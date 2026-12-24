<?php

namespace Tests\Unit;

use App\Erp\Winthor\WinthorFonte;
use PDO;
use Tests\TestCase;

/**
 * Chamado #35 (carga da Boa Mesa): ramos de atividade antes das lojas, só o primeiro e-mail da NF,
 * múltiplo 0 vazio, departamento da própria seção e a chave dos títulos. Sem Oracle aqui: a
 * estrutura é conferida no texto e o que o SQLite entende roda nele (NVL trocado por IFNULL).
 * As consultas ficam a validar com --simular na base do cliente.
 */
class ConsultasCargaBoaMesaTest extends TestCase
{
    private function sql(string $rota): string
    {
        return WinthorFonte::daConfiguracao()->consulta($rota);
    }

    private function sqlite(string $estrutura): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec($estrutura);

        return $pdo;
    }

    public function test_ramos_vao_antes_das_lojas_na_carga_e_no_grupo_cadastros(): void
    {
        $rotas = array_keys(config('extrator.rotas'));
        $this->assertLessThan(array_search('lojas', $rotas, true), array_search('ramos-atividade', $rotas, true));
        $this->assertSame(['descricao'], config('extrator.rotas.ramos-atividade.chave'));

        $cadastros = config('extrator.grupos.cadastros');
        $this->assertLessThan(array_search('lojas', $cadastros, true), array_search('ramos-atividade', $cadastros, true));
        // A empresa de trade não manda o cadastro da loja (nem o ramo dela).
        $this->assertNotContains('ramos-atividade', config('extrator.grupos.equipe'));
    }

    public function test_ramos_so_os_usados_e_um_nome_por_ramo(): void
    {
        $pdo = $this->sqlite("CREATE TABLE PCATIVI (CODATIV INT, RAMO TEXT);
            CREATE TABLE PCCLIENT (CODCLI INT, CODATV1 INT);
            INSERT INTO PCATIVI VALUES (1, 'MERCADO'), (2, 'mercado '), (3, 'PADARIA'), (4, 'SEM CLIENTE'), (5, NULL), (6, '  ');
            INSERT INTO PCCLIENT VALUES (10, 1), (11, 2), (12, 3), (13, 5), (14, 6);");

        // No Oracle o texto vazio já é NULL; no SQLite, não.
        $sql = str_replace('WHERE TRIM(A.RAMO) IS NOT NULL', "WHERE NULLIF(TRIM(A.RAMO), '') IS NOT NULL", $this->sql('ramos-atividade'));
        $linhas = $pdo->query($sql.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame([['DESCRICAO' => 'MERCADO', 'ATIVO' => 'S'], ['DESCRICAO' => 'PADARIA', 'ATIVO' => 'S']], $linhas);
        $this->assertSame([], WinthorFonte::daConfiguracao()->binds($this->sql('ramos-atividade'), null));
    }

    public function test_lojas_mandam_so_o_primeiro_email_da_nf(): void
    {
        $sql = $this->sql('lojas');

        // Chamado #35 (e795cbb): o primeiro token separado por ; , espaço ou quebra de linha, e só se
        // tiver formato de e-mail; senão vai nulo (a API recusaria a loja inteira por este campo).
        $token = "REGEXP_SUBSTR(C.EMAILNFE, '[^;,[:space:]]+', 1, 1)";
        $formato = '^[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}$';
        $this->assertStringContainsString("CASE WHEN REGEXP_LIKE({$token},", $sql);
        $this->assertStringContainsString("'{$formato}')", $sql);
        $this->assertStringContainsString("THEN {$token} END AS EMAIL_NFE", $sql);
        $this->assertStringNotContainsString("REGEXP_SUBSTR(C.EMAILNFE, '[^;,]+', 1, 1)", $sql);
        $this->assertStringContainsString('A.RAMO         AS RAMO_ATIVIDADE', $sql);

        // O mesmo padrão em PHP, para os casos do chamado.
        $primeiro = function (string $v) use ($formato): ?string {
            if (! preg_match('/[^;,\s]+/', $v, $m)) {
                return null;
            }

            return preg_match('/'.$formato.'/', $m[0]) ? $m[0] : null;
        };
        $this->assertSame('nf@loja.com', $primeiro('nf@loja.com; fin@loja.com'));
        $this->assertSame('nf@loja.com', $primeiro('nf@loja.com,fin@loja.com'));
        $this->assertSame('nf@loja.com', $primeiro(' nf@loja.com '));
        $this->assertSame('nf@loja.com', $primeiro("nf@loja.com\nfin@loja.com"));
        $this->assertSame('nf@loja.com.br', $primeiro('nf@loja.com.br fin@loja.com'));
        $this->assertNull($primeiro('nao tem'));
        $this->assertNull($primeiro('S'));
        $this->assertNull($primeiro('@'));
        $this->assertNull($primeiro('nf@loja'));
        $this->assertNull($primeiro(''));
    }

    public function test_produto_vai_com_o_departamento_da_secao_e_sem_multiplo_zero(): void
    {
        $pdo = $this->sqlite("CREATE TABLE PCPRODUT (CODPROD INT, DESCRICAO TEXT, CODAUXILIAR TEXT, CODEPTO INT, CODSEC INT, CODMARCA INT,
                PESOBRUTO REAL, MULTIPLO REAL, ACEITAVENDAFRACAO TEXT, DTEXCLUSAO TEXT, OBS2 TEXT, ENVIARFORCAVENDAS TEXT, REVENDA TEXT);
            CREATE TABLE PCDEPTO (CODEPTO INT, DESCRICAO TEXT);
            CREATE TABLE PCSECAO (CODSEC INT, CODEPTO INT, DESCRICAO TEXT);
            CREATE TABLE PCMARCA (CODMARCA INT, MARCA TEXT);
            CREATE TABLE PCTABPR (CODPROD INT, NUMREGIAO INT, PVENDA REAL, PERDESCMAX REAL);
            INSERT INTO PCDEPTO VALUES (1, 'ALIMENTOS'), (2, 'PADARIA');
            INSERT INTO PCSECAO VALUES (20, 2, 'BOLOS PRONTOS');
            INSERT INTO PCPRODUT VALUES
                (100, 'BOLO', NULL, 1, 20, NULL, 1, 0, 'N', NULL, NULL, 'S', 'S'),
                (101, 'ARROZ', NULL, 1, NULL, NULL, 1, 6, 'N', NULL, NULL, 'S', 'S');");

        $sql = str_replace('NVL(', 'IFNULL(', $this->sql('produtos'));
        $st = $pdo->prepare($sql.' ORDER BY 1');
        $st->execute(['regiao' => 1, 'so_forca_vendas' => 'N', 'so_revenda' => 'N']);
        $linhas = $st->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame(['PADARIA', 'BOLOS PRONTOS', null], [$linhas[0]['DEPARTAMENTO'], $linhas[0]['SECAO'], $linhas[0]['MULTIPLO_VENDA']]);
        $this->assertSame(['ALIMENTOS', null, 6.0], [$linhas[1]['DEPARTAMENTO'], $linhas[1]['SECAO'], (float) $linhas[1]['MULTIPLO_VENDA']]);
        // O #33 continua: filtros no ATIVO.
        $this->assertSame(['S', 'S'], array_column($linhas, 'ATIVO'));
    }

    /** @return list<array<string, mixed>> */
    private function titulos(): array
    {
        $pdo = $this->sqlite("CREATE TABLE PCPREST (NUMTRANSVENDA INT, PREST TEXT, DUPLIC INT, CODCLI INT, DTEMISSAO TEXT, DTVENC TEXT,
                VALOR REAL, CODCOB TEXT, DTPAG TEXT);
            INSERT INTO PCPREST VALUES
                (5001, '1', 123, 10, '2026-11-01', '2026-12-01', 50, 'BK', NULL),
                (7002, '1', 123, 11, '2026-11-02', '2026-12-02', 70, 'BK', NULL);");

        $fonte = WinthorFonte::daConfiguracao();
        $sql = $fonte->consulta('titulos');
        $st = $pdo->prepare($sql.' ORDER BY P.NUMTRANSVENDA');
        $st->execute($fonte->binds($sql, null));

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function test_titulo_sem_o_parametro_continua_com_a_chave_da_duplicata(): void
    {
        $fonte = WinthorFonte::daConfiguracao();
        $this->assertSame(['desde' => '1900-01-01 00:00:00', 'titulos_chave_transacao' => 'N'], $fonte->binds($fonte->consulta('titulos'), null));

        // Padrão = o de antes: trocar o código sem limpar os títulos da empresa duplicaria a ficha.
        $this->assertSame(['123-1', '123-1'], array_column($this->titulos(), 'CODIGO_EXTERNO'));
        $this->assertSame(['titulos' => ['lote' => 5000, 'incremental' => true]], ['titulos' => config('extrator.rotas.titulos')]);
    }

    public function test_titulo_com_o_parametro_tem_a_chave_da_pcprest(): void
    {
        config(['extrator.erp.titulos_chave_transacao' => true]);
        $linhas = $this->titulos();

        // Mesma duplicata e parcela (filiais diferentes): sem o parâmetro, o mesmo código, "repetido no lote".
        $this->assertSame(['5001-1', '7002-1'], array_column($linhas, 'CODIGO_EXTERNO'));
        $this->assertSame([123, 123], array_map('intval', array_column($linhas, 'DOCUMENTO')));
    }

    public function test_readme_tem_o_passo_de_limpeza_antes_de_ligar_a_chave_dos_titulos(): void
    {
        $readme = (string) file_get_contents(base_path('README.md'));

        $this->assertStringContainsString('## Chave dos títulos (`ERP_TITULOS_CHAVE_TRANSACAO`)', $readme);
        $this->assertStringContainsString('DELETE FROM titulos WHERE empresa_id = <id da empresa>;', $readme);
        $this->assertStringContainsString('ERP_TITULOS_CHAVE_TRANSACAO=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_estoque_da_filial_vai_sem_multiplo_zero(): void
    {
        $pdo = $this->sqlite("CREATE TABLE PCEST (CODPROD INT, CODFILIAL TEXT, QTESTGER REAL, QTRESERV REAL, QTBLOQUEADA REAL);
            CREATE TABLE PCPRODFILIAL (CODPROD INT, CODFILIAL TEXT, MULTIPLO REAL, ACEITAVENDAFRACAO TEXT, PROIBIDAVENDA TEXT);
            INSERT INTO PCEST VALUES (100, '1', 10, 2, 1), (101, '1', 5, 0, 0), (102, '1', 3, 0, 0);
            INSERT INTO PCPRODFILIAL VALUES (100, '1', 0, 'N', 'N'), (101, '1', 12, 'N', 'N');");

        $fonte = WinthorFonte::daConfiguracao();
        $sql = str_replace('NVL(', 'IFNULL(', $fonte->consulta('produtos-filiais'));
        $st = $pdo->prepare($sql.' ORDER BY 1');
        $st->execute($fonte->binds($fonte->consulta('produtos-filiais'), null));
        $linhas = $st->fetchAll(PDO::FETCH_ASSOC);

        // Múltiplo 0 vazio (a API exige > 0 e recusava a linha, estoque junto); sem PCPRODFILIAL, vazio.
        $this->assertSame([null, 12.0, null], array_map(fn ($v) => $v === null ? null : (float) $v, array_column($linhas, 'MULTIPLO_VENDA')));
        $this->assertSame([7.0, 5.0, 3.0], array_map('floatval', array_column($linhas, 'ESTOQUE_DISPONIVEL')));
    }
}

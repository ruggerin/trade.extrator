<?php

namespace Tests\Unit;

use App\Erp\Winthor\WinthorFonte;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * produtos.sql (chamado #33): "só força de vendas" (ENVIARFORCAVENDAS) e "só revenda" (REVENDA) por
 * configuração, no ATIVO (não no WHERE), desligados por padrão. Sem Oracle aqui: os binds vêm da
 * WinthorFonte e o CASE do ATIVO roda num SQLite com o NVL trocado por IFNULL.
 */
class ConsultaProdutosTest extends TestCase
{
    public function test_padrao_desligado_passa_n_nos_dois_filtros(): void
    {
        $fonte = WinthorFonte::daConfiguracao();
        $binds = $fonte->binds($fonte->consulta('produtos'), null);

        $this->assertSame(['regiao' => '1', 'so_forca_vendas' => 'N', 'so_revenda' => 'N'], $binds);
    }

    public function test_configuracao_ligada_passa_s(): void
    {
        config(['extrator.erp.produtos.so_forca_vendas' => true, 'extrator.erp.produtos.so_revenda' => true]);
        $fonte = WinthorFonte::daConfiguracao();
        $binds = $fonte->binds($fonte->consulta('produtos'), null);

        $this->assertSame('S', $binds['so_forca_vendas']);
        $this->assertSame('S', $binds['so_revenda']);

        config(['extrator.erp.produtos.so_forca_vendas' => true, 'extrator.erp.produtos.so_revenda' => false]);
        $binds = WinthorFonte::daConfiguracao()->binds($fonte->consulta('produtos'), null);
        $this->assertSame(['S', 'N'], [$binds['so_forca_vendas'], $binds['so_revenda']]);
    }

    public function test_filtros_ficam_no_ativo_e_nao_no_where(): void
    {
        $sql = WinthorFonte::daConfiguracao()->consulta('produtos');

        $this->assertStringNotContainsStringIgnoringCase('WHERE', $sql);
        $this->assertSame(1, preg_match('/CASE WHEN(.+?)AS ATIVO/s', $sql, $m));
        $this->assertStringContainsString(':so_forca_vendas', $m[1]);
        $this->assertStringContainsString('ENVIARFORCAVENDAS', $m[1]);
        $this->assertStringContainsString(':so_revenda', $m[1]);
        $this->assertStringContainsString('REVENDA', $m[1]);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, string>}> */
    public static function casos(): array
    {
        // [so_forca_vendas, so_revenda, codigo => ATIVO esperado]
        return [
            'desligados = comportamento de antes' => ['N', 'N', ['1' => 'S', '2' => 'S', '3' => 'S', '4' => 'S', '5' => 'N', '6' => 'N']],
            'só força de vendas' => ['S', 'N', ['1' => 'S', '2' => 'N', '3' => 'S', '4' => 'N', '5' => 'N', '6' => 'N']],
            'só revenda' => ['N', 'S', ['1' => 'S', '2' => 'S', '3' => 'N', '4' => 'N', '5' => 'N', '6' => 'N']],
            'os dois (Boa Mesa)' => ['S', 'S', ['1' => 'S', '2' => 'N', '3' => 'N', '4' => 'N', '5' => 'N', '6' => 'N']],
        ];
    }

    /** @param  array<string, string>  $esperado */
    #[DataProvider('casos')]
    public function test_ativo_segue_os_filtros(string $soForcaVendas, string $soRevenda, array $esperado): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE PCPRODUT (CODPROD INT, DTEXCLUSAO TEXT, OBS2 TEXT, ENVIARFORCAVENDAS TEXT, REVENDA TEXT)');
        $pdo->exec("INSERT INTO PCPRODUT VALUES
            (1, NULL, NULL, 'S', 'S'),
            (2, NULL, NULL, NULL, 'S'),
            (3, NULL, NULL, 'S', 'N'),
            (4, NULL, NULL, 'N', NULL),
            (5, '2026-01-01', NULL, 'S', 'S'),
            (6, NULL, 'FL', 'S', 'S')");

        $sql = WinthorFonte::daConfiguracao()->consulta('produtos');
        $this->assertSame(1, preg_match('/(CASE WHEN.+?AS ATIVO)/s', $sql, $m));
        $ativo = str_replace('NVL(', 'IFNULL(', $m[1]);

        $st = $pdo->prepare("SELECT CODPROD, {$ativo} FROM PCPRODUT P ORDER BY CODPROD");
        $st->execute(['so_forca_vendas' => $soForcaVendas, 'so_revenda' => $soRevenda]);

        $this->assertSame($esperado, array_map('strval', $st->fetchAll(PDO::FETCH_KEY_PAIR)));
    }

    public function test_departamento_secao_e_marca_vao_sem_nome_repetido(): void
    {
        $fonte = \App\Erp\Winthor\WinthorFonte::daConfiguracao();
        foreach (['departamentos', 'secoes', 'marcas'] as $rota) {
            $this->assertMatchesRegularExpression('/^SELECT DISTINCT TRIM\(/', $fonte->consulta($rota), $rota);
        }
    }
}

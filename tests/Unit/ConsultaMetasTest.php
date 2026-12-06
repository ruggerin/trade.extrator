<?php

namespace Tests\Unit;

use App\Erp\Mapeador;
use PDO;
use Tests\TestCase;

/**
 * metas.sql (chamado #34, ORA-00979): a consulta de fora agrupa pelas mesmas colunas que devolve,
 * e essas colunas são a chave da rota `metas` no extrator. Sem Oracle aqui: a estrutura é conferida
 * no texto e a soma roda num SQLite com as poucas funções do Oracle trocadas.
 */
class ConsultaMetasTest extends TestCase
{
    private function sql(): string
    {
        return (string) file_get_contents(resource_path('sql/winthor/metas.sql'));
    }

    /** SQL sem os comentários de linha. */
    private function semComentarios(): string
    {
        return (string) preg_replace('/--[^\n]*/', '', $this->sql());
    }

    public function test_agrupa_pelas_colunas_da_chave_e_mantem_os_nomes_de_saida(): void
    {
        $sql = $this->semComentarios();
        $chave = array_map('strtoupper', config('extrator.rotas.metas.chave'));

        // GROUP BY de fora = exatamente as colunas da chave, por nome (sem expressão).
        $this->assertSame(1, preg_match('/\)\s*META\s+GROUP BY\s+(.+)$/s', trim($sql), $m));
        $this->assertSame($chave, array_map('trim', explode(',', $m[1])));

        // A consulta de fora devolve as colunas da chave como estão e os valores com o nome de sempre.
        $fora = substr($sql, 0, (int) stripos($sql, 'FROM ('));
        foreach ($chave as $coluna) {
            $this->assertMatchesRegularExpression('/^\s*(SELECT\s+)?'.$coluna.',?\s*$/m', $fora, "{$coluna} fora da consulta de fora");
        }
        foreach (['VALOR_PREVISTO', 'QUANTIDADE_PREVISTA', 'POSITIVACAO_PREVISTA', 'MIX_PREVISTO', 'PEDIDOS_PREVISTOS', 'ATIVO'] as $coluna) {
            $this->assertMatchesRegularExpression('/\bAS\s+'.$coluna.'\b/', $fora);
        }

        // Nenhum :bind (a rota não passa parâmetro).
        $this->assertSame(0, preg_match('/(?<![:\w]):[a-z_]+\b/i', $sql));
    }

    public function test_meta_geral_soma_por_vendedor_e_mes_qualquer_que_seja_o_codigo(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE PCMETA (CODUSUR INT, DATA TEXT, TIPOMETA TEXT, CODIGO INT, VLVENDAPREV REAL, QTVENDAPREV REAL, CLIPOSPREV INT, MIXPREV INT, PEDIDOSPREV INT)');
        $pdo->exec('CREATE TABLE PCDEPTO (CODEPTO INT, DESCRICAO TEXT)');
        $pdo->exec('CREATE TABLE PCSECAO (CODSEC INT, CODEPTO INT, DESCRICAO TEXT)');
        $pdo->exec("INSERT INTO PCDEPTO VALUES (1, 'MERCEARIA')");
        $pdo->exec("INSERT INTO PCSECAO VALUES (10, 1, 'GRAOS')");
        $pdo->exec("INSERT INTO PCMETA VALUES
            (374, '2026-11-01', 'M', 0, 1000, 10, 20, 5, 30),
            (374, '2026-11-01', 'M', 374, 500, 5, 10, 8, 15),
            (374, '2026-12-01', 'M', 0, 700, 7, 14, 4, 21),
            (374, '2026-11-01', 'D', 1, 300, 3, 6, 2, 9),
            (374, '2026-11-01', 'D', 1, 200, 2, 4, 3, 6),
            (374, '2026-11-01', 'S', 10, 150, 1, 2, 1, 3),
            (374, '2026-11-01', 'P', 1234, 80, 8, 1, 1, 1),
            (374, '2026-11-01', 'F', 99, 9999, 0, 0, 0, 0),
            (375, '2026-11-01', 'M', 0, 400, 4, 8, 2, 12)");

        // Troca só o que o SQLite não tem; o filtro de data do Oracle sai (as linhas já são do período).
        $sql = $this->sql();
        $sql = preg_replace("/TO_CHAR\(M\.DATA, 'YYYY-MM'\)/", "strftime('%Y-%m', M.DATA)", $sql);
        $sql = preg_replace('/TO_CHAR\(M\.CODIGO\)/', 'CAST(M.CODIGO AS TEXT)', $sql);
        $sql = preg_replace('/\s+AND M\.DATA\s+[<>]=?\s+ADD_MONTHS\(TRUNC\(SYSDATE, \'MM\'\), -?1\)/', '', $sql);
        $this->assertStringNotContainsString('SYSDATE', $sql);

        $linhas = $pdo->query($sql.' ORDER BY 1, 2, 3')->fetchAll(PDO::FETCH_ASSOC);
        $itens = array_map(fn ($l) => Mapeador::item('metas', $l), $linhas);

        $geral = array_values(array_filter($itens, fn ($i) => $i['tipo'] === 'GERAL'));
        $this->assertCount(3, $geral);
        $this->assertSame(['codigo_externo_vendedor' => '374', 'periodo' => '2026-11', 'tipo' => 'GERAL'], array_intersect_key($geral[0], array_flip(['codigo_externo_vendedor', 'periodo', 'tipo'])));
        $this->assertEquals(1500, $geral[0]['valor_previsto']);
        $this->assertEquals(45, $geral[0]['pedidos_previstos']);
        $this->assertEquals(8, $geral[0]['mix_previsto']);
        $this->assertArrayNotHasKey('codigo_externo_produto', $geral[0]);
        $this->assertEquals(700, $geral[1]['valor_previsto']);
        $this->assertSame('375', $geral[2]['codigo_externo_vendedor']);

        $porTipo = fn (string $tipo) => array_values(array_filter($itens, fn ($i) => $i['tipo'] === $tipo));
        $this->assertCount(1, $porTipo('DEPARTAMENTO'));
        $this->assertSame('MERCEARIA', $porTipo('DEPARTAMENTO')[0]['departamento']);
        $this->assertEquals(500, $porTipo('DEPARTAMENTO')[0]['valor_previsto']);
        $this->assertSame(['MERCEARIA', 'GRAOS'], [$porTipo('SECAO')[0]['departamento'], $porTipo('SECAO')[0]['secao']]);
        $this->assertSame('1234', $porTipo('PRODUTO')[0]['codigo_externo_produto']);
        // Fornecedor (F) fica de fora.
        $this->assertCount(6, $itens);
    }
}

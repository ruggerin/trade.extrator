<?php

namespace Tests\Unit;

use App\Erp\RelatorioEstrutura;
use App\Erp\Winthor\DicionarioOracle;
use Illuminate\Database\ConnectionInterface;
use Mockery;
use Tests\TestCase;

class EstruturaErpTest extends TestCase
{
    /** Conexão falsa: responde pelo começo de cada consulta do dicionário. */
    private function conexao(): ConnectionInterface
    {
        $db = Mockery::mock(ConnectionInterface::class);
        $db->shouldReceive('select')->andReturnUsing(function (string $sql, array $p) {
            if (str_contains($sql, 'FROM all_objects') && $p[0] === 'PCROTACLI') {
                return [(object) ['OWNER' => 'WINTHOR', 'OBJECT_TYPE' => 'TABLE', 'NUM_ROWS' => 1200, 'LAST_ANALYZED' => '2026-11-01', 'COMMENTS' => null]];
            }
            if (str_contains($sql, 'FROM all_objects')) {
                return [];
            }
            if (str_contains($sql, 'all_tab_columns')) {
                return [
                    (object) ['COLUMN_NAME' => 'CODUSUR', 'DATA_TYPE' => 'NUMBER', 'DATA_LENGTH' => 22, 'DATA_PRECISION' => 4, 'DATA_SCALE' => 0, 'NULLABLE' => 'N', 'COMMENTS' => 'RCA'],
                    (object) ['COLUMN_NAME' => 'CLIENTE', 'DATA_TYPE' => 'VARCHAR2', 'DATA_LENGTH' => 60, 'DATA_PRECISION' => null, 'DATA_SCALE' => null, 'NULLABLE' => 'Y', 'COMMENTS' => null],
                ];
            }
            if (str_contains($sql, 'all_indexes')) {
                return [(object) ['INDEX_NAME' => 'PK', 'UNIQUENESS' => 'UNIQUE', 'COLUNAS' => 'CODUSUR, CODCLI']];
            }
            if (str_contains($sql, 'ROWNUM')) {
                return [(object) ['CODUSUR' => 374, 'CLIENTE' => 'MERCADINHO SAO JOSE']];
            }

            return [];
        });

        return $db;
    }

    public function test_levanta_a_tabela_e_mascara_dado_pessoal_na_amostra(): void
    {
        $dicionario = new DicionarioOracle($this->conexao());

        $rota = $dicionario->tabela('pcrotacli', 3);
        $this->assertSame('WINTHOR', $rota[0]['dono']);
        $this->assertSame(['CODUSUR', 'CLIENTE'], array_column($rota[0]['colunas'], 'column_name'));
        $this->assertSame(['codusur' => 374, 'cliente' => 'ME***'], $rota[0]['amostra'][0]);

        $this->assertSame([], $dicionario->tabela('PCNAOEXISTE'));
        // Nome que não é identificador nem chega ao banco.
        $this->assertSame([], $dicionario->tabela('PCCLIENT; DROP TABLE X'));
    }

    public function test_relatorio_lista_colunas_indices_e_o_que_faltou(): void
    {
        $dicionario = new DicionarioOracle($this->conexao());
        $md = RelatorioEstrutura::markdown(
            ['Rota de visita' => ['PCROTACLI', 'PCNAOEXISTE']],
            ['PCROTACLI' => $dicionario->tabela('PCROTACLI', 3), 'PCNAOEXISTE' => []],
            [],
            '28/11/2026 10:00',
        );

        $this->assertStringContainsString('**Não encontradas** (não existem com esse nome ou o usuário não tem acesso): PCNAOEXISTE', $md);
        $this->assertStringContainsString('| CODUSUR | NUMBER(4) | não | RCA |', $md);
        $this->assertStringContainsString('| CLIENTE | VARCHAR2(60) | sim |  |', $md);
        $this->assertStringContainsString('Índices: único (CODUSUR, CODCLI).', $md);
        $this->assertStringContainsString('| 374 | ME*** |', $md);
        $this->assertStringNotContainsString('MERCADINHO', $md);
    }
}

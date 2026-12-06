<?php

namespace Tests\Feature;

use App\Erp\Winthor\PedidosWinthor;
use App\Horus\ClienteHorus;
use App\Sincronizacao\EnvioPedidos;
use App\Sincronizacao\Estado;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Pedido de venda do Horus para a fila do Winthor (PCPEDCFV/PCPEDIFV) e a situação de volta. O
 * Winthor é imitado no SQLite em memória com as colunas que o envio usa; a API do Horus, no
 * Http::fake.
 */
class EnvioPedidosTest extends TestCase
{
    /** @var array<string, list<array<string, mixed>>> pedidos por status_integracao (páginas de 1) */
    private array $fila = [];

    /** @var list<array<string, mixed>> retornos que chegaram ao Horus */
    private array $retornos = [];

    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-pedidos-'.uniqid();

        Schema::create('PCPEDCFV', function ($t) {
            foreach (['NUMPEDRCA', 'CGCCLI', 'CODUSUR', 'DTABERTURAPEDPALM', 'CODCLI', 'DTFECHAMENTOPEDPALM', 'CODFILIAL', 'CONDVENDA', 'ORIGEMPED', 'CODCOB', 'CODPLPAG', 'NUMPEDCLI', 'NUMPED', 'OBSERVACAO_PC'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('IMPORTADO');
        });
        Schema::create('PCPEDIFV', function ($t) {
            foreach (['NUMPEDRCA', 'CGCCLI', 'CODUSUR', 'DTABERTURAPEDPALM', 'CODPROD', 'USAUNIDADEMASTER'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('NUMSEQ');
            $t->float('PVENDA');
            $t->float('QT');
        });
        // Quantidade zero falha no banco, para testar a falha no meio do lote.
        DB::statement('CREATE TRIGGER qt_positiva BEFORE INSERT ON PCPEDIFV WHEN NEW.QT <= 0 BEGIN SELECT RAISE(ABORT, \'QT invalida\'); END');
        Schema::create('PCPEDC', function ($t) {
            $t->string('NUMPED');
            $t->string('POSICAO');
        });

        Http::fake(function (Request $r) {
            if ($r->method() === 'PUT') {
                array_push($this->retornos, ...$r['items']);

                return Http::response(['total' => count($r['items']), 'results' => []]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $pedidos = $this->fila[$q['status_integracao']] ?? [];
            $pagina = (int) ($q['cursor'] ?? 0);

            return Http::response([
                'data' => array_slice($pedidos, $pagina, 1),
                'next_cursor' => $pagina + 1 < count($pedidos) ? (string) ($pagina + 1) : null,
            ]);
        });
    }

    /** @param  list<int>  $importadoOk */
    private function envio(array $importadoOk = [PedidosWinthor::LIBERADO]): EnvioPedidos
    {
        return new EnvioPedidos(
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new PedidosWinthor('sqlite', '1', 'America/Manaus', $importadoOk),
            new Estado($this->pasta),
        );
    }

    private function pedido(array $extra = []): array
    {
        return array_replace([
            'uuid' => 'u-'.($extra['numero'] ?? 1042),
            'numero' => 1042,
            'loja_codigo_externo' => '195',
            'loja_cnpj' => '07552901001379',
            'vendedor_codigo_externo' => '15',
            'filial_codigo_externo' => '2',
            'cobranca_codigo_externo' => 'R',
            'plano_pagamento_codigo_externo' => '3',
            'tipo_venda_codigo_externo' => null,
            'numero_pedido_cliente' => null,
            'aprovado_em' => '2026-11-29T14:00:00Z',
            'itens' => [
                ['codigo_externo_produto' => '35041', 'quantidade' => 12, 'preco' => 12.8],
                ['codigo_externo_produto' => '35042', 'quantidade' => 6, 'preco' => 25.6],
            ],
        ], $extra);
    }

    public function test_grava_na_fila_do_winthor_e_devolve_recebido_ou_erro(): void
    {
        $this->fila['AGUARDANDO'] = [$this->pedido(), $this->pedido(['numero' => 1043, 'loja_cnpj' => null])];

        $resultado = $this->envio()->enviar();

        $this->assertSame([2, 1, 1], [$resultado->lidos, $resultado->gravados, $resultado->incompletos]);
        $cabecalho = (array) DB::table('PCPEDCFV')->first();
        $this->assertSame(['1042', '07552901001379', '15', '195', '2', 'R', '3', '1', 'F', 1], [
            $cabecalho['NUMPEDRCA'], $cabecalho['CGCCLI'], $cabecalho['CODUSUR'], $cabecalho['CODCLI'], $cabecalho['CODFILIAL'],
            $cabecalho['CODCOB'], $cabecalho['CODPLPAG'], $cabecalho['CONDVENDA'], $cabecalho['ORIGEMPED'], $cabecalho['IMPORTADO'],
        ]);
        // Aprovado às 14h UTC = 10h em Manaus; sem número do cliente, a coluna fica nula.
        $this->assertSame('2026-11-29 10:00:00', $cabecalho['DTABERTURAPEDPALM']);
        $this->assertNull($cabecalho['NUMPEDCLI']);
        $itens = DB::table('PCPEDIFV')->orderBy('NUMSEQ')->get();
        $this->assertSame([[1, '35041', 12.0, 12.8, 'N'], [2, '35042', 6.0, 25.6, 'N']],
            $itens->map(fn ($i) => [(int) $i->NUMSEQ, $i->CODPROD, (float) $i->QT, (float) $i->PVENDA, $i->USAUNIDADEMASTER])->all());

        $this->assertSame(['uuid' => 'u-1042', 'situacao' => 'RECEBIDO'], $this->retornos[0]);
        $this->assertSame('ERRO', $this->retornos[1]['situacao']);
        $this->assertStringContainsString('CNPJ da loja', $this->retornos[1]['mensagens'][0]['texto']);
    }

    public function test_reenvio_nao_duplica_e_rejeitado_e_trocado_pelo_corrigido(): void
    {
        $this->fila['AGUARDANDO'] = [$this->pedido()];
        $this->envio()->enviar();

        // O RECEBIDO se perdeu: o pedido volta AGUARDANDO e já está na fila.
        $resultado = $this->envio()->enviar();
        $this->assertSame([0, 1], [$resultado->gravados, $resultado->jaNaFila]);
        $this->assertSame(1, DB::table('PCPEDCFV')->count());
        $this->assertSame(2, DB::table('PCPEDIFV')->count());
        $this->assertSame(['RECEBIDO', 'RECEBIDO'], array_column($this->retornos, 'situacao'));

        // Rejeitado no Winthor, corrigido no Horus e reenviado: a fila fica com a versão nova.
        DB::table('PCPEDCFV')->update(['IMPORTADO' => PedidosWinthor::REJEITADO, 'OBSERVACAO_PC' => 'Sem estoque']);
        $this->fila['AGUARDANDO'] = [$this->pedido(['itens' => [['codigo_externo_produto' => '35041', 'quantidade' => 2, 'preco' => 12.8]]])];
        $this->assertSame(1, $this->envio()->enviar()->gravados);
        $this->assertSame([1, null], [(int) DB::table('PCPEDCFV')->value('IMPORTADO'), DB::table('PCPEDCFV')->value('OBSERVACAO_PC')]);
        $this->assertSame(['35041'], DB::table('PCPEDIFV')->pluck('CODPROD')->all());
    }

    public function test_acompanha_a_fila_e_a_posicao(): void
    {
        $linhas = fn (int $numero) => (new PedidosWinthor('sqlite', '1', 'America/Manaus'))->linhas($this->pedido(['numero' => $numero]));
        $winthor = new PedidosWinthor('sqlite', '1', 'America/Manaus');
        foreach ([1 => 4, 2 => 3, 3 => 1, 4 => 9] as $numero => $importado) {
            $winthor->gravar($linhas($numero));
            DB::table('PCPEDCFV')->where('NUMPEDRCA', $numero)->update(['IMPORTADO' => $importado]);
        }
        DB::table('PCPEDCFV')->where('NUMPEDRCA', 1)->update(['NUMPED' => '900']);
        DB::table('PCPEDCFV')->where('NUMPEDRCA', 2)->update(['OBSERVACAO_PC' => ' Cliente bloqueado ']);
        DB::table('PCPEDC')->insert([['NUMPED' => '800', 'POSICAO' => 'M'], ['NUMPED' => '801', 'POSICAO' => 'F'], ['NUMPED' => '802', 'POSICAO' => 'L']]);

        $this->fila['RECEBIDO'] = array_map(fn ($n) => $this->pedido(['numero' => $n]), [1, 2, 3, 4]);
        $this->fila['IMPORTADO'] = [
            $this->pedido(['numero' => 10, 'numero_pedido_erp' => '800', 'posicao_erp' => 'L']),  // mudou
            $this->pedido(['numero' => 11, 'numero_pedido_erp' => '801', 'posicao_erp' => 'F']),  // final, nem lê
            $this->pedido(['numero' => 12, 'numero_pedido_erp' => '802', 'posicao_erp' => 'L']),  // igual
        ];

        $this->envio()->acompanhar();

        $this->assertSame([
            ['uuid' => 'u-1', 'situacao' => 'IMPORTADO', 'numero_pedido_erp' => '900'],
            ['uuid' => 'u-2', 'situacao' => 'ERRO', 'mensagens' => [['tipo' => 'ERRO', 'texto' => 'Cliente bloqueado']]],
            ['uuid' => 'u-4', 'situacao' => 'CANCELADO_NO_ERP', 'mensagens' => [['tipo' => 'INFO', 'texto' => 'Excluído da fila de pedidos do Winthor.']]],
            ['uuid' => 'u-10', 'situacao' => 'POSICAO', 'posicao_erp' => 'M'],
        ], $this->retornos);
    }

    public function test_falha_do_banco_para_mas_devolve_o_que_ja_gravou(): void
    {
        $this->fila['AGUARDANDO'] = [
            $this->pedido(),
            $this->pedido(['numero' => 1043, 'itens' => [['codigo_externo_produto' => '35041', 'quantidade' => 0, 'preco' => 1]]]),
            $this->pedido(['numero' => 1044]),
        ];

        try {
            $this->envio()->enviar();
            $this->fail('Devia relançar a falha do banco.');
        } catch (QueryException) {
        }

        // O primeiro foi gravado e recebeu RECEBIDO; o que falhou e o seguinte ficam para a próxima.
        $this->assertSame([['uuid' => 'u-1042', 'situacao' => 'RECEBIDO']], $this->retornos);
        $this->assertSame(['1042'], DB::table('PCPEDCFV')->pluck('NUMPEDRCA')->all());
    }

    public function test_simulacao_nao_grava_e_comando_desligado_nao_faz_nada(): void
    {
        $this->fila['AGUARDANDO'] = [$this->pedido()];

        $resultado = $this->envio()->enviar(simular: true);
        $this->assertSame(0, DB::table('PCPEDCFV')->count());
        $this->assertSame('1042', (string) $resultado->exemplos[0]['cabecalho']['NUMPEDRCA']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'dry_run=1'));

        config(['extrator.pedidos_venda.gravar' => false]);
        $this->artisan('horus:enviar-pedidos')->expectsOutputToContain('desligado')->assertSuccessful();
    }
    /** Chamado #40: na Boa Mesa o Winthor deixa IMPORTADO = 2 com NUMPED e nunca grava 4. */
    public function test_boa_mesa_importado_2_com_numped_vira_importado(): void
    {
        $winthor = new PedidosWinthor('sqlite', '1', 'America/Manaus');
        foreach ([1 => ['2', '900'], 2 => ['2', null], 3 => ['4', '901']] as $numero => [$importado, $numped]) {
            $winthor->gravar($winthor->linhas($this->pedido(['numero' => $numero])));
            DB::table('PCPEDCFV')->where('NUMPEDRCA', $numero)->update(['IMPORTADO' => $importado, 'NUMPED' => $numped]);
        }
        $this->fila['RECEBIDO'] = array_map(fn ($n) => $this->pedido(['numero' => $n]), [1, 2, 3]);

        // Padrão (Via Certa): 2 é "processando", mesmo com NUMPED; só o 4 volta.
        $this->envio()->acompanhar();
        $this->assertSame([['uuid' => 'u-3', 'situacao' => 'IMPORTADO', 'numero_pedido_erp' => '901']], $this->retornos);

        // Boa Mesa (ERP_FILA_IMPORTADO_OK=2,4): 2 com NUMPED volta com o número; sem NUMPED, nada.
        $this->retornos = [];
        $this->envio(PedidosWinthor::listaDeSituacoes('2,4'))->acompanhar();
        $this->assertSame([
            ['uuid' => 'u-1', 'situacao' => 'IMPORTADO', 'numero_pedido_erp' => '900'],
            ['uuid' => 'u-3', 'situacao' => 'IMPORTADO', 'numero_pedido_erp' => '901'],
        ], $this->retornos);
    }

    public function test_lista_de_situacoes_importadas_do_env(): void
    {
        $this->assertSame([2, 4], PedidosWinthor::listaDeSituacoes('2,4'));
        $this->assertSame([2, 4], PedidosWinthor::listaDeSituacoes(' 2 , 4 ,2'));
        $this->assertSame([4], PedidosWinthor::listaDeSituacoes(''));
        $this->assertSame([4], PedidosWinthor::listaDeSituacoes(null));
        // Pendente, rejeitado e excluído nunca contam como importado.
        $this->assertSame([2], PedidosWinthor::listaDeSituacoes('1,2,3,9'));
        $this->assertSame([4], PedidosWinthor::listaDeSituacoes('3,9'));
    }
}

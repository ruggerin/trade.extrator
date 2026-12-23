<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Chamado #112 (docs/196 no repositório do Horus): com `so_lojas_do_horus`, o pedido de loja que
 * ainda não estava no Horus ficava de fora e a marca andava; quando a loja chegava, a entrega ia e
 * voltava recusada ("envie o pedido antes da entrega"). Com `historico_loja_nova`, a loja nova tem
 * o histórico da rota reenviado desde a primeira carga. Também: `pending` do Horus não é recusado.
 */
class HistoricoLojaNovaTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $enviados = [];

    /** @var list<string> */
    private array $lojasDoHorus = ['100'];

    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-loja-nova-'.uniqid();
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => array_map(fn ($c) => ['codigo_externo' => $c], $this->lojasDoHorus), 'next_cursor' => null]);
            }
            array_push($this->enviados, ...$r['items']);

            return Http::response(['total' => count($r['items']), 'created' => count($r['items']), 'results' => []]);
        });
    }

    private function sincronizador(bool $historico, ?array &$leituras = null): Sincronizador
    {
        $leituras = [];
        $fonte = new class($leituras) implements FonteErp
        {
            public function __construct(private array &$leituras) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                $this->leituras[] = $desde?->format('Y-m-d');
                // Leitura incremental (desde a marca): só o pedido novo. Desde a primeira carga: o histórico.
                $recentes = [['numero_pedido' => '3', 'codigo_externo_loja' => '100']];

                return $desde !== null && $desde->format('Y-m-d') === '2026-11-01'
                    ? [['numero_pedido' => '1', 'codigo_externo_loja' => '200'], ['numero_pedido' => '2', 'codigo_externo_loja' => '999'], ...$recentes, ['numero_pedido' => '4', 'codigo_externo_loja' => '200']]
                    : $recentes;
            }
        };

        return new Sincronizador(
            $fonte,
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pasta),
            ['pedidos' => ['lote' => 100, 'incremental' => true, 'primeira_carga' => true, 'so_lojas_do_horus' => true, 'historico_loja_nova' => $historico]],
            Carbon::create(2026, 11, 1),
        );
    }

    public function test_loja_nova_no_horus_tem_o_historico_reenviado_uma_vez(): void
    {
        // Primeira execução com a opção: só anota as lojas vistas.
        $this->sincronizador(true)->sincronizar('pedidos');
        $this->assertSame(['3'], array_column($this->enviados, 'numero_pedido'));

        // A loja 200 entrou no Horus: os pedidos dela desde a primeira carga vão (e só os dela).
        $this->lojasDoHorus = ['100', '200'];
        $this->enviados = [];
        $resultado = $this->sincronizador(true, $leituras)->sincronizar('pedidos');
        $this->assertSame(['3', '1', '4'], array_column($this->enviados, 'numero_pedido'));
        $this->assertSame(1, $resultado->lojasNovas);
        $this->assertStringContainsString('histórico de 1 loja(s) nova(s) no Horus reenviado', $resultado->resumo());
        $this->assertSame('2026-11-01', end($leituras));

        // Na próxima, a 200 já não é nova.
        $this->enviados = [];
        $this->sincronizador(true)->sincronizar('pedidos');
        $this->assertSame(['3'], array_column($this->enviados, 'numero_pedido'));
    }

    public function test_simulacao_nao_grava_as_lojas_vistas(): void
    {
        $this->sincronizador(true)->sincronizar('pedidos');
        $this->lojasDoHorus = ['100', '200'];
        $this->sincronizador(true)->sincronizar('pedidos', simular: true);

        $this->enviados = [];
        $this->sincronizador(true)->sincronizar('pedidos');
        $this->assertSame(['3', '1', '4'], array_column($this->enviados, 'numero_pedido'));
    }

    public function test_desligado_e_como_antes(): void
    {
        $this->sincronizador(false)->sincronizar('pedidos');
        $this->lojasDoHorus = ['100', '200'];
        $this->enviados = [];
        $resultado = $this->sincronizador(false, $leituras)->sincronizar('pedidos');

        $this->assertSame(['3'], array_column($this->enviados, 'numero_pedido'));
        $this->assertSame(0, $resultado->lojasNovas);
        $this->assertCount(1, $leituras);
        $this->assertFileDoesNotExist($this->pasta.DIRECTORY_SEPARATOR.'retrato-pedidos-lojas-do-horus.json');
    }

    public function test_pending_do_horus_conta_como_aguardando_e_nao_como_recusado(): void
    {
        $resultado = new \App\Horus\ResultadoEnvio('entregas');
        $resultado->somar([
            'total' => 2, 'created' => 1, 'pending' => 1,
            'results' => [
                ['item' => 1, 'codigo_externo' => '10', 'result' => 'created'],
                ['item' => 2, 'codigo_externo' => '11', 'result' => 'pending', 'message' => 'Pedido 11 ainda não chegou: entrega guardada, entra quando o pedido chegar.'],
            ],
        ], [['numero_pedido' => '10'], ['numero_pedido' => '11']]);

        $this->assertSame(0, $resultado->totalRecusados);
        $this->assertSame(1, $resultado->aguardando);
        $this->assertSame('entregas: 2 enviados, 1 criados, 0 atualizados, 0 sem mudança, 0 recusados, 1 aguardando o pedido no Horus (entram quando ele chegar)', $resultado->resumo());
    }
}

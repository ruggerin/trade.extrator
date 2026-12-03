<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Empresa de trade (docs/125): o ERP tem milhares de clientes e o Horus só as lojas atendidas. Com
 * `so_lojas_do_horus`, só vai o pedido de loja que já está no Horus; o resto é contado, não recusado.
 */
class SoLojasDoHorusTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $enviados = [];

    private int $leiturasDeLojas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                $this->leiturasDeLojas++;

                return Http::response(['data' => [['codigo_externo' => '100'], ['codigo_externo' => '200'], ['codigo_externo' => null]], 'next_cursor' => null]);
            }
            array_push($this->enviados, ...$r['items']);

            return Http::response(['total' => count($r['items']), 'created' => count($r['items']), 'results' => []]);
        });
    }

    private function sincronizador(bool $filtrar): Sincronizador
    {
        $fonte = new class implements FonteErp
        {
            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                return [
                    ['numero_pedido' => '1', 'codigo_externo_loja' => '100'],
                    ['numero_pedido' => '2', 'codigo_externo_loja' => '999'],
                    ['numero_pedido' => '3', 'codigo_externo_loja' => '200'],
                    ['numero_pedido' => '4'],
                ];
            }
        };

        return new Sincronizador(
            $fonte,
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado(sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-lojas-'.uniqid()),
            [
                'pedidos' => ['lote' => 100, 'incremental' => true, 'so_lojas_do_horus' => $filtrar],
                'entregas' => ['lote' => 100, 'incremental' => true, 'so_lojas_do_horus' => $filtrar],
            ],
        );
    }

    public function test_manda_so_o_pedido_de_loja_do_horus_e_le_as_lojas_uma_vez(): void
    {
        $sincronizador = $this->sincronizador(true);
        $resultado = $sincronizador->sincronizar('pedidos', simular: true);
        $sincronizador->sincronizar('entregas', simular: true);

        $this->assertSame(['1', '3', '1', '3'], array_column($this->enviados, 'numero_pedido'));
        $this->assertSame(2, $resultado->foraDoHorus);
        $this->assertSame([], $resultado->recusados);
        $this->assertStringContainsString('2 de clientes que não estão no Horus', $resultado->resumo());
        $this->assertSame(1, $this->leiturasDeLojas);
    }

    public function test_desligado_manda_tudo_sem_ler_as_lojas(): void
    {
        $this->sincronizador(false)->sincronizar('pedidos', simular: true);

        $this->assertCount(4, $this->enviados);
        $this->assertSame(0, $this->leiturasDeLojas);
    }
}

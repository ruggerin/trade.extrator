<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Erp\Mapeador;
use App\Horus\ClienteHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Carteira loja × RCA na empresa de trade (docs/129 F1): só lojas do Horus, um par por RCA, a loja
 * nunca partida entre lotes (a API substitui a carteira de cada loja do lote) e nenhum cadastro de
 * loja enviado.
 */
class CarteiraTradeTest extends TestCase
{
    /** @var list<array{rota: string, itens: list<array<string, mixed>>}> */
    private array $lotes = [];

    /** @var list<array<string, mixed>> o que o "ERP" devolve na próxima leitura */
    private array $erp = [];

    /** @var list<string> lojas que o Horus devolve em GET /lojas */
    private array $lojasDoHorus = ['100', '200', '300'];

    private string $pastaEstado;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pastaEstado = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-carteira-'.uniqid();
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => array_map(fn ($c) => ['codigo_externo' => $c], $this->lojasDoHorus), 'next_cursor' => null]);
            }
            $this->lotes[] = ['rota' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'itens' => $r['items']];

            return Http::response(['total' => count($r['items']), 'created' => count($r['items']), 'results' => []]);
        });
    }

    private function sincronizador(int $lote = 5000): Sincronizador
    {
        $fonte = new class($this) implements FonteErp
        {
            public function __construct(private readonly CarteiraTradeTest $teste) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                // Mesmo caminho da fonte real: linha do ERP → Mapeador.
                foreach ($this->teste->linhasDoErp() as $linha) {
                    yield Mapeador::item($rota, $linha);
                }
            }
        };

        return new Sincronizador(
            $fonte,
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pastaEstado),
            ['carteira' => ['lote' => $lote, 'incremental' => false, 'chave' => ['codigo_externo_loja'], 'pares_vendedor_loja' => true, 'so_lojas_do_horus' => true]],
        );
    }

    /** @return list<array<string, mixed>> */
    public function linhasDoErp(): array
    {
        return $this->erp;
    }

    /** @return list<array<string, mixed>> */
    private function pares(): array
    {
        $pares = [];
        foreach ($this->lotes as $lote) {
            array_push($pares, ...$lote['itens']);
        }

        return $pares;
    }

    public function test_manda_um_par_por_rca_so_das_lojas_do_horus(): void
    {
        $this->erp = [
            ['CODIGO_EXTERNO_LOJA' => '100', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => '20'],
            ['CODIGO_EXTERNO_LOJA' => '999', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => null],  // não está no Horus
            ['CODIGO_EXTERNO_LOJA' => '200', 'VENDEDOR_1' => '30', 'VENDEDOR_2' => '30'],  // repetido vira um
            ['CODIGO_EXTERNO_LOJA' => '300', 'VENDEDOR_1' => null, 'VENDEDOR_2' => null],  // sem RCA: nada
        ];

        $resultado = $this->sincronizador()->sincronizar('carteira', simular: true);

        $this->assertSame([
            ['codigo_externo_loja' => '100', 'codigo_externo_vendedor' => '10'],
            ['codigo_externo_loja' => '100', 'codigo_externo_vendedor' => '20'],
            ['codigo_externo_loja' => '200', 'codigo_externo_vendedor' => '30'],
        ], $this->pares());
        $this->assertSame(['carteira'], array_values(array_unique(array_column($this->lotes, 'rota'))));  // nunca /lojas
        $this->assertSame(1, $resultado->foraDoHorus);
    }

    public function test_nao_parte_a_loja_entre_dois_lotes(): void
    {
        $this->erp = [
            ['CODIGO_EXTERNO_LOJA' => '100', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => '20'],
            ['CODIGO_EXTERNO_LOJA' => '200', 'VENDEDOR_1' => '30', 'VENDEDOR_2' => '40'],
            ['CODIGO_EXTERNO_LOJA' => '300', 'VENDEDOR_1' => '50', 'VENDEDOR_2' => '60'],
        ];

        // Lote de 3 pares: com corte seco a loja 200 cairia metade em cada lote.
        $this->sincronizador(lote: 3)->sincronizar('carteira', simular: true);

        $this->assertGreaterThan(1, count($this->lotes));
        foreach ($this->lotes as $lote) {
            foreach (array_count_values(array_column($lote['itens'], 'codigo_externo_loja')) as $loja => $quantos) {
                $this->assertSame(2, $quantos, "loja {$loja} partida entre lotes");
            }
        }
        $this->assertCount(6, $this->pares());
    }

    public function test_so_manda_de_novo_a_loja_cuja_carteira_mudou(): void
    {
        $this->erp = [
            ['CODIGO_EXTERNO_LOJA' => '100', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => null],
            ['CODIGO_EXTERNO_LOJA' => '200', 'VENDEDOR_1' => '30', 'VENDEDOR_2' => null],
        ];
        $this->sincronizador()->sincronizar('carteira');

        $this->lotes = [];
        $this->erp[1]['VENDEDOR_1'] = '31';  // loja 200 trocou de RCA
        $resultado = $this->sincronizador()->sincronizar('carteira');

        $this->assertSame([['codigo_externo_loja' => '200', 'codigo_externo_vendedor' => '31']], $this->pares());
        $this->assertSame(1, $resultado->iguais);
    }

    public function test_loja_que_entra_no_horus_depois_vai_como_nova(): void
    {
        $this->erp = [['CODIGO_EXTERNO_LOJA' => '999', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => null]];
        $this->sincronizador()->sincronizar('carteira');
        $this->assertSame([], $this->pares());

        // A loja 999 foi cadastrada no Horus: o retrato não a guardou, então vai agora.
        $this->lojasDoHorus[] = '999';
        $this->sincronizador()->sincronizar('carteira');

        $this->assertSame([['codigo_externo_loja' => '999', 'codigo_externo_vendedor' => '10']], $this->pares());
    }

    public function test_grupo_equipe_do_trade_tem_a_carteira_e_nao_tem_lojas(): void
    {
        $this->assertSame(['supervisores', 'vendedores', 'carteira', 'redes', 'lojas-rede'], config('extrator.grupos.equipe'));
        $this->assertNotContains('carteira', config('extrator.grupos.cadastros'));  // força de vendas: vai com a loja
        // Ordem da carga: vendedores antes da carteira (a API recusa vendedor desconhecido).
        $ordem = array_keys(config('extrator.rotas'));
        $this->assertLessThan(array_search('carteira', $ordem), array_search('vendedores', $ordem));
    }
}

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
 * Rede de clientes do Winthor (PCREDECLIENTE): `redes` cadastra as redes pelo código (CODREDE), e
 * `lojas-rede` (empresa de trade) põe a rede nas lojas que já estão no Horus, por PUT /lojas só com o
 * código da loja e o da rede.
 */
class RedeLojasTest extends TestCase
{
    /** @var list<array{rota: string, itens: list<array<string, mixed>>}> */
    private array $lotes = [];

    /** @var array<string, list<array<string, mixed>>> linhas do "ERP" por rota */
    private array $erp = [];

    /** @var list<string> rotas que o comando leu do "ERP" */
    public array $lidas = [];

    private string $pastaEstado;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pastaEstado = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-rede-'.uniqid();
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => [['codigo_externo' => '100'], ['codigo_externo' => '200']], 'next_cursor' => null]);
            }
            $this->lotes[] = ['rota' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'itens' => $r['items']];

            return Http::response(['total' => count($r['items']), 'created' => count($r['items']), 'results' => []]);
        });
    }

    private function fonte(): FonteErp
    {
        return new class($this) implements FonteErp
        {
            public function __construct(private readonly RedeLojasTest $teste) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                $this->teste->lidas[] = $rota;
                foreach ($this->teste->linhasDoErp($rota) as $linha) {
                    yield Mapeador::item($rota, $linha);
                }
            }
        };
    }

    private function sincronizador(): Sincronizador
    {
        return new Sincronizador(
            $this->fonte(),
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pastaEstado),
            (array) config('extrator.rotas'),
        );
    }

    /** @return list<array<string, mixed>> */
    public function linhasDoErp(string $rota): array
    {
        return $this->erp[$rota] ?? [];
    }

    public function test_rede_da_loja_vai_para_lojas_so_com_codigo_e_rede_e_so_das_lojas_do_horus(): void
    {
        $this->erp['lojas-rede'] = [
            ['CODIGO_EXTERNO' => '100', 'CODIGO_EXTERNO_REDE' => 12],  // número no Oracle: vai como texto
            ['CODIGO_EXTERNO' => '999', 'CODIGO_EXTERNO_REDE' => 12],  // não está no Horus
            ['CODIGO_EXTERNO' => '200', 'CODIGO_EXTERNO_REDE' => 7],
        ];

        $resultado = $this->sincronizador()->sincronizar('lojas-rede');

        $this->assertSame([[
            'rota' => 'lojas',
            'itens' => [['codigo_externo' => '100', 'codigo_externo_rede' => '12'], ['codigo_externo' => '200', 'codigo_externo_rede' => '7']],
        ]], $this->lotes);
        $this->assertSame(1, $resultado->foraDoHorus);
        // O resumo (log e painel) diz "lojas-rede", não "lojas": o trade nunca manda o cadastro (chamado #64).
        $this->assertStringStartsWith('lojas-rede: ', $resultado->resumo());

        // Só a loja que trocou de rede vai de novo.
        $this->lotes = [];
        $this->erp['lojas-rede'][2]['CODIGO_EXTERNO_REDE'] = 30;
        $this->sincronizador()->sincronizar('lojas-rede');
        $this->assertSame([['codigo_externo' => '200', 'codigo_externo_rede' => '30']], $this->lotes[0]['itens']);
    }

    public function test_redes_vao_pelo_codigo_a_renomeada_vai_de_novo_e_a_apagada_vai_inativa(): void
    {
        $this->erp['redes'] = [['CODIGO_EXTERNO' => 12, 'DESCRICAO' => 'NOVA ERA'], ['CODIGO_EXTERNO' => 7, 'DESCRICAO' => 'TOP 10']];
        $this->sincronizador()->sincronizar('redes');
        $this->assertSame(['rota' => 'redes', 'itens' => [
            ['codigo_externo' => '12', 'descricao' => 'NOVA ERA'],
            ['codigo_externo' => '7', 'descricao' => 'TOP 10'],
        ]], $this->lotes[0]);

        $this->lotes = [];
        $this->erp['redes'] = [['CODIGO_EXTERNO' => 12, 'DESCRICAO' => 'NOVA ERA SUPERMERCADOS']];
        $this->sincronizador()->sincronizar('redes');
        $this->assertSame([['codigo_externo' => '12', 'descricao' => 'NOVA ERA SUPERMERCADOS']], $this->lotes[0]['itens']);
        $this->assertSame([['codigo_externo' => '7', 'ativo' => false]], $this->lotes[1]['itens']);
    }

    public function test_retrato_antigo_das_redes_pelo_nome_nao_inativa_nada(): void
    {
        // Retrato de antes do código (chave = nome): fica de lado, nada parece sumido.
        (new Estado($this->pastaEstado))->gravarRetrato('redes', ['NOVA ERA' => 'x', 'TOP 10' => 'y']);
        $this->erp['redes'] = [['CODIGO_EXTERNO' => 12, 'DESCRICAO' => 'NOVA ERA']];

        $this->sincronizador()->sincronizar('redes');

        $this->assertSame([['rota' => 'redes', 'itens' => [['codigo_externo' => '12', 'descricao' => 'NOVA ERA']]]], $this->lotes);
    }

    public function test_rede_vai_antes_da_loja_nos_dois_perfis(): void
    {
        $ordem = array_keys(config('extrator.rotas'));
        $this->assertLessThan(array_search('lojas', $ordem), array_search('redes', $ordem));
        $this->assertLessThan(array_search('lojas-rede', $ordem), array_search('redes', $ordem));
        $this->assertContains('redes', config('extrator.grupos.cadastros'));
        $this->assertNotContains('lojas-rede', config('extrator.grupos.cadastros'));  // força de vendas: a rede vai com a loja
    }

    public function test_sem_rota_o_trade_roda_so_as_do_perfil_e_nunca_o_cadastro_de_lojas(): void
    {
        config(['extrator.perfil' => 'trade', 'extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pastaEstado]);
        $this->app->instance(FonteErp::class, $this->fonte());

        $this->artisan('horus:sincronizar', ['--simular' => true])->assertSuccessful();

        $this->assertSame(['supervisores', 'vendedores', 'redes', 'pedidos', 'entregas', 'carteira', 'lojas-rede'], $this->lidas);
    }

    public function test_sem_rota_a_forca_de_vendas_nao_roda_as_rotas_do_trade(): void
    {
        config(['extrator.perfil' => 'forca_de_vendas', 'extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pastaEstado]);
        $this->app->instance(FonteErp::class, $this->fonte());

        $this->artisan('horus:sincronizar', ['--simular' => true])->assertSuccessful();

        $this->assertContains('lojas', $this->lidas);
        $this->assertNotContains('carteira', $this->lidas);
        $this->assertNotContains('lojas-rede', $this->lidas);
    }
}

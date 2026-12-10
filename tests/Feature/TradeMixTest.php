<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Erp\Mapeador;
use App\Erp\Winthor\WinthorFonte;
use App\Horus\ClienteHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Mix comprado da loja no perfil trade (Praxis #566): atrás de EXTRATOR_TRADE_MIX. Desligado, o trade
 * não mexe no mix (como antes); ligado, manda para o PUT /mix os pares loja × produto faturados nos
 * últimos ERP_MIX_MESES meses, só das lojas do Horus, sem `replace` (só acrescenta) e sem tirar do
 * mix o que deixou de ser comprado. Dados inventados.
 */
class TradeMixTest extends TestCase
{
    private const VARIAVEIS = ['EXTRATOR_TRADE_MIX', 'EXTRATOR_TRADE_CATALOGO', 'ERP_MIX_MESES', 'ERP_MIX_SO_PRODUTOS_DO_HORUS'];

    /** @var list<string> caminhos dos GETs recebidos pelo "Horus" */
    private array $gets = [];

    /** @var list<array{url: string, corpo: array<string, mixed>}> PUTs recebidos pelo "Horus" */
    private array $puts = [];

    /** @var list<array<string, mixed>> linhas do "ERP" na rota mix */
    private array $erp = [];

    /** @var list<string> rotas que o comando leu do "ERP" */
    public array $lidas = [];

    private string $pastaEstado;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pastaEstado = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-mix-'.uniqid();
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                $caminho = (string) parse_url($r->url(), PHP_URL_PATH);
                $this->gets[] = $caminho;
                if (str_ends_with($caminho, '/produtos')) {
                    // Produtos do Horus: só o 1 e o 3.
                    return Http::response(['data' => [['codigo_externo' => '1'], ['codigo_externo' => '3']], 'next_cursor' => null]);
                }

                // Lojas do Horus: só a 100 e a 300.
                return Http::response(['data' => [['codigo_externo' => '100'], ['codigo_externo' => '300']], 'next_cursor' => null]);
            }
            $this->puts[] = ['url' => $r->url(), 'corpo' => $r->data()];
            // O Horus recusa o par cujo produto ele não conhece (só tem o 1 e o 3).
            $results = [];
            foreach ($r['items'] as $i => $item) {
                if (! in_array((string) $item['codigo_externo_produto'], ['1', '3'], true)) {
                    $results[] = ['item' => $i + 1, 'result' => 'error', 'message' => 'Produto não encontrado.'];
                }
            }

            return Http::response(['total' => count($r['items']), 'created' => count($r['items']) - count($results), 'results' => $results]);
        });
    }

    protected function tearDown(): void
    {
        foreach (self::VARIAVEIS as $nome) {
            $this->variavel($nome, null);
        }
        parent::tearDown();
    }

    private function variavel(string $nome, ?string $valor): void
    {
        if ($valor === null) {
            unset($_ENV[$nome], $_SERVER[$nome]);
            putenv($nome);
        } else {
            $_ENV[$nome] = $_SERVER[$nome] = $valor;
            putenv($nome.'='.$valor);
        }
    }

    /** Liga/desliga as variáveis e relê o config/extrator.php, como no boot. */
    private function perfilTrade(?string $mix, ?string $meses = null, ?string $soProdutosDoHorus = null): void
    {
        $this->variavel('EXTRATOR_TRADE_MIX', $mix);
        $this->variavel('ERP_MIX_MESES', $meses);
        $this->variavel('ERP_MIX_SO_PRODUTOS_DO_HORUS', $soProdutosDoHorus);
        config(['extrator' => require config_path('extrator.php')]);
        config(['extrator.perfil' => 'trade', 'extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pastaEstado]);
        $this->app->instance(FonteErp::class, $this->fonte());
    }

    private function fonte(): FonteErp
    {
        return new class($this) implements FonteErp
        {
            public function __construct(private readonly TradeMixTest $teste) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                $this->teste->lidas[] = $rota;
                foreach ($this->teste->linhasDoErp($rota) as $linha) {
                    yield Mapeador::item($rota, $linha);
                }
            }
        };
    }

    /** @return list<array<string, mixed>> */
    public function linhasDoErp(string $rota): array
    {
        return $rota === 'mix' ? $this->erp : [];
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

    /** @return list<string> comandos agendados (relê routes/console.php com o config atual) */
    private function agenda(): array
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        return array_map(fn ($e) => (string) $e->command, $schedule->events());
    }

    /** @return list<string> */
    private function agendaDoMix(): array
    {
        return array_values(array_filter($this->agenda(), fn ($c) => str_contains($c, '--grupo=mix')));
    }

    private function par(int $loja, int $produto): array
    {
        return ['CODIGO_EXTERNO_LOJA' => $loja, 'CODIGO_EXTERNO_PRODUTO' => $produto];
    }

    /** @return list<array<string, mixed>> pares mandados em todos os PUTs */
    private function paresMandados(): array
    {
        return array_merge([], ...array_map(fn ($p) => $p['corpo']['items'], $this->puts));
    }

    public function test_sem_a_variavel_o_trade_nao_mexe_no_mix(): void
    {
        $this->perfilTrade(null);

        $this->artisan('horus:sincronizar', ['--simular' => true])->assertSuccessful();

        $this->assertFalse(config('extrator.trade_mix'));
        $this->assertSame(['pedidos', 'equipe'], config('extrator.perfis.trade'));
        $this->assertNotContains('mix', $this->lidas);
        $this->assertSame([], $this->agendaDoMix());
    }

    public function test_com_a_variavel_o_trade_le_o_mix_e_agenda_so_a_diaria(): void
    {
        $this->perfilTrade('true');

        $this->artisan('horus:sincronizar', ['--simular' => true])->assertSuccessful();

        $this->assertSame(['pedidos', 'equipe', 'mix'], config('extrator.perfis.trade'));
        $this->assertContains('mix', $this->lidas);
        $this->assertNotContains('lojas', $this->lidas);
        // Diária e sem --completa: a completa devolveria ao mix o produto tirado à mão no admin.
        $agenda = $this->agendaDoMix();
        $this->assertCount(1, $agenda);
        $this->assertStringEndsWith('horus:sincronizar --grupo=mix', $agenda[0]);
    }

    public function test_mix_e_catalogo_juntos_e_o_forca_de_vendas_fica_como_antes(): void
    {
        $this->variavel('EXTRATOR_TRADE_CATALOGO', 'true');
        $this->perfilTrade('true');

        $this->assertSame(['pedidos', 'equipe', 'catalogo', 'mix'], config('extrator.perfis.trade'));
        $this->assertSame(['cadastros', 'comercial', 'pedidos'], config('extrator.perfis.forca_de_vendas'));

        config(['extrator.perfil' => 'forca_de_vendas']);
        $this->assertSame([], $this->agendaDoMix());
    }

    public function test_manda_so_as_lojas_do_horus_sem_replace_e_nunca_tira_do_mix(): void
    {
        $this->perfilTrade('true');
        $this->erp = [$this->par(100, 1), $this->par(100, 2), $this->par(200, 1), $this->par(300, 3)];

        $resultado = $this->sincronizador()->sincronizar('mix');

        $this->assertSame(1, $resultado->foraDoHorus);
        $this->assertCount(1, $this->puts);
        $url = $this->puts[0]['url'];
        $this->assertSame('/api/integracao/v1/mix', parse_url($url, PHP_URL_PATH));
        // Sem `replace` (nem na URL nem no corpo): a API só acrescenta e não apaga o mix curado.
        $this->assertStringNotContainsString('replace', $url);
        $this->assertSame(['items'], array_keys($this->puts[0]['corpo']));
        $this->assertSame([
            ['codigo_externo_loja' => '100', 'codigo_externo_produto' => '1'],
            ['codigo_externo_loja' => '100', 'codigo_externo_produto' => '2'],
            ['codigo_externo_loja' => '300', 'codigo_externo_produto' => '3'],
        ], $this->paresMandados());

        // Próxima rodada: a loja 100 deixou de comprar o 2 e comprou o 4. Só o par novo vai; o 2
        // continua no mix (nada de inativar nem de apagar).
        $this->puts = [];
        $this->erp = [$this->par(100, 1), $this->par(100, 4), $this->par(300, 3)];
        $this->sincronizador()->sincronizar('mix');

        $this->assertSame([['codigo_externo_loja' => '100', 'codigo_externo_produto' => '4']], $this->paresMandados());
        foreach ($this->puts as $put) {
            $this->assertStringNotContainsString('replace', $put['url']);
            foreach ($put['corpo']['items'] as $item) {
                $this->assertArrayNotHasKey('ativo', $item);
            }
        }
    }

    public function test_sem_a_variavel_o_par_de_produto_fora_do_horus_vai_e_volta_recusado_como_antes(): void
    {
        $this->perfilTrade('true');
        $this->erp = [$this->par(100, 1), $this->par(100, 9)];

        $resultado = $this->sincronizador()->sincronizar('mix');

        $this->assertFalse(config('extrator.rotas.mix.so_produtos_do_horus'));
        $this->assertNotContains('/api/integracao/v1/produtos', $this->gets);
        $this->assertSame(1, $resultado->totalRecusados);
        $this->assertSame(0, $resultado->produtosForaDoHorus);
        $this->assertCount(1, glob($this->pastaEstado.DIRECTORY_SEPARATOR.'recusados-*.jsonl') ?: []);

        // Recusado sai do retrato: vai de novo na rodada seguinte.
        $this->puts = [];
        $this->sincronizador()->sincronizar('mix');
        $this->assertSame([['codigo_externo_loja' => '100', 'codigo_externo_produto' => '9']], $this->paresMandados());
    }

    public function test_com_a_variavel_o_par_de_produto_fora_do_horus_nao_vai_nem_vira_recusado(): void
    {
        $this->perfilTrade('true', null, 'true');
        $this->erp = [$this->par(100, 1), $this->par(100, 9), $this->par(300, 3), $this->par(300, 9), $this->par(200, 9)];

        $resultado = $this->sincronizador()->sincronizar('mix');

        $this->assertContains('/api/integracao/v1/produtos', $this->gets);
        $this->assertSame([
            ['codigo_externo_loja' => '100', 'codigo_externo_produto' => '1'],
            ['codigo_externo_loja' => '300', 'codigo_externo_produto' => '3'],
        ], $this->paresMandados());
        $this->assertSame(0, $resultado->totalRecusados);
        $this->assertSame(1, $resultado->foraDoHorus);
        $this->assertSame(2, $resultado->produtosForaDoHorus);
        $this->assertStringContainsString('2 de produtos que não estão no Horus (não enviados)', $resultado->resumo());
        $this->assertSame([], glob($this->pastaEstado.DIRECTORY_SEPARATOR.'recusados-*.jsonl') ?: []);

        // Rodada seguinte sem mudança: nada vai. Quando o produto 9 chega ao Horus, os pares dele vão como novos.
        $this->puts = [];
        $this->sincronizador()->sincronizar('mix');
        $this->assertSame([], $this->puts);
    }

    public function test_a_rota_nao_inativa_sumido_e_filtra_lojas_do_horus(): void
    {
        $this->perfilTrade('true');
        $rota = config('extrator.rotas.mix');

        $this->assertTrue($rota['so_lojas_do_horus']);
        $this->assertSame(['codigo_externo_loja', 'codigo_externo_produto'], $rota['chave']);
        $this->assertFalse($rota['sumido_inativa'] ?? false);
        $this->assertArrayNotHasKey('endpoint', $rota);
        $this->assertLessThanOrEqual(50000, $rota['lote']);
    }

    public function test_meses_padrao_seis_e_configuravel(): void
    {
        $this->perfilTrade('true');
        $this->assertSame(6, config('extrator.erp.mix_meses'));
        $fonte = WinthorFonte::daConfiguracao();
        $sql = $fonte->consulta('mix');
        $this->assertSame(6, $fonte->binds($sql, null)['mix_meses']);

        $this->perfilTrade('true', '3');
        $fonte = WinthorFonte::daConfiguracao();
        $this->assertSame(3, $fonte->binds($sql, null)['mix_meses']);

        // Zero ou lixo não tiram o filtro de data: vira 1 mês.
        $this->perfilTrade('true', '0');
        $this->assertSame(1, config('extrator.erp.mix_meses'));
    }

    public function test_consulta_tem_filtro_de_data_obrigatorio_e_so_os_campos_da_api(): void
    {
        $this->perfilTrade('true');
        $fonte = WinthorFonte::daConfiguracao();
        $sql = $fonte->consulta('mix');

        $this->assertMatchesRegularExpression('/ADD_MONTHS\(TRUNC\(SYSDATE\),\s*-:mix_meses\)/', $sql);
        $this->assertStringContainsString("C.POSICAO = 'F'", $sql);
        // Sem bonificação (5) e sem troca (11): a loja recebeu, não comprou.
        $this->assertStringContainsString('NVL(C.CONDVENDA, 0) NOT IN (5, 11)', $sql);
        $this->assertSame(['mix_meses'], array_keys($fonte->binds($sql, null)));
        // A API do PUT /mix recusa campo desconhecido: só as duas colunas.
        preg_match_all('/\bAS\s+([A-Z_]+)/', $sql, $m);
        $this->assertSame(['CODIGO_EXTERNO_LOJA', 'CODIGO_EXTERNO_PRODUTO'], $m[1]);
    }
}

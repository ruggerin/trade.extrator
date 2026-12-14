<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Erp\Mapeador;
use App\Horus\ClienteHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Catálogo de produtos no perfil trade (Praxis #565): atrás de EXTRATOR_TRADE_CATALOGO. Desligado, o
 * trade não manda produto (como antes); ligado, manda departamentos, seções e marcas antes dos
 * produtos e das embalagens, com a carga completa do forca_de_vendas: cria, atualiza e inativa o que
 * sumiu, só do que o extrator já mandou (retrato). Dados inventados.
 */
class TradeCatalogoTest extends TestCase
{
    private const VARIAVEL = 'EXTRATOR_TRADE_CATALOGO';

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
        $this->pastaEstado = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-catalogo-'.uniqid();
        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                return Http::response(['data' => [['codigo_externo' => '100']], 'next_cursor' => null]);
            }
            $this->lotes[] = ['rota' => basename((string) parse_url($r->url(), PHP_URL_PATH)), 'itens' => $r['items']];

            return Http::response(['total' => count($r['items']), 'created' => count($r['items']), 'results' => []]);
        });
    }

    protected function tearDown(): void
    {
        $this->variavel(null);
        $this->soNovos(null);
        parent::tearDown();
    }

    /** Liga/desliga a variável e relê o config/extrator.php, como no boot. */
    private function variavel(?string $valor): void
    {
        if ($valor === null) {
            unset($_ENV[self::VARIAVEL], $_SERVER[self::VARIAVEL]);
            putenv(self::VARIAVEL);
        } else {
            $_ENV[self::VARIAVEL] = $_SERVER[self::VARIAVEL] = $valor;
            putenv(self::VARIAVEL.'='.$valor);
        }
    }

    private function perfilTrade(?string $catalogo): void
    {
        $this->variavel($catalogo);
        config(['extrator' => require config_path('extrator.php')]);
        config(['extrator.perfil' => 'trade', 'extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pastaEstado]);
        $this->app->instance(FonteErp::class, $this->fonte());
    }

    private function fonte(): FonteErp
    {
        return new class($this) implements FonteErp
        {
            public function __construct(private readonly TradeCatalogoTest $teste) {}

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

    /** @return list<string> comandos agendados (relê routes/console.php com o config atual) */
    private function agenda(): array
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        return array_map(fn ($e) => (string) $e->command, $schedule->events());
    }

    private function agendaTemCatalogo(): bool
    {
        return (bool) array_filter($this->agenda(), fn ($c) => str_contains($c, '--grupo=catalogo'));
    }

    public function test_sem_a_variavel_o_trade_nao_manda_produto(): void
    {
        $this->perfilTrade(null);

        $this->artisan('horus:sincronizar', ['--simular' => true])->assertSuccessful();

        $this->assertFalse(config('extrator.trade_catalogo'));
        $this->assertSame(['pedidos', 'equipe'], config('extrator.perfis.trade'));
        $this->assertSame(['supervisores', 'vendedores', 'redes', 'pedidos', 'entregas', 'carteira', 'lojas-rede'], $this->lidas);
        $this->assertFalse($this->agendaTemCatalogo());
    }

    public function test_com_a_variavel_falsa_fica_como_antes(): void
    {
        $this->perfilTrade('false');

        $this->assertSame(['pedidos', 'equipe'], config('extrator.perfis.trade'));
        $this->assertFalse($this->agendaTemCatalogo());
    }

    public function test_com_a_variavel_o_trade_manda_o_catalogo_na_ordem_e_nunca_as_lojas(): void
    {
        $this->perfilTrade('true');

        $this->artisan('horus:sincronizar', ['--simular' => true])->assertSuccessful();

        $this->assertSame(['pedidos', 'equipe', 'catalogo'], config('extrator.perfis.trade'));
        // Departamento, seção e marca antes do produto: o PUT /produtos recusa o nome desconhecido.
        $this->assertSame(
            ['departamentos', 'secoes', 'marcas', 'supervisores', 'vendedores', 'redes', 'produtos', 'embalagens', 'pedidos', 'entregas', 'carteira', 'lojas-rede'],
            $this->lidas,
        );
        $this->assertNotContains('lojas', $this->lidas);
        $this->assertNotContains('precos', $this->lidas);
        $this->assertNotContains('produtos-filiais', $this->lidas);
    }

    public function test_com_a_variavel_a_agenda_do_trade_tem_o_catalogo_diario_e_a_completa(): void
    {
        $this->perfilTrade('true');

        $agenda = $this->agenda();

        $this->assertNotEmpty(array_filter($agenda, fn ($c) => str_ends_with($c, 'horus:sincronizar --grupo=catalogo')));
        $this->assertNotEmpty(array_filter($agenda, fn ($c) => str_ends_with($c, 'horus:sincronizar --grupo=catalogo --completa')));
        $this->assertEmpty(array_filter($agenda, fn ($c) => str_contains($c, '--grupo=cadastros')));
    }

    public function test_completa_semanal_do_catalogo_sai_da_agenda_so_com_false(): void
    {
        $nome = 'EXTRATOR_CATALOGO_COMPLETA_SEMANAL';
        try {
            foreach ([null => true, 'true' => true, 'false' => false] as $valor => $temCompleta) {
                if ($valor === '') {
                    unset($_ENV[$nome], $_SERVER[$nome]);
                    putenv($nome);
                } else {
                    $_ENV[$nome] = $_SERVER[$nome] = (string) $valor;
                    putenv($nome.'='.$valor);
                }
                $this->perfilTrade('true');

                $agenda = $this->agenda();

                // A diária do catálogo continua em todos os casos; só a completa depende da variável.
                $this->assertNotEmpty(array_filter($agenda, fn ($c) => str_ends_with($c, 'horus:sincronizar --grupo=catalogo')));
                $this->assertSame($temCompleta, (bool) array_filter($agenda, fn ($c) => str_ends_with($c, 'horus:sincronizar --grupo=catalogo --completa')), "valor: {$valor}");
                // A completa da equipe não depende desta variável.
                $this->assertNotEmpty(array_filter($agenda, fn ($c) => str_ends_with($c, 'horus:sincronizar --grupo=equipe --completa')));
            }
        } finally {
            unset($_ENV[$nome], $_SERVER[$nome]);
            putenv($nome);
        }
    }

    public function test_o_forca_de_vendas_nao_ganha_o_grupo_catalogo(): void
    {
        $this->perfilTrade('true');
        config(['extrator.perfil' => 'forca_de_vendas']);

        $this->assertSame(['cadastros', 'comercial', 'pedidos'], config('extrator.perfis.forca_de_vendas'));
        $this->assertFalse($this->agendaTemCatalogo());
    }

    private function soNovos(?string $valor): void
    {
        $nome = 'EXTRATOR_TRADE_CATALOGO_SO_NOVOS';
        if ($valor === null) {
            unset($_ENV[$nome], $_SERVER[$nome]);
            putenv($nome);
        } else {
            $_ENV[$nome] = $_SERVER[$nome] = $valor;
            putenv($nome.'='.$valor);
        }
    }

    public function test_so_novos_cria_so_o_produto_que_falta_sem_classificacao_e_nunca_atualiza_nem_inativa(): void
    {
        $this->soNovos('true');
        $this->perfilTrade('true');
        $produto = fn (int $codigo, int $ativo) => ['CODIGO_EXTERNO' => $codigo, 'DESCRICAO' => "PRODUTO INVENTADO {$codigo}", 'DEPARTAMENTO' => 'INDUSTRIA FICTICIA', 'SECAO' => 'SECAO FICTICIA', 'MARCA' => 'MARCA FICTICIA', 'ATIVO' => $ativo];
        $embalagem = fn (int $codigo) => ['CODIGO_EXTERNO_PRODUTO' => $codigo, 'CODIGO_BARRAS' => "789{$codigo}", 'ATIVO' => 1];
        // O "Horus" já tem o 100 (GET /produtos do setUp). O 300 está inativo no Winthor.
        $this->erp = [
            'produtos' => [$produto(100, 1), $produto(200, 1), $produto(300, 0)],
            'embalagens' => [$embalagem(100), $embalagem(200), $embalagem(300)],
        ];

        $this->assertSame(['produtos-novos', 'embalagens-novas'], config('extrator.grupos.catalogo'));
        $this->artisan('horus:sincronizar', ['--grupo' => 'catalogo'])->assertSuccessful();

        // Nada de departamento, seção ou marca do Winthor; só o 200, sem a classificação.
        $this->assertSame(['produtos', 'embalagens'], $this->lidas);
        $this->assertSame(['produtos', 'embalagens'], array_column($this->lotes, 'rota'));
        $this->assertSame(['200'], array_column($this->lotes[0]['itens'], 'codigo_externo'));
        $this->assertArrayNotHasKey('departamento', $this->lotes[0]['itens'][0]);
        $this->assertArrayNotHasKey('secao', $this->lotes[0]['itens'][0]);
        $this->assertArrayNotHasKey('marca', $this->lotes[0]['itens'][0]);
        $this->assertSame(['200'], array_column($this->lotes[1]['itens'], 'codigo_externo_produto'));

        // Sumiu tudo do Winthor: com só novos, nada é inativado.
        $this->lotes = [];
        $this->lidas = [];
        $this->erp = [];
        $this->artisan('horus:sincronizar', ['--grupo' => 'catalogo'])->assertSuccessful();
        $this->assertSame([], $this->lotes);
    }

    public function test_carga_do_catalogo_cria_atualiza_e_inativa_so_o_que_o_extrator_mandou(): void
    {
        $this->perfilTrade('true');
        $produto = fn (int $codigo, string $descricao) => ['CODIGO_EXTERNO' => $codigo, 'DESCRICAO' => $descricao, 'DEPARTAMENTO' => 'MERCEARIA', 'SECAO' => 'BISCOITOS', 'MARCA' => 'MARCA TESTE', 'ATIVO' => 1];
        $this->erp = [
            'departamentos' => [['DESCRICAO' => 'MERCEARIA', 'ATIVO' => 1]],
            'secoes' => [['DEPARTAMENTO' => 'MERCEARIA', 'DESCRICAO' => 'BISCOITOS', 'ATIVO' => 1]],
            'marcas' => [['DESCRICAO' => 'MARCA TESTE', 'ATIVO' => 1]],
            'produtos' => [$produto(1, 'BISCOITO INVENTADO 200G'), $produto(2, 'BOLACHA FICTICIA 400G')],
        ];
        $sincronizador = $this->sincronizador();
        foreach (config('extrator.grupos.catalogo') as $rota) {
            $sincronizador->sincronizar($rota);
        }

        $this->assertSame(['departamentos', 'secoes', 'marcas', 'produtos'], array_column($this->lotes, 'rota'));
        $this->assertSame(['1', '2'], array_column($this->lotes[3]['itens'], 'codigo_externo'));

        // Próxima rodada: o 1 mudou de nome, o 2 sumiu do Winthor. O 999 (cadastrado à mão no Horus,
        // nunca mandado pelo extrator) não aparece em lugar nenhum.
        $this->lotes = [];
        $this->erp['produtos'] = [$produto(1, 'BISCOITO INVENTADO 250G')];
        $this->sincronizador()->sincronizar('produtos');

        $itens = array_merge(...array_column($this->lotes, 'itens'));
        $this->assertSame(['1', '2'], array_column($itens, 'codigo_externo'));
        $this->assertSame('BISCOITO INVENTADO 250G', $itens[0]['descricao']);
        $this->assertSame(['codigo_externo' => '2', 'ativo' => false], $itens[1]);
        $this->assertNotContains('999', array_column($itens, 'codigo_externo'));
    }
}

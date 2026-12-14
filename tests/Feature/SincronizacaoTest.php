<?php

namespace Tests\Feature;

use App\Console\Commands\SincronizarCommand;
use App\Erp\FonteErp;
use App\Erp\Winthor\WinthorFonte;
use App\Horus\ClienteHorus;
use App\Horus\ErroHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SincronizacaoTest extends TestCase
{
    private string $pasta;

    /** @var list<array{rota: string, desde: ?string}> */
    private array $lidas = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-teste-'.uniqid();
    }

    // Um fake por teste: o Http::fake soma os stubs e o primeiro que casa responde.
    private function horusAceita(): void
    {
        Http::fake(['*' => Http::response(['total' => 1, 'created' => 1, 'updated' => 0, 'unchanged' => 0, 'errors' => 0, 'results' => []])]);
    }

    private function fonte(): FonteErp
    {
        $teste = $this;

        return new class($teste) implements FonteErp
        {
            public function __construct(private $teste) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                $this->teste->anotar($rota, $desde?->toIso8601String());

                return [['codigo_externo' => 'X']];
            }
        };
    }

    public function anotar(string $rota, ?string $desde): void
    {
        $this->lidas[] = ['rota' => $rota, 'desde' => $desde];
    }

    private function sincronizador(): Sincronizador
    {
        return new Sincronizador(
            $this->fonte(),
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pasta),
            ['pedidos' => ['lote' => 100, 'incremental' => true], 'lojas' => ['lote' => 500, 'incremental' => false]],
        );
    }

    public function test_incremental_usa_a_marca_do_inicio_da_execucao_anterior(): void
    {
        $this->horusAceita();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->sincronizador()->sincronizar('pedidos');
        Carbon::setTestNow('2026-11-25 10:15:00');
        $this->sincronizador()->sincronizar('pedidos');
        // Carga completa ignora a marca; rota não incremental nunca usa.
        $this->sincronizador()->sincronizar('pedidos', completa: true);
        $this->sincronizador()->sincronizar('lojas');

        $this->assertSame([null, Carbon::parse('2026-11-25 10:00:00')->toIso8601String(), null, null], array_column($this->lidas, 'desde'));
        $this->assertTrue((new Estado($this->pasta))->marca('pedidos')->equalTo(Carbon::parse('2026-11-25 10:15:00')));
    }

    public function test_simulacao_nao_avanca_a_marca_e_falha_tambem_nao(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['total' => 1, 'created' => 1, 'results' => []])
            ->push(['title' => 'Não autorizado'], 401)]);
        $this->sincronizador()->sincronizar('pedidos', simular: true);
        $this->assertNull((new Estado($this->pasta))->marca('pedidos'));

        try {
            $this->sincronizador()->sincronizar('pedidos');
        } catch (ErroHorus) {
        }
        $this->assertNull((new Estado($this->pasta))->marca('pedidos'));
    }

    public function test_recusados_vao_para_o_log_do_dia(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        Http::fake(['*' => Http::response(['total' => 1, 'created' => 0, 'errors' => 1, 'results' => [
            ['item' => 1, 'codigo_externo' => 'X', 'result' => 'error', 'message' => 'Loja nova: latitude é obrigatório.'],
        ]])]);

        $this->sincronizador()->sincronizar('lojas');

        $log = file_get_contents($this->pasta.DIRECTORY_SEPARATOR.'recusados-2026-11-25.jsonl');
        $this->assertStringContainsString('"rota":"lojas"', $log);
        $this->assertStringContainsString('latitude é obrigatório', $log);
    }

    public function test_recusados_vao_para_o_log_a_cada_lote_sem_esperar_o_fim_da_rota(): void
    {
        // Chamado #35: os recusados não ficam todos na memória até o fim. Se o segundo lote derruba a
        // rota, os do primeiro já estão no log.
        Carbon::setTestNow('2026-11-25 10:00:00');
        Http::fake(['*' => Http::sequence()
            ->push(['total' => 2, 'created' => 0, 'errors' => 2, 'results' => [
                ['item' => 1, 'codigo_externo' => 'T1', 'result' => 'error', 'message' => 'Loja não encontrada.'],
                ['item' => 2, 'codigo_externo' => 'T2', 'result' => 'error', 'message' => 'Loja não encontrada.'],
            ]])
            ->push(['message' => 'Token inválido.'], 401)]);
        $fonte = new class implements FonteErp
        {
            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                foreach (['T1', 'T2', 'T3'] as $codigo) {
                    yield ['codigo_externo' => $codigo];
                }
            }
        };
        $sincronizador = new Sincronizador(
            $fonte,
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pasta),
            ['titulos' => ['lote' => 2, 'incremental' => true]],
        );

        try {
            $sincronizador->sincronizar('titulos');
            $this->fail('O 401 do segundo lote devia parar a rota.');
        } catch (ErroHorus) {
        }

        $linhas = file($this->pasta.DIRECTORY_SEPARATOR.'recusados-2026-11-25.jsonl', FILE_IGNORE_NEW_LINES);
        $this->assertCount(2, $linhas);
        $this->assertSame(['T1', 'T2'], array_map(fn ($l) => json_decode($l, true)['codigo'], $linhas));
        $this->assertSame('titulos', json_decode($linhas[0], true)['rota']);
        $this->assertNull((new Estado($this->pasta))->marca('titulos'));
    }

    public function test_simulacao_nao_grava_recusados(): void
    {
        Http::fake(['*' => Http::response(['total' => 1, 'created' => 0, 'errors' => 1, 'results' => [
            ['item' => 1, 'codigo_externo' => 'X', 'result' => 'error', 'message' => 'Recusado.'],
        ]])]);

        $resultado = $this->sincronizador()->sincronizar('lojas', simular: true);

        $this->assertSame(1, $resultado->totalRecusados);
        $this->assertSame([], glob($this->pasta.DIRECTORY_SEPARATOR.'recusados-*.jsonl') ?: []);
    }

    // ——— Primeira carga de pedidos e entregas (ERP_PRIMEIRA_CARGA_DESDE, chamados #58 e #65) ———

    private function comPrimeiraCarga(?string $data): Sincronizador
    {
        return new Sincronizador(
            $this->fonte(),
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pasta),
            [
                'pedidos' => ['lote' => 100, 'incremental' => true, 'primeira_carga' => true],
                'titulos' => ['lote' => 100, 'incremental' => true],
            ],
            $data ? Carbon::parse($data) : null,
        );
    }

    public function test_primeira_carga_le_a_partir_da_data_e_o_completa_nao_volta_antes_dela(): void
    {
        $this->horusAceita();
        Carbon::setTestNow('2026-12-12 09:35:00');
        $this->comPrimeiraCarga('2026-11-01')->sincronizar('pedidos');
        Carbon::setTestNow('2026-12-12 09:50:00');
        $this->comPrimeiraCarga('2026-11-01')->sincronizar('pedidos');
        $this->comPrimeiraCarga('2026-11-01')->sincronizar('pedidos', completa: true);
        // Rota sem `primeira_carga` (títulos: os abertos vão sempre) continua sem piso.
        $this->comPrimeiraCarga('2026-11-01')->sincronizar('titulos');

        $this->assertSame('2026-11-01', substr((string) $this->lidas[0]['desde'], 0, 10));
        $this->assertSame('2026-12-12T09:35:00', substr((string) $this->lidas[1]['desde'], 0, 19));
        $this->assertSame('2026-11-01', substr((string) $this->lidas[2]['desde'], 0, 10));
        $this->assertNull($this->lidas[3]['desde']);
        Carbon::setTestNow();
    }

    public function test_sem_a_variavel_a_primeira_carga_le_tudo_como_antes(): void
    {
        $this->horusAceita();
        $this->comPrimeiraCarga(null)->sincronizar('pedidos');
        $this->comPrimeiraCarga(null)->sincronizar('pedidos', completa: true);

        $this->assertNull($this->lidas[0]['desde']);
        $this->assertNull($this->lidas[1]['desde']);
    }

    public function test_data_da_primeira_carga_valida_o_formato(): void
    {
        config(['extrator.erp.primeira_carga_desde' => null]);
        $this->assertNull(Sincronizador::primeiraCargaDaConfiguracao());
        config(['extrator.erp.primeira_carga_desde' => '2026-11-01']);
        $this->assertSame('2026-11-01 00:00:00', Sincronizador::primeiraCargaDaConfiguracao()->format('Y-m-d H:i:s'));
        foreach (['01/11/2026', '2026-13-01', '2026-11-31', 'ontem'] as $invalida) {
            config(['extrator.erp.primeira_carga_desde' => $invalida]);
            try {
                Sincronizador::primeiraCargaDaConfiguracao();
                $this->fail("aceitou {$invalida}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('AAAA-MM-DD', $e->getMessage());
            }
        }
    }

    public function test_comando_com_data_invalida_sai_com_erro_claro_sem_ler_o_erp(): void
    {
        config(['extrator.erp.primeira_carga_desde' => '01/11/2026', 'extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pasta]);
        $this->app->instance(FonteErp::class, $this->fonte());

        $this->artisan('horus:sincronizar', ['rotas' => ['pedidos'], '--simular' => true])
            ->expectsOutputToContain('ERP_PRIMEIRA_CARGA_DESDE inválida')
            ->assertFailed();
        $this->assertSame([], $this->lidas);
    }

    public function test_entregas_filtram_pela_data_do_pedido_da_primeira_carga(): void
    {
        $sql = WinthorFonte::daConfiguracao()->consulta('entregas');
        $this->assertStringContainsString("GREATEST(NVL(C.DTFAT, C.DATA), C.DATA) >= TO_DATE(:primeira_carga, 'YYYY-MM-DD') - 1", $sql);
        $this->assertSame('1900-01-01', WinthorFonte::daConfiguracao()->binds($sql, null)['primeira_carga']);

        config(['extrator.erp.primeira_carga_desde' => '2026-11-01']);
        $this->assertSame('2026-11-01', WinthorFonte::daConfiguracao()->binds($sql, null)['primeira_carga']);
        // A consulta de pedidos não usa o bind (o piso entra pelo :desde).
        $this->assertArrayNotHasKey('primeira_carga', WinthorFonte::daConfiguracao()->binds(WinthorFonte::daConfiguracao()->consulta('pedidos'), null));
    }

    public function test_todas_as_rotas_tem_consulta_e_so_passam_os_parametros_usados(): void
    {
        $fonte = WinthorFonte::daConfiguracao();
        foreach (config('extrator.rotas') as $rota => $config) {
            $sql = $fonte->consulta($config['consulta'] ?? $rota);
            $this->assertStringNotContainsString('--', $sql, $rota);
            $this->assertStringEndsNotWith(';', $sql, $rota);
            foreach (array_keys($fonte->binds($sql, null)) as $nome) {
                $this->assertMatchesRegularExpression('/:'.$nome.'\b/', $sql, $rota);
            }
        }
        $this->assertSame(['regiao', 'so_forca_vendas', 'so_revenda'], array_keys($fonte->binds($fonte->consulta('produtos'), null)));
        $this->assertSame('1900-01-01 00:00:00', $fonte->binds($fonte->consulta('pedidos'), null)['desde']);
    }

    public function test_comando_roda_o_grupo_na_ordem_e_recusa_rota_desconhecida(): void
    {
        config(['extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pasta]);
        $this->app->instance(FonteErp::class, $this->fonte());
        $this->horusAceita();

        $this->artisan('horus:sincronizar', ['--grupo' => 'pedidos'])->assertSuccessful();
        $this->assertSame(['pedidos', 'entregas'], array_column($this->lidas, 'rota'));

        $this->artisan('horus:sincronizar', ['rotas' => ['nada']])->assertExitCode(2);
    }

    public function test_rota_travada_por_outra_execucao_e_pulada_e_as_outras_seguem(): void
    {
        // Chamado #35: a carga à mão e o agendador mandando a mesma rota ao mesmo tempo.
        config(['extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't', 'extrator.estado' => $this->pasta]);
        $this->app->instance(FonteErp::class, $this->fonte());
        $this->horusAceita();
        $soltar = (new Estado($this->pasta))->travar('pedidos');

        $this->artisan('horus:sincronizar', ['--grupo' => 'pedidos'])
            ->expectsOutputToContain('pedidos: outra execução está sincronizando esta rota agora; pulada')
            ->assertSuccessful();
        $this->assertSame(['entregas'], array_column($this->lidas, 'rota'));
        $this->assertNull((new Estado($this->pasta))->marca('pedidos'));

        // Solta: a próxima roda, e a trava da execução terminada também foi solta.
        $soltar();
        $this->artisan('horus:sincronizar', ['--grupo' => 'pedidos'])->assertSuccessful();
        $this->assertSame(['entregas', 'pedidos', 'entregas'], array_column($this->lidas, 'rota'));
        $this->assertNotNull((new Estado($this->pasta))->travar('entregas'));
    }

    public function test_limite_de_memoria_so_sobe(): void
    {
        $antes = ini_get('memory_limit');
        try {
            ini_set('memory_limit', '128M');
            SincronizarCommand::subirMemoria('512M');
            $this->assertSame('512M', ini_get('memory_limit'));
            SincronizarCommand::subirMemoria('256M');
            $this->assertSame('512M', ini_get('memory_limit'));
            SincronizarCommand::subirMemoria('');
            $this->assertSame('512M', ini_get('memory_limit'));
            ini_set('memory_limit', '-1');
            SincronizarCommand::subirMemoria('1G');
            $this->assertSame('-1', ini_get('memory_limit'));
            $this->assertSame(134217728, SincronizarCommand::bytes('134217728'));
            $this->assertSame(1024 ** 3, SincronizarCommand::bytes('1G'));
            $this->assertSame('512M', config('extrator.memoria'));
        } finally {
            ini_set('memory_limit', $antes);
        }
    }

    public function test_sem_token_configurado_nao_roda(): void
    {
        config(['extrator.horus.url' => '', 'extrator.horus.token' => null]);
        $this->artisan('horus:sincronizar')->expectsOutputToContain('Configure HORUS_URL e HORUS_TOKEN')->assertFailed();
    }
}

<?php

namespace Tests\Feature;

use App\Painel\Agenda;
use App\Painel\Formato;
use App\Painel\Processo;
use App\Painel\RegistroExecucoes;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Painel do extrator (/painel): desligado sem senha, login, agenda com trava presa e atraso,
 * histórico das execuções gravado pelos eventos do console.
 */
class PainelTest extends TestCase
{
    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-painel-'.uniqid();
        config([
            'extrator.estado' => $this->pasta,
            'extrator.perfil' => 'forca_de_vendas',
            'extrator.painel.senha' => 'segredo-do-painel',
            'extrator.pedidos_venda.gravar' => false,
        ]);
        Processo::$consulta = fn (int $pid) => true;
    }

    protected function tearDown(): void
    {
        Processo::$consulta = null;
        foreach (glob($this->pasta.DIRECTORY_SEPARATOR.'*') ?: [] as $arquivo) {
            @unlink($arquivo);
        }
        @rmdir($this->pasta);
        parent::tearDown();
    }

    public function test_sem_senha_no_env_o_painel_nao_existe(): void
    {
        config(['extrator.painel.senha' => null]);

        $this->get('/painel')->assertNotFound();
        $this->get('/painel/entrar')->assertNotFound();
        $this->post('/painel/entrar', ['senha' => ''])->assertNotFound();
    }

    public function test_pede_a_senha_e_recusa_a_errada(): void
    {
        $this->get('/painel')->assertRedirect('/painel/entrar');
        $this->get('/painel/entrar')->assertOk()->assertSee('Senha do painel');

        $this->from('/painel/entrar')->post('/painel/entrar', ['senha' => 'chute'])
            ->assertRedirect('/painel/entrar')->assertSessionHasErrors('senha');
        $this->get('/painel')->assertRedirect('/painel/entrar');

        $this->post('/painel/entrar', ['senha' => 'segredo-do-painel'])->assertRedirect('/painel');
        $this->get('/painel')->assertOk()->assertSee('Pedidos faturados e entregas')->assertSee('a cada 15 min');
    }

    public function test_bloqueia_depois_de_cinco_senhas_erradas(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/painel/entrar', ['senha' => 'chute']);
        }
        $this->from('/painel/entrar')->post('/painel/entrar', ['senha' => 'segredo-do-painel'])
            ->assertSessionHasErrors('senha');
        $this->get('/painel')->assertRedirect('/painel/entrar');
    }

    public function test_execucao_de_comando_entra_no_historico(): void
    {
        // Fora dos testes o Laravel já liga os eventos de início/fim do comando; aqui, à mão.
        app(Kernel::class)->rerouteSymfonyCommandEvents();
        Artisan::call('horus:enviar-pedidos');

        $execucoes = RegistroExecucoes::daConfiguracao()->todas();
        $this->assertCount(1, $execucoes);
        $this->assertSame('horus:enviar-pedidos', $execucoes[0]['comando']);
        $this->assertSame('ok', $execucoes[0]['situacao']);
        $this->assertNotNull($execucoes[0]['fim']);

        $this->logado()->get('/painel')->assertOk()
            ->assertSee('Pedidos de venda para o Winthor')
            ->assertSee('horus:enviar-pedidos');
    }

    public function test_diagnostico_nao_entra_no_historico(): void
    {
        // horus:estrutura sem Oracle falha, mas não deve virar execução da rotina.
        app(Kernel::class)->rerouteSymfonyCommandEvents();
        try {
            Artisan::call('horus:estrutura', ['tabelas' => ['PCCLIENT']]);
        } catch (\Throwable) {
        }
        $this->assertSame([], RegistroExecucoes::daConfiguracao()->todas());
    }

    public function test_resumo_do_log_vai_junto_sem_a_senha_do_oracle(): void
    {
        $registro = RegistroExecucoes::daConfiguracao();
        $id = $registro->iniciar('horus:sincronizar --grupo=pedidos', 123, Carbon::now());
        $registro->anotar($id, 'info', 'pedidos: 12 enviados, 0 recusados');
        $registro->anotar($id, 'error', 'pedidos falhou: oci_connect(): ORA-01017: invalid username/password; (DESCRIPTION=(USER=leitura)(PASSWORD=supersecreta))');
        $registro->concluir($id, 1, Carbon::now());

        $execucao = $registro->todas()[0];
        $this->assertSame('falhou', $execucao['situacao']);
        $this->assertSame('pedidos: 12 enviados, 0 recusados', $execucao['linhas'][0]['texto']);
        $this->assertStringContainsString('ORA-01017', $execucao['linhas'][1]['texto']);
        $this->assertStringNotContainsString('supersecreta', $execucao['linhas'][1]['texto']);
        $this->assertStringNotContainsString('supersecreta', (string) file_get_contents($this->pasta.'/execucoes.json'));

        $this->logado()->get('/painel')->assertSee('Falhou')->assertSee('a última execução falhou');
    }

    public function test_processo_que_morreu_no_meio_aparece_interrompido(): void
    {
        RegistroExecucoes::daConfiguracao()->iniciar('horus:sincronizar --grupo=comercial', 999999, Carbon::now()->subMinutes(10));

        $this->assertSame('rodando', RegistroExecucoes::daConfiguracao()->todas()[0]['situacao']);

        Processo::$consulta = fn (int $pid) => false;
        $this->assertSame('interrompida', RegistroExecucoes::daConfiguracao()->todas()[0]['situacao']);
    }

    public function test_trava_presa_aparece_e_destravar_solta(): void
    {
        $evento = $this->evento('horus:sincronizar --grupo=pedidos');
        $evento->mutex->create($evento);

        $this->logado()->get('/painel')->assertOk()
            ->assertSee('Travada')
            ->assertSee('travada. O agendador está pulando essa tarefa', false)
            ->assertSee('Destravar');

        $chave = collect((new Agenda(RegistroExecucoes::daConfiguracao()))->tarefas())
            ->firstWhere('comando', 'horus:sincronizar --grupo=pedidos')['chave'];
        $this->logado()->post('/painel/destravar/'.$chave)->assertRedirect('/painel');

        $this->assertFalse($evento->mutex->exists($evento));
        $this->logado()->get('/painel')->assertSee('Trava solta');
    }

    public function test_trava_de_execucao_em_andamento_nao_e_presa(): void
    {
        $evento = $this->evento('horus:sincronizar --grupo=pedidos');
        $evento->mutex->create($evento);
        RegistroExecucoes::daConfiguracao()->iniciar('horus:sincronizar --grupo=pedidos', 4242, Carbon::now()->subMinutes(2));

        $tarefa = collect((new Agenda(RegistroExecucoes::daConfiguracao()))->tarefas())
            ->firstWhere('comando', 'horus:sincronizar --grupo=pedidos');

        $this->assertTrue($tarefa['travada']);
        $this->assertFalse($tarefa['trava_presa']);
    }

    public function test_tarefa_que_nao_rodou_no_horario_fica_atrasada(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:22:00', 'America/Manaus'));
        $registro = RegistroExecucoes::daConfiguracao();
        // Rodou às 09:45; devia ter rodado às 10:00 e às 10:15.
        $id = $registro->iniciar('horus:sincronizar --grupo=pedidos', 1, Carbon::parse('2026-12-05 09:45:00', 'America/Manaus'));
        $registro->concluir($id, 0, Carbon::parse('2026-12-05 09:46:00', 'America/Manaus'));

        $tarefa = collect((new Agenda($registro))->tarefas())->firstWhere('comando', 'horus:sincronizar --grupo=pedidos');
        $this->assertTrue($tarefa['atrasada']);
        $this->assertSame('10:15', $tarefa['previsto']->format('H:i'));

        $this->logado()->get('/painel')->assertSee('não rodou às 10:15', false);
    }

    public function test_tarefa_em_dia_nao_fica_atrasada(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:22:00', 'America/Manaus'));
        $registro = RegistroExecucoes::daConfiguracao();
        $id = $registro->iniciar('horus:sincronizar --grupo=pedidos', 1, Carbon::parse('2026-12-05 10:15:01', 'America/Manaus'));
        $registro->concluir($id, 0, Carbon::parse('2026-12-05 10:15:40', 'America/Manaus'));

        $tarefa = collect((new Agenda($registro))->tarefas())->firstWhere('comando', 'horus:sincronizar --grupo=pedidos');
        $this->assertFalse($tarefa['atrasada']);
    }

    public function test_marcas_e_recusados_so_com_a_contagem(): void
    {
        mkdir($this->pasta, 0775, true);
        file_put_contents($this->pasta.'/marcas.json', json_encode(['pedidos' => '2026-12-05T10:00:00-04:00']));
        file_put_contents($this->pasta.'/recusados-'.now()->format('Y-m-d').'.jsonl',
            json_encode(['rota' => 'lojas', 'codigo' => 'X', 'mensagem' => 'CNPJ inválido', 'item' => ['razao_social' => 'Mercadinho Inventado']])."\n".
            json_encode(['rota' => 'lojas', 'codigo' => 'Y', 'mensagem' => 'sem rede', 'item' => []])."\n");

        $this->logado()->get('/painel')->assertOk()
            ->assertSee('pedidos')
            ->assertSee('lojas')
            ->assertDontSee('Mercadinho Inventado')
            ->assertDontSee('CNPJ inválido');
    }

    public function test_execucoes_ok_repetidas_sem_resumo_viram_uma_linha(): void
    {
        $registro = RegistroExecucoes::daConfiguracao();
        $base = Carbon::parse('2026-12-05 09:00:00');
        $rodar = function (string $cmd, int $min, int $codigo, array $linhas = []) use ($registro, $base) {
            $id = $registro->iniciar($cmd, 1, $base->copy()->addMinutes($min));
            foreach ($linhas as $l) {
                $registro->anotar($id, 'info', $l);
            }
            $registro->concluir($id, $codigo, $base->copy()->addMinutes($min)->addSeconds(3));
        };
        foreach ([0, 5, 10] as $m) {
            $rodar('horus:enviar-pedidos', $m, 0);
        }
        $rodar('horus:sincronizar --grupo=pedidos', 12, 0, ['pedidos: 3 enviados']);
        foreach ([15, 20] as $m) {
            $rodar('horus:enviar-pedidos', $m, 0);
        }
        $rodar('horus:enviar-pedidos', 25, 1);

        $linhas = RegistroExecucoes::agrupar($registro->todas());

        $this->assertSame([['falhou', 1], ['ok', 2], ['ok', 1], ['ok', 3]],
            array_map(fn ($l) => [$l['situacao'], $l['repeticoes']], $linhas));
        $this->assertSame('horus:sincronizar --grupo=pedidos', $linhas[2]['comando']);
        $this->assertStringStartsWith('2026-12-05T09:00', $linhas[3]['desde']);
    }

    public function test_frequencia_em_portugues(): void
    {
        $this->assertSame('a cada 15 min', Formato::frequencia('*/15 * * * *'));
        $this->assertSame('todo dia às 02:00', Formato::frequencia('0 2 * * *'));
        $this->assertSame('domingo às 03:00', Formato::frequencia('0 3 * * 0'));
        $this->assertSame('5 4 1 * *', Formato::frequencia('5 4 1 * *'));
    }

    public function test_normaliza_o_comando_do_agendador_e_o_do_console(): void
    {
        $this->assertSame('horus:sincronizar --grupo=pedidos', RegistroExecucoes::normalizar('"C:\php\php.exe" "artisan" horus:sincronizar --grupo=pedidos'));
        $this->assertSame('horus:sincronizar --grupo=pedidos', RegistroExecucoes::normalizar("'/usr/bin/php' 'artisan' horus:sincronizar --grupo=pedidos"));
        $this->assertSame('horus:sincronizar --grupo=pedidos', RegistroExecucoes::normalizar("'horus:sincronizar' --grupo=pedidos"));
    }

    private function logado(): static
    {
        return $this->withSession(['painel.emergencia' => true]);
    }

    private function evento(string $comando): \Illuminate\Console\Scheduling\Event
    {
        app(Kernel::class)->bootstrap();
        foreach (app(Schedule::class)->events() as $evento) {
            if (RegistroExecucoes::normalizar((string) $evento->command) === $comando) {
                return $evento;
            }
        }
        $this->fail("Tarefa {$comando} não está na agenda.");
    }
}

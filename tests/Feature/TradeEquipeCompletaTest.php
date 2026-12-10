<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Carga completa semanal da equipe no perfil trade (Praxis #567): atrás de
 * EXTRATOR_EQUIPE_COMPLETA_SEMANAL. Sem a variável (ou true), domingo 03:00 roda o grupo `equipe`
 * com --completa, como antes. Com false, só essa execução extra sai: a diária continua.
 */
class TradeEquipeCompletaTest extends TestCase
{
    private const VARIAVEL = 'EXTRATOR_EQUIPE_COMPLETA_SEMANAL';

    protected function tearDown(): void
    {
        $this->variavel(null);
        parent::tearDown();
    }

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

    /** Liga/desliga a variável e relê o config/extrator.php, como no boot. */
    private function perfil(string $perfil, ?string $valor): void
    {
        $this->variavel($valor);
        config(['extrator' => require config_path('extrator.php')]);
        config(['extrator.perfil' => $perfil]);
    }

    /** @return list<Event> tarefas do grupo equipe (relê routes/console.php com o config atual) */
    private function agendaDaEquipe(): array
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        return array_values(array_filter($schedule->events(), fn (Event $e) => str_contains((string) $e->command, '--grupo=equipe')));
    }

    public function test_sem_a_variavel_a_completa_de_domingo_continua(): void
    {
        $this->perfil('trade', null);

        $this->assertTrue(config('extrator.trade_equipe_completa_semanal'));
        $agenda = $this->agendaDaEquipe();
        $this->assertCount(2, $agenda);
        $this->assertStringEndsWith('horus:sincronizar --grupo=equipe', (string) $agenda[0]->command);
        $this->assertSame('0 2 * * *', $agenda[0]->expression);
        $this->assertStringEndsWith('horus:sincronizar --grupo=equipe --completa', (string) $agenda[1]->command);
        $this->assertSame('0 3 * * 0', $agenda[1]->expression);
    }

    public function test_com_true_fica_como_antes(): void
    {
        $this->perfil('trade', 'true');

        $this->assertCount(2, $this->agendaDaEquipe());
    }

    public function test_com_false_sai_so_a_completa_e_a_diaria_continua_todo_dia(): void
    {
        $this->perfil('trade', 'false');

        $this->assertFalse(config('extrator.trade_equipe_completa_semanal'));
        $agenda = $this->agendaDaEquipe();
        $this->assertCount(1, $agenda);
        $this->assertStringEndsWith('horus:sincronizar --grupo=equipe', (string) $agenda[0]->command);
        // Todo dia, domingo inclusive: a sincronização incremental não perde nada.
        $this->assertSame('0 2 * * *', $agenda[0]->expression);
    }

    public function test_forca_de_vendas_nao_agenda_equipe_nem_muda_a_completa_dos_cadastros(): void
    {
        $this->perfil('forca_de_vendas', 'false');

        $this->assertSame([], $this->agendaDaEquipe());
    }
}

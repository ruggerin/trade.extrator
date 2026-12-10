<?php

namespace App\Painel;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;

/**
 * A agenda do extrator (`routes/console.php`) vista pelo painel: cada tarefa com a última execução, a
 * próxima, se está atrasada e se a trava do `withoutOverlapping` está presa.
 *
 * A trava presa é o "travou" de sempre: um processo morreu no meio e a trava só expira depois do
 * prazo do `withoutOverlapping` (até 6 horas na carga completa). Enquanto isso o agendador pula a
 * tarefa sem avisar. `destravar()` solta a trava.
 */
class Agenda
{
    /** Folga antes de dizer que uma tarefa não rodou no horário (o `schedule:run` roda a cada minuto). */
    private const FOLGA_MINUTOS = 5;

    public function __construct(private readonly RegistroExecucoes $registro) {}

    /** @return list<array<string, mixed>> */
    public function tarefas(?CarbonInterface $agora = null): array
    {
        $agora ??= Carbon::now();
        $execucoes = $this->registro->todas();

        return array_map(function (Event $evento) use ($agora, $execucoes) {
            $comando = RegistroExecucoes::normalizar((string) $evento->command);
            $ultima = $this->registro->ultima($comando, $execucoes);
            $travada = $evento->withoutOverlapping && $evento->mutex->exists($evento);
            $rodando = $ultima && $ultima['situacao'] === 'rodando';
            $previsto = $this->ultimoHorarioPrevisto($evento, $agora);

            return [
                'chave' => $this->chave($evento),
                'descricao' => $evento->description ?: $comando,
                'comando' => $comando,
                'expressao' => $evento->getExpression(),
                'proxima' => Carbon::instance($evento->nextRunDate($agora)),
                'ultima' => $ultima,
                'travada' => $travada,
                // Presa: a trava existe, mas nada está rodando (o processo morreu ou nunca registrou).
                'trava_presa' => $travada && ! $rodando,
                // A que só fica no histórico com atividade (fila vazia some) não tem como saber se atrasou.
                'atrasada' => ! $rodando && $ultima !== null && $previsto !== null && ! RegistroExecucoes::soComAtividade($comando)
                    && Carbon::parse($ultima['inicio'])->lt($previsto->copy()->subMinute())
                    && $previsto->diffInMinutes($agora, true) >= self::FOLGA_MINUTOS,
                'previsto' => $previsto,
            ];
        }, $this->eventos());
    }

    public function destravar(string $chave): bool
    {
        foreach ($this->eventos() as $evento) {
            if ($this->chave($evento) === $chave) {
                $evento->mutex->forget($evento);

                return true;
            }
        }

        return false;
    }

    /** @return list<Event> */
    private function eventos(): array
    {
        // Numa requisição web a agenda ainda não foi montada: o kernel do console carrega o
        // routes/console.php.
        app(Kernel::class)->bootstrap();

        return array_values(app(Schedule::class)->events());
    }

    private function chave(Event $evento): string
    {
        return substr(sha1($evento->mutexName()), 0, 16);
    }

    private function ultimoHorarioPrevisto(Event $evento, CarbonInterface $agora): ?CarbonInterface
    {
        try {
            $fuso = $evento->timezone ?: config('app.timezone');
            $anterior = (new CronExpression($evento->getExpression()))
                ->getPreviousRunDate($agora->copy()->setTimezone($fuso), 0, true, is_string($fuso) ? $fuso : null);

            return Carbon::instance($anterior)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}

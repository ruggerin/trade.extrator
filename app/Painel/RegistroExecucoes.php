<?php

namespace App\Painel;

use App\Console\Commands\SincronizarCommand;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Histórico das execuções do extrator, para o painel (`/painel`): quando cada comando `horus:*`
 * começou e terminou, se deu certo e as linhas `[extrator]` que ele mandou para o log.
 *
 * Fica em `execucoes.json` na pasta de estado (EXTRATOR_ESTADO), sem banco: o extrator não tem banco
 * próprio e o arquivo sobrevive a reinício como os retratos e as marcas. Guarda as últimas
 * `extrator.painel.manter` execuções.
 *
 * Os comandos não sabem disso: `monitorar()` escuta o início e o fim do comando e as mensagens de
 * log. Falha ao gravar aqui nunca derruba a sincronização.
 */
class RegistroExecucoes
{
    public const ARQUIVO = 'execucoes.json';

    /** Diagnóstico, não rotina: não entra no histórico. */
    private const IGNORADOS = ['horus:estrutura'];

    /**
     * Rodam todo minuto e quase sempre sem nada a fazer (docs/165 §6.4): terminou com código 0 sem
     * nenhuma linha `[extrator]` = sai do histórico, senão as `manter` execuções viram horas de fila
     * vazia. Com erro, fica sempre.
     */
    public const SO_COM_ATIVIDADE = ['horus:consultar-lojas'];

    private const LINHAS_POR_EXECUCAO = 40;

    /** Execução em andamento neste processo (um comando por processo no `schedule:run`). */
    private static ?string $atual = null;

    public function __construct(private readonly string $pasta, private readonly int $manter = 300) {}

    public static function daConfiguracao(): self
    {
        return new self((string) config('extrator.estado'), (int) config('extrator.painel.manter', 300));
    }

    public static function monitorar(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $e) {
            if (! self::registravel($e->command)) {
                return;
            }
            self::seguro(fn () => self::$atual = self::daConfiguracao()->iniciar(
                self::normalizar((string) $e->input), (int) getmypid(), Carbon::now()));
        });

        Event::listen(CommandFinished::class, function (CommandFinished $e) {
            if (self::$atual === null || ! self::registravel($e->command)) {
                return;
            }
            $id = self::$atual;
            self::$atual = null;
            self::seguro(fn () => self::daConfiguracao()->concluir($id, $e->exitCode, Carbon::now()));
        });

        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            if (self::$atual === null || ! str_starts_with($e->message, '[extrator]')) {
                return;
            }
            $texto = trim(substr($e->message, strlen('[extrator]')));
            if (isset($e->context['erro'])) {
                $texto .= ': '.$e->context['erro'];
            }
            $id = self::$atual;
            self::seguro(fn () => self::daConfiguracao()->anotar($id, $e->level, $texto));
        });
    }

    public function iniciar(string $comando, int $pid, CarbonInterface $agora): string
    {
        $id = $agora->format('YmdHis').'-'.$pid.'-'.bin2hex(random_bytes(3));
        $this->alterar(function (array $lista) use ($id, $comando, $pid, $agora) {
            $lista[] = [
                'id' => $id,
                'comando' => $comando,
                'pid' => $pid,
                'maquina' => gethostname() ?: null,
                'inicio' => $agora->toIso8601String(),
                'fim' => null,
                'situacao' => 'rodando',
                'codigo_saida' => null,
                'linhas' => [],
            ];

            return array_slice($lista, -$this->manter);
        });

        return $id;
    }

    public function anotar(string $id, string $nivel, string $texto): void
    {
        // O driver Oracle põe usuário e senha na mensagem: o painel mostra só o código ORA-.
        $texto = SincronizarCommand::semCredenciais($texto);
        $this->alterar(fn (array $lista) => array_map(function ($execucao) use ($id, $nivel, $texto) {
            if ($execucao['id'] === $id && count($execucao['linhas']) < self::LINHAS_POR_EXECUCAO) {
                $execucao['linhas'][] = ['nivel' => $nivel, 'texto' => $texto];
            }

            return $execucao;
        }, $lista));
    }

    public function concluir(string $id, int $codigoSaida, CarbonInterface $agora): void
    {
        $this->alterar(fn (array $lista) => array_values(array_filter(array_map(function ($execucao) use ($id, $codigoSaida, $agora) {
            if ($execucao['id'] === $id) {
                $execucao['fim'] = $agora->toIso8601String();
                $execucao['codigo_saida'] = $codigoSaida;
                $execucao['situacao'] = $codigoSaida === 0 ? 'ok' : 'falhou';
                if ($codigoSaida === 0 && ! $execucao['linhas'] && self::soComAtividade((string) $execucao['comando'])) {
                    return null;
                }
            }

            return $execucao;
        }, $lista))));
    }

    /** Comando (normalizado) que só fica no histórico quando fez alguma coisa. */
    public static function soComAtividade(string $comando): bool
    {
        return in_array(strtok($comando, ' '), self::SO_COM_ATIVIDADE, true);
    }

    /**
     * Mais recentes primeiro. Uma execução "rodando" cujo processo não existe mais (derrubado,
     * máquina reiniciada) aparece como "interrompida".
     *
     * @return list<array<string, mixed>>
     */
    public function todas(): array
    {
        $todas = array_map(function (array $execucao) {
            if ($execucao['situacao'] === 'rodando' && Processo::morreu((int) $execucao['pid'], $execucao['maquina'] ?? null)) {
                $execucao['situacao'] = 'interrompida';
            }

            return $execucao;
        }, $this->ler());
        usort($todas, fn ($a, $b) => strcmp((string) $b['inicio'], (string) $a['inicio']));

        return $todas;
    }

    /**
     * Para a lista do painel: execuções OK seguidas do mesmo comando, sem nenhuma linha de resumo
     * (o envio de pedidos a cada 5 minutos sem nada a fazer), viram uma linha só com `repeticoes` e
     * `desde` (início da mais antiga do grupo).
     *
     * @param  list<array<string, mixed>>  $todas  mais recentes primeiro
     * @return list<array<string, mixed>>
     */
    public static function agrupar(array $todas): array
    {
        $linhas = [];
        foreach ($todas as $execucao) {
            $anterior = $linhas ? $linhas[array_key_last($linhas)] : null;
            $repetivel = $execucao['situacao'] === 'ok' && ! $execucao['linhas'];
            if ($repetivel && $anterior && $anterior['situacao'] === 'ok' && ! $anterior['linhas'] && $anterior['comando'] === $execucao['comando']) {
                $linhas[array_key_last($linhas)]['repeticoes']++;
                $linhas[array_key_last($linhas)]['desde'] = $execucao['inicio'];

                continue;
            }
            $linhas[] = $execucao + ['repeticoes' => 1, 'desde' => $execucao['inicio']];
        }

        return $linhas;
    }

    /** A execução mais recente de um comando (comparado já normalizado). */
    public function ultima(string $comando, ?array $todas = null): ?array
    {
        $comando = self::normalizar($comando);
        foreach ($todas ?? $this->todas() as $execucao) {
            if ($execucao['comando'] === $comando) {
                return $execucao;
            }
        }

        return null;
    }

    /**
     * Mesma forma para o que o agendador chama (`'/usr/bin/php' 'artisan' horus:sincronizar
     * --grupo=pedidos`) e para o que o comando recebe (`'horus:sincronizar' --grupo=pedidos`).
     */
    public static function normalizar(string $comando): string
    {
        if (preg_match('/artisan[\'"]?\s+(.*)$/', $comando, $m)) {
            $comando = $m[1];
        }

        return trim((string) preg_replace('/\s+/', ' ', str_replace(['\'', '"'], '', $comando)));
    }

    private static function registravel(?string $comando): bool
    {
        return $comando !== null && str_starts_with($comando, 'horus:') && ! in_array($comando, self::IGNORADOS, true);
    }

    private static function seguro(callable $acao): void
    {
        try {
            $acao();
        } catch (Throwable) {
            // O histórico é para o painel; a sincronização segue mesmo sem ele.
        }
    }

    /** @return list<array<string, mixed>> */
    private function ler(): array
    {
        $caminho = $this->caminho(self::ARQUIVO);
        if (! is_file($caminho)) {
            return [];
        }
        $dados = json_decode((string) file_get_contents($caminho), true);

        return is_array($dados) ? array_values($dados) : [];
    }

    /**
     * Ler, mudar e gravar com uma trava de arquivo: o envio de pedidos e a sincronização podem
     * terminar ao mesmo tempo em processos diferentes.
     */
    private function alterar(callable $mudanca): void
    {
        if (! is_dir($this->pasta)) {
            mkdir($this->pasta, 0775, true);
        }
        $trava = fopen($this->caminho('execucoes.lock'), 'c');
        flock($trava, LOCK_EX);
        try {
            $lista = $mudanca($this->ler());
            $temporario = $this->caminho(self::ARQUIVO.'.tmp');
            file_put_contents($temporario, json_encode(array_values($lista), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            rename($temporario, $this->caminho(self::ARQUIVO));
        } finally {
            flock($trava, LOCK_UN);
            fclose($trava);
        }
    }

    private function caminho(string $arquivo): string
    {
        return rtrim($this->pasta, '/\\').DIRECTORY_SEPARATOR.$arquivo;
    }
}

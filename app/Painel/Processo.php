<?php

namespace App\Painel;

/**
 * O processo de uma execução "rodando" ainda existe? Serve para o painel separar o que está rodando
 * do que morreu no meio (processo derrubado, servidor reiniciado).
 *
 * Só afirma que morreu quando tem certeza: em outra máquina (painel e agendador em contêineres
 * diferentes) ou sem como consultar, responde que não.
 */
class Processo
{
    /** @var (callable(int): ?bool)|null troca a consulta ao sistema nos testes */
    public static $consulta = null;

    public static function morreu(int $pid, ?string $maquina): bool
    {
        if ($pid <= 0 || ($maquina !== null && $maquina !== gethostname())) {
            return false;
        }
        $vivo = self::$consulta ? (self::$consulta)($pid) : self::vivo($pid);

        return $vivo === false;
    }

    private static function vivo(int $pid): ?bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $saida = @shell_exec('tasklist /FI "PID eq '.$pid.'" /NH /FO CSV 2>NUL');

            return is_string($saida) ? str_contains($saida, '"'.$pid.'"') : null;
        }
        if (is_dir('/proc')) {
            return is_dir('/proc/'.$pid);
        }

        return function_exists('posix_kill') ? posix_kill($pid, 0) : null;
    }
}

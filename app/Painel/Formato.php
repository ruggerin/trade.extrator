<?php

namespace App\Painel;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/** Textos do painel: frequência da agenda, horários e durações em português. */
class Formato
{
    private const DIAS = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];

    public static function frequencia(string $expressao): string
    {
        $p = preg_split('/\s+/', trim($expressao));
        if (count($p) !== 5) {
            return $expressao;
        }
        [$min, $hora, $diaMes, $mes, $diaSemana] = $p;

        if (preg_match('#^\*/(\d+)$#', $min, $m) && $hora === '*' && $diaMes === '*' && $mes === '*' && $diaSemana === '*') {
            return "a cada {$m[1]} min";
        }
        if (ctype_digit($min) && ctype_digit($hora) && $diaMes === '*' && $mes === '*') {
            $horario = sprintf('%02d:%02d', $hora, $min);
            if ($diaSemana === '*') {
                return "todo dia às {$horario}";
            }
            if (ctype_digit($diaSemana) && isset(self::DIAS[(int) $diaSemana % 7])) {
                return self::DIAS[(int) $diaSemana % 7]." às {$horario}";
            }
        }

        return $expressao;
    }

    public static function hora(?string $iso): ?CarbonInterface
    {
        return $iso ? Carbon::parse($iso)->setTimezone(config('app.timezone')) : null;
    }

    /** "18:45" hoje, "ontem 18:45", senão "03/12 18:45". */
    public static function quando(?CarbonInterface $data): string
    {
        if (! $data) {
            return '—';
        }
        $data = $data->copy()->setTimezone(config('app.timezone'));
        $hoje = Carbon::now(config('app.timezone'));
        if ($data->isSameDay($hoje)) {
            return $data->format('H:i');
        }
        if ($data->isSameDay($hoje->copy()->subDay())) {
            return 'ontem '.$data->format('H:i');
        }
        if ($data->isSameDay($hoje->copy()->addDay())) {
            return 'amanhã '.$data->format('H:i');
        }

        return $data->format('d/m H:i');
    }

    public static function ha(?CarbonInterface $data): string
    {
        if (! $data) {
            return '';
        }
        $min = (int) floor($data->diffInMinutes(Carbon::now(), true));

        return match (true) {
            $min < 1 => 'agora',
            $min < 60 => "há {$min} min",
            $min < 48 * 60 => 'há '.intdiv($min, 60).' h',
            default => 'há '.intdiv($min, 1440).' dias',
        };
    }

    /** Duração de uma execução; em andamento, até agora. */
    public static function duracao(array $execucao): string
    {
        $inicio = self::hora($execucao['inicio'] ?? null);
        // Interrompida: não se sabe quando parou; contar até agora enganaria.
        if (! $inicio || ($execucao['situacao'] ?? null) === 'interrompida') {
            return '—';
        }
        $fim = self::hora($execucao['fim'] ?? null) ?? Carbon::now();
        $s = max(0, (int) $inicio->diffInSeconds($fim, true));

        return match (true) {
            $s < 60 => "{$s} s",
            $s < 3600 => intdiv($s, 60).' min '.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT).' s',
            default => intdiv($s, 3600).' h '.str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT).' min',
        };
    }

    public static function situacao(?string $situacao): string
    {
        return match ($situacao) {
            'ok' => 'OK',
            'falhou' => 'Falhou',
            'rodando' => 'Rodando',
            'interrompida' => 'Interrompida',
            default => 'Sem registro',
        };
    }
}

<?php

namespace App\Mcp\Comum;

use Carbon\CarbonImmutable;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

class PeriodoTools
{
    /**
     * Converte um período relativo (hoje, ontem, semana atual, mês passado, trimestre, ano...) em
     * data_inicio e data_fim, pelo calendário do servidor. Use SEMPRE antes das outras tools quando o
     * usuário falar de períodos relativos. A semana começa na segunda-feira.
     *
     * @param  string  $periodo  Período relativo
     */
    #[McpTool(name: 'calcular_periodo')]
    public function calcularPeriodo(
        #[Schema(enum: ['hoje', 'ontem', 'semana_atual', 'semana_passada', 'ultimos_7_dias', 'ultimos_30_dias', 'mes_atual', 'mes_passado', 'trimestre_atual', 'trimestre_passado', 'semestre_atual', 'ano_atual', 'ano_passado'])]
        string $periodo,
    ): array {
        $hoje = CarbonImmutable::today();
        [$inicio, $fim] = match ($periodo) {
            'hoje' => [$hoje, $hoje],
            'ontem' => [$hoje->subDay(), $hoje->subDay()],
            'semana_atual' => [$hoje->startOfWeek(), $hoje],
            'semana_passada' => [$hoje->subWeek()->startOfWeek(), $hoje->subWeek()->endOfWeek()],
            'ultimos_7_dias' => [$hoje->subDays(6), $hoje],
            'ultimos_30_dias' => [$hoje->subDays(29), $hoje],
            'mes_atual' => [$hoje->startOfMonth(), $hoje],
            'mes_passado' => [$hoje->subMonthNoOverflow()->startOfMonth(), $hoje->subMonthNoOverflow()->endOfMonth()],
            'trimestre_atual' => [$hoje->startOfQuarter(), $hoje],
            'trimestre_passado' => [$hoje->subQuarterNoOverflow()->startOfQuarter(), $hoje->subQuarterNoOverflow()->endOfQuarter()],
            'semestre_atual' => [$hoje->month <= 6 ? $hoje->startOfYear() : $hoje->setDate($hoje->year, 7, 1), $hoje],
            'ano_atual' => [$hoje->startOfYear(), $hoje],
            'ano_passado' => [$hoje->subYear()->startOfYear(), $hoje->subYear()->endOfYear()],
            default => throw new \InvalidArgumentException("Período desconhecido: {$periodo}"),
        };

        return ['periodo' => $periodo, 'data_inicio' => $inicio->toDateString(), 'data_fim' => $fim->toDateString(), 'hoje' => $hoje->toDateString()];
    }
}

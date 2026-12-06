<?php

namespace App\Mcp\Vendas;

use App\Services\Mcp\ConsultaWinthor;
use PhpMcp\Server\Attributes\McpTool;

class EquipeTools
{
    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Vendedores ativos (RCA) com código, nome e supervisor, para transformar um nome em codusur.
     * termo filtra por parte do nome ou pelo código.
     *
     * @param  string|null  $termo  Parte do nome ou o código do vendedor
     * @param  int|null  $codsupervisor  Só a equipe deste supervisor
     */
    #[McpTool(name: 'vendedores_listar')]
    public function vendedoresListar(?string $termo = null, ?int $codsupervisor = null): array
    {
        $termo = trim((string) $termo);
        $linhas = $this->semSupervisoresFora($this->winthor->linhas('vendedores_listar', [
            'termo' => $termo === '' ? null : '%'.mb_strtoupper($termo).'%',
            'codigo' => ctype_digit($termo) ? (int) $termo : null,
            'codsupervisor' => $codsupervisor,
        ]));

        return ['total' => count($linhas), 'vendedores' => array_map(fn ($l) => [
            'codusur' => (int) $l['codusur'],
            'nome' => trim((string) $l['nome']),
            'codsupervisor' => $l['codsupervisor'] !== null ? (int) $l['codsupervisor'] : null,
            'supervisor' => $l['supervisor'] !== null ? trim((string) $l['supervisor']) : null,
        ], $linhas)];
    }

    /** Supervisores ativos, com código e nome, para transformar um nome em codsupervisor. */
    #[McpTool(name: 'supervisores_listar')]
    public function supervisoresListar(): array
    {
        $linhas = $this->semSupervisoresFora($this->winthor->linhas('supervisores_listar'));

        return ['total' => count($linhas), 'supervisores' => array_map(fn ($l) => [
            'codsupervisor' => (int) $l['codsupervisor'],
            'nome' => trim((string) $l['nome']),
        ], $linhas)];
    }

    /** @param  list<array<string, mixed>>  $linhas */
    private function semSupervisoresFora(array $linhas): array
    {
        $fora = (array) config('mcp.cliente.supervisores_fora', []);

        return array_values(array_filter($linhas, fn ($l) => ! in_array((string) $l['codsupervisor'], $fora, true)));
    }
}

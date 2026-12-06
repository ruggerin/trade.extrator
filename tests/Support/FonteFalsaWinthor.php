<?php

namespace Tests\Support;

use App\Services\Mcp\ConsultaWinthor;

/**
 * Fonte falsa no lugar do Oracle para os testes das tools do MCP: guarda as chamadas, devolve as
 * respostas combinadas e falha se algum :bind do SQL real ficou sem valor vindo da tool.
 */
class FonteFalsaWinthor extends ConsultaWinthor
{
    /** @var list<array{0: string, 1: array}> */
    public array $chamadas = [];

    /** @var array<string, list<array>> */
    public array $respostas = [];

    public function linhas(string $consulta, array $parametros = []): array
    {
        preg_match_all('/(?<![:\w]):([a-z_]+)\b/', $this->sql($consulta), $m);
        $faltando = array_diff(array_unique($m[1]), array_keys($parametros));
        if ($faltando) {
            throw new \LogicException("{$consulta}.sql usa :".implode(', :', $faltando).' sem valor vindo da tool.');
        }
        $this->chamadas[] = [$consulta, array_intersect_key($parametros, array_flip($m[1]))];

        return $this->respostas[$consulta] ?? [];
    }
}

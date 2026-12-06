<?php

namespace App\Services\Mcp;

/**
 * Grupos de tools (docs/133 D5). O grupo de uma tool é a pasta dela: App\Mcp\Vendas\... = vendas.
 * O token recebe grupos; "comum" (ex.: calcular_periodo) vale para todo token.
 */
final class GruposMcp
{
    public const COMUM = 'comum';

    public const ROTULOS = [
        'clientes' => 'Clientes',
        'vendas' => 'Vendas',
        'financeiro' => 'Financeiro',
        'estoque' => 'Estoque',
        'diretoria' => 'Diretoria',
        'compras' => 'Compras',
        'industria' => 'Indústria',
        self::COMUM => 'Comum',
    ];

    /** App\Mcp\Vendas\EquipeTools → "vendas". Fora de App\Mcp\<Grupo> → null. */
    public static function daClasse(string $classe): ?string
    {
        if (preg_match('/^App\\\\Mcp\\\\([^\\\\]+)\\\\/', $classe, $m) !== 1) {
            return null;
        }
        $grupo = mb_strtolower($m[1]);

        return isset(self::ROTULOS[$grupo]) ? $grupo : null;
    }

    /** Grupos que o token escolhe (todos menos "comum", que vem sempre). @return list<string> */
    public static function selecionaveis(): array
    {
        return array_values(array_diff(array_keys(self::ROTULOS), [self::COMUM]));
    }

    /** Só os grupos conhecidos. @return list<string> */
    public static function normalizar(array $grupos): array
    {
        return array_values(array_intersect(self::selecionaveis(), $grupos));
    }
}

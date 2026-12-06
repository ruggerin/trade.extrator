<?php

namespace App\Services\Mcp;

use Illuminate\Support\Facades\Cache;

/**
 * Cache dos resumos pesados do MCP (contas a receber, a pagar, fluxo de caixa): 10 minutos por tool e
 * argumentos. gerado_em diz de quando é o número.
 */
final class CacheMcp
{
    public const MINUTOS = 10;

    public static function guardado(string $tool, array $parametros, \Closure $calcular): array
    {
        return Cache::remember('mcp:'.$tool.':'.md5(json_encode($parametros)), now()->addMinutes(self::MINUTOS),
            fn () => ['gerado_em' => now()->format('Y-m-d H:i:s')] + $calcular());
    }
}

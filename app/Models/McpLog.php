<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Uma requisição ao MCP (uma linha por tools/call). Guarda os argumentos, nunca a resposta. */
class McpLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['usuario', 'ip', 'sessao_id', 'metodo', 'tool', 'argumentos', 'duracao_ms', 'bytes', 'erro'];

    protected function casts(): array
    {
        return ['argumentos' => 'array', 'erro' => 'boolean'];
    }

    /** Some depois de MCP_LOGS_DIAS (agendado em routes/console.php). */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays((int) config('mcp.logs_dias')));
    }
}

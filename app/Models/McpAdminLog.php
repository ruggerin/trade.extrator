<?php

namespace App\Models;

use App\Painel\AcessoPainel;
use Illuminate\Database\Eloquent\Model;

/** Auditoria do painel do MCP: quem criou, alterou ou revogou tokens e ligou ou desligou tools. */
class McpAdminLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'mcp_admin_log';

    protected $fillable = ['usuario', 'acao', 'alvo', 'dados', 'ip'];

    protected function casts(): array
    {
        return ['dados' => 'array'];
    }

    public static function registrar(string $acao, ?string $alvo = null, array $dados = []): void
    {
        static::create([
            'usuario' => AcessoPainel::quem(),
            'acao' => $acao,
            'alvo' => $alvo,
            'dados' => $dados ?: null,
            'ip' => request()?->ip(),
        ]);
    }
}

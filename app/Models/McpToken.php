<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Token de acesso ao MCP, administrado no painel (docs/133 §3). */
class McpToken extends Model
{
    protected $fillable = ['nome', 'token_hash', 'prefixo', 'grupos', 'tools', 'ativo', 'expira_em', 'ultimo_uso_em', 'observacao', 'criado_por', 'revogado_em'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'grupos' => 'array',
            'tools' => 'array',
            'ativo' => 'boolean',
            'expira_em' => 'datetime',
            'ultimo_uso_em' => 'datetime',
            'revogado_em' => 'datetime',
        ];
    }

    public function expirado(): bool
    {
        return $this->expira_em !== null && $this->expira_em->isPast();
    }

    public function vale(): bool
    {
        return $this->ativo && ! $this->expirado();
    }

    /** ativo | revogado | expirado, para o painel. */
    public function situacao(): string
    {
        return ! $this->ativo ? 'revogado' : ($this->expirado() ? 'expirado' : 'ativo');
    }
}

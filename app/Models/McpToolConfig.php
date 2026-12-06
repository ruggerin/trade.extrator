<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tool desligada (ou religada) para todos no painel. Sem linha = ligada. */
class McpToolConfig extends Model
{
    protected $table = 'mcp_tools_config';

    protected $primaryKey = 'nome';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['nome', 'ativo', 'observacao', 'alterado_por'];

    protected function casts(): array
    {
        return ['ativo' => 'boolean'];
    }
}

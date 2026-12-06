<?php

namespace App\Services\Mcp;

use App\Models\McpToken;
use App\Models\McpToolConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tokens e tools desligadas guardados no SQLite do extrator. Se o banco não estiver pronto (sem
 * pdo_sqlite, migration não rodada), responde como vazio: o MCP segue com os tokens do .env.
 */
class TokensMcp
{
    public const PREFIXO = 'hx_';

    private ?bool $instalado = null;

    public function instalado(): bool
    {
        if ($this->instalado === null) {
            try {
                $this->instalado = Schema::hasTable('mcp_tokens');
            } catch (Throwable) {
                $this->instalado = false;
            }
        }

        return $this->instalado;
    }

    public function buscarPorToken(string $valor): ?McpToken
    {
        return $this->instalado() ? McpToken::where('token_hash', self::hash($valor))->first() : null;
    }

    /** @return list<string> nomes em maiúsculas, pra comparar com os do .env */
    public function nomesCadastrados(): array
    {
        return $this->instalado() ? McpToken::pluck('nome')->map(fn ($n) => mb_strtoupper($n))->all() : [];
    }

    /** @return list<string> */
    public function toolsDesligadas(): array
    {
        try {
            return $this->instalado() ? McpToolConfig::where('ativo', false)->pluck('nome')->all() : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** `ultimo_uso_em` no máximo uma vez por minuto por token. */
    public function registrarUso(McpToken $token): void
    {
        if (Cache::add("mcp:uso:{$token->id}", 1, 60)) {
            $token->forceFill(['ultimo_uso_em' => now()])->saveQuietly();
        }
    }

    /** @return array{0: McpToken, 1: string} o token e o valor (que só aparece aqui) */
    public function criar(array $dados, ?string $valor = null): array
    {
        $valor ??= self::gerarValor();
        $token = McpToken::create([...$dados, 'token_hash' => self::hash($valor), 'prefixo' => mb_substr($valor, 0, 8)]);

        return [$token, $valor];
    }

    /** Valor novo; o antigo deixa de valer na hora. */
    public function rotacionar(McpToken $token): string
    {
        $valor = self::gerarValor();
        $token->update(['token_hash' => self::hash($valor), 'prefixo' => mb_substr($valor, 0, 8)]);

        return $valor;
    }

    public static function gerarValor(): string
    {
        return self::PREFIXO.Str::random(40);
    }

    public static function hash(string $valor): string
    {
        return hash('sha256', $valor);
    }
}

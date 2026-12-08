<?php

namespace App\Services\Mcp;

/**
 * Quem chama o MCP e o que pode usar (docs/133 §3.2).
 *
 * 1. Token do painel (SQLite, pelo sha256): revogado ou expirado = sem acesso.
 * 2. Token do .env (MCP_AUTH_TOKENS {"NOME": "token"}), com todos os grupos, para implantar antes do
 *    painel. Se o painel tem um token com o mesmo nome, vale o do painel.
 *
 * A tool pode ser chamada quando está ligada para todos, o grupo dela está no token (ou é "comum") e
 * o token libera todas as tools dos grupos ou tem a tool na lista.
 */
class AcessoMcp
{
    public const ATRIBUTO = 'mcp_acesso';

    public function __construct(
        private readonly TokensMcp $tokens,
        private readonly CatalogoMcp $catalogo,
    ) {}

    /**
     * O token do .env recebe todos os grupos de leitura; os que gravam (metas) só pelo painel.
     *
     * @return array{usuario: string, grupos: list<string>, tools: ?list<string>, token: ?\App\Models\McpToken}|null */
    public function identificar(?string $bearer): ?array
    {
        if ($bearer === null || $bearer === '') {
            return null;
        }

        $token = $this->tokens->buscarPorToken($bearer);
        if ($token !== null) {
            return $token->vale()
                ? ['usuario' => $token->nome, 'grupos' => GruposMcp::normalizar((array) $token->grupos), 'tools' => $token->tools, 'token' => $token]
                : null;
        }

        $noPainel = $this->tokens->nomesCadastrados();
        foreach ((array) config('mcp.auth_tokens', []) as $nome => $valor) {
            if (in_array(mb_strtoupper((string) $nome), $noPainel, true)) {
                continue;
            }
            if (is_scalar($valor) && (string) $valor !== '' && hash_equals((string) $valor, $bearer)) {
                return ['usuario' => (string) $nome, 'grupos' => GruposMcp::deLeitura(), 'tools' => null, 'token' => null];
            }
        }

        return null;
    }

    /** null = pode; texto = motivo da recusa, que volta ao Claude como erro da tool. */
    public function motivoBloqueio(string $tool, array $acesso): ?string
    {
        if (! $this->catalogo->existe($tool)) {
            return null;  // o servidor responde que a tool não existe
        }
        if (in_array($tool, $this->tokens->toolsDesligadas(), true)) {
            return "A tool {$tool} está desligada pelo administrador.";
        }
        $grupo = $this->catalogo->grupoDe($tool);
        $quem = $acesso['usuario'];
        if ($grupo !== GruposMcp::COMUM && ! in_array($grupo, $acesso['grupos'], true)) {
            $rotulo = GruposMcp::ROTULOS[$grupo] ?? (string) $grupo;

            return "A tool {$tool} é do grupo {$rotulo}, que não está liberado para {$quem}. Peça ao administrador no painel do MCP.";
        }
        if ($grupo !== GruposMcp::COMUM && $acesso['tools'] !== null && ! in_array($tool, $acesso['tools'], true)) {
            return "A tool {$tool} não está liberada para {$quem}. Peça ao administrador no painel do MCP.";
        }

        return null;
    }
}

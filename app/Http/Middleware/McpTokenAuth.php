<?php

namespace App\Http\Middleware;

use App\Models\McpLog;
use App\Services\Mcp\AcessoMcp;
use App\Services\Mcp\TokensMcp;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Porta do /mcp (docs/133 §3.2), portada do servidor da Via Certa:
 * - sem token válido: 401;
 * - tools/call de tool bloqueada volta como erro da tool (isError) com o motivo, sem chegar ao
 *   servidor; num lote, uma bloqueada recusa o lote inteiro;
 * - tools/list volta só com as tools que o token pode chamar (resposta JSON, o padrão);
 * - cada tools/call vira uma linha no log de uso (argumentos, tempo, tamanho; nunca a resposta).
 */
class McpTokenAuth
{
    public function __construct(
        private readonly AcessoMcp $acesso,
        private readonly TokensMcp $tokens,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('mcp.habilitado'), 404);

        $acesso = $this->acesso->identificar($request->bearerToken());
        if ($acesso === null) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $request->attributes->set(AcessoMcp::ATRIBUTO, $acesso);
        if ($acesso['token'] !== null) {
            $this->tokens->registrarUso($acesso['token']);
        }

        $mensagens = $this->mensagens($request);
        $inicio = hrtime(true);

        if ($recusa = $this->recusar($mensagens, $acesso)) {
            $this->registrar($request, $acesso, $mensagens, $recusa, $inicio, true);

            return $recusa;
        }

        $resposta = $next($request);

        if ($this->tem($mensagens, 'tools/list')) {
            $this->filtrarLista($resposta, $acesso);
        }
        $this->registrar($request, $acesso, $mensagens, $resposta, $inicio, false);

        return $resposta;
    }

    /** Mensagens JSON-RPC do corpo (uma ou um lote). @return list<array> */
    private function mensagens(Request $request): array
    {
        if (! $request->isMethod('POST')) {
            return [];
        }
        $corpo = json_decode((string) $request->getContent(), true);
        if (! is_array($corpo)) {
            return [];
        }

        return array_values(array_filter(array_is_list($corpo) ? $corpo : [$corpo], 'is_array'));
    }

    private function tem(array $mensagens, string $metodo): bool
    {
        return in_array($metodo, array_column($mensagens, 'method'), true);
    }

    private function recusar(array $mensagens, array $acesso): ?JsonResponse
    {
        $respostas = [];
        $bloqueou = false;
        foreach ($mensagens as $m) {
            if (($m['method'] ?? null) !== 'tools/call' || ! array_key_exists('id', $m)) {
                continue;
            }
            $motivo = $this->acesso->motivoBloqueio((string) ($m['params']['name'] ?? ''), $acesso);
            $bloqueou = $bloqueou || $motivo !== null;
            $respostas[] = ['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => [
                'content' => [['type' => 'text', 'text' => $motivo ?? 'Lote recusado: há uma tool bloqueada no lote.']],
                'isError' => true,
            ]];
        }
        if (! $bloqueou) {
            return null;
        }

        return response()->json(count($mensagens) === 1 ? $respostas[0] : $respostas);
    }

    private function filtrarLista(Response $resposta, array $acesso): void
    {
        if (! str_contains((string) $resposta->headers->get('Content-Type'), 'json')) {
            return;  // SSE: a lista não é filtrada, mas a chamada continua barrada acima
        }
        $dados = json_decode((string) $resposta->getContent(), true);
        if (! is_array($dados)) {
            return;
        }
        $filtrar = function (array $msg) use ($acesso): array {
            if (isset($msg['result']['tools']) && is_array($msg['result']['tools'])) {
                $msg['result']['tools'] = array_values(array_filter(
                    $msg['result']['tools'],
                    fn ($t) => $this->acesso->motivoBloqueio((string) ($t['name'] ?? ''), $acesso) === null,
                ));
            }

            return $msg;
        };
        $dados = array_is_list($dados) ? array_map(fn ($m) => is_array($m) ? $filtrar($m) : $m, $dados) : $filtrar($dados);
        $resposta->setContent((string) json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function registrar(Request $request, array $acesso, array $mensagens, Response $resposta, int $inicio, bool $recusada): void
    {
        if (! $this->tokens->instalado()) {
            return;
        }
        $base = [
            'usuario' => mb_substr($acesso['usuario'], 0, 60),
            'ip' => $request->ip(),
            'sessao_id' => mb_substr((string) $request->header('Mcp-Session-Id'), 0, 100) ?: null,
            'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000),
            'bytes' => strlen((string) $resposta->getContent()),
        ];
        $erro = $recusada || $resposta->getStatusCode() >= 400 || str_contains((string) $resposta->getContent(), '"isError":true');
        try {
            $chamadas = array_filter($mensagens, fn ($m) => ($m['method'] ?? null) === 'tools/call');
            if (! $chamadas) {
                // initialize, tools/list, notificações: uma linha só, sem argumentos
                McpLog::create($base + ['metodo' => mb_substr((string) ($mensagens[0]['method'] ?? $request->method()), 0, 60), 'erro' => $erro]);

                return;
            }
            foreach ($chamadas as $m) {
                McpLog::create($base + [
                    'metodo' => 'tools/call',
                    'tool' => mb_substr((string) ($m['params']['name'] ?? ''), 0, 100),
                    'argumentos' => (array) ($m['params']['arguments'] ?? []),
                    'erro' => $erro,
                ]);
            }
        } catch (Throwable) {
            // o log de uso nunca derruba o MCP
        }
    }
}

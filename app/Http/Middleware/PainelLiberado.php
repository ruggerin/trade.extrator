<?php

namespace App\Http\Middleware;

use App\Painel\AcessoPainel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O painel só existe com `PAINEL_SENHA` preenchida ou com algum usuário cadastrado (sem isso, 404,
 * como se não houvesse página) e só abre depois do login. O extrator fica na rede do cliente.
 *
 * Modos: `aberto` (tela de login), `logado` (painel da extração) e `mcp` (seção MCP: precisa de
 * `MCP_HABILITADO` e de administrador).
 */
class PainelLiberado
{
    public function handle(Request $request, Closure $next, string $modo = 'logado'): Response
    {
        abort_unless(AcessoPainel::ligado(), 404);

        if ($modo === 'aberto') {
            return $next($request);
        }

        if (! AcessoPainel::logado()) {
            return redirect()->guest(route('painel.entrar'));
        }

        if ($modo === 'mcp') {
            abort_unless((bool) config('mcp.habilitado'), 404);
            abort_unless(AcessoPainel::admin(), 403, 'Só administradores do painel abrem a seção MCP.');
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O painel só existe com `PAINEL_SENHA` preenchida (sem ela, 404, como se não houvesse página) e
 * só abre depois do login. O extrator fica na rede do cliente: a senha é a única porta.
 */
class PainelLiberado
{
    public function handle(Request $request, Closure $next, string $modo = 'logado'): Response
    {
        abort_if(blank(config('extrator.painel.senha')), 404);

        if ($modo === 'logado' && ! $request->session()->get('painel.logado')) {
            return redirect()->route('painel.entrar');
        }

        return $next($request);
    }
}

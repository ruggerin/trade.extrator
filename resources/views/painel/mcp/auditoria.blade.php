@extends('painel.layout')

@section('titulo', 'Auditoria do MCP')

@php
    $acoes = [
        'token.criado' => 'Criou o token',
        'token.alterado' => 'Alterou o token',
        'token.rotacionado' => 'Gerou novo valor do token',
        'token.revogado' => 'Revogou o token',
        'token.reativado' => 'Reativou o token',
        'token.importados_env' => 'Importou tokens do .env',
        'tool.ligada' => 'Ligou a tool',
        'tool.desligada' => 'Desligou a tool',
    ];
@endphp

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.auditoria'])

<main class="conteudo">
    <h2>Auditoria <small>cada ação feita na seção MCP do painel</small></h2>
    <div class="cartao">
        <table>
            <thead>
            <tr><th>Quando</th><th>Quem</th><th>O quê</th><th class="some-celular">Detalhe</th></tr>
            </thead>
            <tbody>
            @forelse ($registros as $r)
                <tr>
                    <td class="num">{{ $r->created_at?->format('d/m/Y H:i:s') }}</td>
                    <td>{{ $r->usuario }}<div class="fraco some-celular">{{ $r->ip }}</div></td>
                    <td>{{ $acoes[$r->acao] ?? $r->acao }} @if ($r->alvo)<b>{{ $r->alvo }}</b>@endif</td>
                    <td class="cmd some-celular" style="max-width: 460px; overflow-wrap: anywhere;">{{ $r->dados ? json_encode($r->dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="fraco">Nenhuma ação registrada ainda.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="paginas">
        @if ($registros->previousPageUrl())<a class="botao" href="{{ $registros->previousPageUrl() }}">← Mais recentes</a>@endif
        @if ($registros->nextPageUrl())<a class="botao" href="{{ $registros->nextPageUrl() }}">Mais antigas →</a>@endif
    </div>
</main>
@endsection

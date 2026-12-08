{{-- Topo de todas as telas logadas. $aba: extracao | pedidos | mcp.visao | mcp.tokens | mcp.tools | mcp.uso | mcp.auditoria. $info: [rótulo => valor]. --}}
@php
    use App\Painel\AcessoPainel;
    $mcp = config('mcp.habilitado') && AcessoPainel::admin();
    $abas = ['extracao' => ['Extração', 'painel']];
    if (config('extrator.pedidos_venda.gravar') && \App\Sincronizacao\RegrasProcessamento::daConfiguracao()->ligado()) {
        $abas['pedidos'] = ['Pedidos', 'painel.pedidos'];
    }
    if ($mcp) {
        $abas += [
            'mcp.visao' => ['MCP', 'painel.mcp'],
            'mcp.tokens' => ['Tokens', 'painel.mcp.tokens'],
            'mcp.tools' => ['Tools', 'painel.mcp.tools'],
            'mcp.uso' => ['Uso', 'painel.mcp.uso'],
            'mcp.auditoria' => ['Auditoria', 'painel.mcp.auditoria'],
        ];
    }
@endphp
<header class="topo">
    <div class="conteudo">
        <div class="marca">Extrator Horus <span>· painel</span></div>
        <div class="info">
            @foreach ($info ?? [] as $rotulo => $valor)
                <span class="item">{{ $rotulo }} <b>{{ $valor }}</b></span>
            @endforeach
            <span class="item" title="Quem está no painel">{{ AcessoPainel::quem() }}</span>
            <form method="post" action="{{ route('painel.sair') }}" style="margin: 0;">
                @csrf
                <button type="submit">Sair</button>
            </form>
        </div>
    </div>
    @if (count($abas) > 1)
        <nav class="conteudo abas" aria-label="Seções do painel">
            @foreach ($abas as $chave => [$rotulo, $rota])
                <a href="{{ route($rota) }}" @if ($aba === $chave) aria-current="page" @endif>{{ $rotulo }}</a>
            @endforeach
        </nav>
    @endif
</header>

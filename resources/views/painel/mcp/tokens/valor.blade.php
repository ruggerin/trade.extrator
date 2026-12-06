@extends('painel.layout')

@section('titulo', 'Token de '.$token->nome)

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.tokens'])

@php
    $endereco = url('/mcp');
    $desktop = json_encode(['mcpServers' => ['horus' => [
        'command' => 'npx',
        'args' => ['-y', 'mcp-remote', $endereco, '--header', 'Authorization:${HORUS_TOKEN}'],
        'env' => ['HORUS_TOKEN' => 'Bearer '.$valor],
    ]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
@endphp

<main class="conteudo">
    <p style="margin: 14px 0 6px;"><a href="{{ route('painel.mcp.tokens.edit', $token) }}">← {{ $token->nome }}</a></p>

    <div class="faixa aviso" role="status">
        <b>{{ $como === 'criado' ? 'Token de '.$token->nome.' criado.' : 'Novo valor para '.$token->nome.'. O anterior já não funciona.' }}</b>
        Copie agora: ele não aparece de novo, porque o painel guarda só uma impressão (hash) dele.
        <div class="segredo" style="margin-top: 10px;">
            <code id="valor">{{ $valor }}</code>
            <button type="button" data-copiar="valor">Copiar</button>
        </div>
    </div>

    <h2>Como ligar no Claude</h2>
    <div class="bloco">
        <p style="margin-top: 0;"><b>Claude Desktop.</b> Em Configurações → Desenvolvedor → Editar configuração, junte isto ao <span class="cmd">claude_desktop_config.json</span> e reinicie o Claude (precisa do Node instalado):</p>
        <pre class="codigo" id="desktop">{{ $desktop }}</pre>
        <button type="button" data-copiar="desktop" style="margin-top: 6px;">Copiar configuração</button>

        <p style="margin-bottom: 0;"><b>Claude Code.</b></p>
        <pre class="codigo" id="code">claude mcp add --transport http horus {{ $endereco }} --header "Authorization: Bearer {{ $valor }}"</pre>
        <p class="ajuda" style="margin-bottom: 0;">
            Fora da rede do cliente, o endereço é o do túnel (docs/133 D9), não <span class="cmd">{{ $endereco }}</span>.
            Mande o token só para a pessoa dona dele, por um canal privado.
        </p>
    </div>

    <a class="botao" href="{{ route('painel.mcp.tokens') }}">Voltar para os tokens</a>
</main>

<script>
    document.querySelectorAll('[data-copiar]').forEach(b => b.addEventListener('click', async () => {
        const texto = document.getElementById(b.dataset.copiar).textContent.trim();
        try { await navigator.clipboard.writeText(texto); b.textContent = 'Copiado'; }
        catch { const r = document.createRange(); r.selectNodeContents(document.getElementById(b.dataset.copiar)); getSelection().removeAllRanges(); getSelection().addRange(r); b.textContent = 'Selecionado: Ctrl+C'; }
    }));
</script>
@endsection

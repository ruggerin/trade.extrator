@extends('painel.layout')

@section('titulo', $token->exists ? 'Token '.$token->nome : 'Novo token')

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.tokens'])

@php
    $marcados = old('grupos', $token->grupos ?? []);
    $modo = old('modo_tools', $token->exists && $token->tools !== null ? 'selecionadas' : 'todas');
    $selecionadas = old('tools', $token->tools ?? []);
@endphp

<main class="conteudo">
    <p style="margin: 14px 0 6px;"><a href="{{ route('painel.mcp.tokens') }}">← Tokens</a></p>

    @if (session('aviso'))
        <div class="faixa aviso" role="status" style="margin-bottom: 12px;">{{ session('aviso') }}</div>
    @endif

    <div class="linha" style="margin-bottom: 12px;">
        <h2 style="margin: 0; font-size: 18px;">
            {{ $token->exists ? $token->nome : 'Novo token' }}
            @if ($token->exists)
                <span class="selo {{ $token->situacao() === 'ativo' ? 'ok' : 'falhou' }}" style="vertical-align: middle;">{{ $token->situacao() }}</span>
            @endif
        </h2>
        @if ($token->exists)
            <div class="direita">
                <form method="post" action="{{ route('painel.mcp.tokens.rotacionar', $token) }}" class="inline"
                      onsubmit="return confirm({{ Js::from('Gerar um token novo para '.$token->nome.'? O atual para de funcionar na hora, e a pessoa precisa trocar no Claude.') }});">
                    @csrf
                    <button type="submit">Gerar novo valor</button>
                </form>
                @if ($token->ativo)
                    <form method="post" action="{{ route('painel.mcp.tokens.revogar', $token) }}" class="inline"
                          onsubmit="return confirm({{ Js::from('Revogar o token de '.$token->nome.'?') }});">
                        @csrf
                        <button type="submit" class="perigo">Revogar</button>
                    </form>
                @else
                    <form method="post" action="{{ route('painel.mcp.tokens.reativar', $token) }}" class="inline">
                        @csrf
                        <button type="submit">Reativar</button>
                    </form>
                @endif
            </div>
        @endif
    </div>

    @if ($errors->any())
        <div class="faixa alerta" role="alert" style="margin-bottom: 12px;">
            <b>Confira o formulário.</b>
            <ul>@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="post" action="{{ $token->exists ? route('painel.mcp.tokens.update', $token) : route('painel.mcp.tokens.store') }}">
        @csrf
        @if ($token->exists) @method('PUT') @endif

        <div class="bloco">
            <h2>Identificação</h2>
            <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 14px;">
                <div>
                    <label for="nome" class="rotulo">Nome <span class="ajuda">aparece no log de uso (ex.: JOAO, DIRETORIA)</span></label>
                    <input id="nome" name="nome" type="text" class="campo" value="{{ old('nome', $token->nome) }}" required maxlength="60" style="text-transform: uppercase;">
                </div>
                <div>
                    <label for="expira_em" class="rotulo">Vale até <span class="ajuda">vazio = sem validade</span></label>
                    <input id="expira_em" name="expira_em" type="date" class="campo" value="{{ old('expira_em', $token->expira_em?->toDateString()) }}">
                </div>
            </div>
            <label for="observacao" class="rotulo" style="margin-top: 12px;">Observação</label>
            <input id="observacao" name="observacao" type="text" class="campo" maxlength="255" value="{{ old('observacao', $token->observacao) }}" placeholder="Para que serve, quem pediu">
            @if ($token->exists)
                <p class="ajuda" style="margin: 10px 0 0;">
                    Começa com <span class="cmd">{{ $token->prefixo }}…</span> · criado por {{ $token->criado_por ?? '—' }} em {{ $token->created_at?->format('d/m/Y H:i') }}
                    · último uso {{ $token->ultimo_uso_em?->format('d/m/Y H:i') ?? 'nunca' }}
                </p>
            @endif
        </div>

        <div class="bloco">
            <h2>Grupos <small>o que o Claude dessa pessoa pode consultar</small></h2>
            <div class="colunas">
                @foreach ($grupos as $chave => $rotulo)
                    @php $qtd = count($toolsPorGrupo[$chave] ?? []); @endphp
                    <label class="marcador">
                        <input type="checkbox" name="grupos[]" value="{{ $chave }}" @checked(in_array($chave, $marcados, true))>
                        <span><b>{{ $rotulo }}</b> <span class="ajuda">{{ $qtd ? $qtd.' tool(s)' : 'nenhuma tool ainda' }}</span></span>
                    </label>
                @endforeach
            </div>
            @if ($comuns)
                <p class="ajuda" style="margin: 8px 0 0;">Todo token usa também: <span class="cmd">{{ implode(', ', $comuns) }}</span>.</p>
            @endif
        </div>

        <div class="bloco">
            <h2>Tools</h2>
            <label class="marcador"><input type="radio" name="modo_tools" value="todas" @checked($modo === 'todas')> <span><b>Todas as tools dos grupos marcados</b> <span class="ajuda">inclusive as que entrarem depois</span></span></label>
            <label class="marcador"><input type="radio" name="modo_tools" value="selecionadas" @checked($modo === 'selecionadas')> <span><b>Só as marcadas abaixo</b></span></label>
            <div id="lista-tools" style="margin-top: 6px; {{ $modo === 'todas' ? 'opacity: .45;' : '' }}">
                @forelse ($toolsPorGrupo as $grupo => $itens)
                    <div style="margin-top: 10px; font-weight: 600;">{{ $grupos[$grupo] ?? $grupo }}</div>
                    <div class="colunas">
                        @foreach ($itens as $t)
                            <label class="marcador" title="{{ $t['descricao'] }}">
                                <input type="checkbox" name="tools[]" value="{{ $t['nome'] }}" @checked(in_array($t['nome'], $selecionadas, true))>
                                <span><span class="cmd" style="color: var(--n900);">{{ $t['nome'] }}</span><br><span class="ajuda">{{ \Illuminate\Support\Str::limit(strtok($t['descricao'], "\n"), 90) }}</span></span>
                            </label>
                        @endforeach
                    </div>
                @empty
                    <p class="fraco">Nenhuma tool fora do grupo comum neste servidor.</p>
                @endforelse
            </div>
        </div>

        <button type="submit" class="primario">{{ $token->exists ? 'Salvar' : 'Criar token' }}</button>
        @unless ($token->exists)
            <span class="ajuda" style="margin-left: 8px;">O valor do token aparece uma vez só, na próxima tela.</span>
        @endunless
    </form>

    @if ($token->exists && isset($uso))
        <h2>Uso nos últimos 30 dias</h2>
        <div class="cartao">
            <table>
                <thead><tr><th>Tool</th><th style="text-align: right;">Chamadas</th><th style="text-align: right;">Com erro</th><th>Última</th></tr></thead>
                <tbody>
                @forelse ($uso as $u)
                    <tr>
                        <td class="cmd" style="color: var(--n900);">{{ $u->tool }}</td>
                        <td class="num" style="text-align: right;">{{ $u->total }}</td>
                        <td class="num" style="text-align: right;">{{ $u->erros }}</td>
                        <td class="num fraco">{{ \Carbon\Carbon::parse($u->ultimo)->format('d/m/Y H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="fraco">Nenhuma chamada registrada.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif
</main>

<script>
    const lista = document.getElementById('lista-tools');
    const modo = (v) => document.querySelector(`input[name=modo_tools][value=${v}]`);
    document.querySelectorAll('input[name=modo_tools]').forEach(r => r.addEventListener('change', () => {
        lista.style.opacity = modo('todas').checked ? .45 : 1;
    }));
    document.querySelectorAll('input[name="tools[]"]').forEach(c => c.addEventListener('change', () => {
        if (c.checked && !modo('selecionadas').checked) { modo('selecionadas').click(); }
    }));
</script>
@endsection

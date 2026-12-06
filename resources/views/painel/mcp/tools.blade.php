@extends('painel.layout')

@section('titulo', 'Tools do MCP')

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.tools'])

<main class="conteudo">
    @if (session('aviso'))
        <div class="faixa aviso" role="status" style="margin-bottom: 12px;">{{ session('aviso') }}</div>
    @endif

    <p class="fraco" style="margin: 14px 0 0;">
        O grupo de cada tool define quais tokens podem usá-la. Desligar aqui vale para todos os tokens na hora:
        a tool some da lista do Claude e a chamada é recusada.
    </p>

    @forelse ($porGrupo as $grupo => $tools)
        <h2>{{ $rotulos[$grupo] ?? 'Sem grupo' }}
            <small>{{ $grupo === 'comum' ? 'todo token usa' : count($tools).' tool(s)' }}</small></h2>
        <div class="cartao">
            <table>
                <thead>
                <tr>
                    <th>Tool</th>
                    <th class="some-celular">Argumentos</th>
                    <th class="some-celular" style="text-align: right;">Uso 30 dias</th>
                    <th class="some-celular" style="text-align: right;">Tokens</th>
                    <th>Situação</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($tools as $t)
                    <tr>
                        <td style="max-width: 420px;">
                            <div class="cmd" style="color: var(--n900); font-weight: 600;">{{ $t['nome'] }}</div>
                            <div class="fraco">{{ $t['descricao'] }}</div>
                        </td>
                        <td class="some-celular">
                            @forelse ($t['parametros'] as $nome => $p)
                                <div><span class="cmd" style="color: var(--n700);">{{ $nome }}</span>@if (in_array($nome, $t['obrigatorios'], true))<b title="obrigatório">*</b>@endif
                                    @if (! empty($p['description']))<span class="fraco"> {{ $p['description'] }}</span>@endif</div>
                            @empty
                                <span class="fraco">nenhum</span>
                            @endforelse
                        </td>
                        <td class="num some-celular" style="text-align: right;">
                            {{ $t['uso']->total ?? 0 }}
                            @if ($t['uso'])<div class="fraco">{{ $t['uso']->usuarios }} pessoa(s)</div>@endif
                        </td>
                        <td class="num some-celular" style="text-align: right;" title="Tokens valendo que podem chamar esta tool">{{ $t['tokens'] }}</td>
                        <td style="min-width: 200px;">
                            <span class="selo {{ $t['ativo'] ? 'ok' : 'falhou' }}">{{ $t['ativo'] ? 'ligada' : 'desligada' }}</span>
                            @if (! $t['ativo'] && $t['observacao'])<div class="fraco">{{ $t['observacao'] }}</div>@endif
                            @if (! $t['ativo'] && $t['alterado_por'])<div class="fraco">por {{ $t['alterado_por'] }}</div>@endif
                            <form method="post" action="{{ route('painel.mcp.tools.alternar', $t['nome']) }}" style="margin: 6px 0 0;"
                                  @if ($t['ativo']) onsubmit="const motivo = prompt({{ Js::from('Desligar '.$t['nome'].' para todos? Motivo (opcional):') }}); if (motivo === null) return false; this.observacao.value = motivo; return true;" @endif>
                                @csrf
                                <input type="hidden" name="ativo" value="{{ $t['ativo'] ? 0 : 1 }}">
                                <input type="hidden" name="observacao" value="">
                                <button type="submit" class="{{ $t['ativo'] ? 'perigo' : '' }}">{{ $t['ativo'] ? 'Desligar' : 'Ligar' }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @empty
        <div class="faixa alerta" role="alert" style="margin-top: 14px;">Não consegui ler as tools do servidor MCP. Rode <span class="cmd">php artisan mcp:discover</span> e confira o log.</div>
    @endforelse
</main>
@endsection

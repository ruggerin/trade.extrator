@extends('painel.layout')

@php use App\Services\Mcp\GruposMcp; @endphp

@section('titulo', 'Tokens do MCP')

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.tokens'])

<main class="conteudo">
    @if (session('aviso'))
        <div class="faixa aviso" role="status" style="margin-bottom: 12px;">{{ session('aviso') }}</div>
    @endif

    <div class="linha" style="margin-top: 8px;">
        <h2 style="margin: 0;">Tokens <small>um por pessoa ou por uso; o nome aparece no log de uso</small></h2>
        <a class="botao primario direita" href="{{ route('painel.mcp.tokens.create') }}">Novo token</a>
    </div>

    <div class="cartao" style="margin-top: 10px;">
        <table>
            <thead>
            <tr>
                <th>Nome</th>
                <th>Grupos</th>
                <th class="some-celular">Tools</th>
                <th>Situação</th>
                <th class="some-celular">Último uso</th>
                <th class="some-celular" style="text-align: right;">7 dias</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @forelse ($tokens as $t)
                @php $situacao = $t->situacao(); @endphp
                <tr>
                    <td>
                        <a href="{{ route('painel.mcp.tokens.edit', $t) }}" style="font-weight: 600;">{{ $t->nome }}</a>
                        <div class="cmd">{{ $t->prefixo }}…</div>
                        @if ($t->observacao)<div class="fraco">{{ $t->observacao }}</div>@endif
                    </td>
                    <td>{{ collect($t->grupos)->map(fn ($g) => GruposMcp::ROTULOS[$g] ?? $g)->join(', ') ?: 'só comum' }}</td>
                    <td class="some-celular">{{ $t->tools === null ? 'todas dos grupos' : count($t->tools).' marcada(s)' }}</td>
                    <td>
                        <span class="selo {{ $situacao === 'ativo' ? 'ok' : 'falhou' }}">{{ $situacao }}</span>
                        @if ($t->expira_em && $situacao === 'ativo')<div class="fraco">até {{ $t->expira_em->format('d/m/Y') }}</div>@endif
                    </td>
                    <td class="num some-celular">{{ $t->ultimo_uso_em?->format('d/m H:i') ?? 'nunca' }}</td>
                    <td class="num some-celular" style="text-align: right;">{{ $uso7d[$t->nome] ?? 0 }}</td>
                    <td style="text-align: right; white-space: nowrap;">
                        <a class="botao" href="{{ route('painel.mcp.tokens.edit', $t) }}">Editar</a>
                        @if ($t->ativo)
                            <form method="post" action="{{ route('painel.mcp.tokens.revogar', $t) }}" class="inline"
                                  onsubmit="return confirm({{ Js::from('Revogar o token de '.$t->nome.'? A próxima chamada dele já é recusada.') }});">
                                @csrf
                                <button type="submit" class="perigo">Revogar</button>
                            </form>
                        @else
                            <form method="post" action="{{ route('painel.mcp.tokens.reativar', $t) }}" class="inline">
                                @csrf
                                <button type="submit">Reativar</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="fraco">Nenhum token no painel ainda. Crie um em "Novo token"{{ $doEnv ? ' ou importe os do .env abaixo' : '' }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($doEnv)
        <h2>No .env <small>MCP_AUTH_TOKENS: valem com todos os grupos até virem para o painel</small></h2>
        <div class="bloco">
            <table>
                <tbody>
                @foreach ($doEnv as $nome => $prefixo)
                    <tr><td style="font-weight: 600;">{{ $nome }}</td><td class="cmd">{{ $prefixo }}…</td></tr>
                @endforeach
                </tbody>
            </table>
            <form method="post" action="{{ route('painel.mcp.tokens.importar') }}" style="margin-top: 12px;"
                  onsubmit="return confirm('Trazer estes tokens para o painel? O valor continua o mesmo; quem usa não precisa trocar nada.');">
                @csrf
                <button type="submit" class="primario">Importar para o painel</button>
                <span class="ajuda" style="margin-left: 8px;">Depois, ajuste os grupos de cada um e tire a linha do .env.</span>
            </form>
        </div>
    @endif
</main>
@endsection

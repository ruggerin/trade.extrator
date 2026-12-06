@extends('painel.layout')

@section('titulo', 'MCP')

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.visao'])

<main class="conteudo">
    @if ($tokensDoEnv)
        <div class="faixa aviso" role="status" style="margin-bottom: 12px;">
            {{ $tokensDoEnv === 1 ? '1 token do .env ainda não está' : $tokensDoEnv.' tokens do .env ainda não estão' }} no painel e {{ $tokensDoEnv === 1 ? 'tem' : 'têm' }} acesso a todos os grupos.
            <a href="{{ route('painel.mcp.tokens') }}">Importar em Tokens</a>.
        </div>
    @endif

    <div class="numeros" style="margin-top: 4px;">
        <div class="bloco"><div class="ajuda">Tokens valendo</div><div class="valor">{{ $tokensAtivos }}</div>@if ($tokensDoEnv)<div class="ajuda">+ {{ $tokensDoEnv }} no .env</div>@endif</div>
        <div class="bloco"><div class="ajuda">Chamadas em 7 dias</div><div class="valor">{{ number_format($chamadas7d, 0, ',', '.') }}</div></div>
        <div class="bloco"><div class="ajuda">Com erro em 7 dias</div><div class="valor" @if ($erros7d) style="color: var(--vermelho-700);" @endif>{{ $erros7d }}</div></div>
        <div class="bloco"><div class="ajuda">Tools</div><div class="valor">{{ $toolsTotal - $toolsDesligadas }}</div><div class="ajuda">{{ $toolsDesligadas ? $toolsDesligadas.' desligada(s) de '.$toolsTotal : 'todas ligadas' }}</div></div>
    </div>

    <h2>Chamadas por dia <small>últimos 14 dias</small></h2>
    <div class="cartao">
        @php
            $dias = collect(range(13, 0))->map(fn ($n) => now()->subDays($n)->toDateString());
            $maximo = max(1, ...$dias->map(fn ($d) => (int) ($porDia[$d] ?? 0))->all());
        @endphp
        <table>
            <tbody>
            @foreach ($dias as $d)
                @php $total = (int) ($porDia[$d] ?? 0); @endphp
                <tr>
                    <td class="num" style="width: 90px;">{{ ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][\Carbon\Carbon::parse($d)->dayOfWeek] }} {{ \Carbon\Carbon::parse($d)->format('d/m') }}</td>
                    <td><div class="barra" role="img" aria-label="{{ $total }} chamadas"><span style="width: {{ round($total / $maximo * 100, 1) }}%;"></span></div></td>
                    <td class="num" style="width: 60px; text-align: right;">{{ $total }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <div class="grade">
        <section>
            <h2>Quem mais usa <small>7 dias</small></h2>
            <div class="cartao">
                <table>
                    <tbody>
                    @forelse ($porUsuario as $u)
                        <tr>
                            <td><a href="{{ route('painel.mcp.uso', ['usuario' => $u->usuario]) }}">{{ $u->usuario ?? '—' }}</a></td>
                            <td class="num" style="text-align: right;">{{ $u->total }}</td>
                        </tr>
                    @empty
                        <tr><td class="fraco">Nenhuma chamada nos últimos 7 dias.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        <section>
            <h2>Tools mais usadas <small>7 dias</small></h2>
            <div class="cartao">
                <table>
                    <tbody>
                    @forelse ($porTool as $t)
                        <tr>
                            <td><a class="cmd" style="color: var(--indigo-700);" href="{{ route('painel.mcp.uso', ['tool' => $t->tool]) }}">{{ $t->tool }}</a></td>
                            <td class="num fraco" style="text-align: right;">média {{ number_format((float) $t->media_ms / 1000, 1, ',', '.') }} s</td>
                            <td class="num" style="text-align: right;">{{ $t->total }}</td>
                        </tr>
                    @empty
                        <tr><td class="fraco">Nenhuma chamada nos últimos 7 dias.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <h2>Últimas falhas</h2>
    <div class="cartao">
        <table>
            <tbody>
            @forelse ($falhas as $f)
                <tr>
                    <td class="num">{{ $f->created_at?->format('d/m H:i') }}</td>
                    <td>{{ $f->usuario }}</td>
                    <td class="cmd">{{ $f->tool ?? $f->metodo }}</td>
                    <td class="num fraco" style="text-align: right;">{{ $f->duracao_ms !== null ? number_format($f->duracao_ms / 1000, 1, ',', '.').' s' : '' }}</td>
                </tr>
            @empty
                <tr><td class="fraco">Nenhuma falha registrada.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if (count($falhas))
        <div class="fraco" style="margin-top: 6px;">O detalhe do erro fica no log do Laravel (<span class="cmd">storage/logs</span>), sem usuário e senha do Oracle.</div>
    @endif

    <div class="rodape">Endereço do MCP: <span class="cmd">{{ $endereco }}</span> · fora da rede do cliente, só pelo túnel (docs/133 D9).</div>
</main>
@endsection

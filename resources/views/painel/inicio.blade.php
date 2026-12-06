@extends('painel.layout')

@php use App\Painel\Formato; @endphp

@section('titulo', $problemas ? '('.count($problemas).') Atenção' : 'Tudo em dia')

{{-- Recarrega sozinho: a página fica aberta numa aba enquanto alguém acompanha. --}}
@section('cabecalho')
    <meta http-equiv="refresh" content="60">
@endsection

@section('corpo')
<header class="topo">
    <div class="conteudo">
        <div class="marca">Extrator Horus <span>· painel</span></div>
        <div class="info">
            <span class="item">Perfil <b>{{ $perfil === 'trade' ? 'trade' : 'força de vendas' }}</b></span>
            <span class="item">Horus <b>{{ $horus }}</b></span>
            @if ($perfil !== 'trade')
                <span class="item">Pedidos ao Winthor <b>{{ $gravaPedidos ? 'ligado' : 'desligado' }}</b></span>
            @endif
            <form method="post" action="{{ route('painel.sair') }}" style="margin: 0;">
                @csrf
                <button type="submit">Sair</button>
            </form>
        </div>
    </div>
</header>

<main class="conteudo">
    @if (session('aviso'))
        <div class="faixa aviso" role="status" style="margin-bottom: 12px;">{{ session('aviso') }}</div>
    @endif

    @if ($problemas)
        <div class="faixa alerta" role="alert">
            <b>{{ count($problemas) === 1 ? '1 ponto precisa de atenção' : count($problemas).' pontos precisam de atenção' }}</b>
            <ul>
                @foreach ($problemas as $p)
                    <li>{{ $p }}</li>
                @endforeach
            </ul>
        </div>
    @else
        <div class="faixa tudo-certo" role="status"><b>Tudo em dia.</b> Todas as tarefas rodaram no horário e sem erro.</div>
    @endif

    <h2>Agenda</h2>
    <div class="cartao">
        <table>
            <thead>
            <tr>
                <th>Tarefa</th>
                <th class="some-celular">Frequência</th>
                <th>Última execução</th>
                <th>Próxima</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @forelse ($tarefas as $t)
                @php
                    $ultima = $t['ultima'];
                    $situacao = $t['trava_presa'] ? 'travada' : ($t['atrasada'] ? 'atrasada' : ($ultima['situacao'] ?? 'sem'));
                    $rotulo = match ($situacao) { 'travada' => 'Travada', 'atrasada' => 'Atrasada', default => Formato::situacao($ultima['situacao'] ?? null) };
                    $inicio = Formato::hora($ultima['inicio'] ?? null);
                @endphp
                <tr>
                    <td>
                        <div style="font-weight: 600;">{{ $t['descricao'] }}</div>
                        <div class="cmd">{{ $t['comando'] }}</div>
                    </td>
                    <td class="some-celular">{{ Formato::frequencia($t['expressao']) }}</td>
                    <td>
                        <span class="selo {{ $situacao }}">{{ $rotulo }}</span>
                        @if ($inicio)
                            <div class="num" style="margin-top: 3px;">{{ Formato::quando($inicio) }} <span class="fraco">· {{ Formato::ha($inicio) }} · {{ Formato::duracao($ultima) }}</span></div>
                        @endif
                    </td>
                    <td class="num">{{ Formato::quando($t['proxima']) }}</td>
                    <td style="text-align: right;">
                        @if ($t['travada'])
                            <form method="post" action="{{ route('painel.destravar', $t['chave']) }}" style="margin: 0;"
                                  onsubmit="return confirm({{ Js::from(($t['trava_presa'] ? '' : 'Ainda há uma execução rodando. ').'Soltar a trava de "'.$t['descricao'].'"? A tarefa volta a rodar no próximo horário.') }});">
                                @csrf
                                <button type="submit" class="perigo">Destravar</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="fraco">Nenhuma tarefa agendada para o perfil {{ $perfil }}.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <h2>Últimas execuções <small>mais recentes primeiro, inclusive as rodadas à mão</small></h2>
    <div class="cartao">
        <table>
            <thead>
            <tr>
                <th>Início</th>
                <th>Comando</th>
                <th class="some-celular">Duração</th>
                <th>Situação</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($execucoes as $e)
                <tr>
                    <td class="num">
                        {{ Formato::quando(Formato::hora($e['inicio'])) }}
                        @if ($e['repeticoes'] > 1)
                            <div class="fraco">desde {{ Formato::quando(Formato::hora($e['desde'])) }}</div>
                        @endif
                    </td>
                    <td>
                        <div class="cmd" style="color: var(--n900);">{{ $e['comando'] }}</div>
                        @if ($e['repeticoes'] > 1)
                            <div class="fraco">{{ $e['repeticoes'] }} execuções seguidas, todas OK e sem nada a relatar</div>
                        @endif
                        @if ($e['linhas'])
                            <details>
                                <summary class="fraco">{{ count($e['linhas']) === 1 ? '1 linha de resumo' : count($e['linhas']).' linhas de resumo' }}</summary>
                                <ul>
                                    @foreach ($e['linhas'] as $l)
                                        <li class="{{ $l['nivel'] }}">{{ $l['texto'] }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </td>
                    <td class="num some-celular">{{ $e['repeticoes'] > 1 ? 'última: '.Formato::duracao($e) : Formato::duracao($e) }}</td>
                    <td><span class="selo {{ $e['situacao'] }}">{{ Formato::situacao($e['situacao']) }}</span></td>
                </tr>
            @empty
                <tr><td colspan="4" class="fraco">Nenhuma execução registrada ainda.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="grade">
        <section>
            <h2>Última extração por rota <small>o que já chegou ao Horus</small></h2>
            <div class="cartao">
                <table>
                    <tbody>
                    @forelse ($marcas as $rota => $quando)
                        <tr>
                            <td>{{ $rota }}</td>
                            <td class="num" style="text-align: right;">{{ Formato::quando($quando) }} <span class="fraco">· {{ Formato::ha($quando) }}</span></td>
                        </tr>
                    @empty
                        <tr><td class="fraco">Nenhuma rota incremental extraída ainda.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        <section>
            <h2>Itens recusados pelo Horus <small>últimos 7 dias</small></h2>
            <div class="cartao">
                <table>
                    <tbody>
                    @forelse ($recusados as $dia => $porRota)
                        @foreach ($porRota as $rota => $qtd)
                            <tr>
                                <td class="num">{{ \Carbon\Carbon::parse($dia)->format('d/m') }}</td>
                                <td>{{ $rota }}</td>
                                <td class="num" style="text-align: right;">{{ $qtd }}</td>
                            </tr>
                        @endforeach
                    @empty
                        <tr><td class="fraco">Nenhum item recusado.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if ($recusados)
                <div class="fraco" style="margin-top: 6px;">O motivo de cada item está em <span class="cmd">recusados-AAAA-MM-DD.jsonl</span>, na pasta de estado do extrator.</div>
            @endif
        </section>
    </div>

    <div class="rodape">Atualizado às {{ now()->format('H:i:s') }} · a página recarrega a cada minuto.</div>
</main>
@endsection

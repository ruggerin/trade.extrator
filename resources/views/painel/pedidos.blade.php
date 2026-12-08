@extends('painel.layout')

@section('titulo', count($parados) ? '('.count($parados).') Pedidos na fila' : 'Pedidos na fila')

@section('cabecalho')
    <meta http-equiv="refresh" content="60">
@endsection

@section('corpo')
@include('painel._topo', ['aba' => 'pedidos', 'info' => [
    'Processamento' => $regras->automatico() ? 'automático' : 'manual',
    'Carência' => $regras->carenciaMin.' min',
]])

<main class="conteudo">
    @if (session('aviso'))
        <div class="faixa aviso" role="status" style="margin-bottom: 12px;">{{ session('aviso') }}</div>
    @endif

    @if ($erro)
        <div class="faixa alerta" role="alert"><b>Não foi possível ler a fila.</b> {{ $erro }}</div>
    @elseif ($parados)
        <div class="faixa alerta" role="alert">
            <b>{{ count($parados) === 1 ? '1 pedido do Horus está' : count($parados).' pedidos do Horus estão' }} na fila do Winthor esperando importação.</b>
            @if ($regras->automatico())
                O extrator importa sozinho a cada 5 minutos, depois de {{ $regras->carenciaMin }} min na fila.
            @else
                O processamento está no modo manual: use o botão para importar.
            @endif
        </div>
    @else
        <div class="faixa tudo-certo" role="status"><b>Nenhum pedido parado.</b> Todos os pedidos do Horus já foram importados no Winthor.</div>
    @endif

    <h2>Parados na fila <small>PCPEDCFV com IMPORTADO = 1, só os pedidos do Horus</small></h2>
    <div class="cartao">
        <table>
            <thead>
            <tr>
                <th>Pedido</th>
                <th>Vendedor</th>
                <th>Cliente</th>
                <th class="num">Valor</th>
                <th class="num">Na fila há</th>
                <th>Tentativas</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @forelse ($parados as ['pedido' => $p, 'fila' => $f, 'tentativas' => $t])
                <tr>
                    <td class="num"><b>{{ $p['numero'] }}</b></td>
                    <td>{{ $p['criado_por']['nome'] ?? '—' }} <div class="fraco">RCA {{ $f['codusur'] }}</div></td>
                    <td class="num">{{ $p['loja_codigo_externo'] ?? '—' }}</td>
                    <td class="num">{{ isset($p['valor_total']) ? 'R$ '.number_format((float) $p['valor_total'], 2, ',', '.') : '—' }}</td>
                    <td class="num">{{ $f['idade_min'] !== null ? $f['idade_min'].' min' : '—' }}</td>
                    <td>
                        @if ($t)
                            {{ $t['n'] }}{{ $t['n'] >= $regras->tentativas ? ' (o automático parou)' : '' }}
                            <div class="fraco">{{ $t['erro'] }}</div>
                        @else
                            <span class="fraco">nenhuma</span>
                        @endif
                    </td>
                    <td>
                        @if ($podeProcessar)
                            <form method="post" action="{{ route('painel.pedidos.processar') }}" style="margin: 0;"
                                  onsubmit="return confirm({{ Js::from('Importar o pedido '.$p['numero'].' no Winthor agora? Ele entra como pedido real do RCA '.$f['codusur'].'.') }});">
                                @csrf
                                <input type="hidden" name="numero" value="{{ $p['numero'] }}">
                                <button type="submit">Processar agora</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="fraco">Nada parado.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($podeProcessar && count($parados) > 1)
        <form method="post" action="{{ route('painel.pedidos.processar') }}" style="margin-top: 14px;"
              onsubmit="return confirm({{ Js::from('Importar no Winthor todos os pedidos parados (até '.$regras->lote.')?') }});">
            @csrf
            <button type="submit" class="primario">Processar todos</button>
        </form>
    @elseif (! $podeProcessar && $parados)
        <p class="fraco">Só administradores do painel podem processar pedidos.</p>
    @endif

    <p class="rodape">
        O botão chama a importação do Winthor (a mesma que a rotina 2596 faz) só para os pedidos do Horus,
        sem esperar a carência. O resultado volta ao Horus na hora: importado com o número do pedido, ou erro com a crítica do Winthor.
        Pelo terminal: <span class="cmd">php artisan horus:processar-pedidos [--pedido=N] [--forcar]</span>.
    </p>
</main>
@endsection

@extends('painel.layout')

@section('titulo', 'Uso do MCP')

@section('corpo')
@include('painel._topo', ['aba' => 'mcp.uso'])

<main class="conteudo">
    <form method="get" action="{{ route('painel.mcp.uso') }}" class="bloco" style="margin-top: 14px;">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; align-items: end;">
            <div>
                <label for="usuario" class="rotulo">Quem</label>
                <select id="usuario" name="usuario" class="campo">
                    <option value="">todos</option>
                    @foreach ($usuarios as $u)
                        <option value="{{ $u }}" @selected(($filtros['usuario'] ?? '') === $u)>{{ $u }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="tool" class="rotulo">Tool</label>
                <select id="tool" name="tool" class="campo">
                    <option value="">todas</option>
                    @foreach ($tools as $t)
                        <option value="{{ $t }}" @selected(($filtros['tool'] ?? '') === $t)>{{ $t }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="de" class="rotulo">De</label>
                <input id="de" name="de" type="date" class="campo" value="{{ $filtros['de'] ?? '' }}">
            </div>
            <div>
                <label for="ate" class="rotulo">Até</label>
                <input id="ate" name="ate" type="date" class="campo" value="{{ $filtros['ate'] ?? '' }}">
            </div>
            <label class="marcador" style="padding-bottom: 8px;"><input type="checkbox" name="erros" value="1" @checked(! empty($filtros['erros']))> <span>Só com erro</span></label>
            <div class="linha">
                <button type="submit" class="primario">Filtrar</button>
                <a class="botao" href="{{ route('painel.mcp.uso') }}">Limpar</a>
            </div>
        </div>
    </form>

    <div class="cartao">
        <table>
            <thead>
            <tr>
                <th>Quando</th>
                <th>Quem</th>
                <th>Tool</th>
                <th class="some-celular">Argumentos</th>
                <th style="text-align: right;">Tempo</th>
                <th class="some-celular" style="text-align: right;">Resposta</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @forelse ($logs as $l)
                <tr>
                    <td class="num">{{ $l->created_at?->format('d/m/Y H:i:s') }}</td>
                    <td>{{ $l->usuario }}<div class="fraco some-celular">{{ $l->ip }}</div></td>
                    <td class="cmd" style="color: var(--n900);">{{ $l->tool }}</td>
                    <td class="cmd some-celular" style="max-width: 360px; overflow-wrap: anywhere;">{{ $l->argumentos ? json_encode($l->argumentos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '—' }}</td>
                    <td class="num" style="text-align: right;">{{ $l->duracao_ms !== null ? number_format($l->duracao_ms / 1000, 2, ',', '.').' s' : '—' }}</td>
                    <td class="num some-celular" style="text-align: right;">{{ $l->bytes !== null ? number_format($l->bytes / 1024, 1, ',', '.').' KB' : '—' }}</td>
                    <td>@if ($l->erro)<span class="selo falhou">erro</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="fraco">Nenhuma chamada com esses filtros.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="paginas">
        @if ($logs->previousPageUrl())<a class="botao" href="{{ $logs->previousPageUrl() }}">← Mais recentes</a>@endif
        @if ($logs->nextPageUrl())<a class="botao" href="{{ $logs->nextPageUrl() }}">Mais antigas →</a>@endif
    </div>
    <div class="rodape">Cada linha é uma chamada de tool. O painel grava os argumentos e nunca a resposta. Guardado por {{ config('mcp.logs_dias') }} dias.</div>
</main>
@endsection

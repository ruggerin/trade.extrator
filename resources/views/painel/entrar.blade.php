@extends('painel.layout')

@section('titulo', 'Entrar')

@section('corpo')
<div style="min-height: 100vh; display: grid; place-items: center; padding: 20px;">
    <form method="post" action="{{ route('painel.entrar') }}" class="cartao" style="width: 100%; max-width: 340px; padding: 24px;">
        @csrf
        <div style="font-weight: 650; font-size: 16px;">Extrator Horus</div>
        <div class="fraco" style="margin-bottom: 18px;">Painel de acompanhamento</div>

        @if ($comUsuarios)
            <label for="email" class="rotulo">E-mail</label>
            <input id="email" name="email" type="email" autocomplete="username" value="{{ old('email') }}" autofocus class="campo">
            @if ($comEmergencia)
                <div class="fraco" style="margin-top: 4px;">Vazio para entrar com a <span class="cmd">PAINEL_SENHA</span>.</div>
            @endif
        @endif

        <label for="senha" class="rotulo" style="margin-top: 14px;">{{ $comUsuarios ? 'Senha' : 'Senha do painel' }}</label>
        <input id="senha" name="senha" type="password" autocomplete="current-password" {{ $comUsuarios ? '' : 'autofocus' }} required class="campo">
        @error('senha')
            <div style="color: var(--vermelho-700); font-size: 13px; margin-top: 6px;">{{ $message }}</div>
        @enderror
        @unless ($comUsuarios)
            <div class="fraco" style="margin-top: 6px;">É a <span class="cmd">PAINEL_SENHA</span> do .env do extrator.</div>
        @endunless

        <button type="submit" class="primario" style="width: 100%; margin-top: 18px;">Entrar</button>
    </form>
</div>
@endsection

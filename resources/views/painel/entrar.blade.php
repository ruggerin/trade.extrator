@extends('painel.layout')

@section('titulo', 'Entrar')

@section('corpo')
<div style="min-height: 100vh; display: grid; place-items: center; padding: 20px;">
    <form method="post" action="{{ route('painel.entrar') }}" class="cartao" style="width: 100%; max-width: 340px; padding: 24px;">
        @csrf
        <div style="font-weight: 650; font-size: 16px;">Extrator Horus</div>
        <div class="fraco" style="margin-bottom: 18px;">Painel de acompanhamento</div>

        <label for="senha" style="display: block; font-weight: 600; font-size: 13px; margin-bottom: 4px;">Senha do painel</label>
        <input id="senha" name="senha" type="password" autocomplete="current-password" autofocus required
               style="width: 100%; font: inherit; padding: 8px 10px; border: 1px solid var(--n300); border-radius: 7px;">
        @error('senha')
            <div style="color: var(--vermelho-700); font-size: 13px; margin-top: 6px;">{{ $message }}</div>
        @enderror
        <div class="fraco" style="margin-top: 6px;">É a <span class="cmd">PAINEL_SENHA</span> do .env do extrator.</div>

        <button type="submit" class="primario" style="width: 100%; margin-top: 18px;">Entrar</button>
    </form>
</div>
@endsection

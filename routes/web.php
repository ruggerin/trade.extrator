<?php

use App\Http\Controllers\PainelController;
use App\Http\Middleware\PainelLiberado;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/painel');

// Painel do extrator. Sem PAINEL_SENHA no .env, tudo aqui responde 404.
Route::prefix('painel')->group(function () {
    Route::middleware(PainelLiberado::class.':aberto')->group(function () {
        Route::get('entrar', [PainelController::class, 'entrar'])->name('painel.entrar');
        Route::post('entrar', [PainelController::class, 'autenticar']);
    });

    Route::middleware(PainelLiberado::class)->group(function () {
        Route::get('/', [PainelController::class, 'inicio'])->name('painel');
        Route::post('destravar/{chave}', [PainelController::class, 'destravar'])->name('painel.destravar');
        Route::post('sair', [PainelController::class, 'sair'])->name('painel.sair');
    });
});

<?php

use App\Http\Controllers\Mcp\McpPainelController;
use App\Http\Controllers\Mcp\McpTokensController;
use App\Http\Controllers\PainelController;
use App\Http\Controllers\PedidosPainelController;
use App\Http\Middleware\PainelLiberado;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/painel');

// Painel do extrator. Sem PAINEL_SENHA no .env e sem usuário cadastrado, tudo aqui responde 404.
Route::prefix('painel')->group(function () {
    Route::middleware(PainelLiberado::class.':aberto')->group(function () {
        Route::get('entrar', [PainelController::class, 'entrar'])->name('painel.entrar');
        Route::post('entrar', [PainelController::class, 'autenticar']);
    });

    Route::middleware(PainelLiberado::class)->group(function () {
        Route::get('/', [PainelController::class, 'inicio'])->name('painel');
        Route::post('destravar/{chave}', [PainelController::class, 'destravar'])->name('painel.destravar');
        Route::post('sair', [PainelController::class, 'sair'])->name('painel.sair');

        // Pedidos parados na fila do Winthor (tarefa #529): só com ERP_PEDIDOS_PROCESSAR ligado.
        Route::get('pedidos', [PedidosPainelController::class, 'index'])->name('painel.pedidos');
        Route::post('pedidos/processar', [PedidosPainelController::class, 'processar'])->name('painel.pedidos.processar');
    });

    // Seção MCP (docs/133): só com MCP_HABILITADO e para administrador do painel.
    Route::middleware(PainelLiberado::class.':mcp')->prefix('mcp')->name('painel.mcp')->group(function () {
        Route::get('/', [McpPainelController::class, 'visao'])->name('');
        Route::get('tools', [McpPainelController::class, 'tools'])->name('.tools');
        Route::post('tools/{nome}', [McpPainelController::class, 'alternarTool'])->name('.tools.alternar');
        Route::get('uso', [McpPainelController::class, 'uso'])->name('.uso');
        Route::get('auditoria', [McpPainelController::class, 'auditoria'])->name('.auditoria');

        Route::get('tokens', [McpTokensController::class, 'index'])->name('.tokens');
        Route::get('tokens/novo', [McpTokensController::class, 'create'])->name('.tokens.create');
        Route::post('tokens', [McpTokensController::class, 'store'])->name('.tokens.store');
        Route::post('tokens/importar-env', [McpTokensController::class, 'importarEnv'])->name('.tokens.importar');
        Route::get('tokens/{token}', [McpTokensController::class, 'edit'])->name('.tokens.edit');
        Route::put('tokens/{token}', [McpTokensController::class, 'update'])->name('.tokens.update');
        Route::post('tokens/{token}/rotacionar', [McpTokensController::class, 'rotacionar'])->name('.tokens.rotacionar');
        Route::post('tokens/{token}/revogar', [McpTokensController::class, 'revogar'])->name('.tokens.revogar');
        Route::post('tokens/{token}/reativar', [McpTokensController::class, 'reativar'])->name('.tokens.reativar');
    });
});

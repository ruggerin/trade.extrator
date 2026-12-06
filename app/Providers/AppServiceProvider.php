<?php

namespace App\Providers;

use App\Erp\FonteErp;
use App\Erp\Winthor\WinthorFonte;
use App\Painel\RegistroExecucoes;
use App\Services\Mcp\CatalogoMcp;
use App\Services\Mcp\TokensMcp;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Winthor no primeiro cliente; outro ERP = outra implementação de FonteErp.
        $this->app->bind(FonteErp::class, fn () => WinthorFonte::daConfiguracao());
        // MCP: um catálogo e um cache de tokens por requisição (docs/133).
        $this->app->scoped(CatalogoMcp::class);
        $this->app->scoped(TokensMcp::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Histórico das execuções para o painel (/painel): início, fim e o resumo de cada comando.
        RegistroExecucoes::monitorar();
    }
}

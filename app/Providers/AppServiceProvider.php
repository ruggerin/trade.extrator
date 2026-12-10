<?php

namespace App\Providers;

use App\Erp\ConsultaLojaErp;
use App\Erp\FonteErp;
use App\Erp\Winthor\ConsultaLojaWinthor;
use App\Erp\Winthor\MetasWinthor;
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
        // "Completar pelo ERP" do admin (docs/165): um cliente pelo código, só leitura.
        $this->app->bind(ConsultaLojaErp::class, fn () => ConsultaLojaWinthor::daConfiguracao());
        // Metas do RCA no Winthor (tarefa #492): as tools metas_* gravam por aqui.
        $this->app->bind(MetasWinthor::class, fn () => MetasWinthor::daConfiguracao());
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

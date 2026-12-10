<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Rotina do extrator (docs/119 §4). A `description` é o nome da tarefa no painel (/painel). Ligar no servidor do cliente com o agendador do sistema
 * chamando `php artisan schedule:run` a cada minuto (cron no Linux, Agendador de Tarefas no
 * Windows). `withoutOverlapping`: uma execução longa não encavala com a próxima da mesma tarefa.
 * Tarefas diferentes com a mesma rota (a diária e a completa, ou uma carga feita à mão) ficam na
 * trava por rota do horus:sincronizar (chamado #35): a segunda pula a rota.
 */

// Pedidos faturados, devoluções e entregas: histórico da loja, "pedido a caminho" e faturamento.
Schedule::command('horus:sincronizar --grupo=pedidos')->description('Pedidos faturados e entregas')->everyFifteenMinutes()->withoutOverlapping(60);

// Empresa de trade (EXTRATOR_PERFIL=trade, docs/125 e docs/129): os pedidos acima e a equipe
// comercial com a carteira loja × RCA (a carteira do gestor depende dela) e a rede de clientes,
// só das lojas do Horus.
if (config('extrator.perfil') === 'trade') {
    Schedule::command('horus:sincronizar --grupo=equipe')->description('Equipe, carteira e rede (só o que mudou)')->dailyAt('02:00')->withoutOverlapping(60);

    // Carga completa semanal (EXTRATOR_EQUIPE_COMPLETA_SEMANAL, Praxis #567): reenvia carteira e rede
    // de todas as lojas do Horus. Desligada, sai só esta execução; a diária acima já roda no domingo.
    if (config('extrator.trade_equipe_completa_semanal')) {
        Schedule::command('horus:sincronizar --grupo=equipe --completa')->description('Equipe, carteira e rede (completa)')->weeklyOn(0, '03:00')->withoutOverlapping(120);
    }

    // Catálogo de produtos (EXTRATOR_TRADE_CATALOGO, Praxis #565): como os cadastros do
    // forca_de_vendas, de madrugada só o que mudou e domingo a carga completa. Fora dos horários da
    // equipe para não somar a leitura no Oracle do cliente. A completa desfaz a correção feita à mão
    // no admin: EXTRATOR_CATALOGO_COMPLETA_SEMANAL=false tira só ela, a diária continua.
    if (config('extrator.trade_catalogo')) {
        Schedule::command('horus:sincronizar --grupo=catalogo')->description('Catálogo de produtos (só o que mudou)')->dailyAt('01:00')->withoutOverlapping(120);
        if (config('extrator.trade_catalogo_completa_semanal')) {
            Schedule::command('horus:sincronizar --grupo=catalogo --completa')->description('Catálogo de produtos (completa)')->weeklyOn(0, '05:00')->withoutOverlapping(240);
        }
    }

    // Mix comprado da loja (EXTRATOR_TRADE_MIX, Praxis #566): de madrugada, depois do catálogo (o
    // par com produto que ainda não está no Horus é recusado). Sem carga completa semanal de
    // propósito: ela mandaria de novo todos os pares e devolveria ao mix o produto que alguém tirou
    // à mão no admin. Só o par novo vai.
    if (config('extrator.trade_mix')) {
        Schedule::command('horus:sincronizar --grupo=mix')->description('Mix comprado das lojas (só o par novo)')->dailyAt('04:00')->withoutOverlapping(120);
    }
}

if (config('extrator.perfil') !== 'trade') {
    // Cadastros: de madrugada, só o que mudou; domingo, carga completa.
    Schedule::command('horus:sincronizar --grupo=cadastros')->description('Cadastros (só o que mudou)')->dailyAt('02:00')->withoutOverlapping(180);
    Schedule::command('horus:sincronizar --grupo=cadastros --completa')->description('Cadastros (completa)')->weeklyOn(0, '03:00')->withoutOverlapping(360);

    // Estoque e crédito do cliente: o vendedor vê no pedido.
    Schedule::command('horus:sincronizar --grupo=comercial')->description('Estoque, preço e crédito')->everyThirtyMinutes()->withoutOverlapping(60);

    // Pedido de venda do Horus para o Winthor e a situação de volta. Sem ERP_GRAVAR_PEDIDOS, não faz nada.
    Schedule::command('horus:enviar-pedidos')->description('Pedidos de venda para o Winthor')->everyFiveMinutes()->withoutOverlapping(30);

    // Cliente novo pedido pelo vendedor para o Winthor e o código de volta (docs/143). Sem ERP_GRAVAR_CLIENTES, não faz nada.
    Schedule::command('horus:enviar-clientes')->description('Clientes novos para o Winthor')->everyFiveMinutes()->withoutOverlapping(30);
}

// "Completar pelo ERP" do admin (docs/165): a pessoa espera na tela, por isso todo minuto. Sem ERP_CONSULTAR_LOJAS, não entra na agenda.
if (config('extrator.consulta_lojas.ligado')) {
    Schedule::command('horus:consultar-lojas')->description('Consultas de loja do admin')->everyMinute()->withoutOverlapping(5);
}

if (config('mcp.habilitado')) {
    // Log de uso do MCP: guarda MCP_LOGS_DIAS (docs/133 §3.4).
    Schedule::command('model:prune', ['--model' => [\App\Models\McpLog::class]])->description('Limpa o log de uso do MCP')->dailyAt('04:30');
}

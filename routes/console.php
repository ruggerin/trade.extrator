<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Rotina do extrator (docs/119 §4). Ligar no servidor do cliente com o agendador do sistema
 * chamando `php artisan schedule:run` a cada minuto (cron no Linux, Agendador de Tarefas no
 * Windows). `withoutOverlapping`: uma execução longa não encavala com a próxima.
 */

// Cadastros: de madrugada, só o que mudou; domingo, carga completa.
Schedule::command('horus:sincronizar --grupo=cadastros')->dailyAt('02:00')->withoutOverlapping(180);
Schedule::command('horus:sincronizar --grupo=cadastros --completa')->weeklyOn(0, '03:00')->withoutOverlapping(360);

// Estoque e crédito do cliente: o vendedor vê no pedido.
Schedule::command('horus:sincronizar --grupo=comercial')->everyThirtyMinutes()->withoutOverlapping(60);

// Pedidos faturados e entregas: histórico da loja e "pedido a caminho".
Schedule::command('horus:sincronizar --grupo=pedidos')->everyFifteenMinutes()->withoutOverlapping(60);

<?php

/*
 * Extrator Horus (docs/119 e docs/120 no repositório do Horus): lê o ERP do cliente e manda para a
 * API de integração do Horus. Tudo por variável de ambiente; o token nunca vai no código.
 */
return [
    'horus' => [
        // Ex.: https://trade-teste-api.prossigatec.com.br/api/integracao/v1
        'url' => rtrim((string) env('HORUS_URL', ''), '/'),
        'token' => env('HORUS_TOKEN'),
        'timeout' => (int) env('HORUS_TIMEOUT', 120),
        // Espera entre tentativas depois de 5xx/timeout (segundos). 429 respeita o Retry-After.
        'esperas' => [5, 30, 120],
    ],

    'erp' => [
        // Conexão do config/database.php com o Oracle do Winthor.
        'conexao' => env('ERP_CONEXAO', 'winthor'),
        // Pasta das consultas (uma por rota). Quem implanta ajusta aqui, sem mexer no código.
        'sql' => env('ERP_SQL', resource_path('sql/winthor')),
        // Filial do estoque e região da tabela de preço (Winthor), passadas às consultas.
        'filial' => env('ERP_FILIAL', '1'),
        'regiao' => env('ERP_REGIAO', '1'),
    ],

    // Onde ficam a marca da última extração de cada rota e o log de itens recusados.
    'estado' => env('EXTRATOR_ESTADO', storage_path('app/extrator')),

    /*
     * Rotas, na ordem de uma carga (uma aponta para a outra pelo código). `lote` = itens por
     * chamada (limite da API). `incremental` = a consulta aceita a marca da última extração
     * (`:desde`); sem isso, vai tudo a cada execução.
     */
    'rotas' => [
        'planos-pagamento' => ['lote' => 500, 'incremental' => false],
        'cobrancas' => ['lote' => 500, 'incremental' => false],
        'departamentos' => ['lote' => 500, 'incremental' => false],
        'secoes' => ['lote' => 500, 'incremental' => false],
        'marcas' => ['lote' => 500, 'incremental' => false],
        'supervisores' => ['lote' => 5000, 'incremental' => false],
        'vendedores' => ['lote' => 5000, 'incremental' => false],
        // A loja leva a carteira (vendedores) e o plano/cobrança padrão.
        'lojas' => ['lote' => 500, 'incremental' => false],
        'creditos' => ['lote' => 500, 'incremental' => false],
        'produtos' => ['lote' => 500, 'incremental' => false],
        'embalagens' => ['lote' => 500, 'incremental' => false],
        'estoques' => ['lote' => 500, 'incremental' => false],
        'pedidos' => ['lote' => 100, 'incremental' => true],
        'entregas' => ['lote' => 500, 'incremental' => true],
    ],

    // Grupos para o agendamento (routes/console.php).
    'grupos' => [
        'cadastros' => ['planos-pagamento', 'cobrancas', 'departamentos', 'secoes', 'marcas', 'supervisores', 'vendedores', 'lojas', 'produtos', 'embalagens'],
        'comercial' => ['estoques', 'creditos'],
        'pedidos' => ['pedidos', 'entregas'],
    ],
];

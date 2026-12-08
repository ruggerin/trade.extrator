<?php

/*
 * Servidor MCP do extrator (docs/133 no repositório do Horus): o Claude dos gestores consulta o
 * Winthor por tools só de leitura, com token e tools liberadas no painel. Desligado por padrão
 * (MCP_HABILITADO): sem ele, /mcp responde 404 e a seção some do painel.
 *
 * A base é a configuração do php-mcp/laravel; as chaves do Horus estão no começo.
 */
return [
    'habilitado' => (bool) env('MCP_HABILITADO', false),

    // Tokens do .env para implantar antes do painel: {"NOME": "token"}. Tem acesso a todos os grupos.
    // Um token do painel com o mesmo nome vale no lugar deste.
    'auth_tokens' => json_decode((string) env('MCP_AUTH_TOKENS', '{}'), true) ?: [],

    // Quantos dias o log de uso guarda.
    'logs_dias' => (int) env('MCP_LOGS_DIAS', 180),

    // Regras de cada cliente que as tools usam (docs/133 D7). Vazio = sem filtro.
    'cliente' => [
        // Supervisores que não entram nas listas de equipe (ex.: o código de "sem supervisor").
        'supervisores_fora' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_SUPERVISORES_FORA', ''))), 'strlen')),
        // Filiais que as tools de estoque somam quando o codfilial não vem (ex.: só as de venda). Vazio = todas.
        'estoque_filiais' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_ESTOQUE_FILIAIS', ''))), 'strlen')),
        // Região de preço (PCTABPR.NUMREGIAO) do valor a preço de venda no estoque. Padrão: a mesma da carga (ERP_REGIAO).
        'regiao_preco' => env('MCP_REGIAO_PRECO', env('ERP_REGIAO', '1')),
        // Grupos de conta (PCCONTA.GRUPOCONTA) fora do contas a pagar e do fluxo de caixa: os de controle
        // (ex.: 103,995,996,997). Vazio = nenhum.
        'pagar_grupos_fora' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_PAGAR_GRUPOS_FORA', ''))), 'strlen')),
    ],

    // Metas do RCA no Winthor (tarefa #492): as tools metas_lancar/metas_ratear GRAVAM na PCMETA e na
    // PCMETARCA. Desligado = só a prévia. Ligar só com a autorização da empresa (exceção à regra 1 do
    // CLAUDE.md) e um token do painel com o grupo "metas".
    'metas' => [
        'gravar' => (bool) env('MCP_METAS_GRAVAR', false),
        // PCMETA.CODIGO das metas M (na Boa Mesa, 61: o mesmo das metas que já estavam lá).
        'codigo' => env('MCP_METAS_CODIGO', '61'),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Server Information
    |--------------------------------------------------------------------------
    |
    | This section defines basic information about your MCP server instance,
    | including its name, version, and any initialization instructions that
    | should be provided to clients during the initial handshake.
    |
    */
    'server' => [
        'name' => env('MCP_SERVER_NAME', 'Horus Extrator'),
        'version' => env('MCP_SERVER_VERSION', '1.0.0'),
        'instructions' => env('MCP_SERVER_INSTRUCTIONS', 'Servidor MCP do extrator Horus: consulta, só para leitura, o ERP Winthor da empresa '
            .'(clientes, vendas, financeiro, estoque). Para períodos relativos ("mês passado", "esta semana"), chame '
            .'calcular_periodo antes das outras tools. As únicas que gravam são metas_lancar e metas_ratear (grupo Metas): '
            .'mostre sempre a prévia à pessoa e só confirme com o ok explícito dela.'),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Discovery Configuration
    |--------------------------------------------------------------------------
    |
    | These options control how the MCP server discovers and registers tools,
    | resources and prompts in your application. You can configure which
    | directories to scan, what to exclude, and how discovery behaves.
    |
    */
    'discovery' => [
        'base_path' => base_path(),
        'directories' => array_filter(explode(',', env('MCP_DISCOVERY_DIRECTORIES', 'app/Mcp'))),
        'exclude_dirs' => [
            'vendor',
            'tests',
            'storage',
            'public',
            'resources',
            'bootstrap',
            'config',
            'database',
            'routes',
            'node_modules',
            '.git',
        ],
        'definitions_file' => base_path('routes/mcp.php'),
        'auto_discover' => (bool) env('MCP_AUTO_DISCOVER', true),
        'save_to_cache' => (bool) env('MCP_DISCOVERY_SAVE_TO_CACHE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Cache Configuration
    |--------------------------------------------------------------------------
    |
    | Configure how the MCP server caches discovered elements using Laravel's cache system.
    | You can specify which store to use and how long items should be cached.
    |
    */
    'cache' => [
        'store' => env('MCP_CACHE_STORE', config('cache.default')),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Transport Configuration
    |--------------------------------------------------------------------------
    |
    | Configure the available transports for MCP communication.
    |
    | Supported Transports:
    | - `stdio`: for CLI clients.
    | - `http_dedicated`: for a standalone server running on a process.
    | - `http_integrated`: for serving through Laravel's routing system.
    |
    | The 'legacy' option is used to enable the deprecated HTTP+SSE transport.
    | It is not recommended to use this option.
    */
    'transports' => [
        'stdio' => [
            'enabled' => false,
        ],

        'http_dedicated' => [
            'enabled' => false,
            'legacy' => (bool) env('MCP_HTTP_DEDICATED_LEGACY', false),
            'host' => env('MCP_HTTP_DEDICATED_HOST', '127.0.0.1'),
            'port' => (int) env('MCP_HTTP_DEDICATED_PORT', 8090),
            'path_prefix' => env('MCP_HTTP_DEDICATED_PATH_PREFIX', 'mcp'),
            'stateless' => (bool) env('MCP_HTTP_DEDICATED_STATELESS', false),
            'ssl_context_options' => [],
            'enable_json_response' => (bool) env('MCP_HTTP_DEDICATED_JSON_RESPONSE', true),
            'event_store' => null, // FQCN or null
        ],

        'http_integrated' => [
            'enabled' => (bool) env('MCP_HABILITADO', false),
            'legacy' => (bool) env('MCP_HTTP_INTEGRATED_LEGACY', false),
            'route_prefix' => env('MCP_HTTP_INTEGRATED_ROUTE_PREFIX', 'mcp'),
            'stateless' => (bool) env('MCP_HTTP_INTEGRATED_STATELESS', false),
            'middleware' => ['api', \App\Http\Middleware\McpTokenAuth::class],
            'domain' => env('MCP_HTTP_INTEGRATED_DOMAIN'),
            'sse_poll_interval' => (int) env('MCP_HTTP_INTEGRATED_SSE_POLL_SECONDS', 1),
            'cors_origin' => env('MCP_HTTP_INTEGRATED_CORS_ORIGIN', '*'),
            'enable_json_response' => (bool) env('MCP_HTTP_INTEGRATED_JSON_RESPONSE', true),
            'event_store' => null, // FQCN or null
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Session Management Configuration
    |--------------------------------------------------------------------------
    |
    | Configure how the MCP server manages client sessions. Sessions store
    | client state, message queues, and subscriptions. Supports Laravel's
    | native session drivers for seamless integration.
    |
    */
    'session' => [
        'driver' => env('MCP_SESSION_DRIVER', 'cache'), // 'file', 'cache', 'database', 'redis', 'memcached', 'dynamodb', 'array'
        'ttl' => (int) env('MCP_SESSION_TTL', 3600),

        // For cache-based drivers (redis, memcached, etc.)
        'store' => env('MCP_SESSION_CACHE_STORE', config('cache.default')),

        // For file driver
        'path' => env('MCP_SESSION_FILE_PATH', storage_path('framework/mcp_sessions')),

        // For database driver
        'connection' => env('MCP_SESSION_DB_CONNECTION', config('database.default')),
        'table' => env('MCP_SESSION_DB_TABLE', 'mcp_sessions'),

        // Session garbage collection probability. 2% chance that garbage collection will run on any given session operation.
        'lottery' => [2, 100],
    ],

    /*
    |--------------------------------------------------------------------------
    | Pagination Limit
    |--------------------------------------------------------------------------
    |
    | This value determines the maximum number of items that will be returned
    | by list methods in the MCP server.
    |
    */
    'pagination_limit' => env('MCP_PAGINATION_LIMIT', 50),

    /*
    |--------------------------------------------------------------------------
    | MCP Capabilities Configuration
    |--------------------------------------------------------------------------
    |
    | Define which MCP features are enabled in your server instance. This includes
    | support for tools, resources, prompts, and their related functionality like
    | subscriptions and change notifications.
    |
    | The following capabilities are supported:
    | - tools - Whether the server offers tools.
    | - toolsListChanged - Whether the server supports sending a notification when the list of tools changes.
    | - resources - Whether the server offers resources.
    | - resourcesSubscribe - Whether the server supports resource subscriptions.
    | - resourcesListChanged - Whether the server supports sending a notification when the list of resources changes.
    | - prompts - Whether the server offers prompts.
    | - promptsListChanged - Whether the server supports sending a notification when the list of prompts changes.
    | - logging - Whether the server supports sending log messages to the client.
    | - completions - Whether the server supports argument autocompletion suggestions.
    | - experimental - Experimental, non-standard capabilities that the server supports.
    |
    */
    'capabilities' => [
        'tools' => (bool) env('MCP_CAP_TOOLS_ENABLED', true),
        'toolsListChanged' => (bool) env('MCP_CAP_TOOLS_LIST_CHANGED', true),

        'resources' => (bool) env('MCP_CAP_RESOURCES_ENABLED', true),
        'resourcesSubscribe' => (bool) env('MCP_CAP_RESOURCES_SUBSCRIBE', true),
        'resourcesListChanged' => (bool) env('MCP_CAP_RESOURCES_LIST_CHANGED', true),

        'prompts' => (bool) env('MCP_CAP_PROMPTS_ENABLED', true),
        'promptsListChanged' => (bool) env('MCP_CAP_PROMPTS_LIST_CHANGED', true),

        'logging' => (bool) env('MCP_CAP_LOGGING_ENABLED', true),

        'completions' => (bool) env('MCP_CAP_COMPLETIONS_ENABLED', true),

        'experimental' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging Configuration
    |--------------------------------------------------------------------------
    |
    | Configure how the MCP server handles logging. You can specify which Laravel
    | log channel to use and set the default log level.
    |
    */
    'logging' => [
        'channel' => env('MCP_LOG_CHANNEL', config('logging.default')),
        'level' => env('MCP_LOG_LEVEL', 'info'),
    ],
];

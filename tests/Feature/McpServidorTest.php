<?php

namespace Tests\Feature;

use App\Models\McpLog;
use App\Models\McpToolConfig;
use App\Services\Mcp\ConsultaWinthor;
use App\Services\Mcp\TokensMcp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Servidor MCP (docs/133): handshake em /mcp, token do painel e do .env, grupos, tools/list
 * filtrado, tools/call recusada com o motivo, log de uso e as primeiras tools.
 */
class McpServidorTest extends TestCase
{
    use RefreshDatabase;

    private ?string $sessao = null;

    private int $id = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(ConsultaWinthor::class, new class extends ConsultaWinthor
        {
            public array $chamadas = [];

            public function linhas(string $consulta, array $parametros = []): array
            {
                $this->chamadas[] = [$consulta, $parametros];

                return match ($consulta) {
                    'vendedores_listar' => [
                        ['codusur' => 374, 'nome' => 'DIEMY ', 'codsupervisor' => 2, 'supervisor' => 'CARLOS'],
                        ['codusur' => 900, 'nome' => 'SEM EQUIPE', 'codsupervisor' => 8, 'supervisor' => 'GERAL'],
                    ],
                    'supervisores_listar' => [['codsupervisor' => 2, 'nome' => 'CARLOS'], ['codsupervisor' => 8, 'nome' => 'GERAL']],
                    default => [],
                };
            }
        });
    }

    private function rpc(string $token, string $metodo, array $params = []): TestResponse
    {
        $this->flushHeaders();  // o withHeaders guarda os cabeçalhos entre requisições
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'];
        if ($this->sessao) {
            $headers['Mcp-Session-Id'] = $this->sessao;
        }

        return $this->withHeaders($headers)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => $metodo, 'params' => (object) $params]);
    }

    private function conectar(string $token): void
    {
        $this->sessao = null;
        $r = $this->rpc($token, 'initialize', [
            'protocolVersion' => '2025-03-26', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'teste', 'version' => '1'],
        ]);
        $r->assertOk();
        $this->sessao = $r->headers->get('Mcp-Session-Id');
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Mcp-Session-Id' => (string) $this->sessao, 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    }

    /** @return list<string> */
    private function nomesDasTools(string $token): array
    {
        return array_column($this->rpc($token, 'tools/list')->assertOk()->json('result.tools'), 'name');
    }

    private function tokenDoPainel(array $grupos, ?array $tools = null, array $extra = []): string
    {
        [, $valor] = app(TokensMcp::class)->criar(['nome' => 'GESTOR'.uniqid(), 'grupos' => $grupos, 'tools' => $tools] + $extra);

        return $valor;
    }

    public function test_sem_token_ou_token_invalido_401(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->rpc('hx_errado', 'tools/list')->assertUnauthorized();
    }

    public function test_desligado_responde_404(): void
    {
        config(['mcp.habilitado' => false]);
        $this->rpc($this->tokenDoPainel(['vendas']), 'tools/list')->assertNotFound();
    }

    public function test_token_do_painel_ve_so_os_grupos_dele_e_o_comum(): void
    {
        $semTools = $this->tokenDoPainel(['diretoria']);  // grupo ainda sem tools (F5)
        $this->conectar($semTools);
        $this->assertSame(['calcular_periodo'], $this->nomesDasTools($semTools));

        $financeiro = $this->tokenDoPainel(['financeiro']);
        $this->conectar($financeiro);
        $nomes = $this->nomesDasTools($financeiro);
        $this->assertContains('titulos_buscar', $nomes);
        $this->assertNotContains('vendedores_listar', $nomes);
        $this->assertNotContains('estoque_produto', $nomes);

        $comVendas = $this->tokenDoPainel(['vendas']);
        $this->conectar($comVendas);
        $nomes = $this->nomesDasTools($comVendas);
        $this->assertContains('calcular_periodo', $nomes);
        $this->assertContains('vendedores_listar', $nomes);
        $this->assertContains('faturamento', $nomes);
        $this->assertNotContains('cliente_buscar', $nomes);  // grupo Clientes
    }

    public function test_tool_fora_do_grupo_volta_erro_com_o_motivo_e_nao_consulta_o_erp(): void
    {
        $token = $this->tokenDoPainel(['financeiro']);
        $this->conectar($token);

        $this->rpc($token, 'tools/call', ['name' => 'vendedores_listar', 'arguments' => (object) []])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', fn ($t) => str_contains($t, 'grupo Vendas'));
        $this->assertSame([], app(ConsultaWinthor::class)->chamadas);
    }

    public function test_lista_de_tools_do_token_e_tool_desligada_para_todos(): void
    {
        $token = $this->tokenDoPainel(['vendas'], ['vendedores_listar']);
        $this->conectar($token);
        $this->assertEqualsCanonicalizing(['calcular_periodo', 'vendedores_listar'], $this->nomesDasTools($token));

        McpToolConfig::create(['nome' => 'vendedores_listar', 'ativo' => false]);
        $this->assertSame(['calcular_periodo'], $this->nomesDasTools($token));
        $this->rpc($token, 'tools/call', ['name' => 'vendedores_listar', 'arguments' => (object) []])
            ->assertJsonPath('result.content.0.text', fn ($t) => str_contains($t, 'desligada'));
    }

    public function test_revogado_expirado_e_rotacionado_perdem_o_acesso(): void
    {
        $tokens = app(TokensMcp::class);
        [$revogado, $v1] = $tokens->criar(['nome' => 'A', 'grupos' => ['vendas']]);
        $revogado->update(['ativo' => false]);
        $this->rpc($v1, 'tools/list')->assertUnauthorized();

        [, $v2] = $tokens->criar(['nome' => 'B', 'grupos' => ['vendas'], 'expira_em' => now()->subMinute()]);
        $this->rpc($v2, 'tools/list')->assertUnauthorized();

        [$rodado, $v3] = $tokens->criar(['nome' => 'C', 'grupos' => ['vendas']]);
        $novo = $tokens->rotacionar($rodado);
        $this->rpc($v3, 'tools/list')->assertUnauthorized();
        $this->conectar($novo);
        $this->assertContains('vendedores_listar', $this->nomesDasTools($novo));

        $this->assertNotSame($novo, $rodado->fresh()->token_hash);  // o valor não é guardado
        $this->assertSame(hash('sha256', $novo), $rodado->fresh()->token_hash);
    }

    public function test_token_do_env_vale_ate_ir_para_o_painel(): void
    {
        config(['mcp.auth_tokens' => ['DIRETORIA' => 'segredo-env']]);
        $this->conectar('segredo-env');
        $this->assertContains('vendedores_listar', $this->nomesDasTools('segredo-env'));

        app(TokensMcp::class)->criar(['nome' => 'diretoria', 'grupos' => ['financeiro']]);
        $this->sessao = null;
        $this->rpc('segredo-env', 'tools/list')->assertUnauthorized();
    }

    public function test_vendedores_listar_tira_os_supervisores_fora_e_registra_o_uso(): void
    {
        config(['mcp.cliente.supervisores_fora' => ['8']]);
        $token = $this->tokenDoPainel(['vendas']);
        $this->conectar($token);

        $r = $this->rpc($token, 'tools/call', ['name' => 'vendedores_listar', 'arguments' => ['termo' => 'die']])->assertOk();
        $dados = json_decode($r->json('result.content.0.text'), true);

        $this->assertSame(1, $dados['total']);
        $this->assertSame(['codusur' => 374, 'nome' => 'DIEMY', 'codsupervisor' => 2, 'supervisor' => 'CARLOS'], $dados['vendedores'][0]);
        $this->assertSame(['vendedores_listar', ['termo' => '%DIE%', 'codigo' => null, 'codsupervisor' => null]], app(ConsultaWinthor::class)->chamadas[0]);

        $log = McpLog::where('tool', 'vendedores_listar')->sole();
        $this->assertSame(['termo' => 'die'], $log->argumentos);
        $this->assertFalse($log->erro);
    }

    public function test_calcular_periodo(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-05 10:00:00');
        $token = $this->tokenDoPainel([]);
        $this->conectar($token);

        $r = $this->rpc($token, 'tools/call', ['name' => 'calcular_periodo', 'arguments' => ['periodo' => 'mes_passado']]);
        $dados = json_decode($r->json('result.content.0.text'), true);

        $this->assertSame(['periodo' => 'mes_passado', 'data_inicio' => '2026-11-01', 'data_fim' => '2026-11-30', 'hoje' => '2026-12-05'], $dados);
    }
}

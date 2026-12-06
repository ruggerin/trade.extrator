<?php

namespace Tests\Feature;

use App\Models\McpAdminLog;
use App\Models\McpLog;
use App\Models\McpToken;
use App\Models\McpToolConfig;
use App\Models\User;
use App\Services\Mcp\AcessoMcp;
use App\Services\Mcp\TokensMcp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seção MCP do painel (docs/133 F2): usuários do painel, tokens (valor uma vez, revogar, rotacionar,
 * importar do .env), tools ligadas e desligadas, uso e auditoria.
 */
class PainelMcpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['extrator.painel.senha' => null, 'mcp.habilitado' => true, 'mcp.auth_tokens' => []]);
    }

    private function usuario(bool $admin = true, string $email = 'gestor@cliente.com.br'): User
    {
        $u = new User(['name' => 'Gestor', 'email' => $email, 'password' => 'senha-forte-123']);
        $u->admin = $admin;
        $u->save();

        return $u;
    }

    private function comoAdmin(): static
    {
        return $this->actingAs($this->usuario());
    }

    private function acesso(string $valor): ?array
    {
        return app(AcessoMcp::class)->identificar($valor);
    }

    private function criarToken(array $campos = []): string
    {
        $r = $this->post('/painel/mcp/tokens', $campos + ['nome' => 'joao', 'grupos' => ['vendas'], 'modo_tools' => 'todas'])->assertOk();
        preg_match('/<code id="valor">(hx_[A-Za-z0-9]{40})<\/code>/', $r->getContent(), $m);
        $this->assertNotEmpty($m, 'o valor do token aparece na resposta da criação');

        return $m[1];
    }

    public function test_comando_cria_usuario_e_o_login_e_por_email(): void
    {
        $this->artisan('painel:usuario', ['email' => 'Ana@Cliente.com.br', '--admin' => true])
            ->expectsQuestion('Senha (mínimo 10 caracteres)', 'senha-da-ana-1')
            ->expectsQuestion('Repita a senha', 'senha-da-ana-1')
            ->assertSuccessful();

        $ana = User::where('email', 'ana@cliente.com.br')->sole();
        $this->assertTrue($ana->admin);
        $this->assertNotSame('senha-da-ana-1', $ana->password);

        // Sem PAINEL_SENHA, mas com usuário: o painel existe e pede e-mail.
        $this->get('/painel/entrar')->assertOk()->assertSee('E-mail');
        $this->from('/painel/entrar')->post('/painel/entrar', ['email' => 'ana@cliente.com.br', 'senha' => 'errada-errada'])
            ->assertRedirect('/painel/entrar')->assertSessionHasErrors('senha');
        $this->post('/painel/entrar', ['email' => 'ANA@cliente.com.br', 'senha' => 'senha-da-ana-1'])->assertRedirect('/painel');
        $this->get('/painel/mcp')->assertOk()->assertSee('Chamadas em 7 dias');
    }

    public function test_comando_recusa_senha_curta_e_tira_o_admin(): void
    {
        $this->artisan('painel:usuario', ['email' => 'b@c.com'])
            ->expectsQuestion('Senha (mínimo 10 caracteres)', 'curta')
            ->assertFailed();
        $this->assertSame(0, User::count());

        $this->usuario(true, 'b@c.com');
        $this->artisan('painel:usuario', ['email' => 'b@c.com', '--sem-admin' => true])->assertSuccessful();
        $this->assertFalse(User::sole()->admin);

        $this->artisan('painel:usuario', ['email' => 'b@c.com', '--remover' => true])->assertSuccessful();
        $this->assertSame(0, User::count());
    }

    public function test_cinco_tentativas_por_email_e_ip(): void
    {
        $this->usuario();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/painel/entrar', ['email' => 'gestor@cliente.com.br', 'senha' => 'chute-'.$i]);
        }
        $this->from('/painel/entrar')->post('/painel/entrar', ['email' => 'gestor@cliente.com.br', 'senha' => 'senha-forte-123'])
            ->assertSessionHasErrors('senha');
        $this->assertStringStartsWith('Muitas tentativas', session('errors')->first('senha'));
        $this->assertFalse(auth()->check());

        // Outro e-mail no mesmo IP não fica bloqueado.
        $this->usuario(true, 'outro@cliente.com.br');
        $this->post('/painel/entrar', ['email' => 'outro@cliente.com.br', 'senha' => 'senha-forte-123'])->assertRedirect('/painel');
    }

    public function test_sem_senha_e_sem_usuario_o_painel_nao_existe(): void
    {
        $this->get('/painel/entrar')->assertNotFound();
        $this->get('/painel/mcp')->assertNotFound();
    }

    public function test_quem_nao_e_admin_nao_ve_a_secao_mcp(): void
    {
        $this->actingAs($this->usuario(false));
        $this->get('/painel/mcp')->assertForbidden();
        $this->post('/painel/mcp/tokens', ['nome' => 'x', 'modo_tools' => 'todas'])->assertForbidden();
        $this->assertSame(0, McpToken::count());
    }

    public function test_mcp_desligado_esconde_a_secao(): void
    {
        config(['mcp.habilitado' => false]);
        $this->comoAdmin()->get('/painel/mcp/tokens')->assertNotFound();
    }

    public function test_senha_de_emergencia_vale_como_admin_e_aparece_na_auditoria(): void
    {
        config(['extrator.painel.senha' => 'emergencia-123']);
        $this->post('/painel/entrar', ['senha' => 'emergencia-123'])->assertRedirect('/painel');
        $this->criarToken();

        $this->assertSame('PAINEL_SENHA', McpAdminLog::sole()->usuario);
        $this->assertSame('PAINEL_SENHA', McpToken::sole()->criado_por);
    }

    public function test_criar_token_mostra_o_valor_uma_vez_e_ele_da_acesso(): void
    {
        $this->comoAdmin();
        $valor = $this->criarToken(['observacao' => 'vendedor da capital', 'expira_em' => now()->addMonth()->toDateString()]);

        $token = McpToken::sole();
        $this->assertSame('JOAO', $token->nome);
        $this->assertSame(['vendas'], $token->grupos);
        $this->assertNull($token->tools);
        $this->assertSame(hash('sha256', $valor), $token->token_hash);
        $this->assertSame('gestor@cliente.com.br', $token->criado_por);
        $this->assertTrue($token->expira_em->isSameDay(now()->addMonth()));

        $this->assertSame('JOAO', $this->acesso($valor)['usuario']);
        $this->get('/painel/mcp/tokens')->assertOk()->assertSee('JOAO')->assertDontSee($valor);
        $this->get("/painel/mcp/tokens/{$token->id}")->assertOk()->assertDontSee($valor);

        $log = McpAdminLog::sole();
        $this->assertSame(['token.criado', 'JOAO', 'gestor@cliente.com.br'], [$log->acao, $log->alvo, $log->usuario]);
    }

    public function test_tool_marcada_precisa_ser_de_grupo_marcado(): void
    {
        $this->comoAdmin()->from('/painel/mcp/tokens/novo')
            ->post('/painel/mcp/tokens', ['nome' => 'ana', 'grupos' => ['financeiro'], 'modo_tools' => 'selecionadas', 'tools' => ['vendedores_listar']])
            ->assertRedirect('/painel/mcp/tokens/novo')->assertSessionHasErrors('tools');

        $this->post('/painel/mcp/tokens', ['nome' => 'ana', 'grupos' => ['vendas'], 'modo_tools' => 'selecionadas', 'tools' => []])
            ->assertSessionHasErrors('tools');
        $this->assertSame(0, McpToken::count());

        $this->criarToken(['nome' => 'ana', 'grupos' => ['vendas'], 'modo_tools' => 'selecionadas', 'tools' => ['vendedores_listar']]);
        $this->assertSame(['vendedores_listar'], McpToken::sole()->tools);
    }

    public function test_nome_repetido_e_recusado(): void
    {
        $this->comoAdmin();
        $this->criarToken();
        $this->post('/painel/mcp/tokens', ['nome' => 'João', 'grupos' => [], 'modo_tools' => 'todas'])->assertSessionHasErrors('nome');
        $this->post('/painel/mcp/tokens', ['nome' => ' joao ', 'grupos' => [], 'modo_tools' => 'todas'])->assertSessionHasErrors(['nome' => 'Já existe um token com esse nome.']);
    }

    public function test_editar_revogar_reativar_e_rotacionar(): void
    {
        $this->comoAdmin();
        $valor = $this->criarToken();
        $token = McpToken::sole();

        $this->put("/painel/mcp/tokens/{$token->id}", ['nome' => 'JOAO', 'grupos' => ['vendas', 'financeiro'], 'modo_tools' => 'todas'])
            ->assertRedirect("/painel/mcp/tokens/{$token->id}");
        $this->assertSame(['vendas', 'financeiro'], $token->fresh()->grupos);
        $this->assertSame(['vendas'], McpAdminLog::where('acao', 'token.alterado')->sole()->dados['antes']['grupos']);

        $this->post("/painel/mcp/tokens/{$token->id}/revogar")->assertRedirect();
        $this->assertNull($this->acesso($valor));
        $this->assertNotNull($token->fresh()->revogado_em);

        $this->post("/painel/mcp/tokens/{$token->id}/reativar")->assertRedirect();
        $this->assertNotNull($this->acesso($valor));

        $r = $this->post("/painel/mcp/tokens/{$token->id}/rotacionar")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        preg_match('/<code id="valor">(hx_[A-Za-z0-9]{40})<\/code>/', $r->getContent(), $m);
        $this->assertNull($this->acesso($valor));
        $this->assertSame('JOAO', $this->acesso($m[1])['usuario']);

        $this->assertSame(
            ['token.criado', 'token.alterado', 'token.revogado', 'token.reativado', 'token.rotacionado'],
            McpAdminLog::orderBy('id')->pluck('acao')->all(),
        );
    }

    public function test_importar_do_env_mantem_o_valor(): void
    {
        config(['mcp.auth_tokens' => ['DIRETORIA' => 'valor-antigo-do-env', 'VAZIO' => '']]);
        $this->comoAdmin()->get('/painel/mcp/tokens')->assertOk()->assertSee('Importar para o painel')->assertDontSee('valor-antigo-do-env');

        $this->post('/painel/mcp/tokens/importar-env')->assertRedirect();

        $token = McpToken::sole();
        $this->assertSame('DIRETORIA', $token->nome);
        $this->assertSame(hash('sha256', 'valor-antigo-do-env'), $token->token_hash);
        $this->assertNotNull($this->acesso('valor-antigo-do-env')['token']);  // agora quem responde é o painel
        $this->assertSame(['nomes' => ['DIRETORIA']], McpAdminLog::sole()->dados);

        $this->post('/painel/mcp/tokens/importar-env');
        $this->assertSame(1, McpToken::count());
    }

    public function test_desligar_e_ligar_tool_para_todos(): void
    {
        $this->comoAdmin()->get('/painel/mcp/tools')->assertOk()->assertSee('vendedores_listar')->assertSee('Vendas');

        $this->post('/painel/mcp/tools/vendedores_listar', ['ativo' => 0, 'observacao' => 'SQL em revisão'])->assertRedirect();
        $this->assertFalse(McpToolConfig::find('vendedores_listar')->ativo);
        $this->assertContains('vendedores_listar', app(TokensMcp::class)->toolsDesligadas());
        $this->get('/painel/mcp/tools')->assertSee('SQL em revisão');

        $this->post('/painel/mcp/tools/vendedores_listar', ['ativo' => 1])->assertRedirect();
        $this->assertSame([], app(TokensMcp::class)->toolsDesligadas());
        $this->assertSame(['tool.desligada', 'tool.ligada'], McpAdminLog::orderBy('id')->pluck('acao')->all());

        $this->post('/painel/mcp/tools/nao_existe', ['ativo' => 0])->assertNotFound();
    }

    public function test_visao_uso_com_filtros_e_auditoria(): void
    {
        McpLog::create(['usuario' => 'JOAO', 'tool' => 'vendedores_listar', 'argumentos' => ['termo' => 'die'], 'duracao_ms' => 1200, 'bytes' => 2048, 'erro' => false]);
        McpLog::create(['usuario' => 'ANA', 'tool' => 'supervisores_listar', 'duracao_ms' => 300, 'erro' => true]);
        McpAdminLog::create(['usuario' => 'gestor@cliente.com.br', 'acao' => 'token.revogado', 'alvo' => 'PEDRO']);

        $this->comoAdmin()->get('/painel/mcp')->assertOk()->assertSee('JOAO')->assertSee('supervisores_listar');

        $this->get('/painel/mcp/uso?usuario=JOAO')->assertOk()->assertSee('{"termo":"die"}')->assertDontSee('<td class="cmd" style="color: var(--n900);">supervisores_listar</td>', false);
        $this->get('/painel/mcp/uso?erros=1')->assertOk()->assertSee('<td class="cmd" style="color: var(--n900);">supervisores_listar</td>', false)->assertDontSee('{"termo":"die"}');
        $this->get('/painel/mcp/uso?de=2000-13-01')->assertSessionHasErrors('de');

        $this->get('/painel/mcp/auditoria')->assertOk()->assertSee('Revogou o token')->assertSee('PEDRO');
    }
}

<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpAdminLog;
use App\Models\McpLog;
use App\Models\McpToken;
use App\Painel\AcessoPainel;
use App\Services\Mcp\CatalogoMcp;
use App\Services\Mcp\GruposMcp;
use App\Services\Mcp\TokensMcp;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Illuminate\View\View;

/**
 * Tokens do MCP no painel (docs/133 F2.2). O valor do token aparece uma vez, na resposta da criação ou
 * da rotação (sem passar pela sessão); só o sha256 fica guardado. Toda ação vai para a auditoria.
 */
class McpTokensController extends Controller
{
    public function __construct(
        private readonly TokensMcp $tokens,
        private readonly CatalogoMcp $catalogo,
    ) {}

    public function index(): View
    {
        return view('painel.mcp.tokens.index', [
            'tokens' => McpToken::orderByDesc('ativo')->orderBy('nome')->get(),
            'uso7d' => McpLog::where('created_at', '>=', now()->subDays(7))->whereNotNull('tool')
                ->selectRaw('usuario, COUNT(*) as total')->groupBy('usuario')->pluck('total', 'usuario'),
            'doEnv' => $this->doEnvNaoImportados(),
        ]);
    }

    public function create(): View
    {
        return view('painel.mcp.tokens.form', ['token' => new McpToken(['grupos' => [], 'ativo' => true])] + $this->dadosDoForm());
    }

    public function store(Request $request): Response
    {
        [$token, $valor] = $this->tokens->criar($this->validar($request) + ['ativo' => true, 'criado_por' => AcessoPainel::quem()]);
        McpAdminLog::registrar('token.criado', $token->nome, $this->resumo($token));

        return $this->mostrarValor($token, $valor, 'criado');
    }

    public function edit(McpToken $token): View
    {
        $uso = McpLog::where('usuario', $token->nome)->where('created_at', '>=', now()->subDays(30))->whereNotNull('tool')
            ->selectRaw('tool, COUNT(*) as total, SUM(CASE WHEN erro THEN 1 ELSE 0 END) as erros, MAX(created_at) as ultimo')
            ->groupBy('tool')->orderByDesc('total')->get();

        return view('painel.mcp.tokens.form', ['token' => $token, 'uso' => $uso] + $this->dadosDoForm());
    }

    public function update(Request $request, McpToken $token): RedirectResponse
    {
        $antes = $this->resumo($token);
        $token->update($this->validar($request, $token));
        McpAdminLog::registrar('token.alterado', $token->nome, ['antes' => $antes, 'depois' => $this->resumo($token)]);

        return redirect()->route('painel.mcp.tokens.edit', $token)->with('aviso', 'Token salvo. Vale a partir da próxima chamada.');
    }

    public function rotacionar(McpToken $token): Response
    {
        $valor = $this->tokens->rotacionar($token);
        McpAdminLog::registrar('token.rotacionado', $token->nome);

        return $this->mostrarValor($token, $valor, 'rotacionado');
    }

    public function revogar(McpToken $token): RedirectResponse
    {
        $token->update(['ativo' => false, 'revogado_em' => now()]);
        McpAdminLog::registrar('token.revogado', $token->nome);

        return back()->with('aviso', "Token {$token->nome} revogado. A próxima chamada dele já é recusada.");
    }

    public function reativar(McpToken $token): RedirectResponse
    {
        $token->update(['ativo' => true, 'revogado_em' => null]);
        McpAdminLog::registrar('token.reativado', $token->nome);

        return back()->with('aviso', "Token {$token->nome} reativado.");
    }

    /**
     * Traz os tokens do .env para o painel com o mesmo valor (só o hash é gravado) e todos os grupos,
     * que é o que eles já tinham. O Claude de quem usa continua funcionando sem trocar nada.
     */
    public function importarEnv(): RedirectResponse
    {
        $importados = [];
        foreach ($this->doEnvNaoImportados() as $nome => $prefixo) {
            $this->tokens->criar([
                'nome' => $nome,
                'grupos' => GruposMcp::selecionaveis(),
                'tools' => null,
                'ativo' => true,
                'observacao' => 'Importado do .env',
                'criado_por' => AcessoPainel::quem(),
            ], (string) config("mcp.auth_tokens.{$nome}"));
            $importados[] = $nome;
        }
        if ($importados) {
            McpAdminLog::registrar('token.importados_env', null, ['nomes' => $importados]);
        }

        return back()->with('aviso', $importados
            ? 'Importados: '.implode(', ', $importados).'. O mesmo token continua valendo, agora administrado aqui. Ajuste os grupos de cada um.'
            : 'Nada para importar.');
    }

    private function mostrarValor(McpToken $token, string $valor, string $como): Response
    {
        return response()->view('painel.mcp.tokens.valor', ['token' => $token, 'valor' => $valor, 'como' => $como])
            ->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, string> nome => começo do token, dos tokens do .env que ainda não estão no painel */
    private function doEnvNaoImportados(): array
    {
        $noPainel = $this->tokens->nomesCadastrados();
        $saida = [];
        foreach ((array) config('mcp.auth_tokens', []) as $nome => $valor) {
            if (is_scalar($valor) && (string) $valor !== '' && ! in_array(mb_strtoupper((string) $nome), $noPainel, true)) {
                $saida[(string) $nome] = mb_substr((string) $valor, 0, 4);
            }
        }

        return $saida;
    }

    private function dadosDoForm(): array
    {
        $tools = $this->catalogo->listar();

        return [
            'grupos' => array_intersect_key(GruposMcp::ROTULOS, array_flip(GruposMcp::selecionaveis())),
            'toolsPorGrupo' => collect($tools)->where('grupo', '!=', GruposMcp::COMUM)->groupBy('grupo')->all(),
            'comuns' => collect($tools)->where('grupo', GruposMcp::COMUM)->pluck('nome')->all(),
        ];
    }

    private function validar(Request $request, ?McpToken $token = null): array
    {
        $request->merge(['nome' => mb_strtoupper(trim((string) $request->input('nome')))]);
        $nomesTools = array_column($this->catalogo->listar(), 'nome');

        $dados = validator($request->all(), [
            'nome' => ['required', 'string', 'min:2', 'max:60', 'regex:/^[A-Z0-9_. -]+$/u', Rule::unique('mcp_tokens', 'nome')->ignore($token?->id)],
            'grupos' => ['array'],
            'grupos.*' => [Rule::in(GruposMcp::selecionaveis())],
            'modo_tools' => ['required', Rule::in(['todas', 'selecionadas'])],
            'tools' => ['array', 'required_if:modo_tools,selecionadas'],
            'tools.*' => ['string', Rule::in($nomesTools)],
            'expira_em' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'observacao' => ['nullable', 'string', 'max:255'],
        ], [
            'nome.regex' => 'Use letras sem acento, números, espaço, ponto, _ ou -.',
            'nome.unique' => 'Já existe um token com esse nome.',
            'tools.required_if' => 'Marque ao menos uma tool, ou escolha "todas as tools dos grupos".',
            'tools.*.in' => 'Tool desconhecida.',
            'expira_em.after_or_equal' => 'A validade não pode estar no passado.',
        ])->after(function (Validator $v) use ($request): void {
            if ($request->input('modo_tools') !== 'selecionadas') {
                return;
            }
            $grupos = (array) $request->input('grupos', []);
            $fora = array_filter((array) $request->input('tools', []), fn ($t) => ! in_array($this->catalogo->grupoDe((string) $t), $grupos, true));
            if ($fora) {
                $v->errors()->add('tools', 'Estas tools são de grupos não marcados: '.implode(', ', $fora).'. Marque o grupo ou desmarque a tool.');
            }
        })->validate();

        return [
            'nome' => $dados['nome'],
            'grupos' => GruposMcp::normalizar($dados['grupos'] ?? []),
            'tools' => $dados['modo_tools'] === 'todas' ? null : array_values(array_unique($dados['tools'] ?? [])),
            'expira_em' => filled($dados['expira_em'] ?? null) ? Carbon::parse($dados['expira_em'])->endOfDay() : null,
            'observacao' => $dados['observacao'] ?? null,
        ];
    }

    private function resumo(McpToken $t): array
    {
        return ['grupos' => $t->grupos, 'tools' => $t->tools, 'expira_em' => $t->expira_em?->toDateString(), 'observacao' => $t->observacao];
    }
}

<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpAdminLog;
use App\Models\McpLog;
use App\Models\McpToken;
use App\Models\McpToolConfig;
use App\Painel\AcessoPainel;
use App\Services\Mcp\CatalogoMcp;
use App\Services\Mcp\GruposMcp;
use App\Services\Mcp\TokensMcp;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Seção MCP do painel (docs/133 F2.3 e F2.4): visão, tools, uso e auditoria. */
class McpPainelController extends Controller
{
    public function __construct(private readonly CatalogoMcp $catalogo) {}

    public function visao(TokensMcp $tokens): View
    {
        $desde = now()->subDays(7);
        $chamadas = McpLog::where('created_at', '>=', $desde)->whereNotNull('tool');
        $doEnv = array_filter((array) config('mcp.auth_tokens', []), fn ($v, $nome) => is_scalar($v) && (string) $v !== ''
            && ! in_array(mb_strtoupper((string) $nome), $tokens->nomesCadastrados(), true), ARRAY_FILTER_USE_BOTH);

        return view('painel.mcp.visao', [
            'tokensAtivos' => McpToken::all()->filter->vale()->count(),
            'tokensDoEnv' => count($doEnv),
            'toolsTotal' => count($this->catalogo->listar()),
            'toolsDesligadas' => count($tokens->toolsDesligadas()),
            'chamadas7d' => (clone $chamadas)->count(),
            'erros7d' => (clone $chamadas)->where('erro', true)->count(),
            'porUsuario' => (clone $chamadas)->selectRaw('usuario, COUNT(*) as total')->groupBy('usuario')->orderByDesc('total')->limit(10)->get(),
            'porTool' => (clone $chamadas)->selectRaw('tool, COUNT(*) as total, AVG(duracao_ms) as media_ms')->groupBy('tool')->orderByDesc('total')->limit(10)->get(),
            'porDia' => McpLog::where('created_at', '>=', now()->subDays(13)->startOfDay())->whereNotNull('tool')
                ->selectRaw('DATE(created_at) as dia, COUNT(*) as total')->groupBy('dia')->pluck('total', 'dia'),
            'falhas' => McpLog::where('erro', true)->orderByDesc('id')->limit(10)->get(),
            'endereco' => url('/mcp'),
        ]);
    }

    public function tools(): View
    {
        $config = McpToolConfig::all()->keyBy('nome');
        $uso = McpLog::where('created_at', '>=', now()->subDays(30))->whereNotNull('tool')
            ->selectRaw('tool, COUNT(*) as total, COUNT(DISTINCT usuario) as usuarios, MAX(created_at) as ultimo')
            ->groupBy('tool')->get()->keyBy('tool');
        $validos = McpToken::where('ativo', true)->get()->filter->vale();

        $tools = array_map(function (array $t) use ($config, $uso, $validos) {
            $t['ativo'] = ! isset($config[$t['nome']]) || $config[$t['nome']]->ativo;
            $t['observacao'] = $config[$t['nome']]->observacao ?? null;
            $t['alterado_por'] = $config[$t['nome']]->alterado_por ?? null;
            $t['uso'] = $uso[$t['nome']] ?? null;
            $t['tokens'] = $validos->filter(fn (McpToken $k) => $t['grupo'] === GruposMcp::COMUM
                || (in_array($t['grupo'], (array) $k->grupos, true) && ($k->tools === null || in_array($t['nome'], $k->tools, true))))->count();

            return $t;
        }, $this->catalogo->listar());

        return view('painel.mcp.tools', [
            'porGrupo' => collect($tools)->groupBy(fn ($t) => $t['grupo'] ?? 'sem'),
            'rotulos' => GruposMcp::ROTULOS,
        ]);
    }

    public function alternarTool(Request $request, string $nome): RedirectResponse
    {
        abort_unless($this->catalogo->existe($nome), 404);
        $dados = $request->validate([
            'ativo' => ['required', 'boolean'],
            'observacao' => ['nullable', 'string', 'max:255'],
        ]);
        $ativo = (bool) $dados['ativo'];
        McpToolConfig::updateOrCreate(['nome' => $nome], [
            'ativo' => $ativo,
            'observacao' => $dados['observacao'] ?? null,
            'alterado_por' => AcessoPainel::quem(),
        ]);
        McpAdminLog::registrar($ativo ? 'tool.ligada' : 'tool.desligada', $nome, array_filter(['observacao' => $dados['observacao'] ?? null]));

        return back()->with('aviso', $ativo ? "Tool {$nome} ligada." : "Tool {$nome} desligada para todos os tokens.");
    }

    public function uso(Request $request): View
    {
        $filtros = $request->validate([
            'usuario' => ['nullable', 'string', 'max:60'],
            'tool' => ['nullable', 'string', 'max:100'],
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
            'erros' => ['nullable', 'boolean'],
        ]);

        $q = McpLog::query()->whereNotNull('tool')->orderByDesc('id');
        foreach (['usuario', 'tool'] as $campo) {
            if (filled($filtros[$campo] ?? null)) {
                $q->where($campo, $filtros[$campo]);
            }
        }
        if (filled($filtros['de'] ?? null)) {
            $q->where('created_at', '>=', Carbon::parse($filtros['de'])->startOfDay());
        }
        if (filled($filtros['ate'] ?? null)) {
            $q->where('created_at', '<=', Carbon::parse($filtros['ate'])->endOfDay());
        }
        if ($request->boolean('erros')) {
            $q->where('erro', true);
        }
        $recentes = McpLog::whereNotNull('tool')->where('created_at', '>=', now()->subDays(90));

        return view('painel.mcp.uso', [
            'logs' => $q->simplePaginate(50)->withQueryString(),
            'filtros' => $filtros,
            'usuarios' => (clone $recentes)->distinct()->orderBy('usuario')->pluck('usuario'),
            'tools' => (clone $recentes)->distinct()->orderBy('tool')->pluck('tool'),
        ]);
    }

    public function auditoria(): View
    {
        return view('painel.mcp.auditoria', ['registros' => McpAdminLog::orderByDesc('id')->simplePaginate(50)]);
    }
}

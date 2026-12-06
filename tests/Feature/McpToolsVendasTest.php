<?php

namespace Tests\Feature;

use App\Mcp\Clientes\ClientesTools;
use App\Mcp\Vendas\FaturamentoTools;
use App\Mcp\Vendas\PedidosTools;
use App\Mcp\Vendas\RotaTools;
use App\Services\Mcp\CatalogoMcp;
use App\Services\Mcp\ConsultaWinthor;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Tools de clientes e vendas (docs/133 F3) com uma fonte falsa no lugar do Oracle: forma da resposta,
 * argumentos e, para cada consulta, se todo :bind do SQL recebeu valor (o SQL é o arquivo real).
 */
class McpToolsVendasTest extends TestCase
{
    private FonteFalsaWinthor $fonte;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fonte = new FonteFalsaWinthor;
        $this->app->instance(ConsultaWinthor::class, $this->fonte);
    }

    private function chamada(string $consulta): array
    {
        foreach ($this->fonte->chamadas as [$nome, $parametros]) {
            if ($nome === $consulta) {
                return $parametros;
            }
        }
        $this->fail("A consulta {$consulta} não foi chamada.");
    }

    public function test_todo_sql_do_mcp_e_so_leitura(): void
    {
        $winthor = new ConsultaWinthor;
        $arquivos = glob(resource_path('sql/winthor/mcp/*.sql'));
        $this->assertGreaterThanOrEqual(15, count($arquivos));
        foreach ($arquivos as $arquivo) {
            $this->assertMatchesRegularExpression('/^\(?\s*(SELECT|WITH)\b/i', $winthor->sql(basename($arquivo, '.sql')));
        }
    }

    public function test_tools_novas_estao_nos_grupos_certos(): void
    {
        $catalogo = app(CatalogoMcp::class);
        foreach (['cliente_buscar', 'cliente_detalhe', 'clientes_listar', 'cliente_posicao_financeira', 'cliente_mix'] as $t) {
            $this->assertSame('clientes', $catalogo->grupoDe($t), $t);
        }
        foreach (['faturamento', 'faturamento_por_cliente', 'vendas_por_dimensao', 'meta', 'pedidos_status_resumo', 'pedidos_status_listar', 'pedido_linha_do_tempo', 'rota_clientes'] as $t) {
            $this->assertSame('vendas', $catalogo->grupoDe($t), $t);
        }
    }

    public function test_cliente_buscar_por_nome_cnpj_e_codigo(): void
    {
        $tools = app(ClientesTools::class);
        $this->fonte->respostas['cliente_buscar'] = [[
            'codcli' => '1234', 'cliente' => 'MERCADO SÃO JOÃO LTDA ', 'fantasia' => 'SÃO JOÃO', 'cnpj' => '12.345.678/0001-90',
            'municipio' => 'MANAUS', 'uf' => 'AM', 'codusur' => '374', 'vendedor' => 'DIEMY', 'bloqueado' => 'N',
            'ultima_compra' => '2026-11-30 00:00:00', 'excluido_em' => null,
        ]];

        $r = $tools->buscar('são joão');
        $this->assertSame(['codcli' => null, 'documento' => null, 'nome' => '%SAO JOAO%', 'incluir_excluidos' => 0, 'limite' => 20], $this->chamada('cliente_buscar'));
        $this->assertSame(['codcli' => 1234, 'cliente' => 'MERCADO SÃO JOÃO LTDA', 'fantasia' => 'SÃO JOÃO', 'cnpj' => '12.345.678/0001-90',
            'municipio' => 'MANAUS', 'uf' => 'AM', 'codusur' => 374, 'vendedor' => 'DIEMY', 'bloqueado' => false,
            'ultima_compra' => '2026-11-30', 'excluido' => false], $r['clientes'][0]);

        $this->fonte->chamadas = [];
        $tools->buscar('12.345.678/0001-90', true, 500);
        $this->assertSame(['codcli' => null, 'documento' => '12345678000190', 'nome' => null, 'incluir_excluidos' => 1, 'limite' => 200], $this->chamada('cliente_buscar'));

        $this->fonte->chamadas = [];
        $tools->buscar('1234');
        $this->assertSame(1234, $this->chamada('cliente_buscar')['codcli']);

        $this->expectException(InvalidArgumentException::class);
        $tools->buscar('ab');
    }

    public function test_cliente_detalhe_e_posicao_financeira(): void
    {
        $tools = app(ClientesTools::class);
        $this->fonte->respostas['cliente_detalhe'] = [['codcli' => '7', 'cliente' => 'X', 'limite_credito' => '1500.5', 'bloqueado' => 'S',
            'cadastrado_em' => '2020-01-02 00:00:00', 'ultima_compra' => null, 'excluido_em' => null, 'codusur1' => '10', 'praca' => ' CENTRO ']];
        $d = $tools->detalhe(7);
        $this->assertSame([7, 1500.5, true, '2020-01-02', 10, 'CENTRO', false], [$d['codcli'], $d['limite_credito'], $d['bloqueado'], $d['cadastrado_em'], $d['codusur1'], $d['praca'], $d['excluido']]);

        $this->fonte->respostas['cliente_posicao_financeira'] = [['codcli' => '7', 'cliente' => 'X', 'limite_credito' => '1000', 'bloqueado' => 'N',
            'em_aberto' => '800', 'vencido' => '300', 'titulos' => '4', 'titulos_vencidos' => '1', 'maior_atraso_dias' => '12', 'proximo_vencimento' => '2026-12-10 00:00:00']];
        $p = $tools->posicaoFinanceira(7);
        $this->assertSame([800.0, 300.0, 500.0, 200.0, 12, '2026-12-10'], [$p['em_aberto'], $p['vencido'], $p['a_vencer'], $p['limite_disponivel'], $p['maior_atraso_dias'], $p['proximo_vencimento']]);

        $this->fonte->respostas['cliente_detalhe'] = [];
        $this->expectExceptionMessage('Cliente 99 não encontrado.');
        $tools->detalhe(99);
    }

    public function test_clientes_listar_filtros_e_paginacao(): void
    {
        $this->fonte->respostas['clientes_listar'] = [['codcli' => 1, 'cliente' => 'A', 'fantasia' => null, 'municipio' => 'MANAUS', 'uf' => 'AM', 'codusur' => 5,
            'vendedor' => 'V', 'codpraca' => 3, 'praca' => 'P', 'bloqueado' => 'N', 'limite_credito' => 0, 'cadastrado_em' => null, 'ultima_compra' => null, 'total_linhas' => 120]];

        $r = app(ClientesTools::class)->listar(codusur: 5, municipio: 'manaus', bloqueado: false, sem_compra_dias: 60, cadastrados_desde: '2026-01-01', limite: 50, pagina: 2);

        $this->assertSame(['pagina' => 2, 'limite' => 50, 'total' => 120, 'tem_mais' => true], $r['paginacao']);
        $this->assertSame(['codusur' => 5, 'codsupervisor' => null, 'codpraca' => null, 'municipio' => '%MANAUS%', 'bloqueado' => 'N', 'sem_compra_dias' => 60,
            'cadastrados_desde' => '2026-01-01', 'incluir_excluidos' => 0, 'pular' => 50, 'limite' => 50], $this->chamada('clientes_listar'));

        $this->expectExceptionMessage('cadastrados_desde precisa estar no formato AAAA-MM-DD');
        app(ClientesTools::class)->listar(cadastrados_desde: '01/01/2026');
    }

    public function test_cliente_mix_limita_a_janela(): void
    {
        app(ClientesTools::class)->mix(7, dias: 1000, ordenar_por: 'quantidade');
        $this->assertSame(['codcli' => 7, 'dias' => 366, 'ordenar' => 'quantidade', 'pular' => 0, 'limite' => 50], $this->chamada('cliente_mix'));
    }

    public function test_faturamento_calcula_liquido_lucro_e_percentuais(): void
    {
        $this->fonte->respostas['faturamento'] = [['faturamento_bruto' => '10000', 'devolucao' => '500', 'bonificacao' => '120', 'quantidade' => '950',
            'custo' => '6000', 'clientes_positivados' => '42', 'mix' => '130', 'notas' => '61']];

        $r = app(FaturamentoTools::class)->faturamento('2026-11-01', '2026-11-30', 'equipe', codsupervisor: 2, nivel: 'departamento', codigo: 10);

        $this->assertSame(['data_inicio' => '2026-11-01', 'data_fim' => '2026-11-30'], $r['periodo']);
        $this->assertSame(['origem' => 'equipe', 'codsupervisor' => 2, 'nivel' => 'departamento', 'codepto' => 10], $r['filtros']);
        $this->assertSame([10000.0, 500.0, 5.0, 9500.0, 6000.0, 3500.0, 35.0, 42, 120.0],
            [$r['faturamento_bruto'], $r['devolucao'], $r['percentual_devolucao'], $r['faturamento_liquido'], $r['custo'], $r['lucro'], $r['percentual_lucro'], $r['clientes_positivados'], $r['bonificacao']]);
        $this->assertSame(['data_inicio' => '2026-11-01', 'data_fim' => '2026-11-30', 'codusur' => null, 'codsupervisor' => 2,
            'codepto' => 10, 'codsec' => null, 'codprod' => null, 'codcli' => null], $this->chamada('faturamento'));
    }

    public function test_faturamento_recusa_argumentos_incompletos(): void
    {
        $tools = app(FaturamentoTools::class);
        foreach ([
            fn () => $tools->faturamento('2026-11-01', '2026-11-30', 'vendedor'),
            fn () => $tools->faturamento('2026-11-01', '2026-11-30', nivel: 'produto'),
            fn () => $tools->faturamento('2026-12-01', '2026-11-30'),
            fn () => $tools->faturamento('2025-01-01', '2026-11-30'),
            fn () => $tools->faturamento('2026-11-31', '2026-12-01'),
        ] as $i => $chamada) {
            try {
                $chamada();
                $this->fail("caso {$i} devia recusar");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->fonte->chamadas, 'argumento inválido não chega ao ERP');
    }

    public function test_faturamento_por_cliente_traz_totais_e_pagina(): void
    {
        $this->fonte->respostas['faturamento'] = [['faturamento_bruto' => 3000, 'devolucao' => 0, 'custo' => 1000]];
        $this->fonte->respostas['faturamento_por_cliente'] = [['codcli' => 9, 'cliente' => 'C', 'fantasia' => null, 'codusur' => 1, 'vendedor' => 'V',
            'faturamento_bruto' => 2000, 'devolucao' => 100, 'quantidade' => 10, 'mix' => 3, 'notas' => 2, 'custo' => 900, 'ultima_venda' => '2026-11-20', 'total_linhas' => 2]];

        $r = app(FaturamentoTools::class)->porCliente('2026-11-01', '2026-11-30', ordenar_por: 'lucro', limite: 1);

        $this->assertSame(3000.0, $r['totais']['faturamento_bruto']);
        $this->assertSame([1900.0, 1000.0, 50.0], [$r['clientes'][0]['faturamento_liquido'], $r['clientes'][0]['lucro'], $r['clientes'][0]['percentual_lucro']]);
        $this->assertTrue($r['paginacao']['tem_mais']);
        $this->assertSame('lucro', $this->chamada('faturamento_por_cliente')['ordenar']);
    }

    public function test_vendas_por_dimensao_participacao(): void
    {
        $this->fonte->respostas['vendas_por_dimensao'] = [
            ['chave' => '374', 'nome' => 'DIEMY', 'valor' => 750, 'pedidos' => 10, 'clientes' => 8, 'total_linhas' => 12, 'valor_total' => 1000],
            ['chave' => '12', 'nome' => 'JOSE', 'valor' => 250, 'pedidos' => 3, 'clientes' => 3, 'total_linhas' => 12, 'valor_total' => 1000],
        ];
        $r = app(FaturamentoTools::class)->porDimensao('vendedor', '2026-11-01', '2026-11-30');

        $this->assertSame([1000.0, 12, 75.0, '374'], [$r['valor_total'], $r['itens_na_dimensao'], $r['ranking'][0]['participacao_percentual'], $r['ranking'][0]['codigo']]);
        $this->assertSame(['data_inicio' => '2026-11-01', 'data_fim' => '2026-11-30', 'dimensao' => 'vendedor', 'codigo' => null, 'limite' => 10], $this->chamada('vendas_por_dimensao'));

        $this->expectException(InvalidArgumentException::class);
        app(FaturamentoTools::class)->porDimensao('regiao', '2026-11-01', '2026-11-30');
    }

    public function test_meta_compara_com_o_liquido(): void
    {
        $this->fonte->respostas['meta_previsto'] = [['mes' => '2026-11', 'valor_previsto' => 20000, 'quantidade_prevista' => 100, 'positivacao_prevista' => 50, 'mix_previsto' => 10, 'vendedores' => 1]];
        $this->fonte->respostas['faturamento'] = [['faturamento_bruto' => 16000, 'devolucao' => 1000, 'custo' => 0, 'clientes_positivados' => 40]];

        $r = app(FaturamentoTools::class)->meta('2026-11-01', '2026-11-30', codusur: 374, tipo: 'produto', codigo: 555);

        $this->assertSame([20000.0, 15000.0, 75.0, 80.0, null], [$r['meta']['valor'], $r['realizado']['faturamento_liquido'], $r['atingimento_percentual'], $r['atingimento_positivacao_percentual'], $r['aviso']]);
        $this->assertSame('P', $this->chamada('meta_previsto')['tipometa']);
        $this->assertSame(555, $this->chamada('meta_previsto')['codigo']);
        $this->assertSame(555, $this->chamada('faturamento')['codprod']);

        $this->expectExceptionMessage('meta é por vendedor ou equipe');
        app(FaturamentoTools::class)->meta('2026-11-01', '2026-11-30', origem: 'empresa');
    }

    public function test_pedidos_resumo_lista_e_linha_do_tempo(): void
    {
        $tools = app(PedidosTools::class);
        $this->fonte->respostas['pedidos_status_resumo'] = [['status' => 'E', 'pedidos' => 30, 'valor' => 9000, 'clientes' => 20], ['status' => 'B', 'pedidos' => 2, 'valor' => 400, 'clientes' => 2]];
        $r = $tools->resumo('2026-12-01', '2026-12-06', codsupervisor: 2);
        $this->assertSame(['pedidos' => 32, 'valor' => 9400.0], $r['total']);
        $this->assertSame('Entregue (carga fechada)', $r['por_status'][0]['descricao']);

        $linha = ['numped' => 501, 'status' => 'B', 'codcli' => 7, 'cliente' => 'X', 'codusur' => 374, 'vendedor' => 'DIEMY', 'codsupervisor' => 2, 'valor' => 200,
            'plano_pagamento' => '28 DIAS', 'condvenda' => 1, 'emitido_em' => '2026-12-05 10:00:00', 'montado_em' => null, 'faturado_em' => null, 'fechado_em' => null, 'numcar' => 0, 'numnota' => null, 'total_linhas' => 1];
        $this->fonte->respostas['pedidos_status_listar'] = [$linha];
        $l = $tools->listar('2026-12-01', '2026-12-06', status: 'b');
        $this->assertSame(['B', null, '2026-12-05'], [$this->chamada('pedidos_status_listar')['status'], $l['pedidos'][0]['numcar'], $l['pedidos'][0]['emitido_em']]);

        $this->fonte->respostas['pedido_linha_do_tempo'] = [$linha + ['codfilial' => '1', 'supervisor' => 'CARLOS', 'valor_digitado' => 200, 'valor_atendido' => 0, 'previsao_entrega' => null]];
        $t = $tools->linhaDoTempo(501);
        $this->assertSame('bloqueado', $t['etapas'][1]['situacao']);
        $this->assertSame(['emissao', 'montagem_carga', 'faturamento', 'fechamento_carga'], array_column($t['etapas'], 'etapa'));

        $this->expectException(InvalidArgumentException::class);
        $tools->listar('2026-12-01', '2026-12-06', status: 'X');
    }

    public function test_rota_clientes(): void
    {
        $this->fonte->respostas['rota_clientes'] = [['codusur' => 374, 'vendedor' => 'DIEMY', 'codcli' => 7, 'cliente' => 'X', 'fantasia' => null, 'municipio' => 'MANAUS',
            'diasemana' => 'TERCA', 'periodicidade' => '15', 'proxima_visita' => '2026-12-08', 'vigencia_inicio' => null, 'vigencia_fim' => null, 'total_linhas' => 1]];
        $r = app(RotaTools::class)->rota(codusur: 374, diasemana: 'terça', data: '2026-12-08', somente_vigentes: false);

        $this->assertSame(15, $r['visitas'][0]['periodicidade_dias']);
        $this->assertSame(['codcli' => null, 'codusur' => 374, 'diasemana' => 'TERCA', 'data_visita' => '2026-12-08', 'somente_vigentes' => 0, 'pular' => 0, 'limite' => 50], $this->chamada('rota_clientes'));

        $this->expectException(InvalidArgumentException::class);
        app(RotaTools::class)->rota(diasemana: 'feriado');
    }
}

/**
 * ConsultaWinthor falsa: guarda a chamada, confere que todo :bind do SQL real recebeu um parâmetro e
 * devolve a resposta preparada no teste.
 */
class FonteFalsaWinthor extends ConsultaWinthor
{
    /** @var list<array{0: string, 1: array}> */
    public array $chamadas = [];

    /** @var array<string, list<array>> */
    public array $respostas = [];

    public function linhas(string $consulta, array $parametros = []): array
    {
        preg_match_all('/(?<![:\w]):([a-z_]+)\b/', $this->sql($consulta), $m);
        $faltando = array_diff(array_unique($m[1]), array_keys($parametros));
        if ($faltando) {
            throw new \LogicException("{$consulta}.sql usa :".implode(', :', $faltando).' sem valor vindo da tool.');
        }
        $this->chamadas[] = [$consulta, array_intersect_key($parametros, array_flip($m[1]))];

        return $this->respostas[$consulta] ?? [];
    }
}

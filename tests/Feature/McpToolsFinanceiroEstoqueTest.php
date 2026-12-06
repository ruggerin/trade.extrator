<?php

namespace Tests\Feature;

use App\Mcp\Estoque\EstoqueTools;
use App\Mcp\Financeiro\FluxoCaixaTools;
use App\Mcp\Financeiro\PagarTools;
use App\Mcp\Financeiro\ReceberTools;
use App\Services\Mcp\CatalogoMcp;
use App\Services\Mcp\ConsultaWinthor;
use Carbon\Carbon;
use InvalidArgumentException;
use Tests\Support\FonteFalsaWinthor;
use Tests\TestCase;

/**
 * Tools de financeiro (receber, pagar, fluxo de caixa) e estoque (docs/133 F4 e F5.1) com a fonte falsa no lugar do Oracle: argumentos,
 * forma da resposta, cache dos resumos e se todo :bind do SQL real recebe valor.
 */
class McpToolsFinanceiroEstoqueTest extends TestCase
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

    private function titulo(array $extra = []): array
    {
        return $extra + [
            'duplic' => '123456', 'prest' => '1', 'codcli' => '77', 'cliente' => 'MERCADO X ', 'codfilial' => '1',
            'codcob' => 'BK', 'cobranca' => 'BOLETO', 'codusur' => '374', 'dtemissao' => '2026-11-01 00:00:00',
            'dtvenc' => '2026-11-30 00:00:00', 'dtpag' => null, 'valor' => '150.456', 'valor_pago' => null,
            'linha_digitavel' => '23790.00000 ', 'dias_atraso' => '6',
            'total_linhas' => '3', 'total_valor' => '400', 'total_vencido' => '150.456', 'total_titulos_vencidos' => '1',
        ];
    }

    public function test_tools_estao_nos_grupos_certos(): void
    {
        $catalogo = app(CatalogoMcp::class);
        foreach (['titulos_buscar', 'titulos_em_aberto_cliente', 'titulos_a_vencer', 'receber_resumo', 'pagar_resumo', 'pagar_lancamentos', 'fluxo_caixa'] as $t) {
            $this->assertSame('financeiro', $catalogo->grupoDe($t), $t);
        }
        foreach (['estoque_produto', 'estoque_resumo'] as $t) {
            $this->assertSame('estoque', $catalogo->grupoDe($t), $t);
        }
    }

    public function test_titulos_buscar_filtros_totais_e_titulo(): void
    {
        $tools = app(ReceberTools::class);
        $this->fonte->respostas['titulos_buscar'] = [$this->titulo()];

        $r = $tools->buscar(codcli: 77, codcob: 'bk', limite: 2, pagina: 2);
        $this->assertSame([
            'codcli' => 77, 'codfilial' => null, 'codcob' => 'BK', 'situacao' => 'aberto', 'periodo_campo' => 'dtvenc',
            'data_inicio' => null, 'data_fim' => null, 'pular' => 2, 'limite' => 2,
        ], $this->chamada('titulos_buscar'));
        $this->assertSame(['titulos' => 3, 'valor' => 400.0, 'vencido' => 150.46, 'titulos_vencidos' => 1], $r['totais']);
        $this->assertSame(['pagina' => 2, 'limite' => 2, 'total' => 3, 'tem_mais' => false], $r['paginacao']);
        $this->assertSame([
            'duplicata' => '123456', 'prestacao' => '1', 'codcli' => 77, 'cliente' => 'MERCADO X', 'codfilial' => '1',
            'codcob' => 'BK', 'cobranca' => 'BOLETO', 'codusur' => 374, 'emissao' => '2026-11-01', 'vencimento' => '2026-11-30',
            'pagamento' => null, 'valor' => 150.46, 'valor_pago' => null, 'dias_atraso' => 6, 'linha_digitavel' => '23790.00000',
        ], $r['titulos'][0]);

        $this->fonte->chamadas = [];
        $r = $tools->buscar(situacao: 'pago', periodo_campo: 'dtpag', data_inicio: '2026-11-01', data_fim: '2026-11-30');
        $this->assertSame(['situacao' => 'pago', 'periodo_campo' => 'dtpag', 'data_inicio' => '2026-11-01', 'data_fim' => '2026-11-30'],
            array_intersect_key($this->chamada('titulos_buscar'), array_flip(['situacao', 'periodo_campo', 'data_inicio', 'data_fim'])));
        $this->assertNull($r['filtro']['codcli']);
    }

    public function test_titulos_buscar_recusa_sem_cliente_nem_periodo_e_opcao_invalida(): void
    {
        $tools = app(ReceberTools::class);
        foreach ([
            fn () => $tools->buscar(),
            fn () => $tools->buscar(codcli: 1, situacao: 'quitado'),
            fn () => $tools->buscar(data_inicio: '2025-01-01', data_fim: '2026-06-30'),
        ] as $chamada) {
            try {
                $chamada();
                $this->fail('Devia recusar.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $this->fonte->chamadas);
    }

    public function test_titulos_em_aberto_cliente_soma_vencido_e_a_vencer(): void
    {
        $this->fonte->respostas['titulos_buscar'] = [$this->titulo(), $this->titulo(['dias_atraso' => '0']), $this->titulo(['dias_atraso' => '0'])];

        $r = app(ReceberTools::class)->emAbertoDoCliente(77);
        $this->assertSame('aberto', $this->chamada('titulos_buscar')['situacao']);
        $this->assertSame(77, $this->chamada('titulos_buscar')['codcli']);
        $this->assertSame('MERCADO X', $r['cliente']);
        $this->assertSame(249.54, $r['totais']['a_vencer']);
        $this->assertCount(3, $r['titulos']);
        $this->assertArrayNotHasKey('aviso', $r);
    }

    public function test_titulos_a_vencer_soma_por_dia_e_cobranca_e_guarda_10_minutos(): void
    {
        Carbon::setTestNow('2026-12-06 08:00:00');
        $tools = app(ReceberTools::class);
        $this->fonte->respostas['titulos_a_vencer'] = [
            ['dtvenc' => '2026-12-07 00:00:00', 'codcob' => 'BK', 'cobranca' => 'BOLETO', 'titulos' => '2', 'valor' => '100'],
            ['dtvenc' => '2026-12-07 00:00:00', 'codcob' => 'CH', 'cobranca' => 'CHEQUE', 'titulos' => '1', 'valor' => '300'],
            ['dtvenc' => '2026-12-08 00:00:00', 'codcob' => 'BK', 'cobranca' => 'BOLETO', 'titulos' => '1', 'valor' => '50.5'],
        ];
        $this->fonte->respostas['titulos_a_vencer_maiores'] = [
            ['duplic' => '9', 'prest' => '2', 'codcli' => '5', 'cliente' => 'Y', 'codfilial' => '1', 'codcob' => 'CH', 'dtvenc' => '2026-12-07', 'valor' => '300'],
        ];

        $r = $tools->aVencer(dias: 500);
        $this->assertSame(['dias' => 90, 'codfilial' => null, 'codcob' => null], $this->chamada('titulos_a_vencer'));
        $this->assertSame('2026-12-06 08:00:00', $r['gerado_em']);
        $this->assertSame(['titulos' => 4, 'valor' => 450.5], $r['total']);
        $this->assertSame([['dia' => '2026-12-07', 'titulos' => 3, 'valor' => 400.0], ['dia' => '2026-12-08', 'titulos' => 1, 'valor' => 50.5]], $r['por_dia']);
        $this->assertSame(['CH', 'BK'], array_column($r['por_cobranca'], 'codcob'));
        $this->assertSame(150.5, $r['por_cobranca'][1]['valor']);
        $this->assertSame(300.0, $r['maiores'][0]['valor']);

        Carbon::setTestNow('2026-12-06 08:09:00');
        $this->fonte->chamadas = [];
        $this->assertSame('2026-12-06 08:00:00', $tools->aVencer(dias: 90)['gerado_em']);
        $this->assertSame([], $this->fonte->chamadas);

        Carbon::setTestNow('2026-12-06 08:11:00');
        $this->assertSame('2026-12-06 08:11:00', $tools->aVencer(dias: 90)['gerado_em']);
    }

    public function test_receber_resumo_faixas_e_grupos(): void
    {
        $tools = app(ReceberTools::class);
        $linha = fn ($codigo, $nome) => ['codigo' => $codigo, 'nome' => $nome, 'titulos' => '10', 'total' => '1000',
            'a_vencer' => '600', 'ate_30' => '200', 'de_31_a_60' => '100', 'de_61_a_90' => '50', 'acima_de_90' => '50'];

        $this->fonte->respostas['receber_resumo'] = [$linha('TODOS', 'TODOS')];
        $r = $tools->resumo();
        $this->assertSame('faixa_atraso', $this->chamada('receber_resumo')['agrupar_por']);
        $this->assertSame(['titulos' => 10, 'total' => 1000.0, 'a_vencer' => 600.0, 'ate_30' => 200.0, 'de_31_a_60' => 100.0,
            'de_61_a_90' => 50.0, 'acima_de_90' => 50.0, 'vencido' => 400.0, 'percentual_vencido' => 40.0], $r['total']);
        $this->assertArrayNotHasKey('grupos', $r);

        $this->fonte->respostas['receber_resumo'] = [$linha('374', 'DIEMY'), $linha('375', 'JOAO')];
        $this->fonte->chamadas = [];
        $r = $tools->resumo('vendedor', '1');
        $this->assertSame(['agrupar_por' => 'vendedor', 'codfilial' => '1'], $this->chamada('receber_resumo'));
        $this->assertSame(2000.0, $r['total']['total']);
        $this->assertSame(['374', '375'], array_column($r['grupos'], 'codigo'));
    }

    public function test_pagar_resumo_creditos_liquido_grupos_fora_e_periodo(): void
    {
        config(['mcp.cliente.pagar_grupos_fora' => ['103', '995']]);
        $tools = app(PagarTools::class);
        $this->fonte->respostas['pagar_resumo'] = [[
            'codigo' => '100', 'nome' => 'CMV', 'lancamentos' => '8', 'a_pagar' => '5000', 'creditos' => '-200.5', 'vencido' => '1000',
            'total_grupos' => '3', 'total_lancamentos' => '20', 'total_a_pagar' => '9000', 'total_creditos' => '-300', 'total_vencido' => '1500',
        ]];

        $r = $tools->resumo();
        $this->assertSame(['situacao' => 'aberto', 'periodo_campo' => 'dtvenc', 'data_inicio' => null, 'data_fim' => null, 'agrupar_por' => 'grupo',
            'codgrupo' => null, 'codfilial' => null, 'grupos_fora' => '103,995', 'limite' => 30], $this->chamada('pagar_resumo'));
        $this->assertSame(['grupos' => 3, 'lancamentos' => 20, 'a_pagar' => 9000.0, 'creditos_estornos' => -300.0, 'liquido' => 8700.0, 'vencido' => 1500.0], $r['total']);
        $this->assertSame(4799.5, $r['grupos'][0]['liquido']);
        $this->assertArrayHasKey('gerado_em', $r);

        $this->fonte->chamadas = [];
        $tools->resumo('mes', 'pago', '2026-11-01', '2026-11-30');
        $this->assertSame('dtpagto', $this->chamada('pagar_resumo')['periodo_campo']);

        foreach ([fn () => $tools->resumo(situacao: 'pago'), fn () => $tools->resumo('semana'), fn () => $tools->resumo('cliente')] as $chamada) {
            try {
                $chamada();
                $this->fail('Devia recusar.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_pagar_lancamentos_filtros_e_lancamento(): void
    {
        $this->fonte->respostas['pagar_lancamentos'] = [[
            'recnum' => '555', 'codfilial' => '1', 'codconta' => '2010', 'conta' => 'ENERGIA', 'codgrupo' => '300', 'grupo' => 'DESPESAS',
            'tipoparceiro' => 'F', 'codfornec' => '88', 'parceiro' => 'CIA ENERGIA ', 'historico' => 'CONTA NOV', 'numnota' => '123', 'duplic' => '1',
            'dtemissao' => '2026-11-05', 'dtvenc' => '2026-12-10', 'dtpagto' => null, 'dtcompetencia' => '2026-11-01', 'valor' => '890.1',
            'valor_pago' => null, 'codbanco' => null, 'banco' => null, 'dias_atraso' => '0',
            'total_linhas' => '1', 'total_debitos' => '890.1', 'total_creditos' => '0',
        ]];

        $r = app(PagarTools::class)->lancamentos(tipo: 'todos', fornecedor: 'energia', codconta: 2010);
        $c = $this->chamada('pagar_lancamentos');
        $this->assertSame(['todos', '%ENERGIA%', 2010, null, 'aberto'], [$c['tipo'], $c['fornecedor'], $c['codconta'], $c['grupos_fora'], $c['situacao']]);
        $this->assertSame(['lancamentos' => 1, 'debitos' => 890.1, 'creditos_estornos' => 0.0, 'liquido' => 890.1], $r['totais']);
        $this->assertSame(['CIA ENERGIA', '2026-12-10', null, 890.1], [$r['lancamentos'][0]['parceiro'], $r['lancamentos'][0]['vencimento'], $r['lancamentos'][0]['pagamento'], $r['lancamentos'][0]['valor']]);
    }

    public function test_fluxo_caixa_saldo_acumulado_e_bancos(): void
    {
        $this->fonte->respostas['fluxo_caixa'] = [
            ['periodo' => '2026-11-02 00:00:00', 'recebido' => '1000', 'recebido_sem_banco' => '100', 'a_receber' => '0', 'pago' => '700', 'a_pagar' => '0'],
            ['periodo' => '2026-11-09 00:00:00', 'recebido' => '0', 'recebido_sem_banco' => '0', 'a_receber' => '500', 'pago' => '0', 'a_pagar' => '900'],
        ];
        $this->fonte->respostas['fluxo_caixa_bancos'] = [
            ['codbanco' => '1', 'banco' => 'BRADESCO', 'recebido' => '900', 'pago' => '700'],
            ['codbanco' => null, 'banco' => null, 'recebido' => '100', 'pago' => '0'],
        ];

        $r = app(FluxoCaixaTools::class)->fluxo('2026-11-01', '2026-11-15');
        $this->assertSame(['data_inicio' => '2026-11-01', 'data_fim' => '2026-11-15', 'agrupar_por' => 'semana', 'codfilial' => null, 'grupos_fora' => null], $this->chamada('fluxo_caixa'));
        $this->assertSame([300.0, -100.0], array_column($r['periodos'], 'saldo_acumulado'));
        $this->assertSame('2026-11-09', $r['periodos'][1]['inicio']);
        $this->assertSame(['recebido' => 1000.0, 'recebido_sem_banco' => 100.0, 'a_receber' => 500.0, 'pago' => 700.0, 'a_pagar' => 900.0,
            'entradas' => 1500.0, 'saidas' => 1600.0, 'saldo' => -100.0], $r['total']);
        $this->assertSame('SEM BANCO', $r['por_banco'][1]['banco']);

        $this->expectException(InvalidArgumentException::class);
        app(FluxoCaixaTools::class)->fluxo('2026-01-01', '2027-06-30');
    }

    public function test_estoque_produto_busca_filiais_padrao_e_regiao(): void
    {
        config(['mcp.cliente.estoque_filiais' => ['1', '6'], 'mcp.cliente.regiao_preco' => '7']);
        $tools = app(EstoqueTools::class);
        $this->fonte->respostas['estoque_produto'] = [[
            'codprod' => '1001', 'descricao' => 'ARROZ 5KG ', 'codigo_barras' => '7891234567890', 'codigo_fabrica' => null,
            'codepto' => '1', 'departamento' => 'MERCEARIA', 'codsec' => '10', 'secao' => 'GRAOS', 'codfornec' => '50', 'fornecedor' => 'CEREAIS SA',
            'codfilial' => '1', 'estoque' => '120', 'disponivel' => '100', 'reservado' => '15', 'bloqueado' => '5', 'pendente' => '0',
            'custo' => '18.12345', 'preco' => '25.9', 'valor_custo' => '2174.814', 'valor_venda' => '3108', 'ultima_entrada' => '2026-12-01 00:00:00',
            'ultima_saida' => null, 'total_linhas' => '1',
        ]];

        $r = $tools->produto('arroz');
        $this->assertSame(['codigo' => null, 'termo_exato' => 'ARROZ', 'termo_like' => '%ARROZ%', 'filiais' => '1,6', 'numregiao' => 7,
            'codepto' => null, 'codsec' => null, 'codfornec' => null, 'situacao' => 'todos', 'pular' => 0, 'limite' => 50], $this->chamada('estoque_produto'));
        $item = $r['itens'][0];
        $this->assertSame([1001, 'ARROZ 5KG', 100.0, 18.1235, 25.9, 2174.81, null], [$item['codprod'], $item['descricao'], $item['disponivel'], $item['custo'], $item['preco'], $item['valor_custo'], $item['ultima_saida']]);

        $this->fonte->chamadas = [];
        $tools->produto('7891234567890', codfilial: '6', numregiao: 2, situacao: 'negativo');
        $c = $this->chamada('estoque_produto');
        $this->assertSame([null, '7891234567890', '6', 2, 'negativo'], [$c['codigo'], $c['termo_exato'], $c['filiais'], $c['numregiao'], $c['situacao']]);

        $this->fonte->chamadas = [];
        config(['mcp.cliente.estoque_filiais' => [], 'mcp.cliente.regiao_preco' => null]);
        $tools->produto('1001');
        $c = $this->chamada('estoque_produto');
        $this->assertSame([1001, null, null], [$c['codigo'], $c['filiais'], $c['numregiao']]);
    }

    public function test_estoque_resumo_totais_e_margem(): void
    {
        $this->fonte->respostas['estoque_resumo'] = [[
            'codigo' => '1', 'nome' => 'MERCEARIA', 'produtos' => '40', 'com_estoque' => '35', 'negativos' => '2', 'sem_preco' => '1',
            'estoque' => '900', 'disponivel' => '850', 'valor_custo' => '7500', 'valor_venda' => '10000',
            'total_grupos' => '12', 'total_valor_custo' => '30000', 'total_valor_venda' => '40000',
        ]];

        $r = app(EstoqueTools::class)->resumo(limite: 5, situacao: 'com_estoque');
        $this->assertSame('departamento', $this->chamada('estoque_resumo')['agrupar_por']);
        $this->assertSame(5, $this->chamada('estoque_resumo')['limite']);
        $this->assertSame(['grupos' => 12, 'valor_custo' => 30000.0, 'valor_venda' => 40000.0, 'margem_potencial' => 10000.0, 'percentual_margem' => 25.0], $r['total']);
        $this->assertSame(2500.0, $r['grupos'][0]['margem_potencial']);
        $this->assertSame(1, $r['grupos'][0]['sem_preco']);

        $this->expectException(InvalidArgumentException::class);
        app(EstoqueTools::class)->resumo('marca');
    }
}

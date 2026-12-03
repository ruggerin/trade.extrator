<?php

namespace Tests\Unit;

use App\Erp\Mapeador;
use Tests\TestCase;

class MapeadorTest extends TestCase
{
    public function test_tipos_e_campos_vazios_fora(): void
    {
        $item = Mapeador::item('produtos', [
            'CODIGO_EXTERNO' => ' 001234 ',
            'DESCRICAO' => 'Arroz 5kg  ',
            'CODIGO_BARRAS' => '7891234567895',
            'PRECO_TABELA' => '12,50',
            'DESCONTO_MAXIMO_PCT' => '.5',
            'MULTIPLO_VENDA' => 6,
            'ACEITA_FRACAO' => 'N',
            'ATIVO' => 'S',
            'MARCA' => '   ',
            'PESO_KG' => null,
        ]);

        $this->assertSame([
            'codigo_externo' => '001234',
            'descricao' => 'Arroz 5kg',
            'codigo_barras' => '7891234567895',
            'preco_tabela' => 12.5,
            'desconto_maximo_pct' => 0.5,
            'multiplo_venda' => 6.0,
            'aceita_fracao' => false,
            'ativo' => true,
        ], $item);
    }

    public function test_loja_junta_os_vendedores_e_cobranca_os_planos(): void
    {
        $loja = Mapeador::item('lojas', ['CODIGO_EXTERNO' => '10', 'VENDEDOR_1' => '374', 'VENDEDOR_2' => '374', 'VENDEDOR_3' => null, 'CEP' => '69000000']);
        $this->assertSame(['codigo_externo' => '10', 'cep' => '69000000', 'vendedores' => ['374']], $loja);

        $cobranca = Mapeador::item('cobrancas', ['CODIGO_EXTERNO' => 'BK', 'PLANOS' => '030|045|']);
        $this->assertSame(['030', '045'], $cobranca['planos']);
    }

    public function test_rota_manda_dias_em_lista_mesmo_vazia_e_a_proxima_visita_como_data(): void
    {
        $semanal = Mapeador::item('rotas', ['CODIGO_EXTERNO_VENDEDOR' => '0374', 'CODIGO_EXTERNO_LOJA' => '010', 'DIAS' => 'QUI|SEG', 'PROXIMA_VISITA' => null, 'ATIVO' => 'S']);
        $this->assertSame(['codigo_externo_vendedor' => '0374', 'codigo_externo_loja' => '010', 'dias' => ['QUI', 'SEG'], 'ativo' => true], $semanal);

        // Quinzenal: sem dia semanal (lista vazia tira a semanal do par) e com a data pronta do Winthor.
        $quinzenal = Mapeador::item('rotas', ['CODIGO_EXTERNO_VENDEDOR' => '374', 'CODIGO_EXTERNO_LOJA' => '10', 'DIAS' => null, 'PROXIMA_VISITA' => '2026-12-07 00:00:00', 'ATIVO' => 'S']);
        $this->assertSame([], $quinzenal['dias']);
        $this->assertSame('2026-12-07', $quinzenal['proxima_visita']);
    }

    public function test_meta_leva_os_previstos_com_tipo_e_sem_os_itens_vazios(): void
    {
        $meta = Mapeador::item('metas', ['CODIGO_EXTERNO_VENDEDOR' => '0374', 'PERIODO' => '2026-11', 'TIPO' => 'DEPARTAMENTO', 'DEPARTAMENTO' => 'MERCEARIA',
            'SECAO' => null, 'CODIGO_EXTERNO_PRODUTO' => null, 'VALOR_PREVISTO' => '150000,5', 'POSITIVACAO_PREVISTA' => '80', 'MIX_PREVISTO' => null, 'ATIVO' => 'S']);
        $this->assertSame(['codigo_externo_vendedor' => '0374', 'periodo' => '2026-11', 'tipo' => 'DEPARTAMENTO', 'departamento' => 'MERCEARIA',
            'valor_previsto' => 150000.5, 'positivacao_prevista' => 80, 'ativo' => true], $meta);
    }

    public function test_titulo_aberto_vai_com_pago_em_vazio_e_pago_com_a_data(): void
    {
        $aberto = Mapeador::item('titulos', ['CODIGO_EXTERNO' => '88421-1', 'CODIGO_EXTERNO_LOJA' => '10', 'VENCIMENTO' => '2026-10-12 00:00:00', 'VALOR' => '620,00', 'PAGO_EM' => null]);
        $this->assertSame(['codigo_externo' => '88421-1', 'codigo_externo_loja' => '10', 'vencimento' => '2026-10-12', 'valor' => 620.0, 'pago_em' => ''], $aberto);

        $pago = Mapeador::item('titulos', ['CODIGO_EXTERNO' => '88421-1', 'PAGO_EM' => '2026-11-20 00:00:00']);
        $this->assertSame('2026-11-20', $pago['pago_em']);
    }

    public function test_campos_comerciais_da_fase_a(): void
    {
        $plano = Mapeador::item('planos-pagamento', ['CODIGO_EXTERNO' => '030', 'COLUNA_PRECO' => '5', 'TIPO' => 'A_PRAZO', 'FILIAIS' => '1|6']);
        $this->assertSame(['codigo_externo' => '030', 'coluna_preco' => 5, 'tipo' => 'A_PRAZO', 'filiais' => ['1', '6']], $plano);

        // Amarração apagada no ERP: lista vazia vai, para o Horus limpar.
        $loja = Mapeador::item('lojas', ['CODIGO_EXTERNO' => '10', 'FILIAL' => '01', 'REGIAO' => '2', 'PLANOS_PERMITIDOS' => null]);
        $this->assertSame(['codigo_externo' => '10', 'filial' => '01', 'regiao' => '2', 'planos_permitidos' => []], $loja);

        $preco = Mapeador::item('precos', ['CODIGO_EXTERNO_PRODUTO' => 'P1', 'REGIAO' => '1', 'PRECO_1' => '1,744215', 'PRECO_2' => null]);
        $this->assertSame(['codigo_externo_produto' => 'P1', 'regiao' => '1', 'preco_1' => 1.744215], $preco);

        $credito = Mapeador::item('creditos', ['CODIGO_EXTERNO_LOJA' => '10', 'BLOQUEADO' => 'S', 'TITULOS_VENCIDOS_QTD' => '3']);
        $this->assertSame(['codigo_externo_loja' => '10', 'bloqueado' => true, 'titulos_vencidos_qtd' => 3], $credito);

        $filial = Mapeador::item('produtos-filiais', ['CODIGO_EXTERNO_PRODUTO' => 'P1', 'FILIAL' => '6', 'ESTOQUE_DISPONIVEL' => '12,5', 'VENDA_BLOQUEADA' => 'N']);
        $this->assertSame(['codigo_externo_produto' => 'P1', 'filial' => '6', 'estoque_disponivel' => 12.5, 'venda_bloqueada' => false], $filial);
    }

    public function test_pedidos_agrupa_os_itens_de_cada_pedido(): void
    {
        $linhas = [
            ['NUMERO_PEDIDO' => '1', 'DATA_PEDIDO' => '2026-11-20 00:00:00', 'VALOR_TOTAL' => '20', 'ITEM_CODIGO_EXTERNO_PRODUTO' => 'P1', 'ITEM_QUANTIDADE' => '2', 'ITEM_PRECO_UNITARIO' => '5'],
            ['NUMERO_PEDIDO' => '1', 'DATA_PEDIDO' => '2026-11-20 00:00:00', 'VALOR_TOTAL' => '20', 'ITEM_CODIGO_EXTERNO_PRODUTO' => 'P2', 'ITEM_QUANTIDADE' => '1', 'ITEM_PRECO_UNITARIO' => '10'],
            (object) ['NUMERO_PEDIDO' => '2', 'DATA_PEDIDO' => '2026-11-21', 'VALOR_TOTAL' => '-7,5', 'ITEM_CODIGO_EXTERNO_PRODUTO' => 'P1', 'ITEM_QUANTIDADE' => '1'],
        ];

        $pedidos = iterator_to_array(Mapeador::pedidos($linhas), false);

        $this->assertCount(2, $pedidos);
        $this->assertSame('2026-11-20', $pedidos[0]['data_pedido']);
        $this->assertSame(['P1', 'P2'], array_column($pedidos[0]['itens'], 'codigo_externo_produto'));
        $this->assertSame(-7.5, $pedidos[1]['valor_total']);
        $this->assertSame([['codigo_externo_produto' => 'P1', 'quantidade' => 1.0]], $pedidos[1]['itens']);
    }
}

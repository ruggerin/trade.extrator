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

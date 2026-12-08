<?php

namespace Tests\Unit;

use App\Erp\Winthor\AcompanhamentoWinthor;
use App\Erp\Winthor\WinthorFonte;
use Tests\TestCase;

/**
 * Comissão prevista (docs/163 no repositório do Horus): % do produto, do vendedor e do item do
 * pedido, atrás de ERP_COMISSAO (desligado por padrão), com as consultas "A VALIDAR NO WINTHOR".
 * Dados inventados.
 */
class ComissaoExtratorTest extends TestCase
{
    public function test_desligado_por_padrao(): void
    {
        $this->assertFalse((bool) config('extrator.erp.comissao'));
    }

    public function test_consultas_existem_e_estao_marcadas_a_validar(): void
    {
        $pasta = resource_path('sql/winthor');
        foreach (['comissao/produtos.sql', 'comissao/vendedores.sql', 'pedidos-venda/comissao-itens.sql'] as $arquivo) {
            $conteudo = (string) file_get_contents($pasta.'/'.$arquivo);
            $this->assertStringContainsString('A VALIDAR NO WINTHOR', $conteudo, $arquivo);
            $this->assertStringContainsString('ERP_COMISSAO', $conteudo, $arquivo);
        }
        $produtos = WinthorFonte::daConfiguracao()->consulta('comissao'.DIRECTORY_SEPARATOR.'produtos');
        $this->assertStringContainsString('AS PERCENTUAL_COMISSAO', $produtos);
        $this->assertStringContainsString('AS CODIGO_EXTERNO', $produtos);
        // O cadastro de produtos validado não muda: a comissão fica na consulta separada.
        $this->assertStringNotContainsStringIgnoringCase('PCOMREP', WinthorFonte::daConfiguracao()->consulta('produtos'));
        $this->assertStringNotContainsStringIgnoringCase('PERCOM', (string) file_get_contents($pasta.'/pedidos-venda/itens.sql'));
    }

    public function test_percentual_entra_no_item_pelo_codigo(): void
    {
        $mapa = ['P1' => 2.5];
        $this->assertSame(['codigo_externo' => 'P1', 'descricao' => 'Arroz', 'percentual_comissao' => 2.5], WinthorFonte::comPercentual(['codigo_externo' => 'P1', 'descricao' => 'Arroz'], $mapa));
        // Sem % para o código: vai como antes, sem o campo (a API não mexe).
        $this->assertSame(['codigo_externo' => 'P2', 'descricao' => 'Feijão'], WinthorFonte::comPercentual(['codigo_externo' => 'P2', 'descricao' => 'Feijão'], $mapa));
    }

    public function test_falha_da_consulta_segue_sem_percentual(): void
    {
        // Pasta sem a consulta de comissão (pasta própria do cliente): não derruba, devolve vazio.
        $fonte = new WinthorFonte(sys_get_temp_dir().'/sem-consultas-'.uniqid(), 'winthor', [], true);
        $this->assertSame([], $fonte->percentuais('produtos'));
    }

    public function test_percom_por_produto(): void
    {
        $r = AcompanhamentoWinthor::percentuaisPorProduto([
            ['CODPROD' => '35041', 'NUMSEQ' => 1, 'PERCOM' => 5],
            ['CODPROD' => '35042', 'NUMSEQ' => 2, 'PERCOM' => 3],
            ['CODPROD' => '35042', 'NUMSEQ' => 3, 'PERCOM' => 3.0],
            // Percentuais diferentes no mesmo produto: vazio (não se escolhe).
            ['CODPROD' => '35043', 'NUMSEQ' => 4, 'PERCOM' => 2],
            ['CODPROD' => '35043', 'NUMSEQ' => 5, 'PERCOM' => 4],
            ['CODPROD' => '35044', 'NUMSEQ' => 6, 'PERCOM' => 150],
        ]);
        $this->assertSame(['35041' => 5.0, '35042' => 3.0, '35043' => null, '35044' => null], $r);
    }

    public function test_payload_do_acompanhamento_leva_o_percentual_so_com_a_consulta(): void
    {
        $pedido = ['uuid' => 'u-1', 'itens' => [
            ['codigo_externo_produto' => '35041', 'quantidade' => 12],
            ['codigo_externo_produto' => '35042', 'quantidade' => 6],
        ]];
        $linhas = [
            ['CODPROD' => '35041', 'NUMSEQ' => 1, 'QT' => 12, 'QTFALTA' => 0, 'CORTE' => null, 'POSICAO' => 'L', 'NUMNOTA' => null, 'DTFAT' => null],
            ['CODPROD' => '35042', 'NUMSEQ' => 2, 'QT' => 6, 'QTFALTA' => 0, 'CORTE' => null, 'POSICAO' => 'L', 'NUMNOTA' => null, 'DTFAT' => null],
        ];

        // Desligado (sem a chave `comissao`, como o extrator de antes): o item não ganha o campo.
        $sem = AcompanhamentoWinthor::payload($pedido, ['itens' => $linhas, 'pedido' => null, 'motivos' => []], null);
        $this->assertArrayNotHasKey('percentual_comissao_erp', $sem['itens'][0]);

        $com = AcompanhamentoWinthor::payload($pedido, ['itens' => $linhas, 'pedido' => null, 'motivos' => [], 'comissao' => [
            ['CODPROD' => '35041', 'NUMSEQ' => 1, 'PERCOM' => 5],
        ]], null);
        $this->assertSame(5.0, $com['itens'][0]['percentual_comissao_erp']);
        // Produto sem linha na consulta: sem o campo (a API não mexe).
        $this->assertArrayNotHasKey('percentual_comissao_erp', $com['itens'][1]);
    }
}

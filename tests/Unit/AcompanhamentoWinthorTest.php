<?php

namespace Tests\Unit;

use App\Erp\Winthor\AcompanhamentoWinthor;
use App\Erp\Winthor\PedidosWinthor;
use Tests\TestCase;

/**
 * Linhas das consultas pedidos-venda/*.sql → item do PUT /pedidos-venda/acompanhamento (docs/141).
 * Dados inventados.
 */
class AcompanhamentoWinthorTest extends TestCase
{
    private function pedido(): array
    {
        return ['uuid' => 'u-1', 'itens' => [
            ['codigo_externo_produto' => '35041', 'quantidade' => 12],
            ['codigo_externo_produto' => '35042', 'quantidade' => 6],
            ['codigo_externo_produto' => '35043', 'quantidade' => 3],
        ]];
    }

    private function linha(string $codprod, float $qt, array $extra = []): array
    {
        return array_replace(['CODPROD' => $codprod, 'NUMSEQ' => 1, 'QT' => $qt, 'QTFALTA' => 0, 'CORTE' => null, 'POSICAO' => 'F', 'NUMNOTA' => 88001, 'DTFAT' => '2026-12-07 00:00:00'], $extra);
    }

    public function test_faturado_com_corte_parcial_produto_fora_e_nota(): void
    {
        $item = AcompanhamentoWinthor::payload($this->pedido(), [
            'itens' => [
                $this->linha('35041', 12),
                $this->linha('35042', 3, ['NUMSEQ' => 2, 'CORTE' => 'S']),
                $this->linha('35042', 1, ['NUMSEQ' => 3]),
            ],
            'pedido' => ['POSICAO' => 'F'],
            'motivos' => [],
        ], null);

        $this->assertSame('u-1', $item['uuid']);
        $this->assertArrayNotHasKey('criticas', $item);
        $this->assertSame([
            ['codigo_externo_produto' => '35041', 'quantidade_atendida' => 12.0, 'quantidade_faturada' => 12.0, 'quantidade_cortada' => 0.0,
                'motivo' => null, 'motivo_codigo' => null, 'numero_nf' => '88001', 'data_nf' => '2026-12-07'],
            // Duas linhas do mesmo produto somam: 4 de 6, corte marcado no Winthor.
            ['codigo_externo_produto' => '35042', 'quantidade_atendida' => 4.0, 'quantidade_faturada' => 4.0, 'quantidade_cortada' => 2.0,
                'motivo' => 'Corte no Winthor', 'motivo_codigo' => 'CORTE', 'numero_nf' => '88001', 'data_nf' => '2026-12-07'],
            // Não está na PCPEDI: cortado inteiro.
            ['codigo_externo_produto' => '35043', 'quantidade_atendida' => 0.0, 'quantidade_faturada' => 0.0, 'quantidade_cortada' => 3.0,
                'motivo' => AcompanhamentoWinthor::SEM_PEDIDO_NO_WINTHOR, 'motivo_codigo' => 'NAO_IMPORTADO', 'numero_nf' => '88001', 'data_nf' => '2026-12-07'],
        ], $item['itens']);
    }

    public function test_antes_de_faturar_sem_nota_e_motivo_da_consulta_de_motivos_vence(): void
    {
        $item = AcompanhamentoWinthor::payload($this->pedido(), [
            'itens' => [
                $this->linha('35041', 10, ['POSICAO' => 'L', 'QTFALTA' => 2]),
                $this->linha('35042', 6, ['POSICAO' => 'L']),
                $this->linha('35043', 1, ['POSICAO' => 'L', 'QTFALTA' => 2]),
            ],
            'pedido' => ['POSICAO' => 'L'],
            'motivos' => [['CODPROD' => '35043', 'CODMOTIVO' => 7, 'MOTIVO' => 'Avaria no depósito']],
        ], null);

        $itens = collect($item['itens'])->keyBy('codigo_externo_produto');
        $this->assertSame([10.0, null, 2.0, 'Falta no Winthor', 'FALTA', null], [
            $itens['35041']['quantidade_atendida'], $itens['35041']['quantidade_faturada'], $itens['35041']['quantidade_cortada'],
            $itens['35041']['motivo'], $itens['35041']['motivo_codigo'], $itens['35041']['numero_nf'],
        ]);
        $this->assertSame([0.0, null], [$itens['35042']['quantidade_cortada'], $itens['35042']['motivo']]);
        $this->assertSame(['Avaria no depósito', '7'], [$itens['35043']['motivo'], $itens['35043']['motivo_codigo']]);
    }

    public function test_criticas_da_fila_do_bloqueio_e_do_cancelamento(): void
    {
        $bloqueado = AcompanhamentoWinthor::payload($this->pedido(), [
            'itens' => [],
            'pedido' => ['POSICAO' => 'B', 'MOTIVOPOSICAO' => 'Limite de crédito excedido', 'CODMOTIVO' => 12, 'BLOQFINANCEIRO' => 'S', 'BLOQCOMERCIAL' => 'N'],
            'motivos' => [],
        ], ['importado' => 2, 'numped' => '900', 'observacao' => ' Cliente com título vencido ']);

        $this->assertArrayNotHasKey('itens', $bloqueado);
        $this->assertSame([
            ['chave' => 'PCPEDCFV.OBSERVACAO_PC:'.md5('Cliente com título vencido'), 'nivel' => 'ALERTA', 'mensagem' => 'Cliente com título vencido'],
            ['chave' => 'PCPEDC.POSICAO:B:12:'.md5('Limite de crédito excedido'), 'nivel' => 'ALERTA', 'codigo' => '12',
                'mensagem' => 'Pedido bloqueado no Winthor (financeiro): Limite de crédito excedido.'],
        ], $bloqueado['criticas']);

        // Mesma entrada = mesmas chaves: o reenvio cai nas mesmas críticas no Horus.
        $this->assertSame($bloqueado, AcompanhamentoWinthor::payload($this->pedido(), [
            'itens' => [],
            'pedido' => ['POSICAO' => 'B', 'MOTIVOPOSICAO' => 'Limite de crédito excedido', 'CODMOTIVO' => 12, 'BLOQFINANCEIRO' => 'S', 'BLOQCOMERCIAL' => 'N'],
            'motivos' => [],
        ], ['importado' => 2, 'numped' => '900', 'observacao' => ' Cliente com título vencido ']));

        // Cancelado: crítica ERRO e os itens não vão (não é corte).
        $cancelado = AcompanhamentoWinthor::payload($this->pedido(), [
            'itens' => [$this->linha('35041', 12, ['POSICAO' => 'C'])],
            'pedido' => ['POSICAO' => 'C', 'MOTIVOPOSICAO' => null, 'CODMOTIVO' => null],
            'motivos' => [],
        ], ['importado' => PedidosWinthor::REJEITADO, 'numped' => null, 'observacao' => 'Plano de pagamento inválido']);
        $this->assertArrayNotHasKey('itens', $cancelado);
        $this->assertSame(['ERRO', 'ERRO'], array_column($cancelado['criticas'], 'nivel'));
        $this->assertSame('Pedido cancelado no Winthor.', $cancelado['criticas'][1]['mensagem']);
        $this->assertArrayNotHasKey('codigo', $cancelado['criticas'][1]);
    }

    public function test_sem_nada_no_winthor_nao_manda(): void
    {
        $this->assertNull(AcompanhamentoWinthor::payload($this->pedido(), ['itens' => [], 'pedido' => null, 'motivos' => []], null));
        $this->assertNull(AcompanhamentoWinthor::payload($this->pedido(), ['itens' => [], 'pedido' => ['POSICAO' => 'L'], 'motivos' => []],
            ['importado' => 4, 'numped' => '900', 'observacao' => null]));
    }
}

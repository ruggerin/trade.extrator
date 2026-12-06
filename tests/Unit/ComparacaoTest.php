<?php

namespace Tests\Unit;

use App\Sincronizacao\Comparacao;
use App\Sincronizacao\Estado;
use PHPUnit\Framework\TestCase;

/**
 * Comparacao (chamado #35): mesma conta de antes, com o item lido saindo do retrato em vez de ficar
 * nas duas listas, e o retrato gravado item a item.
 */
class ComparacaoTest extends TestCase
{
    private function assinatura(array $item): string
    {
        return md5(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function test_novos_mudados_iguais_sumidos_e_recusados(): void
    {
        $a = ['codigo_externo' => '1', 'nome' => 'A'];
        $b = ['codigo_externo' => '2', 'nome' => 'B'];
        $sumiu = ['codigo_externo' => '3', 'nome' => 'C'];
        $retrato = ['1' => $this->assinatura($a), '2' => $this->assinatura($b), '3' => $this->assinatura($sumiu)];

        $bMudou = ['codigo_externo' => '2', 'nome' => 'B2'];
        $novo = ['codigo_externo' => '4', 'nome' => 'D'];
        $novoRecusado = ['codigo_externo' => '5', 'nome' => 'E'];
        $c = new Comparacao(['codigo_externo'], $retrato);
        $enviados = iterator_to_array($c->filtrar([$a, $bMudou, $novo, $novoRecusado]), false);

        $this->assertSame([$bMudou, $novo, $novoRecusado], $enviados);
        $this->assertSame(1, $c->semMudanca());
        $this->assertSame(0, $c->semMudanca(true));
        $this->assertSame(['3'], $c->sumidos());
        $this->assertSame(3, $c->totalRetrato());
        $this->assertSame(['codigo_externo' => '3', 'ativo' => false], $c->inativo('3'));

        // Recusados: o mudado volta à assinatura antiga; o novo sai. Sumido retido continua.
        $novoRetrato = $c->retratoNovo([$c->chave($bMudou), $c->chave($novoRecusado)], false);
        $this->assertSame([
            '1' => $this->assinatura($a),
            '2' => $this->assinatura($b),
            '4' => $this->assinatura($novo),
            '3' => $this->assinatura($sumiu),
        ], $novoRetrato);
    }

    public function test_sumido_inativado_sai_e_completa_manda_tudo(): void
    {
        $a = ['codigo_externo' => '1', 'nome' => 'A'];
        $c = new Comparacao(['codigo_externo'], ['1' => $this->assinatura($a), '9' => 'x']);

        $this->assertSame([$a], iterator_to_array($c->filtrar([$a], true), false));
        $this->assertSame(['1' => $this->assinatura($a)], $c->retratoNovo([$c->chave($a)], true));
    }

    public function test_chave_repetida_na_leitura_compara_com_o_retrato_original(): void
    {
        $a = ['codigo_externo' => '1', 'nome' => 'A'];
        $a2 = ['codigo_externo' => '1', 'nome' => 'A2'];
        $c = new Comparacao(['codigo_externo'], ['1' => $this->assinatura($a)]);

        // Igual, depois diferente: o segundo vai; recusado, volta ao do retrato.
        $this->assertSame([$a2], iterator_to_array($c->filtrar([$a, $a2]), false));
        $this->assertSame(0, $c->semMudanca());
        $this->assertSame([], $c->sumidos());
        $this->assertSame(['1' => $this->assinatura($a)], $c->retratoNovo([$c->chave($a2)], true));

        // Diferente, depois igual de novo: conta como sem mudança no fim.
        $c = new Comparacao(['codigo_externo'], ['1' => $this->assinatura($a)]);
        $this->assertSame([$a2], iterator_to_array($c->filtrar([$a2, $a]), false));
        $this->assertSame(1, $c->semMudanca());
    }

    public function test_chave_numerica_e_composta(): void
    {
        $item = ['codigo_externo_vendedor' => '10', 'codigo_externo_loja' => '20', 'dias' => ['SEG']];
        $c = new Comparacao(['codigo_externo_vendedor', 'codigo_externo_loja'], ['10 × 21' => 'velho']);
        iterator_to_array($c->filtrar([$item]));

        $this->assertSame(['10 × 21'], $c->sumidos());
        $this->assertSame(['codigo_externo_vendedor' => '10', 'codigo_externo_loja' => '21', 'ativo' => false], $c->inativo('10 × 21'));

        // Chave só com dígitos vira índice inteiro no array do PHP: sumidos() devolve texto.
        $c = new Comparacao(['codigo_externo'], ['123' => 'velho']);
        iterator_to_array($c->filtrar([]));
        $this->assertSame(['123'], $c->sumidos());
    }

    public function test_retrato_grande_sem_copias_e_gravado_item_a_item(): void
    {
        $n = 150000;
        $itens = function () use ($n) {
            for ($i = 1; $i <= $n; $i++) {
                yield ['codigo_externo' => (string) $i, 'nome' => "Loja {$i}"];
            }
        };
        $retrato = [];
        foreach ($itens() as $item) {
            $retrato[$item['codigo_externo']] = $this->assinatura($item);
        }

        $base = memory_get_usage();
        memory_reset_peak_usage();
        $c = new Comparacao(['codigo_externo'], $retrato);
        unset($retrato);
        foreach ($c->filtrar($itens()) as $_) {
            $this->fail('nada mudou');
        }
        $this->assertSame($n, $c->semMudanca());
        $novo = $c->retratoNovo([], true);
        $pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-comparacao-'.uniqid();
        (new Estado($pasta))->gravarRetrato('lojas', $novo);
        $pico = memory_get_peak_usage() - $base;

        // Medido em 06/12: ~6 MB agora; ~23 MB antes (retrato + leitura + as cópias das duas + o
        // JSON inteiro em texto). Com 128 MB, a conta antiga estourava perto de 800 mil itens.
        $this->assertLessThan(14 * 1024 * 1024, $pico, 'pico de '.round($pico / 1048576, 1).' MB');
        $this->assertCount($n, $novo);
        $this->assertSame($novo, (new Estado($pasta))->retrato('lojas'));
    }

    public function test_retrato_vazio_e_gravado_e_lido(): void
    {
        $pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-comparacao-'.uniqid();
        $estado = new Estado($pasta);
        $estado->gravarRetrato('x', []);
        $this->assertSame([], $estado->retrato('x'));
        $estado->gravarRetrato('x', ['1' => 'a', 'Ação × 2' => 'b']);
        $this->assertSame(['1' => 'a', 'Ação × 2' => 'b'], $estado->retrato('x'));
    }

    public function test_trava_da_rota_e_exclusiva_e_solta(): void
    {
        $estado = new Estado(sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-trava-'.uniqid());

        $soltar = $estado->travar('pedidos');
        $this->assertNotNull($soltar);
        $this->assertNull($estado->travar('pedidos'));
        $this->assertNotNull($outra = $estado->travar('entregas'));
        $soltar();
        $this->assertNotNull($estado->travar('pedidos'));
        $outra();
    }
}

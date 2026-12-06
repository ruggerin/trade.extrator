<?php

namespace Tests\Unit;

use App\Horus\ResultadoEnvio;
use PHPUnit\Framework\TestCase;

/**
 * Chamado #35: com centenas de milhares de recusados (títulos de lojas que não chegaram ao Horus) o
 * resultado não pode guardar cada item. Os recusados de cada lote vão para `$aoRecusar` na hora;
 * aqui ficam a contagem e uma amostra.
 */
class ResultadoEnvioTest extends TestCase
{
    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} resposta do Horus e o lote */
    private function loteTodoRecusado(int $inicio, int $tamanho): array
    {
        $lote = [];
        $resultados = [];
        for ($i = 1; $i <= $tamanho; $i++) {
            $codigo = 'T'.($inicio + $i);
            $lote[] = ['codigo_externo' => $codigo, 'valor' => 10.0];
            $resultados[] = ['item' => $i, 'codigo_externo' => $codigo, 'result' => 'error', 'message' => 'Loja não encontrada.'];
        }

        return [['total' => $tamanho, 'created' => 0, 'errors' => $tamanho, 'results' => $resultados], $lote];
    }

    public function test_recusados_vao_por_lote_para_quem_grava_e_so_a_amostra_fica(): void
    {
        $recebidos = [];
        $resultado = new ResultadoEnvio('titulos', function (array $recusados) use (&$recebidos) {
            $recebidos[] = count($recusados);
        });

        $lotes = 3;
        $tamanho = 5000;
        for ($n = 0; $n < $lotes; $n++) {
            $resultado->somar(...$this->loteTodoRecusado($n * $tamanho, $tamanho));
        }
        $resultado->somar(['total' => 1, 'created' => 1, 'results' => []], [['codigo_externo' => 'OK']]);

        $this->assertSame([$tamanho, $tamanho, $tamanho], $recebidos);
        $this->assertSame($lotes * $tamanho, $resultado->totalRecusados);
        $this->assertCount(ResultadoEnvio::AMOSTRA_RECUSADOS, $resultado->recusados);
        $this->assertSame(['codigo' => 'T1', 'mensagem' => 'Loja não encontrada.', 'item' => ['codigo_externo' => 'T1', 'valor' => 10.0]], $resultado->recusados[0]);
        $this->assertStringContainsString('15001 enviados, 1 criados, 0 atualizados, 0 sem mudança, 15000 recusados', $resultado->resumo());
    }

    public function test_juntar_soma_a_contagem_e_completa_a_amostra_sem_passar_do_limite(): void
    {
        $a = new ResultadoEnvio('lojas');
        $a->somar(...$this->loteTodoRecusado(0, 600));
        $b = new ResultadoEnvio('lojas');
        $b->somar(...$this->loteTodoRecusado(600, 900));

        $a->juntar($b);

        $this->assertSame(1500, $a->totalRecusados);
        $this->assertCount(ResultadoEnvio::AMOSTRA_RECUSADOS, $a->recusados);
        $this->assertSame('T1000', $a->recusados[999]['codigo']);
    }
}

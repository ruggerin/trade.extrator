<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rotas comparadas: só vai ao Horus o que é novo ou mudou desde a última execução, e o que sumiu do
 * ERP vai como inativo — com trava para sumiço grande (consulta quebrada não derruba o cadastro).
 */
class SincronizacaoComparadaTest extends TestCase
{
    /** @var list<array<string, mixed>> o que a consulta do ERP devolve agora */
    public array $erp = [];

    /** @var list<list<array<string, mixed>>> itens de cada PUT que chegou ao Horus */
    private array $lotes = [];

    /** @var list<string> códigos que o Horus recusa */
    private array $recusar = [];

    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-comparada-'.uniqid();
        Http::fake(function (Request $r) {
            $itens = $r['items'];
            $this->lotes[] = $itens;
            $results = [];
            foreach ($itens as $i => $item) {
                $recusado = in_array($item['codigo_externo'] ?? null, $this->recusar, true);
                $results[] = ['item' => $i + 1, 'codigo_externo' => $item['codigo_externo'] ?? null, 'result' => $recusado ? 'error' : 'updated', 'message' => $recusado ? 'Recusado.' : null];
            }

            return Http::response(['total' => count($itens), 'updated' => count($itens), 'results' => $results]);
        });
    }

    private function sincronizar(array $opcoes = []): \App\Horus\ResultadoEnvio
    {
        $teste = $this;
        $fonte = new class($teste) implements FonteErp
        {
            public function __construct(private $teste) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                return $this->teste->erp;
            }
        };
        $lotes = count($this->lotes);
        $sincronizador = new Sincronizador(
            $fonte,
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new Estado($this->pasta),
            [
                'lojas' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
                'rotas' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo_vendedor', 'codigo_externo_loja'], 'sumido_inativa' => true],
                'creditos' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo_loja']],
            ],
        );
        $resultado = $sincronizador->sincronizar($opcoes['rota'] ?? 'lojas', $opcoes['completa'] ?? false, $opcoes['simular'] ?? false, $opcoes['inativar'] ?? false);
        $this->ultimos = array_merge(...array_slice($this->lotes, $lotes) ?: [[]]);

        return $resultado;
    }

    /** @var list<array<string, mixed>> itens mandados na última sincronização */
    private array $ultimos = [];

    private function lojas(int $quantas, array $trocar = []): array
    {
        return array_map(fn ($n) => ['codigo_externo' => (string) $n, 'fantasia' => $trocar[$n] ?? "Loja {$n}", 'ativo' => true], range(1, $quantas));
    }

    public function test_so_manda_o_que_mudou_e_inativa_o_que_sumiu(): void
    {
        $this->erp = $this->lojas(20);
        $this->assertSame(20, $this->sincronizar()->total);

        // Nada mudou: nada vai.
        $resultado = $this->sincronizar();
        $this->assertSame([0, 20], [$resultado->total, $resultado->iguais]);
        $this->assertSame([], $this->ultimos);

        // Loja 3 mudou, a 21 é nova, a 20 sumiu.
        $this->erp = array_merge(array_slice($this->lojas(19, [3 => 'Loja Três']), 0), [['codigo_externo' => '21', 'fantasia' => 'Nova', 'ativo' => true]]);
        $resultado = $this->sincronizar();
        $this->assertSame([
            ['codigo_externo' => '3', 'fantasia' => 'Loja Três', 'ativo' => true],
            ['codigo_externo' => '21', 'fantasia' => 'Nova', 'ativo' => true],
            ['codigo_externo' => '20', 'ativo' => false],
        ], $this->ultimos);
        $this->assertSame([1, 18], [$resultado->inativados, $resultado->iguais]);

        // A inativada saiu do retrato: não vai de novo; se voltar ao ERP, vai como nova.
        $this->sincronizar();
        $this->assertSame([], $this->ultimos);
    }

    public function test_recusado_vai_de_novo_e_simulacao_nao_grava_o_retrato(): void
    {
        $this->erp = $this->lojas(3);
        $this->recusar = ['2'];
        $this->sincronizar();

        $this->recusar = [];
        $this->sincronizar();
        $this->assertSame(['2'], array_column($this->ultimos, 'codigo_externo'));

        $this->erp = $this->lojas(3, [1 => 'Mudou']);
        $this->sincronizar(['simular' => true]);
        $this->sincronizar(['simular' => true]);
        $this->assertSame(['1'], array_column($this->ultimos, 'codigo_externo'));

        // Completa manda tudo, mudado ou não.
        $this->assertSame(3, $this->sincronizar(['completa' => true])->total);
    }

    public function test_sumico_grande_nao_inativa_sem_confirmacao(): void
    {
        $this->erp = $this->lojas(100);
        $this->sincronizar();

        // Consulta quebrada: veio só um quarto.
        $this->erp = $this->lojas(25);
        $resultado = $this->sincronizar();
        $this->assertSame([75, 0], [$resultado->sumidosRetidos, $resultado->inativados]);
        $this->assertSame([], $this->ultimos);

        // Continua retido na próxima (o retrato guardou os sumidos) até alguém confirmar.
        $this->assertSame(75, $this->sincronizar()->sumidosRetidos);
        $resultado = $this->sincronizar(['inativar' => true]);
        $this->assertSame(75, $resultado->inativados);
        $this->assertCount(75, $this->ultimos);
        $this->assertSame([false], array_values(array_unique(array_column($this->ultimos, 'ativo'))));
        $this->assertSame(0, $this->sincronizar()->total);
    }

    public function test_chave_composta_e_rota_sem_ativo_so_esquece_o_sumido(): void
    {
        $this->erp = [
            ['codigo_externo_vendedor' => '374', 'codigo_externo_loja' => '10', 'dias' => ['SEG'], 'ativo' => true],
            ['codigo_externo_vendedor' => '374', 'codigo_externo_loja' => '11', 'dias' => ['TER'], 'ativo' => true],
        ];
        $this->sincronizar(['rota' => 'rotas']);
        $this->erp = [$this->erp[0]];
        $this->sincronizar(['rota' => 'rotas']);
        $this->assertSame([['codigo_externo_vendedor' => '374', 'codigo_externo_loja' => '11', 'ativo' => false]], $this->ultimos);

        // Crédito não tem `ativo` no Horus: o sumido não vai, e só sai do retrato.
        $this->erp = [['codigo_externo_loja' => '10', 'limite_credito' => 100.0], ['codigo_externo_loja' => '11', 'limite_credito' => 50.0]];
        $this->sincronizar(['rota' => 'creditos']);
        $this->erp = [$this->erp[0]];
        $this->assertSame(0, $this->sincronizar(['rota' => 'creditos'])->total);
        $this->erp[] = ['codigo_externo_loja' => '11', 'limite_credito' => 50.0];
        $this->assertSame(1, $this->sincronizar(['rota' => 'creditos'])->total);
    }
}

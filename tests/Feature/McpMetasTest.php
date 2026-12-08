<?php

namespace Tests\Feature;

use App\Erp\Winthor\MetasWinthor;
use App\Mcp\Metas\MetasTools;
use App\Services\Mcp\AcessoMcp;
use App\Services\Mcp\CatalogoMcp;
use App\Services\Mcp\GruposMcp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Meta do RCA no Winthor pelo MCP (tarefa #492). O Winthor é imitado no SQLite em memória com as
 * colunas que as tools usam: PCMETA, PCMETARCA, PCDIASUTEIS e PCUSUARI.
 */
class McpMetasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        config(['mcp.metas.gravar' => true, 'mcp.metas.codigo' => '61']);
        $this->app->bind(MetasWinthor::class, fn () => new MetasWinthor('sqlite', '61'));

        Schema::create('PCMETA', function ($t) {
            $t->integer('CODUSUR');
            $t->string('CODFILIAL');
            $t->string('DATA');
            $t->string('TIPOMETA');
            $t->integer('CODIGO')->nullable();
            $t->decimal('VLVENDAPREV', 14, 2)->nullable();
            $t->integer('CLIPOSPREV')->nullable();
        });
        Schema::create('PCMETARCA', function ($t) {
            $t->integer('CODUSUR');
            $t->string('DATA');
            $t->string('CODFILIAL');
            $t->decimal('VLVENDAPREV', 14, 2)->nullable();
        });
        Schema::create('PCDIASUTEIS', function ($t) {
            $t->string('CODFILIAL');
            $t->string('DATA');
            $t->string('DIAVENDAS');
        });
        Schema::create('PCUSUARI', function ($t) {
            $t->integer('CODUSUR');
        });

        foreach ([1019, 1215, 1250] as $codusur) {
            DB::table('PCUSUARI')->insert(['CODUSUR' => $codusur]);
        }
        // Dezembro/2026: 3 dias úteis de venda na filial 1 (e um sábado que não é de venda).
        foreach (['2026-12-01' => 'S', '2026-12-02' => 'S', '2026-12-05' => 'N', '2026-12-03' => 'S'] as $dia => $venda) {
            DB::table('PCDIASUTEIS')->insert(['CODFILIAL' => '1', 'DATA' => "{$dia} 00:00:00", 'DIAVENDAS' => $venda]);
        }
        DB::table('PCDIASUTEIS')->insert(['CODFILIAL' => '2', 'DATA' => '2026-12-04 00:00:00', 'DIAVENDAS' => 'S']);
    }

    private function tools(): MetasTools
    {
        return app(MetasTools::class);
    }

    private function rateio(int $codusur, string $filial = '1'): array
    {
        return DB::table('PCMETARCA')->where('CODUSUR', $codusur)->where('CODFILIAL', $filial)->orderBy('DATA')
            ->get()->map(fn ($l) => [substr($l->DATA, 0, 10), (float) $l->VLVENDAPREV])->all();
    }

    public function test_previa_nao_grava_e_mostra_o_rateio_com_os_centavos_no_ultimo_dia(): void
    {
        $r = $this->tools()->lancar('2026-12', '1', [['codusur' => 1019, 'vlvendaprev' => 100000, 'cliposprev' => 60]]);

        $this->assertFalse($r['gravado']);
        $this->assertSame(3, $r['dias_uteis']);
        $this->assertSame('2026-12-01 a 2026-12-03', $r['periodo']);
        $this->assertSame(33333.33, $r['rcas'][0]['valor_por_dia']);
        $this->assertSame(33333.34, $r['rcas'][0]['valor_ultimo_dia']);
        $this->assertNull($r['rcas'][0]['meta_atual']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $r['confirmacao']);
        $this->assertSame(0, DB::table('PCMETA')->count());
        $this->assertSame(0, DB::table('PCMETARCA')->count());
    }

    public function test_confirmar_grava_a_meta_e_o_rateio_que_soma_a_meta_do_mes(): void
    {
        $metas = [['codusur' => 1019, 'vlvendaprev' => 100000, 'cliposprev' => 60], ['codusur' => 1215, 'vlvendaprev' => 70000]];
        $codigo = $this->tools()->lancar('2026-12', '1', $metas)['confirmacao'];

        $r = $this->tools()->lancar('2026-12', '1', $metas, $codigo);

        $this->assertTrue($r['gravado']);
        $this->assertSame(170000.0, $r['total_mes']);
        $meta = DB::table('PCMETA')->where('CODUSUR', 1019)->sole();
        $this->assertSame(['2026-12-01 00:00:00', 'M', 61, 100000.0, 60], [$meta->DATA, $meta->TIPOMETA, (int) $meta->CODIGO, (float) $meta->VLVENDAPREV, (int) $meta->CLIPOSPREV]);
        $this->assertSame([['2026-12-01', 33333.33], ['2026-12-02', 33333.33], ['2026-12-03', 33333.34]], $this->rateio(1019));
        $this->assertSame(70000.0, round(array_sum(array_column($this->rateio(1215), 1)), 2));
        Storage::assertExists($r['copia_do_antes']);
    }

    public function test_relancar_atualiza_a_meta_e_refaz_o_mes_sem_duplicar_e_sem_tocar_outro_rca(): void
    {
        DB::table('PCMETA')->insert(['CODUSUR' => 1019, 'CODFILIAL' => '1', 'DATA' => '2026-12-01 00:00:00', 'TIPOMETA' => 'M', 'CODIGO' => 61, 'VLVENDAPREV' => 50000, 'CLIPOSPREV' => 40]);
        // Linha M fora do dia 1 (o C# não via): sai, e o mês fica com uma linha só.
        DB::table('PCMETA')->insert(['CODUSUR' => 1019, 'CODFILIAL' => '1', 'DATA' => '2026-12-15 00:00:00', 'TIPOMETA' => 'M', 'CODIGO' => 61, 'VLVENDAPREV' => 1, 'CLIPOSPREV' => null]);
        DB::table('PCMETARCA')->insert(['CODUSUR' => 1019, 'CODFILIAL' => '1', 'DATA' => '2026-12-10 00:00:00', 'VLVENDAPREV' => 999]);
        DB::table('PCMETARCA')->insert(['CODUSUR' => 1215, 'CODFILIAL' => '1', 'DATA' => '2026-12-01 00:00:00', 'VLVENDAPREV' => 123]);
        DB::table('PCMETARCA')->insert(['CODUSUR' => 1019, 'CODFILIAL' => '1', 'DATA' => '2026-11-30 00:00:00', 'VLVENDAPREV' => 777]);

        $metas = [['codusur' => 1019, 'vlvendaprev' => 90000]];
        $previa = $this->tools()->lancar('2026-12', '1', $metas);
        $this->assertSame(['vlvendaprev' => 50001.0, 'cliposprev' => 40], $previa['rcas'][0]['meta_atual']);
        $this->assertSame(['vlvendaprev' => 90000.0, 'cliposprev' => 40], $previa['rcas'][0]['meta_nova'], 'sem cliposprev, fica a positivação atual');

        $this->tools()->lancar('2026-12', '1', $metas, $previa['confirmacao']);

        $meta = DB::table('PCMETA')->where('CODUSUR', 1019)->sole();
        $this->assertSame(['2026-12-01 00:00:00', 90000.0, 40], [$meta->DATA, (float) $meta->VLVENDAPREV, (int) $meta->CLIPOSPREV]);
        $this->assertSame([['2026-11-30', 777.0], ['2026-12-01', 30000.0], ['2026-12-02', 30000.0], ['2026-12-03', 30000.0]], $this->rateio(1019));
        $this->assertSame([['2026-12-01', 123.0]], $this->rateio(1215), 'RCA fora da lista não muda');
    }

    public function test_codigo_que_nao_bate_com_a_previa_atual_nao_grava(): void
    {
        $metas = [['codusur' => 1019, 'vlvendaprev' => 100000]];
        $codigo = $this->tools()->lancar('2026-12', '1', $metas)['confirmacao'];

        try {
            $this->tools()->lancar('2026-12', '1', [['codusur' => 1019, 'vlvendaprev' => 200000]], $codigo);
            $this->fail('Gravou com o código de outra prévia.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('não bate', $e->getMessage());
        }
        $this->assertSame(0, DB::table('PCMETA')->count());
    }

    public function test_gravacao_desligada_so_faz_a_previa(): void
    {
        config(['mcp.metas.gravar' => false]);
        $metas = [['codusur' => 1019, 'vlvendaprev' => 100000]];
        $previa = $this->tools()->lancar('2026-12', '1', $metas);
        $this->assertStringContainsString('desligada', $previa['proximo_passo']);

        $this->expectExceptionMessage('desligada');
        try {
            $this->tools()->lancar('2026-12', '1', $metas, $previa['confirmacao']);
        } finally {
            $this->assertSame(0, DB::table('PCMETA')->count());
        }
    }

    public function test_ratear_refaz_o_rateio_das_metas_que_ja_estao_no_winthor_na_filial_da_meta(): void
    {
        DB::table('PCMETA')->insert(['CODUSUR' => 1250, 'CODFILIAL' => '2', 'DATA' => '2026-12-01 00:00:00', 'TIPOMETA' => 'M', 'CODIGO' => 61, 'VLVENDAPREV' => 75000, 'CLIPOSPREV' => null]);
        DB::table('PCMETA')->insert(['CODUSUR' => 1250, 'CODFILIAL' => '1', 'DATA' => '2026-12-01 00:00:00', 'TIPOMETA' => 'M', 'CODIGO' => 61, 'VLVENDAPREV' => 30000, 'CLIPOSPREV' => null]);

        $codigo = $this->tools()->ratear('2026-12', '2')['confirmacao'];
        $r = $this->tools()->ratear('2026-12', '2', null, $codigo);

        $this->assertFalse($r['lanca_meta']);
        $this->assertSame([['2026-12-04', 75000.0]], $this->rateio(1250, '2'));
        $this->assertSame([], $this->rateio(1250, '1'), 'a meta da filial 1 não é regravada na 2 (o erro do C#)');
        $this->assertSame(2, DB::table('PCMETA')->count(), 'ratear não mexe na meta');
    }

    public function test_erros_claros_antes_de_gravar(): void
    {
        foreach ([
            ['2027-01', [['codusur' => 1019, 'vlvendaprev' => 1]], 'dia útil'],
            ['12/2026', [['codusur' => 1019, 'vlvendaprev' => 1]], 'AAAA-MM'],
            ['2026-12', [['codusur' => 9999, 'vlvendaprev' => 1]], 'PCUSUARI: 9999'],
            ['2026-12', [['codusur' => 1019, 'vlvendaprev' => 1], ['codusur' => 1019, 'vlvendaprev' => 2]], 'mais de uma vez'],
            ['2026-12', [['codusur' => 1019, 'vlvendaprev' => -5]], 'vlvendaprev'],
            ['2026-12', [], 'de 1 a 200'],
        ] as [$mes, $metas, $trecho]) {
            try {
                $this->tools()->lancar($mes, '1', $metas);
                $this->fail("Deveria recusar: {$trecho}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($trecho, $e->getMessage());
            }
        }
        $this->expectExceptionMessage('Não há meta mensal');
        $this->tools()->ratear('2026-12', '1');
    }

    public function test_grupo_metas_so_vem_marcado_no_painel(): void
    {
        $catalogo = app(CatalogoMcp::class);
        $this->assertSame('metas', $catalogo->grupoDe('metas_lancar'));
        $this->assertSame('metas', $catalogo->grupoDe('metas_ratear'));
        $this->assertNotContains('metas', GruposMcp::deLeitura());

        config(['mcp.auth_tokens' => ['DIRETORIA' => 'segredo-env']]);
        $acesso = app(AcessoMcp::class)->identificar('segredo-env');
        $this->assertNotNull(app(AcessoMcp::class)->motivoBloqueio('metas_lancar', $acesso), 'token do .env não grava metas');
        $this->assertNull(app(AcessoMcp::class)->motivoBloqueio('faturamento', $acesso));
    }
}

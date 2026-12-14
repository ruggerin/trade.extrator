<?php

namespace Tests\Feature;

use App\Horus\ClienteHorus;
use App\Horus\ErroHorus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClienteHorusTest extends TestCase
{
    private array $esperas = [];

    private function cliente(): ClienteHorus
    {
        return new ClienteHorus('https://horus.teste/api/integracao/v1', 'horus_test_x', 10, [5, 30], function (int $s) {
            $this->esperas[] = $s;
        });
    }

    private function resposta(int $total, array $resultados = []): array
    {
        return ['total' => $total, 'created' => $total - count($resultados), 'updated' => 0, 'unchanged' => 0, 'errors' => count($resultados), 'results' => $resultados];
    }

    public function test_horus_url_sem_o_caminho_da_integracao_da_erro_claro(): void
    {
        config(['extrator.horus.token' => 't']);
        foreach (['https://api.horus.teste', 'https://api.horus.teste/', 'https://api.horus.teste/api'] as $url) {
            config(['extrator.horus.url' => $url]);
            try {
                ClienteHorus::daConfiguracao();
                $this->fail("aceitou {$url}");
            } catch (ErroHorus $e) {
                $this->assertStringContainsString('HORUS_URL tem que terminar em /api/integracao/v1', $e->getMessage());
            }
        }
        foreach (['https://api.horus.teste/api/integracao/v1', 'https://api.horus.teste/api/integracao/v1/'] as $url) {
            config(['extrator.horus.url' => $url]);
            $this->assertInstanceOf(ClienteHorus::class, ClienteHorus::daConfiguracao());
        }
    }

    public function test_divide_em_lotes_com_chave_por_lote_e_soma_os_recusados(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push($this->resposta(2))
                ->push($this->resposta(1, [['item' => 1, 'codigo_externo' => 'P3', 'result' => 'error', 'message' => 'Sem descrição.']])),
        ]);

        $r = $this->cliente()->enviar('produtos', [['codigo_externo' => 'P1'], ['codigo_externo' => 'P2'], ['codigo_externo' => 'P3']], 2, prefixoChave: 'carga');

        $this->assertSame(3, $r->total);
        $this->assertSame(2, $r->criados);
        $this->assertSame([['codigo' => 'P3', 'mensagem' => 'Sem descrição.', 'item' => ['codigo_externo' => 'P3']]], $r->recusados);

        $chaves = [];
        Http::assertSent(function (Request $req) use (&$chaves) {
            $chaves[] = $req->header('Idempotency-Key')[0];

            return $req->method() === 'PUT' && $req->url() === 'https://horus.teste/api/integracao/v1/produtos'
                && $req->hasHeader('Authorization', 'Bearer horus_test_x');
        });
        $this->assertSame(['carga-1', 'carga-2'], $chaves);
    }

    public function test_429_respeita_retry_after_e_5xx_repete_com_a_mesma_chave(): void
    {
        Http::fake([
            '*' => Http::sequence()
                ->push(['title' => 'Muitas'], 429, ['Retry-After' => '7'])
                ->push(['title' => 'Erro'], 503)
                ->push($this->resposta(1)),
        ]);

        $r = $this->cliente()->enviar('produtos-filiais', [['codigo_externo_produto' => 'P1', 'estoque_disponivel' => 1]], 500, prefixoChave: 'e');

        $this->assertSame(1, $r->criados);
        $this->assertSame([7, 30], $this->esperas);
        $chaves = [];
        Http::assertSent(function (Request $req) use (&$chaves) {
            $chaves[] = $req->header('Idempotency-Key')[0];

            return true;
        });
        $this->assertSame(['e-1', 'e-1', 'e-1'], $chaves);
    }

    public function test_401_e_403_param_na_hora(): void
    {
        Http::fake(['*' => Http::response(['title' => 'Proibido', 'detail' => 'Falta o escopo estoque:escrever.'], 403)]);

        try {
            $this->cliente()->enviar('produtos-filiais', [['codigo_externo_produto' => 'P1']], 500);
            $this->fail('Deveria parar.');
        } catch (ErroHorus $e) {
            $this->assertSame(403, $e->status);
            $this->assertStringContainsString('Falta o escopo estoque:escrever.', $e->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame([], $this->esperas);
    }

    public function test_tentativas_esgotadas_desistem(): void
    {
        Http::fake(['*' => Http::response([], 500)]);

        $this->expectException(ErroHorus::class);
        $this->cliente()->enviar('lojas', [['codigo_externo' => 'L1']], 500);
    }

    public function test_simulacao_usa_dry_run_e_lista_vazia_nao_chama(): void
    {
        Http::fake(['*' => Http::response($this->resposta(1))]);

        $this->cliente()->enviar('lojas', [], 500);
        Http::assertNothingSent();

        $this->cliente()->enviar('lojas', [['codigo_externo' => 'L1']], 500, simular: true);
        Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/lojas?dry_run=1'));
    }

    public function test_409_do_lote_ainda_em_processamento_espera_e_repete_com_a_mesma_chave(): void
    {
        // Chamado #35: o timeout aqui fez repetir o lote enquanto o Horus ainda gravava a primeira
        // tentativa; o 409 derrubava a rota. Agora espera e repete até a resposta guardada voltar.
        Http::fake([
            '*' => Http::sequence()
                ->push(['title' => 'Conflito', 'detail' => 'A operação com esta Idempotency-Key ainda está sendo processada.'], 409, ['Retry-After' => '5'])
                ->push(['title' => 'Conflito'], 409)
                ->push($this->resposta(1)),
        ]);

        $r = $this->cliente()->enviar('titulos', [['codigo_externo' => 'T1']], 500, prefixoChave: 't');

        $this->assertSame(1, $r->total);
        $this->assertSame([5, 30], $this->esperas);
        $chaves = [];
        Http::assertSent(function (Request $req) use (&$chaves) {
            $chaves[] = $req->header('Idempotency-Key')[0];

            return true;
        });
        $this->assertSame(['t-1', 't-1', 't-1'], $chaves);
    }

    public function test_409_que_nao_acaba_desiste_depois_das_tentativas(): void
    {
        Http::fake(['*' => Http::response(['title' => 'Conflito'], 409, ['Retry-After' => '5'])]);

        $this->expectException(ErroHorus::class);
        $this->expectExceptionMessage('409');
        $this->cliente()->enviar('titulos', [['codigo_externo' => 'T1']], 500);
    }
}

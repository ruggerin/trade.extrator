<?php

namespace Tests\Feature;

use App\Erp\ConsultaLojaErp;
use App\Erp\Winthor\ConsultaLojaWinthor;
use App\Horus\ClienteHorus;
use App\Painel\RegistroExecucoes;
use App\Sincronizacao\ConsultaLojas;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\WinthorClientesFalso;

/**
 * "Completar pelo ERP" do admin do Horus (docs/165 §6 e §8.2, Praxis #564): `horus:consultar-lojas`
 * lê a fila de consultas, faz um SELECT por código no Winthor (SQLite em memória, dados inventados) e
 * devolve num PUT. A API do Horus fica no Http::fake. Nada de dado do cliente no log nem na saída.
 */
class ConsultaLojasTest extends TestCase
{
    use WinthorClientesFalso;

    private const VARIAVEIS = ['ERP_CONSULTAR_LOJAS', 'EXTRATOR_PERFIL', 'ERP_CONSULTAR_LOJAS_TENTATIVAS'];

    /** @var list<array<string, mixed>> consultas na fila do "Horus" */
    private array $fila = [];

    /** @var list<array{url: string, chave: ?string, itens: list<array<string, mixed>>}> PUTs recebidos */
    private array $puts = [];

    /** @var list<string> URLs dos GET */
    private array $gets = [];

    /** @var array<string, array{0: string, 1: string}> uuid => [result, message] que o "Horus" devolve */
    private array $resultados = [];

    private int $statusGet = 200;

    /** @var list<string> mensagens de log (com o contexto) */
    private array $log = [];

    private string $pastaEstado;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pastaEstado = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-consultas-'.uniqid();
        $this->criarWinthorClientes();
        $this->ligar(true);

        Http::fake(function (Request $r) {
            if ($r->method() === 'GET') {
                $this->gets[] = $r->url();

                return $this->statusGet === 200
                    ? Http::response(['data' => $this->fila, 'next_cursor' => null])
                    : Http::response(['title' => 'Sem permissão', 'detail' => 'Token sem o escopo.'], $this->statusGet);
            }
            $this->puts[] = ['url' => $r->url(), 'chave' => $r->header('Idempotency-Key')[0] ?? null, 'itens' => $r['items']];
            $results = [];
            foreach ($r['items'] as $i => $item) {
                [$result, $mensagem] = $this->resultados[$item['uuid']] ?? ['updated', null];
                $results[] = ['item' => $i + 1, 'uuid' => $item['uuid'], 'result' => $result] + ($mensagem ? ['message' => $mensagem] : []);
            }

            return Http::response(['total' => count($results), 'created' => 0, 'updated' => count($results), 'results' => $results]);
        });
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->log[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE));
    }

    protected function tearDown(): void
    {
        foreach (self::VARIAVEIS as $nome) {
            $this->variavel($nome, null);
        }
        parent::tearDown();
    }

    private function variavel(string $nome, ?string $valor): void
    {
        if ($valor === null) {
            unset($_ENV[$nome], $_SERVER[$nome]);
            putenv($nome);
        } else {
            $_ENV[$nome] = $_SERVER[$nome] = $valor;
            putenv($nome.'='.$valor);
        }
    }

    /** Liga/desliga ERP_CONSULTAR_LOJAS e relê o config/extrator.php, como no boot. */
    private function ligar(bool $ligado, string $perfil = 'trade'): void
    {
        $this->variavel('ERP_CONSULTAR_LOJAS', $ligado ? 'true' : 'false');
        $this->variavel('EXTRATOR_PERFIL', $perfil);
        config(['extrator' => require config_path('extrator.php')]);
        config([
            'extrator.horus.url' => 'https://horus.teste/api/integracao/v1',
            'extrator.horus.token' => 't',
            'extrator.horus.esperas' => [],
            'extrator.estado' => $this->pastaEstado,
        ]);
        $this->app->instance(ConsultaLojaErp::class, new ConsultaLojaWinthor(resource_path('sql/winthor'), 'sqlite'));
    }

    private function consulta(string $uuid, string $codigo): array
    {
        return ['uuid' => $uuid, 'codigo_externo' => $codigo, 'solicitada_em' => '2026-12-09T14:00:00Z', 'reservada_ate' => '2026-12-09T14:02:00Z'];
    }

    /** @return array{0: int, 1: string} código de saída e saída do comando */
    private function rodar(array $opcoes = []): array
    {
        $codigo = Artisan::call('horus:consultar-lojas', $opcoes);

        return [$codigo, Artisan::output()];
    }

    /** @return list<\Illuminate\Console\Scheduling\Event> */
    private function agenda(): array
    {
        $schedule = new Schedule;
        $this->app->instance(Schedule::class, $schedule);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        return array_values(array_filter($schedule->events(), fn ($e) => str_contains((string) $e->command, 'horus:consultar-lojas')));
    }

    private function horus(): ClienteHorus
    {
        return new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [], fn () => null);
    }

    public function test_desligado_nao_chama_o_horus_e_nao_entra_na_agenda(): void
    {
        $this->ligar(false);
        $this->fila = [$this->consulta('c-1', '4321')];

        [$codigo, $saida] = $this->rodar();

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('Consulta de lojas no ERP desligada (ERP_CONSULTAR_LOJAS).', $saida);
        Http::assertNothingSent();
        $this->assertSame([], $this->agenda());
    }

    public function test_ligado_entra_na_agenda_todo_minuto_sem_encavalar_nos_dois_perfis(): void
    {
        foreach (['trade', 'forca_de_vendas'] as $perfil) {
            $this->ligar(true, $perfil);
            $eventos = $this->agenda();

            $this->assertCount(1, $eventos, $perfil);
            $this->assertSame('* * * * *', $eventos[0]->getExpression());
            $this->assertTrue($eventos[0]->withoutOverlapping);
            $this->assertSame('Consultas de loja do admin', $eventos[0]->description);
        }
    }

    public function test_encontrado_vai_com_os_dados_no_formato_do_horus(): void
    {
        $this->fila = [$this->consulta('c-1', ' 4321 ')];

        [$codigo, $saida] = $this->rodar();

        $this->assertSame(0, $codigo);
        $this->assertStringNotContainsString('simular', $this->gets[0]);
        $this->assertStringContainsString('limit=20', $this->gets[0]);
        $this->assertCount(1, $this->puts);
        $this->assertStringEndsWith('/consultas-loja/retorno', $this->puts[0]['url']);
        $item = $this->puts[0]['itens'][0];
        $this->assertSame('c-1', $item['uuid']);
        $this->assertSame('ENCONTRADO', $item['situacao']);
        $this->assertSame('98765432000110', $item['dados']['cnpj']);
        $this->assertSame('69099999', $item['dados']['cep']);
        $this->assertSame(['374'], $item['dados']['vendedores']);
        $this->assertSame('REDE INVENTADA', $item['dados']['rede']);
        $this->assertArrayNotHasKey('latitude', $item['dados']);
        $this->assertArrayNotHasKey('longitude', $item['dados']);
        $this->assertEmpty(array_diff(array_keys($item['dados']), ConsultaLojaWinthor::CAMPOS));
        $this->assertStringContainsString('consultas de loja: 1 (1 encontrada, 0 não encontradas, 0 com erro)', $saida);
    }

    public function test_nao_encontrado_vai_sem_dados(): void
    {
        $this->fila = [$this->consulta('c-2', '999')];

        $this->rodar();

        $this->assertSame([['uuid' => 'c-2', 'situacao' => 'NAO_ENCONTRADO']], $this->puts[0]['itens']);
    }

    public function test_codigo_com_letra_vira_erro_sem_ir_ao_banco(): void
    {
        $erp = new class implements ConsultaLojaErp
        {
            public int $chamadas = 0;

            public function consultar(string $codigo): ?array
            {
                $this->chamadas++;

                return null;
            }
        };
        $this->app->instance(ConsultaLojaErp::class, $erp);
        $this->fila = [$this->consulta('c-3', 'AB12')];

        [$codigo] = $this->rodar();

        $this->assertSame(0, $codigo);
        $this->assertSame(0, $erp->chamadas);
        $this->assertSame([['uuid' => 'c-3', 'situacao' => 'ERRO', 'mensagem' => 'No Winthor o código do cliente só tem números.']], $this->puts[0]['itens']);
    }

    public function test_codigo_com_zero_a_esquerda_vira_erro_claro_sem_ir_ao_banco(): void
    {
        $erp = new class implements ConsultaLojaErp
        {
            public int $chamadas = 0;

            public function consultar(string $codigo): ?array
            {
                $this->chamadas++;

                return ['codigo_externo' => ltrim($codigo, '0')];
            }
        };
        $this->app->instance(ConsultaLojaErp::class, $erp);
        $this->fila = [$this->consulta('c-4', '00123'), $this->consulta('c-5', '000')];

        [$codigo] = $this->rodar();

        $this->assertSame(0, $codigo);
        $this->assertSame(0, $erp->chamadas);
        $this->assertSame([
            ['uuid' => 'c-4', 'situacao' => 'ERRO', 'mensagem' => 'No Winthor o código do cliente não tem zero à esquerda. Troque o código da loja para 123 e consulte de novo.'],
            ['uuid' => 'c-5', 'situacao' => 'ERRO', 'mensagem' => 'No Winthor não existe cliente com o código 0.'],
        ], $this->puts[0]['itens']);
    }

    public function test_erro_do_oracle_vira_erro_curto_so_com_o_codigo_ora(): void
    {
        $this->app->instance(ConsultaLojaErp::class, new class implements ConsultaLojaErp
        {
            public function consultar(string $codigo): ?array
            {
                throw new QueryException('winthor', 'SELECT 1', [], new \Exception('ORA-00904: "X": identificador inválido (Connection: oci:dbname=//10.0.0.9/WINT;user=USUARIO_SECRETO;password=SENHA_SECRETA)'));
            }
        });
        $this->fila = [$this->consulta('c-4', '4321'), $this->consulta('c-5', '4321')];

        [$codigo, $saida] = $this->rodar();

        // Erro de consulta (não de conexão): responde ERRO e o comando segue OK.
        $this->assertSame(0, $codigo);
        $this->assertSame('Erro ao consultar o ERP (ORA-00904). Conferir consulta-loja.sql.', $this->puts[0]['itens'][0]['mensagem']);
        $texto = $saida.implode("\n", $this->log).json_encode($this->puts);
        $this->assertStringNotContainsString('USUARIO_SECRETO', $texto);
        $this->assertStringNotContainsString('SENHA_SECRETA', $texto);
    }

    public function test_oracle_fora_em_todas_as_consultas_sai_com_erro(): void
    {
        $this->app->instance(ConsultaLojaErp::class, new class implements ConsultaLojaErp
        {
            public function consultar(string $codigo): ?array
            {
                throw new QueryException('winthor', 'SELECT 1', [], new \Exception('ORA-12541: TNS:no listener user=USUARIO_SECRETO password=SENHA_SECRETA'));
            }
        });
        $this->fila = [$this->consulta('c-6', '4321')];

        [$codigo, $saida] = $this->rodar();

        $this->assertSame(1, $codigo);
        $this->assertSame('ERRO', $this->puts[0]['itens'][0]['situacao']);
        $this->assertStringContainsString('ORA-12541', $saida);
        $this->assertStringNotContainsString('SENHA_SECRETA', $saida.implode("\n", $this->log).json_encode($this->puts));
    }

    public function test_oracle_fora_antes_da_ultima_tentativa_nao_responde_e_avisa(): void
    {
        $this->variavel('ERP_CONSULTAR_LOJAS_TENTATIVAS', '3');
        $this->ligar(true);
        $this->oracleFora();
        $this->fila = [$this->consulta('c-7', '4321') + ['tentativas' => 1], $this->consulta('c-8', '4322') + ['tentativas' => 2]];

        [$codigo, $saida] = $this->rodar();

        // Nenhuma resposta: as duas reservas vencem e o Horus devolve à fila. O comando avisa (Oracle fora).
        $this->assertSame(1, $codigo);
        $this->assertSame([], $this->puts);
        $this->assertStringContainsString('2 para tentar de novo (ERP fora)', $saida);
        $this->assertStringContainsString('ORA-12541', $saida);
    }

    public function test_oracle_fora_na_ultima_tentativa_responde_erro(): void
    {
        $this->variavel('ERP_CONSULTAR_LOJAS_TENTATIVAS', '3');
        $this->ligar(true);
        $this->oracleFora();
        $this->fila = [$this->consulta('c-9', '4321') + ['tentativas' => 3], $this->consulta('c-10', '4322') + ['tentativas' => 1]];

        [$codigo] = $this->rodar();

        $this->assertSame(1, $codigo);
        $this->assertCount(1, $this->puts[0]['itens']);
        $this->assertSame('c-9', $this->puts[0]['itens'][0]['uuid']);
        $this->assertSame('ERRO', $this->puts[0]['itens'][0]['situacao']);
    }

    public function test_padrao_uma_tentativa_responde_erro_na_hora(): void
    {
        $this->oracleFora();
        $this->fila = [$this->consulta('c-11', '4321') + ['tentativas' => 1]];

        $this->rodar();

        $this->assertSame('ERRO', $this->puts[0]['itens'][0]['situacao']);
    }

    private function oracleFora(): void
    {
        $this->app->instance(ConsultaLojaErp::class, new class implements ConsultaLojaErp
        {
            public function consultar(string $codigo): ?array
            {
                throw new QueryException('winthor', 'SELECT 1', [], new \Exception('ORA-12541: TNS:no listener'));
            }
        });
    }

    public function test_log_e_saida_nao_tem_nenhum_valor_do_cliente(): void
    {
        $this->fila = [$this->consulta('c-1', '4321'), $this->consulta('c-2', '999')];

        [, $saida] = $this->rodar();
        [, $simulada] = $this->rodar(['--simular' => true]);

        $texto = $saida.$simulada.implode("\n", $this->log);
        foreach (['98765432000110', '98.765.432', 'MERCADINHO', 'RUA IMAGINARIA', 'CIDADE FALSA', 'REDE INVENTADA', '4321', '69099999'] as $valor) {
            $this->assertStringNotContainsString($valor, $texto, "o valor {$valor} vazou");
        }
        $this->assertContains('[extrator] consultas de loja: 2 (1 encontrada, 1 não encontrada, 0 com erro) []', $this->log);
    }

    public function test_simular_nao_reserva_manda_dry_run_e_mostra_so_os_nomes_dos_campos(): void
    {
        $this->ligar(false); // --simular funciona desligado
        $this->fila = [$this->consulta('c-1', '4321')];

        [$codigo, $saida] = $this->rodar(['--simular' => true]);

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('simular=1', $this->gets[0]);
        $this->assertStringContainsString('dry_run=1', $this->puts[0]['url']);
        $this->assertStringContainsString('c-1: ENCONTRADO — campos: codigo_externo, razao_social, fantasia, cnpj', $saida);
        $this->assertStringContainsString('(simulação: nada foi gravado)', $saida);
    }

    public function test_fila_vazia_nao_manda_put_nem_escreve_no_log(): void
    {
        [$codigo, $saida] = $this->rodar();

        $this->assertSame(0, $codigo);
        $this->assertSame([], $this->puts);
        $this->assertSame([], array_filter($this->log, fn ($l) => str_starts_with($l, '[extrator]')));
        $this->assertStringContainsString('Nenhuma consulta de loja na fila.', $saida);
    }

    public function test_painel_tira_do_historico_a_execucao_sem_atividade(): void
    {
        $registro = new RegistroExecucoes($this->pastaEstado);
        $agora = Carbon::parse('2026-12-10 10:00:00');

        $vazia = $registro->iniciar('horus:consultar-lojas', 1, $agora);
        $registro->concluir($vazia, 0, $agora);
        $comResumo = $registro->iniciar('horus:consultar-lojas', 1, $agora);
        $registro->anotar($comResumo, 'info', 'consultas de loja: 1 (1 encontrada, 0 não encontradas, 0 com erro)');
        $registro->concluir($comResumo, 0, $agora);
        $falhou = $registro->iniciar('horus:consultar-lojas', 1, $agora);
        $registro->concluir($falhou, 1, $agora);
        $outro = $registro->iniciar('horus:enviar-pedidos', 1, $agora);
        $registro->concluir($outro, 0, $agora);

        $ids = array_column($registro->todas(), 'id');
        $this->assertNotContains($vazia, $ids);
        $this->assertContains($comResumo, $ids);
        $this->assertContains($falhou, $ids);
        $this->assertContains($outro, $ids, 'as outras tarefas continuam no histórico mesmo sem resumo');
    }

    public function test_idempotency_key_igual_na_mesma_rodada_e_diferente_quando_muda_a_resposta(): void
    {
        $this->fila = [$this->consulta('c-1', '4321'), $this->consulta('c-2', '999')];
        $this->rodar();
        // A fila reentrega as mesmas consultas em outra ordem (o Horus caiu no meio da rodada).
        $this->fila = array_reverse($this->fila);
        $this->rodar();
        // Mesma consulta com resposta diferente.
        $this->fila = [$this->consulta('c-1', 'X1'), $this->consulta('c-2', '999')];
        $this->rodar();

        $this->assertSame($this->puts[0]['chave'], $this->puts[1]['chave']);
        $this->assertNotSame($this->puts[0]['chave'], $this->puts[2]['chave']);
        $this->assertMatchesRegularExpression('/^consultas-loja-[0-9a-f]{16}/', (string) $this->puts[0]['chave']);
        $simulada = ConsultaLojas::chave([['uuid' => 'c-1', 'situacao' => 'ENCONTRADO']], true);
        $this->assertNotSame(ConsultaLojas::chave([['uuid' => 'c-1', 'situacao' => 'ENCONTRADO']]), $simulada, 'o dry_run não pode valer pela resposta de verdade');
    }

    public function test_expirada_ou_ja_respondida_e_descartada_sem_derrubar_o_comando(): void
    {
        $this->fila = [$this->consulta('c-1', '4321'), $this->consulta('c-2', '999'), $this->consulta('c-3', '555')];
        $this->resultados = [
            'c-1' => ['error', 'Consulta expirada.'],
            'c-2' => ['error', 'Consulta já respondida.'],
            'c-3' => ['unchanged', null],
        ];

        [$codigo, $saida] = $this->rodar();

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('2 descartadas (expiradas ou já respondidas)', $saida);
        $this->assertStringNotContainsString('recusadas pelo Horus', $saida);
    }

    public function test_403_derruba_com_a_mensagem_do_escopo(): void
    {
        $this->statusGet = 403;
        $this->fila = [$this->consulta('c-1', '4321')];

        [$codigo, $saida] = $this->rodar();

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('Conferir o token e o escopo consultas_loja:escrever no admin.', $saida);
        $this->assertSame([], $this->puts);
    }

    public function test_horus_fora_depois_das_tentativas_sai_com_erro(): void
    {
        $this->statusGet = 503;

        [$codigo, $saida] = $this->rodar();

        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('Horus respondeu 503', $saida);
    }

    public function test_limite_da_rodada_vai_na_fila_entre_1_e_50(): void
    {
        $this->fila = [];
        (new ConsultaLojas($this->horus(), app(ConsultaLojaErp::class), 500))->processar();
        (new ConsultaLojas($this->horus(), app(ConsultaLojaErp::class), 0))->processar();

        $this->assertStringContainsString('limit=50', $this->gets[0]);
        $this->assertStringContainsString('limit=1', $this->gets[1]);
    }
}

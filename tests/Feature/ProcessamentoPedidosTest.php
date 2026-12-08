<?php

namespace Tests\Feature;

use App\Erp\Winthor\PedidosWinthor;
use App\Horus\ClienteHorus;
use App\Sincronizacao\EnvioPedidos;
use App\Sincronizacao\Estado;
use App\Sincronizacao\RegrasProcessamento;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa processar (tarefa #529): o extrator chama a importação do Winthor para os pedidos do Horus
 * parados na fila PCPEDCFV. A procedure é imitada por uma subclasse do PedidosWinthor (o SQLite não
 * tem PL/SQL), que faz o que a INTEGRADORA faria com a linha.
 */
class ProcessamentoPedidosTest extends TestCase
{
    /** @var array<string, list<array<string, mixed>>> pedidos do Horus por status_integracao */
    private array $fila = [];

    /** @var list<array<string, mixed>> retornos que chegaram ao Horus */
    private array $retornos = [];

    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-processar-'.uniqid();
        WinthorDeTeste::$chamadas = [];
        WinthorDeTeste::$efeito = 'importa';

        Schema::create('PCPEDCFV', function ($t) {
            foreach (['NUMPEDRCA', 'CGCCLI', 'CODUSUR', 'DTABERTURAPEDPALM', 'CODCLI', 'DTFECHAMENTOPEDPALM', 'CODFILIAL', 'CONDVENDA', 'ORIGEMPED', 'CODCOB', 'CODPLPAG', 'NUMPEDCLI', 'NUMPED', 'OBSERVACAO_PC', 'DTINCLUSAO', 'DADOSPED', 'OBS1', 'OBS2', 'OBSENTREGA1', 'OBSENTREGA2', 'OBSENTREGA3'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('IMPORTADO');
        });
        Schema::create('PCPEDIFV', function ($t) {
            foreach (['NUMPEDRCA', 'CGCCLI', 'CODUSUR', 'DTABERTURAPEDPALM', 'CODPROD', 'USAUNIDADEMASTER'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('NUMSEQ');
            $t->float('PVENDA');
            $t->float('QT');
        });
        Schema::create('PCPEDC', function ($t) {
            $t->string('NUMPED');
            $t->string('POSICAO');
        });

        Http::fake(function (Request $r) {
            if ($r->method() === 'PUT') {
                array_push($this->retornos, ...$r['items']);

                return Http::response(['total' => count($r['items']), 'results' => []]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $pedidos = $this->fila[$q['status_integracao']] ?? [];

            return Http::response(['data' => $pedidos, 'next_cursor' => null]);
        });
    }

    protected function tearDown(): void
    {
        foreach (glob($this->pasta.DIRECTORY_SEPARATOR.'*') ?: [] as $arquivo) {
            @unlink($arquivo);
        }
        @rmdir($this->pasta);
        parent::tearDown();
    }

    private function envio(?RegrasProcessamento $regras = null): EnvioPedidos
    {
        return new EnvioPedidos(
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new WinthorDeTeste('sqlite', '1', 'America/Manaus', [2, 4]),
            new Estado($this->pasta),
            30,
            null,
            $regras ?? new RegrasProcessamento(RegrasProcessamento::AUTOMATICO, 2, 20, 3),
        );
    }

    /** Pedido RECEBIDO no Horus e a linha dele na fila, há `$minutos` na fila. */
    private function naFila(int $numero, int $minutos = 10, array $linha = [], array $pedido = []): void
    {
        $this->fila['RECEBIDO'][] = array_replace([
            'uuid' => "u-{$numero}", 'numero' => $numero, 'loja_cnpj' => '07552901001379', 'loja_codigo_externo' => '195',
            'valor_total' => 100.5, 'criado_por' => ['nome' => 'Vendedor Teste'],
        ], $pedido);
        DB::table('PCPEDCFV')->insert(array_replace([
            'NUMPEDRCA' => (string) $numero, 'CGCCLI' => '07552901001379', 'CODUSUR' => '1236', 'ORIGEMPED' => 'F',
            'IMPORTADO' => 1, 'DTINCLUSAO' => DB::selectOne("SELECT datetime('now', ?) AS d", ["-{$minutos} minutes"])->d,
        ], $linha));
    }

    public function test_importa_o_pedido_parado_e_devolve_o_numero_na_mesma_execucao(): void
    {
        $this->naFila(2);

        $resultado = $this->envio()->processar();

        $this->assertSame([1, 1], [$resultado->lidos, $resultado->processados]);
        $this->assertCount(1, WinthorDeTeste::$chamadas);
        [$sql, $valores] = WinthorDeTeste::$chamadas[0];
        $this->assertSame('BEGIN U_C4OZGU_WI.INTEGRADORA.IMPORTARPEDIDO(1, TRUNC(SYSDATE), TRUNC(SYSDATE), ?, NULL, ?, ?); END;', $sql);
        $this->assertSame(['99', 1236, 2], $valores);
        $this->assertSame([['uuid' => 'u-2', 'situacao' => 'IMPORTADO', 'numero_pedido_erp' => '1236000002']], $this->retornos);
    }

    public function test_so_processa_os_pedidos_do_horus_pendentes_e_fora_da_carencia(): void
    {
        $this->naFila(2, minutos: 1);                                 // na carência
        $this->naFila(3, linha: ['DADOSPED' => 'json da Maxima']);    // da Máxima
        $this->naFila(4, linha: ['IMPORTADO' => 2, 'NUMPED' => '9']);  // já importado
        $this->naFila(5, linha: ['ORIGEMPED' => 'W']);                // outra origem
        DB::table('PCPEDCFV')->insert(['NUMPEDRCA' => '6', 'CGCCLI' => '1', 'CODUSUR' => '1', 'ORIGEMPED' => 'F', 'IMPORTADO' => 1]); // não é do Horus

        $resultado = $this->envio()->processar();

        $this->assertSame([1, 0, 1], [$resultado->lidos, $resultado->processados, $resultado->naCarencia]);
        $this->assertSame([], WinthorDeTeste::$chamadas);

        // Forçado (painel, --forcar): ignora a carência, mas não o que não é nosso.
        $resultado = $this->envio()->processar(forcar: true);
        $this->assertSame(1, $resultado->processados);
        $this->assertSame([['99', 1236, 2]], array_column(WinthorDeTeste::$chamadas, 1));
    }

    public function test_pedido_excluido_do_winthor_vira_cancelado_na_segunda_leitura(): void
    {
        $this->fila['IMPORTADO'] = [
            ['uuid' => 'u-2', 'numero' => 2, 'numero_pedido_erp' => '1236001044', 'posicao_erp' => 'L'],
            ['uuid' => 'u-3', 'numero' => 3, 'numero_pedido_erp' => '1236001045', 'posicao_erp' => 'L'],
        ];
        DB::table('PCPEDC')->insert(['NUMPED' => '1236001045', 'POSICAO' => 'M']);

        $this->envio()->acompanhar();
        $this->assertSame([['uuid' => 'u-3', 'situacao' => 'POSICAO', 'posicao_erp' => 'M']], $this->retornos, 'uma leitura sem o pedido ainda não cancela');

        $this->retornos = [];
        $this->envio()->acompanhar();
        $this->assertSame('CANCELADO_NO_ERP', $this->retornos[0]['situacao']);
        $this->assertSame('u-2', $this->retornos[0]['uuid']);
        $this->assertStringContainsString('1236001044 excluído do Winthor', $this->retornos[0]['mensagens'][0]['texto']);

        // Sumiu uma vez e voltou: não cancela.
        $this->fila['IMPORTADO'] = [['uuid' => 'u-4', 'numero' => 4, 'numero_pedido_erp' => '9', 'posicao_erp' => 'L']];
        $this->retornos = [];
        $this->envio()->acompanhar();
        DB::table('PCPEDC')->insert(['NUMPED' => '9', 'POSICAO' => 'L']);
        $this->envio()->acompanhar();
        DB::table('PCPEDC')->where('NUMPED', '9')->delete();
        $this->envio()->acompanhar();
        $this->assertSame([], $this->retornos);
    }

    public function test_rejeitado_pelo_winthor_volta_erro_com_a_critica(): void
    {
        WinthorDeTeste::$efeito = 'rejeita';
        $this->naFila(2);

        $resultado = $this->envio()->processar();

        $this->assertSame(1, $resultado->processados);
        $this->assertSame('ERRO', $this->retornos[0]['situacao']);
        $this->assertSame('Cliente bloqueado', $this->retornos[0]['mensagens'][0]['texto']);
    }

    public function test_sem_resultado_conta_tentativa_e_o_automatico_desiste_depois_do_limite(): void
    {
        WinthorDeTeste::$efeito = 'nada';
        $this->naFila(2);
        $envio = $this->envio(new RegrasProcessamento(RegrasProcessamento::AUTOMATICO, 2, 20, 2));

        $this->assertSame(1, $envio->processar()->semResultado);
        $this->assertSame(1, $envio->processar()->semResultado);
        $terceira = $envio->processar();
        $this->assertSame([0, 1], [$terceira->semResultado, $terceira->desistidos]);
        $this->assertCount(2, WinthorDeTeste::$chamadas);
        $this->assertSame([], $this->retornos, 'sem resultado o pedido continua RECEBIDO no Horus');

        $parado = iterator_to_array($envio->paradosNaFila(), false)[0];
        $this->assertSame(2, $parado['tentativas']['n']);

        // Pessoa forçando ainda processa; deu certo, a tentativa sai do estado.
        WinthorDeTeste::$efeito = 'importa';
        $this->assertSame(1, $envio->processar(forcar: true)->processados);
        $this->assertSame([], (new Estado($this->pasta))->retrato(EnvioPedidos::ESTADO_TENTATIVAS));
    }

    public function test_erro_da_procedure_nao_para_os_outros_e_sai_sem_credenciais(): void
    {
        WinthorDeTeste::$efeito = 'explode';
        $this->naFila(2);
        $this->naFila(3);

        $resultado = $this->envio()->processar();

        $this->assertSame(2, $resultado->semResultado);
        $this->assertCount(2, WinthorDeTeste::$chamadas);
        $this->assertStringContainsString('ORA-06550', $resultado->erros[0]);
        $this->assertStringNotContainsString('senha-secreta', implode(' ', $resultado->erros));
    }

    public function test_lote_limita_as_chamadas_por_execucao(): void
    {
        $this->naFila(2);
        $this->naFila(3);

        $resultado = $this->envio(new RegrasProcessamento(RegrasProcessamento::AUTOMATICO, 2, 1, 3))->processar();

        $this->assertSame([1, 1], [$resultado->processados, $resultado->adiados]);
        $this->assertCount(1, WinthorDeTeste::$chamadas);
    }

    public function test_um_pedido_so_simulacao_e_desligado(): void
    {
        $this->naFila(2);
        $this->naFila(3);

        $this->assertSame(1, $this->envio()->processar(numero: 3)->processados);
        $this->assertSame([['99', 1236, 3]], array_column(WinthorDeTeste::$chamadas, 1));

        $simulado = $this->envio()->processar(simular: true);
        $this->assertSame([['numero' => 2, 'rca' => '1236', 'na_fila_ha_min' => 10]], $simulado->exemplos);
        $this->assertCount(1, WinthorDeTeste::$chamadas);

        $desligado = $this->envio(new RegrasProcessamento)->processar();
        $this->assertSame(0, $desligado->lidos);
        $this->assertCount(1, WinthorDeTeste::$chamadas);
    }

    public function test_procedure_com_nome_invalido_nao_e_chamada(): void
    {
        $winthor = new WinthorDeTeste('sqlite', '1', 'America/Manaus', [2], 'X; DROP TABLE PCPEDC');

        $this->expectException(\InvalidArgumentException::class);
        $winthor->processar('1236', 2);
    }

    public function test_observacoes_do_pedido_vao_para_a_fila(): void
    {
        $winthor = new PedidosWinthor('sqlite', '1', 'America/Manaus');
        $obs = 'TESTE INTEGRACAO #293 - NAO FATURAR'."\n".str_repeat('x', 70);

        $cabecalho = $winthor->linhas([
            'numero' => 2, 'loja_cnpj' => '1', 'loja_codigo_externo' => '195', 'vendedor_codigo_externo' => '1236',
            'observacao' => $obs, 'observacao_entrega' => 'Entregar pela manhã',
            'itens' => [['codigo_externo_produto' => '1', 'quantidade' => 1, 'preco' => 1]],
        ])['cabecalho'];

        $this->assertSame('TESTE INTEGRACAO #293 - NAO FATURAR xxxxxxxxxxxxxx', $cabecalho['OBS1']);
        $this->assertSame(str_repeat('x', 50), $cabecalho['OBS2']);
        $this->assertSame('Entregar pela manhã', $cabecalho['OBSENTREGA1']);
        $this->assertArrayNotHasKey('OBSENTREGA2', $cabecalho);
        $this->assertSame([], PedidosWinthor::colunasDeTexto("  \n ", ['OBS1'], 50));
    }

    public function test_modo_vem_do_env_e_valor_estranho_e_desligado(): void
    {
        $this->naFila(2);
        config(['extrator.pedidos_venda.gravar' => true, 'extrator.estado' => $this->pasta, 'extrator.pedidos_venda.processar' => 'manual']);

        $this->assertSame(RegrasProcessamento::MANUAL, RegrasProcessamento::daConfiguracao()->modo);
        $this->assertFalse(RegrasProcessamento::daConfiguracao()->automatico());
        config(['extrator.pedidos_venda.processar' => 'qualquer']);
        $this->assertSame(RegrasProcessamento::DESLIGADO, RegrasProcessamento::daConfiguracao()->modo);
        config(['extrator.pedidos_venda.processar' => 'AUTOMATICO']);
        $this->assertTrue(RegrasProcessamento::daConfiguracao()->automatico());
    }

    public function test_comando_manual_desligado_nao_faz_nada(): void
    {
        config(['extrator.pedidos_venda.gravar' => true, 'extrator.pedidos_venda.processar' => 'desligado']);

        $this->artisan('horus:processar-pedidos')
            ->expectsOutputToContain('Processamento da fila desligado')
            ->assertSuccessful();

        config(['extrator.pedidos_venda.gravar' => false]);
        $this->artisan('horus:processar-pedidos')->expectsOutputToContain('ERP_GRAVAR_PEDIDOS')->assertSuccessful();
    }

    public function test_painel_so_mostra_pedidos_com_o_processamento_ligado(): void
    {
        config(['extrator.estado' => $this->pasta, 'extrator.painel.senha' => 'segredo', 'extrator.pedidos_venda.gravar' => true, 'extrator.pedidos_venda.processar' => 'desligado']);
        $this->post('/painel/entrar', ['senha' => 'segredo']);

        $this->get('/painel/pedidos')->assertNotFound();
        $this->get('/painel')->assertOk()->assertDontSee('/painel/pedidos');

        config(['extrator.pedidos_venda.processar' => 'manual']);
        $this->get('/painel')->assertOk()->assertSee('/painel/pedidos');
    }

    public function test_painel_lista_os_parados_e_o_botao_processa(): void
    {
        $this->naFila(2, pedido: ['criado_por' => ['nome' => 'Fulano RCA']]);
        config(['extrator.estado' => $this->pasta, 'extrator.painel.senha' => 'segredo', 'extrator.pedidos_venda.gravar' => true,
            'extrator.pedidos_venda.processar' => 'manual', 'extrator.pedidos_venda.importado_ok' => '2,4',
            'extrator.pedidos_venda.conexao' => 'sqlite', 'extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't']);
        $this->app->bind(PedidosWinthor::class, fn () => new WinthorDeTeste('sqlite', '1', 'America/Manaus', [2, 4]));
        $this->post('/painel/entrar', ['senha' => 'segredo']);

        $this->get('/painel/pedidos')->assertOk()->assertSee('Fulano RCA')->assertSee('R$ 100,50')->assertSee('Processar agora');

        $this->post('/painel/pedidos/processar', ['numero' => 2])->assertRedirect('/painel/pedidos');
        $this->assertSame([['99', 1236, 2]], array_column(WinthorDeTeste::$chamadas, 1));
        $this->assertSame('IMPORTADO', $this->retornos[0]['situacao']);
        $this->get('/painel/pedidos')->assertSee('1 processados no ERP')->assertSee('Nenhum pedido parado');
    }
}

/** A INTEGRADORA de mentira: faz com a linha da fila o que a procedure faria. */
class WinthorDeTeste extends PedidosWinthor
{
    /** @var list<array{0: string, 1: array}> */
    public static array $chamadas = [];

    /** importa | rejeita | nada | explode */
    public static string $efeito = 'importa';

    protected function executar(string $sql, array $valores): void
    {
        self::$chamadas[] = [$sql, $valores];
        [, $rca, $numero] = $valores;
        $linha = DB::table('PCPEDCFV')->where('NUMPEDRCA', (string) $numero)->where('CODUSUR', (string) $rca)->where('IMPORTADO', 1);

        match (self::$efeito) {
            'importa' => $linha->update(['IMPORTADO' => 2, 'NUMPED' => $rca.str_pad((string) $numero, 6, '0', STR_PAD_LEFT)]),
            'rejeita' => $linha->update(['IMPORTADO' => 3, 'OBSERVACAO_PC' => 'Cliente bloqueado']),
            'explode' => throw new RuntimeException('ORA-06550: line 1 (Connection: winthor, Host: 10.0.0.1, Password: senha-secreta)'),
            default => null,
        };
    }
}

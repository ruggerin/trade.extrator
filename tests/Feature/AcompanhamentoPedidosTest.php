<?php

namespace Tests\Feature;

use App\Erp\Winthor\AcompanhamentoWinthor;
use App\Erp\Winthor\PedidosWinthor;
use App\Horus\ClienteHorus;
use App\Sincronizacao\EnvioPedidos;
use App\Sincronizacao\Estado;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Etapa "acompanhamento" do horus:enviar-pedidos (docs/141): as consultas de
 * resources/sql/winthor/pedidos-venda rodam num SQLite em memória com as colunas que usam, e o
 * PUT /pedidos-venda/acompanhamento vai para o Http::fake. Dados inventados.
 */
class AcompanhamentoPedidosTest extends TestCase
{
    /** @var list<array<string, mixed>> pedidos IMPORTADO no Horus */
    private array $importados = [];

    /** @var list<array{rota: string, items: list<array<string, mixed>>}> */
    private array $envios = [];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('PCPEDCFV', function ($t) {
            foreach (['NUMPEDRCA', 'CGCCLI', 'NUMPED', 'OBSERVACAO_PC'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('IMPORTADO');
        });
        Schema::create('PCPEDC', function ($t) {
            foreach (['NUMPED', 'POSICAO', 'MOTIVOPOSICAO', 'CODMOTIVO', 'BLOQFINANCEIRO', 'BLOQCOMERCIAL', 'NUMNOTA', 'DTFAT'] as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::create('PCPEDI', function ($t) {
            foreach (['NUMPED', 'CODPROD', 'CORTE'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('NUMSEQ');
            $t->float('QT');
            $t->float('QTFALTA')->nullable();
        });

        Http::fake(function (Request $r) {
            if ($r->method() === 'PUT') {
                $this->envios[] = ['rota' => (string) parse_url($r->url(), PHP_URL_PATH), 'items' => $r['items']];

                return Http::response(['total' => count($r['items']), 'results' => []]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return Http::response(['data' => $q['status_integracao'] === 'IMPORTADO' ? $this->importados : [], 'next_cursor' => null]);
        });
    }

    private function envio(bool $ligado = true, bool $motivos = false): EnvioPedidos
    {
        return new EnvioPedidos(
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            new PedidosWinthor('sqlite', '1', 'America/Manaus'),
            new Estado(sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-acomp-'.uniqid()),
            30,
            $ligado ? new AcompanhamentoWinthor('sqlite', base_path('resources/sql/winthor/pedidos-venda'), $motivos) : null,
        );
    }

    private function cenario(): void
    {
        $this->importados = [
            ['uuid' => 'u-1', 'numero' => 1042, 'loja_cnpj' => '11222333000181', 'numero_pedido_erp' => '900', 'posicao_erp' => 'L', 'posicao_erp_em' => now()->subHours(3)->toIso8601ZuluString(),
                'itens' => [['codigo_externo_produto' => '35041', 'quantidade' => 12], ['codigo_externo_produto' => '35042', 'quantidade' => 6]]],
            // Faturado há dias: não é lido de novo.
            ['uuid' => 'u-2', 'numero' => 1043, 'loja_cnpj' => '11222333000181', 'numero_pedido_erp' => '901', 'posicao_erp' => 'F', 'posicao_erp_em' => now()->subDays(3)->toIso8601ZuluString(),
                'itens' => [['codigo_externo_produto' => '35041', 'quantidade' => 1]]],
            // Sem nada no Winthor: não vai.
            ['uuid' => 'u-3', 'numero' => 1044, 'loja_cnpj' => '11222333000181', 'numero_pedido_erp' => '902', 'posicao_erp' => null, 'posicao_erp_em' => null,
                'itens' => [['codigo_externo_produto' => '35041', 'quantidade' => 1]]],
        ];
        DB::table('PCPEDCFV')->insert(['NUMPEDRCA' => '1042', 'CGCCLI' => '11222333000181', 'NUMPED' => '900', 'IMPORTADO' => 4, 'OBSERVACAO_PC' => 'Item 35042 sem estoque']);
        DB::table('PCPEDC')->insert([
            ['NUMPED' => '900', 'POSICAO' => 'F', 'MOTIVOPOSICAO' => null, 'CODMOTIVO' => null, 'BLOQFINANCEIRO' => 'N', 'BLOQCOMERCIAL' => 'N', 'NUMNOTA' => '88001', 'DTFAT' => '2026-12-07 00:00:00'],
            ['NUMPED' => '901', 'POSICAO' => 'F', 'MOTIVOPOSICAO' => null, 'CODMOTIVO' => null, 'BLOQFINANCEIRO' => 'N', 'BLOQCOMERCIAL' => 'N', 'NUMNOTA' => '88002', 'DTFAT' => '2026-12-01 00:00:00'],
        ]);
        DB::table('PCPEDI')->insert([
            ['NUMPED' => '900', 'CODPROD' => '35041', 'NUMSEQ' => 1, 'QT' => 12, 'QTFALTA' => 0, 'CORTE' => null],
            ['NUMPED' => '900', 'CODPROD' => '35042', 'NUMSEQ' => 2, 'QT' => 4, 'QTFALTA' => 2, 'CORTE' => null],
            ['NUMPED' => '901', 'CODPROD' => '35041', 'NUMSEQ' => 1, 'QT' => 1, 'QTFALTA' => 0, 'CORTE' => null],
        ]);
    }

    public function test_le_o_winthor_e_manda_criticas_e_cortes_igual_a_cada_execucao(): void
    {
        $this->cenario();

        $resultado = $this->envio()->acompanhamento();

        $this->assertSame(2, $resultado->lidos);
        $this->assertCount(1, $this->envios);
        $this->assertStringEndsWith('/pedidos-venda/acompanhamento', $this->envios[0]['rota']);
        // assertEquals: no JSON 12.0 e 12 são o mesmo número.
        $this->assertEquals([[
            'uuid' => 'u-1',
            'criticas' => [['chave' => 'PCPEDCFV.OBSERVACAO_PC:'.md5('Item 35042 sem estoque'), 'nivel' => 'ALERTA', 'mensagem' => 'Item 35042 sem estoque']],
            'itens' => [
                ['codigo_externo_produto' => '35041', 'quantidade_atendida' => 12, 'quantidade_faturada' => 12, 'quantidade_cortada' => 0,
                    'motivo' => null, 'motivo_codigo' => null, 'numero_nf' => '88001', 'data_nf' => '2026-12-07'],
                ['codigo_externo_produto' => '35042', 'quantidade_atendida' => 4, 'quantidade_faturada' => 4, 'quantidade_cortada' => 2,
                    'motivo' => 'Falta no Winthor', 'motivo_codigo' => 'FALTA', 'numero_nf' => '88001', 'data_nf' => '2026-12-07'],
            ],
        ]], $this->envios[0]['items']);

        // Segunda execução sem mudança no Winthor: o mesmo corpo (mesmas chaves), que o Horus
        // devolve como unchanged.
        $this->envio()->acompanhamento();
        $this->assertSame($this->envios[0]['items'], $this->envios[1]['items']);
    }

    public function test_motivos_a_validar_sem_a_tabela_segue_sem_motivo_e_desligado_nao_faz_nada(): void
    {
        $this->cenario();

        // ERP_PEDIDOS_MOTIVOS_CORTE ligado e a PCCORTEI não existe: registra e segue.
        $this->envio(motivos: true)->acompanhamento();
        $this->assertSame('Falta no Winthor', $this->envios[0]['items'][0]['itens'][1]['motivo']);

        // Com a tabela de cortes (nomes da hipótese do motivos-corte.sql), o motivo vem dela.
        Schema::create('PCCORTEI', function ($t) {
            $t->string('NUMPED');
            $t->string('CODPROD');
            $t->string('CODMOTIVO');
        });
        Schema::create('PCMOTCORTE', function ($t) {
            $t->string('CODMOTIVO');
            $t->string('DESCRICAO');
        });
        DB::table('PCCORTEI')->insert(['NUMPED' => '900', 'CODPROD' => '35042', 'CODMOTIVO' => '3']);
        DB::table('PCMOTCORTE')->insert(['CODMOTIVO' => '3', 'DESCRICAO' => 'Sem estoque na separação']);
        $this->envio(motivos: true)->acompanhamento();
        $this->assertSame(['Sem estoque na separação', '3'], [
            $this->envios[1]['items'][0]['itens'][1]['motivo'], $this->envios[1]['items'][0]['itens'][1]['motivo_codigo'],
        ]);

        // ERP_PEDIDOS_ACOMPANHAMENTO desligado: nem lê o Horus.
        $resultado = $this->envio(ligado: false)->acompanhamento();
        $this->assertSame(0, $resultado->lidos);
        $this->assertCount(2, $this->envios);
    }

    public function test_simulacao_manda_com_dry_run(): void
    {
        $this->cenario();
        $resultado = $this->envio()->acompanhamento(simular: true);

        $this->assertSame('u-1', $resultado->exemplos[0]['uuid']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'acompanhamento?dry_run=1'));
    }
}

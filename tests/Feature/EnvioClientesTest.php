<?php

namespace Tests\Feature;

use App\Erp\Winthor\ClienteIncompleto;
use App\Erp\Winthor\ClientesWinthor;
use App\Horus\ClienteHorus;
use App\Sincronizacao\EnvioClientes;
use App\Sincronizacao\Estado;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Cliente novo do Horus para a fila de clientes do Winthor (PCCLIENTFV) e o código de volta
 * (docs/143). O Winthor é imitado no SQLite em memória com as colunas dos SQL de
 * resources/sql/winthor/cliente-fv (os mesmos que vão para a base); a API do Horus, no Http::fake.
 */
class EnvioClientesTest extends TestCase
{
    /** @var array<string, list<array<string, mixed>>> clientes por status (páginas de 1) */
    private array $fila = [];

    /** @var list<array<string, mixed>> retornos que chegaram ao Horus */
    private array $retornos = [];

    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pasta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'extrator-clientes-'.uniqid();

        Schema::create('PCCLIENTFV', function ($t) {
            foreach (['CGCENT', 'TIPOFJ', 'CLIENTE', 'FANTASIA', 'IEENT', 'ENDERENT', 'NUMEROENT', 'COMPLEMENTOENT', 'BAIRROENT', 'MUNICENT',
                'ESTENT', 'CEPENT', 'TELENT', 'EMAIL', 'EMAILNFE', 'PONTOREFER', 'CODUSUR1', 'CODPLPAG', 'CODCOB', 'CODFILIALNF', 'CODPRACA',
                'CODATV1', 'LATITUDE', 'LONGITUDE', 'OBS', 'DTINCLUSAO', 'CODCLI', 'OBSERVACAO_PC', 'CODREDE'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('IMPORTADO');
        });
        // Endereço grande demais falha como no Oracle, para testar o erro de dado de um cliente só.
        DB::statement("CREATE TRIGGER endereco_curto BEFORE INSERT ON PCCLIENTFV WHEN length(NEW.ENDERENT) > 40 BEGIN SELECT RAISE(ABORT, 'ORA-12899: value too large for column ENDERENT'); END");
        Schema::create('PCCLIENT', function ($t) {
            $t->string('CODCLI');
            $t->string('CGCENT');
            $t->string('DTCADASTRO');
        });

        Http::fake(function (Request $r) {
            if ($r->method() === 'PUT') {
                array_push($this->retornos, ...$r['items']);

                return Http::response(['total' => count($r['items']), 'results' => []]);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $clientes = $this->fila[$q['status'] ?? (isset($q['remover_da_fila']) ? 'REMOVER' : '')] ?? [];
            $pagina = (int) ($q['cursor'] ?? 0);

            return Http::response([
                'data' => array_slice($clientes, $pagina, 1),
                'next_cursor' => $pagina + 1 < count($clientes) ? (string) ($pagina + 1) : null,
            ]);
        });
    }

    private function winthor(array $padroes = ['praca' => '12', 'atividade' => '3'], ?string $pastaSql = null, bool $enviarRede = false): ClientesWinthor
    {
        return new ClientesWinthor('sqlite', $pastaSql ?? resource_path('sql/winthor/cliente-fv'), '1', 'America/Manaus', $padroes, $enviarRede);
    }

    private function envio(): EnvioClientes
    {
        return new EnvioClientes(
            new ClienteHorus('https://horus.teste/api/integracao/v1', 't', 10, [1], fn () => null),
            $this->winthor(),
            new Estado($this->pasta),
            'America/Manaus',
        );
    }

    private function cliente(array $extra = []): array
    {
        return array_replace([
            'uuid' => 'c-1',
            'status' => 'APROVADO',
            'cnpj' => '11222333000181',
            'cnpj_formatado' => '11.222.333/0001-81',
            'tipo_pessoa' => 'J',
            'razao_social' => 'Mercado Bom Preço Ltda',
            'fantasia' => 'Bom Preço',
            'inscricao_estadual' => null,
            'cnae' => '4711302',
            'endereco' => 'Rua das Flores',
            'numero' => '100',
            'complemento' => null,
            'bairro' => 'Centro',
            'cidade' => 'Manaus',
            'uf' => 'AM',
            'cep' => '69000000',
            'codigo_ibge' => '1302603',
            'telefone' => '92999990000',
            'email' => null,
            'contato_nome' => 'Joana',
            'contato_telefone' => '92988887777',
            'latitude' => -3.1019,
            'longitude' => -60.025,
            'observacao' => 'Abre às 7h',
            'vendedor_codigo_externo' => '57',
            'plano_pagamento_codigo_externo' => '030',
            'cobranca_codigo_externo' => null,
            'filial_codigo_externo' => null,
            'regiao_codigo_externo' => '2',
            'aprovado_em' => '2026-12-07T14:00:00Z',
            'enviado_erp_em' => null,
        ], $extra);
    }

    public function test_mapeamento_dos_valores_e_o_que_falta(): void
    {
        $valores = $this->winthor()->valores($this->cliente());

        $this->assertSame('11.222.333/0001-81', $valores['cgcent']);
        $this->assertSame('11222333000181', $valores['cnpj']);
        $this->assertSame(['57', '030', null, '1', '2', '12', '3'], [
            $valores['codusur1'], $valores['codplpag'], $valores['codcob'], $valores['codfilialnf'], $valores['numregiao'], $valores['codpraca'], $valores['codatv1'],
        ]);
        // Aprovado às 14h UTC = 10h em Manaus.
        $this->assertSame('2026-12-07 10:00:00', $valores['dtinclusao']);
        $this->assertSame('Horus c-1 | Abre às 7h | Contato: Joana 92988887777 | CNAE 4711302', $valores['obs']);
        $this->assertSame('Horus c-1', $valores['referencia']);
        $this->assertSame(1, $valores['importado']);

        // Sem RCA no Horus, vale o padrão do .env; sem os dois, falta.
        $semRca = $this->cliente(['vendedor_codigo_externo' => null]);
        $this->assertSame('99', $this->winthor(['rca' => '99'])->valores($semRca)['codusur1']);
        try {
            $this->winthor([])->valores($this->cliente(['vendedor_codigo_externo' => null, 'cidade' => '', 'cnpj' => '123']));
            $this->fail('Devia recusar o cliente incompleto.');
        } catch (ClienteIncompleto $e) {
            $this->assertSame('Falta para gravar no Winthor: CNPJ/CPF, cidade, código do vendedor (RCA) de quem pediu.', $e->getMessage());
        }
    }

    // ——— Rede do cliente novo (docs/197 no Horus) ———

    public function test_rede_desligada_grava_como_antes_sem_rede(): void
    {
        $cliente = $this->cliente(['rede_codigo_externo' => '12', 'rede_descricao' => 'Rede Silva']);
        $winthor = $this->winthor();
        $valores = $winthor->valores($cliente);

        $this->assertStringNotContainsString('CODREDE', $winthor->sqlDeInserir());
        $this->assertNull($valores['codrede']);
        $this->assertStringNotContainsString('Rede', $valores['obs']);
        $this->assertTrue($winthor->gravar($valores));
        $this->assertNull(DB::table('PCCLIENTFV')->value('CODREDE'));
        // O padrão da configuração é desligado.
        $this->assertFalse((bool) config('extrator.clientes_novos.enviar_rede'));
    }

    public function test_rede_ligada_grava_o_codigo_do_erp_ou_vai_sem_rede(): void
    {
        $winthor = $this->winthor(enviarRede: true);
        $this->assertMatchesRegularExpression('/IMPORTADO, CODREDE\s*\) VALUES .*:importado, :codrede\s*\)$/s', $winthor->sqlDeInserir());

        // Rede que veio do ERP: vai pelo código.
        $this->assertTrue($winthor->gravar($winthor->valores($this->cliente(['rede_codigo_externo' => '12', 'rede_descricao' => 'Rede Silva']))));
        $this->assertSame('12', DB::table('PCCLIENTFV')->where('CGCENT', '11.222.333/0001-81')->value('CODREDE'));

        // Rede só do Horus: sem rede, com o nome na OBS para o cadastro do ERP acertar.
        $soHorus = $winthor->valores($this->cliente(['uuid' => 'c-2', 'cnpj' => '11444777000161', 'cnpj_formatado' => '11.444.777/0001-61', 'rede_codigo_externo' => null, 'rede_descricao' => 'Rede do Bairro']));
        $this->assertNull($soHorus['codrede']);
        $this->assertStringEndsWith('Rede: Rede do Bairro (sem código no ERP)', $soHorus['obs']);
        $this->assertTrue($winthor->gravar($soHorus));
        $this->assertNull(DB::table('PCCLIENTFV')->where('CGCENT', '11.444.777/0001-61')->value('CODREDE'));

        // Sem rede (ou API antiga, sem as chaves): nulo e nada na OBS.
        $semRede = $winthor->valores($this->cliente(['uuid' => 'c-3']));
        $this->assertNull($semRede['codrede']);
        $this->assertStringNotContainsString('Rede', $semRede['obs']);
    }

    /** Pasta ERP_SQL_CLIENTES com os SQL padrão e o inserir.sql trocado pelo da base. */
    private function pastaComInserir(string $inserir): string
    {
        $pasta = $this->pasta.DIRECTORY_SEPARATOR.'sql-'.uniqid();
        mkdir($pasta, 0777, true);
        foreach (glob(resource_path('sql/winthor/cliente-fv/*.sql')) as $arquivo) {
            copy($arquivo, $pasta.DIRECTORY_SEPARATOR.basename($arquivo));
        }
        file_put_contents($pasta.'/inserir.sql', $inserir);

        return $pasta;
    }

    public function test_rede_ligada_usa_o_inserir_sql_ajustado_da_base(): void
    {
        // A base tirou LATITUDE/LONGITUDE (não existem) e incluiu uma coluna obrigatória fixa.
        $pasta = $this->pastaComInserir(<<<'SQL'
            -- ajustado na base: sem LATITUDE/LONGITUDE, com OBSERVACAO_PC obrigatória
            INSERT INTO PCCLIENTFV (
                CGCENT, TIPOFJ, CLIENTE, FANTASIA, ENDERENT, MUNICENT, ESTENT, CODUSUR1, CODPRACA, CODATV1,
                OBS, DTINCLUSAO, IMPORTADO, OBSERVACAO_PC
            ) VALUES (
                :cgcent, :tipofj, UPPER(:cliente), UPPER(:fantasia), UPPER(:enderent), UPPER(:municent), :estent, :codusur1, :codpraca, :codatv1,
                :obs, :dtinclusao, :importado, 'HORUS'
            );
            SQL);
        $winthor = $this->winthor(pastaSql: $pasta, enviarRede: true);

        $this->assertTrue($winthor->gravar($winthor->valores($this->cliente(['rede_codigo_externo' => '12', 'rede_descricao' => 'Rede Silva']))));
        $linha = DB::table('PCCLIENTFV')->first();
        $this->assertSame(['12', 'HORUS', null], [$linha->CODREDE, $linha->OBSERVACAO_PC, $linha->LATITUDE]);
        // Desligado, o mesmo arquivo vai como está, sem rede.
        $this->assertStringNotContainsString('CODREDE', $this->winthor(pastaSql: $pasta)->sqlDeInserir());
    }

    public function test_rede_ligada_respeita_inserir_com_rede_e_inserir_que_ja_tem_codrede(): void
    {
        $proprio = "INSERT INTO PCCLIENTFV (CGCENT, OBS, IMPORTADO, CODREDE) VALUES (:cgcent, :obs, :importado, NVL(:codrede, '0'))";
        $pasta = $this->pastaComInserir($proprio);
        $this->assertSame($proprio, $this->winthor(pastaSql: $pasta, enviarRede: true)->sqlDeInserir());

        file_put_contents($pasta.'/inserir-com-rede.sql', "INSERT INTO PCCLIENTFV (CGCENT, CODREDE) VALUES (:cgcent, :codrede)\n");
        $this->assertSame('INSERT INTO PCCLIENTFV (CGCENT, CODREDE) VALUES (:cgcent, :codrede)', $this->winthor(pastaSql: $pasta, enviarRede: true)->sqlDeInserir());
        // O arquivo à parte só vale com a rede ligada.
        $this->assertSame($proprio, $this->winthor(pastaSql: $pasta)->sqlDeInserir());
    }

    public function test_rede_ligada_com_inserir_fora_do_formato_avisa(): void
    {
        $pasta = $this->pastaComInserir("INSERT INTO PCCLIENTFV SELECT :cgcent, :obs FROM DUAL");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('inserir-com-rede.sql');
        $this->winthor(pastaSql: $pasta, enviarRede: true)->sqlDeInserir();
    }

    public function test_grava_na_fila_com_o_sql_isolado_e_devolve_recebido_ou_erro(): void
    {
        $this->fila['APROVADO'] = [
            $this->cliente(),
            $this->cliente(['uuid' => 'c-2', 'cnpj' => '11444777000161', 'cnpj_formatado' => '11.444.777/0001-61', 'razao_social' => null]),
            $this->cliente(['uuid' => 'c-3', 'cnpj' => '52998224725', 'cnpj_formatado' => '529.982.247-25', 'endereco' => str_repeat('Avenida ', 8)]),
        ];

        $resultado = $this->envio()->enviar();

        $this->assertSame([3, 1, 1, 1], [$resultado->lidos, $resultado->gravados, $resultado->incompletos, $resultado->recusadosPeloErp]);
        $linha = (array) DB::table('PCCLIENTFV')->first();
        $this->assertSame(['11.222.333/0001-81', 'MERCADO BOM PREçO LTDA', 'ISENTO', 'RUA DAS FLORES', 'AM', '69000000', '57', '12', '3', 1], [
            $linha['CGCENT'], $linha['CLIENTE'], $linha['IEENT'], $linha['ENDERENT'], $linha['ESTENT'], $linha['CEPENT'], $linha['CODUSUR1'],
            $linha['CODPRACA'], $linha['CODATV1'], (int) $linha['IMPORTADO'],
        ]);
        $this->assertSame('2026-12-07 10:00:00', $linha['DTINCLUSAO']);

        $this->assertSame(['uuid' => 'c-1', 'situacao' => 'RECEBIDO'], $this->retornos[0]);
        $this->assertSame('ERRO', $this->retornos[1]['situacao']);
        $this->assertStringContainsString('razão social', $this->retornos[1]['mensagens'][0]['texto']);
        $this->assertSame('ERRO', $this->retornos[2]['situacao']);
        $this->assertStringContainsString('ORA-12899', $this->retornos[2]['mensagens'][0]['texto']);
        $this->assertStringNotContainsString('insert into', strtolower($this->retornos[2]['mensagens'][0]['texto']));
    }

    public function test_reenvio_nao_duplica_e_rejeitado_e_trocado_pelo_corrigido(): void
    {
        $this->fila['APROVADO'] = [$this->cliente()];
        $this->envio()->enviar();

        // O RECEBIDO se perdeu: o cliente volta APROVADO e já está na fila.
        $resultado = $this->envio()->enviar();
        $this->assertSame([0, 1], [$resultado->gravados, $resultado->jaNaFila]);
        $this->assertSame(1, DB::table('PCCLIENTFV')->count());

        // Rejeitado no Winthor, corrigido no Horus e reenviado: a fila fica com a versão nova.
        DB::table('PCCLIENTFV')->update(['IMPORTADO' => 3, 'OBSERVACAO_PC' => 'Praça obrigatória']);
        $this->fila['APROVADO'] = [$this->cliente(['bairro' => 'Adrianópolis'])];
        $this->assertSame(1, $this->envio()->enviar()->gravados);
        $this->assertSame(1, DB::table('PCCLIENTFV')->count());
        $this->assertSame(['ADRIANóPOLIS', 1], [DB::table('PCCLIENTFV')->value('BAIRROENT'), (int) DB::table('PCCLIENTFV')->value('IMPORTADO')]);
    }

    public function test_acompanha_a_fila_e_o_cliente_criado_na_pcclient(): void
    {
        $winthor = $this->winthor();
        $documentos = [1 => '11222333000181', 2 => '11444777000161', 3 => '52998224725', 4 => '07552901001379', 5 => '11222333000262'];
        $clientes = [];
        foreach ($documentos as $n => $doc) {
            $clientes[$n] = $this->cliente(['uuid' => "c-{$n}", 'cnpj' => $doc, 'cnpj_formatado' => null, 'status' => 'ENVIADO_ERP', 'enviado_erp_em' => '2026-12-07T13:00:00Z']);
        }
        foreach ([1, 2, 3] as $n) {
            $winthor->gravar($winthor->valores($clientes[$n]));
        }
        $cgc = fn (int $n) => $winthor->valores($clientes[$n])['cgcent'];
        DB::table('PCCLIENTFV')->where('CGCENT', $cgc(1))->update(['CODCLI' => '18450', 'IMPORTADO' => 2]);
        DB::table('PCCLIENTFV')->where('CGCENT', $cgc(2))->update(['IMPORTADO' => 3, 'OBSERVACAO_PC' => ' Praça obrigatória ']);
        // 4: a rotina apagou a linha da fila e o cliente está na PCCLIENT (cadastrado hoje);
        // 5: só há um cliente antigo com o mesmo CNPJ (chamado #36), que não é o novo.
        DB::table('PCCLIENT')->insert([
            ['CODCLI' => '18460', 'CGCENT' => '07.552.901/0013-79', 'DTCADASTRO' => '2026-12-07 11:00:00'],
            ['CODCLI' => '500', 'CGCENT' => '11.222.333/0002-62', 'DTCADASTRO' => '2020-01-01 00:00:00'],
        ]);
        $this->fila['ENVIADO_ERP'] = array_values($clientes);

        $resultado = $this->envio()->acompanhar();

        $this->assertSame(2, $resultado->integrados);
        $this->assertSame([
            ['uuid' => 'c-1', 'situacao' => 'INTEGRADO', 'codigo_cliente_erp' => '18450'],
            ['uuid' => 'c-2', 'situacao' => 'ERRO', 'mensagens' => [['tipo' => 'ERRO', 'texto' => 'Praça obrigatória']]],
            ['uuid' => 'c-4', 'situacao' => 'INTEGRADO', 'codigo_cliente_erp' => '18460'],
        ], $this->retornos);
    }

    public function test_simulacao_nao_grava_e_comando_desligado_nao_faz_nada(): void
    {
        $this->fila['APROVADO'] = [$this->cliente()];

        $resultado = $this->envio()->enviar(simular: true);
        $this->assertSame(0, DB::table('PCCLIENTFV')->count());
        $this->assertSame('11.222.333/0001-81', $resultado->exemplos[0]['cgcent']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'clientes-pendentes/retorno?dry_run=1'));

        config(['extrator.clientes_novos.gravar' => false]);
        $this->artisan('horus:enviar-clientes')->expectsOutputToContain('desligado')->assertSuccessful();
    }

    public function test_sql_com_bind_que_o_extrator_nao_entrega_avisa_com_o_nome(): void
    {
        $pasta = $this->pasta.DIRECTORY_SEPARATOR.'sql';
        mkdir($pasta, 0777, true);
        file_put_contents($pasta.'/situacao.sql', "-- comentário com :ignorado\nSELECT 'PENDENTE' AS SITUACAO, TO_CHAR('HH24:MI') AS X FROM PCCLIENTFV WHERE CGCENT = :cgcent AND CODPRACA = :inventado");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(':inventado');
        $this->winthor([], $pasta)->situacao($this->winthor()->valores($this->cliente()));
    }

    public function test_linha_antiga_do_mesmo_cnpj_na_fila_nao_e_deste_pedido(): void
    {
        // CNPJ repetido (chamado #36): a fila ainda guarda a linha de um cadastro antigo, já importado.
        DB::table('PCCLIENTFV')->insert(['CGCENT' => '11.222.333/0001-81', 'CLIENTE' => 'ANTIGO', 'OBS' => 'Horus c-antigo', 'CODCLI' => '100', 'IMPORTADO' => 2]);
        DB::table('PCCLIENTFV')->insert(['CGCENT' => '11.222.333/0001-81', 'CLIENTE' => 'OUTRO CANAL', 'OBS' => 'cadastro pelo balcão', 'IMPORTADO' => 1]);
        $this->fila['APROVADO'] = [$this->cliente()];

        $resultado = $this->envio()->enviar();
        $this->assertSame([1, 0], [$resultado->gravados, $resultado->jaNaFila]);
        $this->assertSame(3, DB::table('PCCLIENTFV')->count());

        // Ainda pendente: não pega o CODCLI 100 do cadastro antigo.
        $this->retornos = [];
        $this->fila['ENVIADO_ERP'] = [$this->cliente(['status' => 'ENVIADO_ERP', 'enviado_erp_em' => '2026-12-07T13:00:00Z'])];
        $this->assertSame(0, $this->envio()->acompanhar()->integrados);
        $this->assertSame([], $this->retornos);

        // Rejeitado e corrigido: troca só a linha deste pedido.
        DB::table('PCCLIENTFV')->where('OBS', 'like', 'Horus c-1%')->update(['IMPORTADO' => 3]);
        $this->fila['APROVADO'] = [$this->cliente(['bairro' => 'Adrianópolis'])];
        $this->assertSame(1, $this->envio()->enviar()->gravados);
        $this->assertSame(3, DB::table('PCCLIENTFV')->count());
        $this->assertSame('100', DB::table('PCCLIENTFV')->where('OBS', 'Horus c-antigo')->value('CODCLI'));
    }

    public function test_remove_da_fila_o_recusado_depois_do_erro(): void
    {
        $winthor = $this->winthor();
        foreach (['c-1' => '11222333000181', 'c-2' => '11444777000161'] as $uuid => $doc) {
            $winthor->gravar($winthor->valores($this->cliente(['uuid' => $uuid, 'cnpj' => $doc, 'cnpj_formatado' => null])));
        }
        DB::table('PCCLIENTFV')->update(['IMPORTADO' => 3]);
        // c-2 foi reprocessado no Winthor por fora e virou cliente; c-3 nunca chegou à fila.
        DB::table('PCCLIENTFV')->where('CGCENT', '11.444.777/0001-61')->update(['CODCLI' => '555']);
        // Outro cadastro do mesmo CNPJ do c-1 fica.
        DB::table('PCCLIENTFV')->insert(['CGCENT' => '11.222.333/0001-81', 'OBS' => 'Horus c-9', 'IMPORTADO' => 1]);
        $recusado = fn (string $uuid, string $doc) => ['uuid' => $uuid, 'status' => 'RECUSADO', 'cnpj' => $doc, 'cnpj_formatado' => null, 'remover_da_fila_erp' => true, 'razao_social' => null];
        $this->fila['REMOVER'] = [$recusado('c-1', '11222333000181'), $recusado('c-2', '11444777000161'), $recusado('c-3', '07552901001379')];

        // Simulação não apaga.
        $this->envio()->remover(simular: true);
        $this->assertSame(3, DB::table('PCCLIENTFV')->count());

        $this->retornos = [];
        $resultado = $this->envio()->remover();

        $this->assertSame([3, 1, 1], [$resultado->lidos, $resultado->removidos, $resultado->jaEraCliente]);
        $this->assertSame(0, DB::table('PCCLIENTFV')->where('OBS', 'like', 'Horus c-1%')->count());
        $this->assertSame(1, DB::table('PCCLIENTFV')->where('OBS', 'like', 'Horus c-2%')->count());
        $this->assertSame(1, DB::table('PCCLIENTFV')->where('OBS', 'Horus c-9')->count());
        $this->assertSame([
            ['uuid' => 'c-1', 'situacao' => 'REMOVIDO'],
            ['uuid' => 'c-2', 'situacao' => 'REMOVIDO', 'mensagens' => [['tipo' => 'ALERTA', 'texto' => 'Não tirado da fila do Winthor: já virou o cliente 555.']]],
            ['uuid' => 'c-3', 'situacao' => 'REMOVIDO'],
        ], $this->retornos);
    }
}

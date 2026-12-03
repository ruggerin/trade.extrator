<?php

namespace Tests\Feature;

use App\Erp\FonteErp;
use App\Erp\Mapeador;
use App\Sincronizacao\ConferenciaLojas;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Conferência de códigos lojas do Horus × clientes do ERP (docs/129 §3.2), só leitura. */
class ConferenciaLojasTest extends TestCase
{
    /** Linhas cruas do "Winthor", passando pelo Mapeador como na fonte real. */
    private const ERP = [
        ['CODIGO_EXTERNO' => '100', 'FANTASIA' => 'SUPER A', 'CNPJ' => '11.111.111/0001-11', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => null, 'ATIVO' => 'S'],
        ['CODIGO_EXTERNO' => '200', 'FANTASIA' => 'SUPER B', 'CNPJ' => '22222222000122', 'VENDEDOR_1' => null, 'VENDEDOR_2' => null, 'ATIVO' => 'S'],
        ['CODIGO_EXTERNO' => '300', 'FANTASIA' => 'SUPER C', 'CNPJ' => '33333333000133', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => null, 'ATIVO' => 'N'],
        ['CODIGO_EXTERNO' => '301', 'FANTASIA' => 'SUPER C NOVO', 'CNPJ' => '33333333000133', 'VENDEDOR_1' => '20', 'VENDEDOR_2' => null, 'ATIVO' => 'S'],
        ['CODIGO_EXTERNO' => '400', 'FANTASIA' => 'SUPER D', 'CNPJ' => '44444444000144', 'VENDEDOR_1' => '10', 'VENDEDOR_2' => '20', 'ATIVO' => 'S'],
    ];

    private const HORUS = [
        ['uuid' => 'u1', 'codigo_externo' => '100', 'fantasia' => 'Super A', 'cnpj' => '11111111000111', 'ativo' => true],        // ok
        ['uuid' => 'u2', 'codigo_externo' => '200', 'fantasia' => 'Super B', 'ativo' => true],                                    // sem RCA
        ['uuid' => 'u3', 'codigo_externo' => '300', 'fantasia' => 'Super C', 'cnpj' => '33.333.333/0001-33', 'ativo' => true],   // excluído → sugere 301
        ['uuid' => 'u4', 'codigo_externo' => null, 'fantasia' => 'Super D', 'cnpj' => '44444444000144', 'ativo' => true],          // sem código → sugere 400
        ['uuid' => 'u5', 'codigo_externo' => '999', 'fantasia' => 'Fantasma', 'ativo' => true],                                    // não existe
        ['uuid' => 'u6', 'codigo_externo' => '555', 'fantasia' => 'Dup 1', 'ativo' => true],                                       // repetido
        ['uuid' => 'u7', 'codigo_externo' => '555', 'fantasia' => 'Dup 2', 'ativo' => true],                                       // repetido
        ['uuid' => 'u8', 'codigo_externo' => '100', 'fantasia' => 'Inativa', 'ativo' => false],                                    // fora (inativa)
    ];

    /** @return list<array<string, mixed>> */
    private function clientesErp(): array
    {
        return array_map(fn ($l) => Mapeador::item('conferencia-lojas', $l), self::ERP);
    }

    public function test_classifica_cada_loja_e_sugere_pelo_cnpj(): void
    {
        $c = ConferenciaLojas::cruzar(self::HORUS, $this->clientesErp());
        $porUuid = array_column($c->linhas, null, 'uuid_horus');

        $this->assertSame(7, $c->total());  // a inativa fica de fora
        $this->assertSame(ConferenciaLojas::OK, $porUuid['u1']['situacao']);
        $this->assertSame('10', $porUuid['u1']['rcas_erp']);
        $this->assertSame(ConferenciaLojas::SEM_RCA, $porUuid['u2']['situacao']);
        $this->assertSame(ConferenciaLojas::EXCLUIDO_NO_ERP, $porUuid['u3']['situacao']);
        $this->assertSame('301', $porUuid['u3']['sugestao_codigo_pelo_cnpj']);
        $this->assertSame(ConferenciaLojas::SEM_CODIGO, $porUuid['u4']['situacao']);
        $this->assertSame('400', $porUuid['u4']['sugestao_codigo_pelo_cnpj']);
        $this->assertSame(ConferenciaLojas::NAO_EXISTE_NO_ERP, $porUuid['u5']['situacao']);
        $this->assertSame('', $porUuid['u5']['sugestao_codigo_pelo_cnpj']);
        $this->assertSame(ConferenciaLojas::CODIGO_REPETIDO, $porUuid['u6']['situacao']);
        $this->assertSame(ConferenciaLojas::CODIGO_REPETIDO, $porUuid['u7']['situacao']);
        $this->assertSame(2, $c->casadas());
    }

    public function test_com_inativas_conta_todas(): void
    {
        $c = ConferenciaLojas::cruzar(self::HORUS, $this->clientesErp(), soAtivas: false);
        $this->assertSame(8, $c->total());
        // A inativa usa o 100, que também é da u1: agora o 100 fica repetido (u1, u8) além do 555 (u6, u7).
        $this->assertSame(4, $c->totais[ConferenciaLojas::CODIGO_REPETIDO]);
    }

    public function test_comando_le_os_dois_lados_grava_csv_e_nao_manda_nada(): void
    {
        $escritas = 0;
        Http::fake(function (Request $r) use (&$escritas) {
            if ($r->method() !== 'GET') {
                $escritas++;
            }

            return Http::response(['data' => self::HORUS, 'next_cursor' => null]);
        });
        config(['extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't']);
        $erp = $this->clientesErp();
        $this->app->bind(FonteErp::class, fn () => new class($erp) implements FonteErp
        {
            public function __construct(private readonly array $erp) {}

            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                return $rota === 'conferencia-lojas' ? $this->erp : [];
            }
        });
        $arquivo = sys_get_temp_dir().DIRECTORY_SEPARATOR.'conferencia-'.uniqid().'.csv';

        $this->artisan('horus:conferir-lojas', ['--arquivo' => $arquivo])
            ->expectsOutputToContain('Recebem pedidos do ERP: 2 de 7.')
            ->assertSuccessful();

        $this->assertSame(0, $escritas);
        $csv = file_get_contents($arquivo);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('excluido_no_erp;', $csv);
        $this->assertStringContainsString(';301;u3', $csv);
        @unlink($arquivo);
    }

    public function test_erro_do_oracle_nao_vaza_a_string_de_conexao(): void
    {
        Http::fake(fn () => Http::response(['data' => self::HORUS, 'next_cursor' => null]));
        config(['extrator.horus.url' => 'https://horus.teste/api/integracao/v1', 'extrator.horus.token' => 't']);
        $this->app->bind(FonteErp::class, fn () => new class implements FonteErp
        {
            public function ler(string $rota, ?CarbonInterface $desde): iterable
            {
                throw new \ErrorException('oci_connect(): ORA-12541: no listener ("(DESCRIPTION=(HOST=segredo))", "USUARIO", "SENHA")');
            }
        });

        $this->artisan('horus:conferir-lojas', ['--arquivo' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'x.csv'])
            ->expectsOutput('Falha ao ler o ERP (ORA-12541). Confira a conexão do .env.')
            ->doesntExpectOutputToContain('SENHA')
            ->assertFailed();
    }

    public function test_sincronizar_nao_mostra_a_senha_do_oracle(): void
    {
        $msg = \App\Console\Commands\SincronizarCommand::semCredenciais(
            'oci_connect(): ORA-12541: Cannot connect. No listener at host 1.2.3.4 port 8016. ("(DESCRIPTION = (HOST = x))", "USUARIO", "SENHA")'
        );
        $this->assertStringContainsString('ORA-12541', $msg);
        $this->assertStringNotContainsString('SENHA', $msg);
        $this->assertStringNotContainsString('USUARIO', $msg);
        $this->assertSame('Horus 422: x', \App\Console\Commands\SincronizarCommand::semCredenciais('Horus 422: x'));
    }
}

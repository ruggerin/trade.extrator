<?php

namespace Tests\Unit;

use App\Erp\Winthor\ConsultaLojaWinthor;
use Tests\TestCase;
use Tests\WinthorClientesFalso;

/**
 * Consulta de um cliente pelo código para o "Completar pelo ERP" (docs/165 §6.2 e §6.3): a
 * consulta-loja.sql roda no SQLite com PCCLIENT/PCREDECLIENTE/PCATIVI mínimas e dados inventados.
 */
class ConsultaLojaWinthorTest extends TestCase
{
    use WinthorClientesFalso;

    private function consulta(): ConsultaLojaWinthor
    {
        return new ConsultaLojaWinthor(resource_path('sql/winthor'), 'sqlite');
    }

    public function test_o_sql_usa_o_bind_e_nao_tem_coordenadas(): void
    {
        $arquivo = (string) file_get_contents(resource_path('sql/winthor/consulta-loja.sql'));
        $sql = $this->consulta()->consulta();

        $this->assertStringContainsString(':codcli', $sql);
        $this->assertStringNotContainsStringIgnoringCase('LATITUDE', $arquivo);
        $this->assertStringNotContainsStringIgnoringCase('LONGITUDE', $arquivo);
        $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|MERGE)\b/i', $sql);
        $this->assertStringStartsWith('SELECT', $sql);
        $this->assertStringEndsNotWith(';', $sql);
    }

    public function test_encontrado_traz_os_campos_do_horus_normalizados(): void
    {
        $this->criarWinthorClientes();

        $dados = $this->consulta()->consultar('4321');

        $this->assertSame([
            'codigo_externo' => '4321',
            'razao_social' => 'MERCADINHO FICTICIO LTDA',
            // Fantasia só com espaços cai para a razão social.
            'fantasia' => 'MERCADINHO FICTICIO LTDA',
            'cnpj' => '98765432000110',
            'endereco' => 'RUA IMAGINARIA',
            'numero' => '77',
            'bairro' => 'BAIRRO NENHUM',
            'cidade' => 'CIDADE FALSA',
            'uf' => 'am',
            'cep' => '69099999',
            'codigo_externo_rede' => '12',
            'rede' => 'REDE INVENTADA',
            'ramo_atividade' => 'MERCEARIA',
            'vendedores' => ['374'],
            'ativo' => 'S',
        ], $dados);
    }

    public function test_vendedor_repetido_e_vazio_saem_e_excluido_vem_com_ativo_n(): void
    {
        $this->criarWinthorClientes();

        $dados = $this->consulta()->consultar('555');

        $this->assertSame(['680'], $dados['vendedores']);
        $this->assertSame('N', $dados['ativo']);
        $this->assertArrayNotHasKey('cnpj', $dados, 'vazio no ERP fica fora (o Horus nunca apaga com vazio)');
        $this->assertArrayNotHasKey('rede', $dados);
    }

    public function test_nao_encontrado_e_null(): void
    {
        $this->criarWinthorClientes();

        $this->assertNull($this->consulta()->consultar('999'));
    }

    public function test_coluna_fora_do_contrato_nao_sai(): void
    {
        $dados = ConsultaLojaWinthor::dados([
            'CODIGO_EXTERNO' => '1', 'LATITUDE' => '-3.1', 'LONGITUDE' => '-60', 'TELEFONE' => '9290000', 'VENDEDOR_1' => '0', 'VENDEDOR_2' => null,
        ]);

        $this->assertSame(['codigo_externo' => '1'], $dados);
    }
}

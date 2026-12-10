<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PCCLIENT, PCREDECLIENTE e PCATIVI mínimas no SQLite em memória, para rodar a consulta-loja.sql de
 * verdade (docs/165 §8.2). NVL e REGEXP_REPLACE do Oracle viram funções do SQLite. Dados inventados.
 */
trait WinthorClientesFalso
{
    protected function criarWinthorClientes(): void
    {
        $pdo = DB::connection('sqlite')->getPdo();
        // No Oracle, texto vazio é NULL: NVL(TRIM('   '), x) dá x.
        $pdo->sqliteCreateFunction('NVL', fn ($a, $b) => $a === null || $a === '' ? $b : $a, 2);
        $pdo->sqliteCreateFunction('REGEXP_REPLACE', fn ($texto, $padrao, $troca) => $texto === null ? null : preg_replace('/'.$padrao.'/u', (string) $troca, (string) $texto), 3);

        Schema::create('PCCLIENT', function ($t) {
            $t->integer('CODCLI');
            foreach (['CLIENTE', 'FANTASIA', 'CGCENT', 'ENDERENT', 'NUMEROENT', 'BAIRROENT', 'MUNICENT', 'ESTENT', 'CEPENT', 'CODREDE',
                'CODATV1', 'CODUSUR1', 'CODUSUR2', 'DTEXCLUSAO', 'LATITUDE', 'LONGITUDE', 'TELENT'] as $c) {
                $t->string($c)->nullable();
            }
        });
        Schema::create('PCREDECLIENTE', function ($t) {
            $t->string('CODREDE');
            $t->string('DESCRICAO');
        });
        Schema::create('PCATIVI', function ($t) {
            $t->string('CODATIV');
            $t->string('RAMO');
        });

        DB::table('PCREDECLIENTE')->insert(['CODREDE' => '12', 'DESCRICAO' => ' REDE INVENTADA ']);
        DB::table('PCATIVI')->insert(['CODATIV' => '3', 'RAMO' => 'MERCEARIA']);
        DB::table('PCCLIENT')->insert([
            'CODCLI' => 4321,
            'CLIENTE' => ' MERCADINHO FICTICIO LTDA ',
            'FANTASIA' => '   ',
            'CGCENT' => '98.765.432/0001-10',
            'ENDERENT' => 'RUA IMAGINARIA',
            'NUMEROENT' => ' 77 ',
            'BAIRROENT' => 'BAIRRO NENHUM',
            'MUNICENT' => 'CIDADE FALSA',
            'ESTENT' => 'am',
            'CEPENT' => '69.099-999',
            'CODREDE' => '12',
            'CODATV1' => '3',
            'CODUSUR1' => '374',
            'CODUSUR2' => '0',
            'DTEXCLUSAO' => null,
            'LATITUDE' => '-3.1',
            'LONGITUDE' => '-60.0',
            'TELENT' => '92900000000',
        ]);
        DB::table('PCCLIENT')->insert([
            'CODCLI' => 555,
            'CLIENTE' => 'OUTRO CLIENTE INVENTADO',
            'FANTASIA' => 'OUTRO',
            'CGCENT' => '',
            'CODUSUR1' => '680',
            'CODUSUR2' => '680',
            'DTEXCLUSAO' => '2026-01-01',
        ]);
    }
}

<?php

namespace App\Mcp\Vendas;

use App\Services\Mcp\Argumentos as A;
use App\Services\Mcp\ConsultaWinthor;
use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;

/** Roteiro de visita dos clientes (PCROTACLI). */
class RotaTools
{
    private const DIAS = ['SEGUNDA', 'TERCA', 'QUARTA', 'QUINTA', 'SEXTA', 'SABADO', 'DOMINGO'];

    public function __construct(private readonly ConsultaWinthor $winthor) {}

    /**
     * Roteiro de visita (PCROTACLI): em que dia da semana e com que periodicidade (7, 15 ou 30 dias) um
     * vendedor visita cada cliente, e a próxima data prevista. Um cliente pode aparecer em mais de uma
     * linha (mais de um dia de visita, ou mais de um vendedor). Filtra por cliente, vendedor, dia da
     * semana ou data exata da próxima visita (use data para "quem está na rota de hoje/desse dia"). Por
     * padrão só traz rotas vigentes hoje; para ver tudo, informe somente_vigentes=false. Paginado.
     *
     * @param  int|null  $codcli  Só este cliente
     * @param  int|null  $codusur  Só este vendedor (RCA)
     * @param  string|null  $diasemana  Dia da semana da visita
     * @param  string|null  $data  Data exata da próxima visita (AAAA-MM-DD)
     * @param  bool  $somente_vigentes  Só rotas vigentes hoje (padrão true)
     * @param  int|null  $limite  Máximo de itens (1–200, padrão 50)
     * @param  int|null  $pagina  Página (padrão 1)
     */
    #[McpTool(name: 'rota_clientes')]
    public function rota(
        ?int $codcli = null,
        ?int $codusur = null,
        #[Schema(enum: ['SEGUNDA', 'TERCA', 'QUARTA', 'QUINTA', 'SEXTA', 'SABADO'])] ?string $diasemana = null,
        ?string $data = null,
        bool $somente_vigentes = true,
        ?int $limite = null,
        ?int $pagina = null,
    ): array {
        $dia = filled($diasemana) ? A::termo($diasemana, 3) : null;
        if ($dia !== null && ! in_array($dia, self::DIAS, true)) {
            throw new InvalidArgumentException("diasemana inválido: {$diasemana}. Use SEGUNDA, TERCA, QUARTA, QUINTA, SEXTA ou SABADO.");
        }
        $p = A::paginacao($limite, $pagina, 50);
        $linhas = $this->winthor->linhas('rota_clientes', [
            'codcli' => $codcli,
            'codusur' => $codusur,
            'diasemana' => $dia,
            'data_visita' => A::data($data, 'data'),
            'somente_vigentes' => $somente_vigentes ? 1 : 0,
            'pular' => $p['offset'],
            'limite' => $p['limite'],
        ]);

        return [
            'paginacao' => A::blocoPaginacao($p, (int) ($linhas[0]['total_linhas'] ?? 0), count($linhas)),
            'visitas' => array_map(fn ($l) => [
                'codusur' => (int) $l['codusur'],
                'vendedor' => A::texto($l['vendedor']),
                'codcli' => (int) $l['codcli'],
                'cliente' => A::texto($l['cliente']),
                'fantasia' => A::texto($l['fantasia']),
                'municipio' => A::texto($l['municipio']),
                'diasemana' => A::texto($l['diasemana']),
                'periodicidade_dias' => A::inteiro($l['periodicidade']),
                'proxima_visita' => A::dia($l['proxima_visita']),
                'vigencia_inicio' => A::dia($l['vigencia_inicio']),
                'vigencia_fim' => A::dia($l['vigencia_fim']),
            ], $linhas),
        ];
    }
}

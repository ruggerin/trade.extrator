<?php

namespace App\Erp\Winthor;

use Illuminate\Database\ConnectionInterface;

/**
 * Lê o dicionário de dados do Oracle (ALL_TABLES, ALL_TAB_COLUMNS, comentários e índices) para
 * conhecer as tabelas do Winthor antes de escrever as consultas (`horus:estrutura`). Só leitura:
 * o usuário do extrator já é só de leitura e só enxerga o que tem permissão.
 */
final class DicionarioOracle
{
    /** Colunas com dado pessoal: na amostra, só o começo do valor. */
    private const SENSIVEIS = '/(CGC|CPF|CNPJ|RG|EMAIL|TEL|FONE|CELULAR|NOME|CLIENTE|FANTASIA|ENDER|BAIRRO|CEP|CONJUGE|NASC|SENHA|OBS)/i';

    public function __construct(private ConnectionInterface $db, private ?string $esquema = null) {}

    /**
     * Uma tabela (ou visão): colunas com tipo e comentário, índices, linhas estimadas e amostra.
     * Vazio quando a tabela não existe ou o usuário não a enxerga.
     *
     * @return list<array<string, mixed>> uma entrada por dono (esquema) que tem a tabela
     */
    public function tabela(string $nome, int $amostra = 0): array
    {
        $nome = strtoupper(trim($nome));
        if (! preg_match('/^[A-Z0-9_$#]+$/', $nome)) {
            return [];
        }

        $donos = $this->linhas(
            "SELECT o.owner, o.object_type, t.num_rows, t.last_analyzed, tc.comments
               FROM all_objects o
               LEFT JOIN all_tables t ON t.owner = o.owner AND t.table_name = o.object_name
               LEFT JOIN all_tab_comments tc ON tc.owner = o.owner AND tc.table_name = o.object_name
              WHERE o.object_name = ? AND o.object_type IN ('TABLE', 'VIEW')".($this->esquema ? ' AND o.owner = ?' : '').'
              ORDER BY o.owner',
            $this->esquema ? [$nome, strtoupper($this->esquema)] : [$nome],
        );

        $resultado = [];
        foreach ($donos as $dono) {
            $owner = (string) $dono['owner'];
            $resultado[] = [
                'tabela' => $nome,
                'dono' => $owner,
                'tipo' => $dono['object_type'],
                'linhas_estimadas' => $dono['num_rows'] !== null ? (int) $dono['num_rows'] : null,
                'estatistica_em' => $dono['last_analyzed'],
                'comentario' => $dono['comments'],
                'colunas' => $this->linhas(
                    'SELECT c.column_name, c.data_type, c.data_length, c.data_precision, c.data_scale, c.nullable, cc.comments
                       FROM all_tab_columns c
                       LEFT JOIN all_col_comments cc ON cc.owner = c.owner AND cc.table_name = c.table_name AND cc.column_name = c.column_name
                      WHERE c.owner = ? AND c.table_name = ?
                      ORDER BY c.column_id',
                    [$owner, $nome],
                ),
                'indices' => $this->linhas(
                    "SELECT i.index_name, i.uniqueness, LISTAGG(ic.column_name, ', ') WITHIN GROUP (ORDER BY ic.column_position) AS colunas
                       FROM all_indexes i
                       JOIN all_ind_columns ic ON ic.index_owner = i.owner AND ic.index_name = i.index_name
                      WHERE i.table_owner = ? AND i.table_name = ?
                      GROUP BY i.index_name, i.uniqueness
                      ORDER BY i.uniqueness DESC, i.index_name",
                    [$owner, $nome],
                ),
                'amostra' => $amostra > 0 ? $this->amostra($owner, $nome, $amostra) : [],
            ];
        }

        return $resultado;
    }

    /**
     * Tabelas e visões cujo nome contém o trecho (ex.: "ROTA"), para achar a tabela certa.
     *
     * @return list<array<string, mixed>>
     */
    public function procurar(string $trecho): array
    {
        $trecho = strtoupper(trim($trecho));
        if (! preg_match('/^[A-Z0-9_$#%]+$/', $trecho)) {
            return [];
        }

        return $this->linhas(
            "SELECT o.owner, o.object_name, o.object_type, t.num_rows, tc.comments
               FROM all_objects o
               LEFT JOIN all_tables t ON t.owner = o.owner AND t.table_name = o.object_name
               LEFT JOIN all_tab_comments tc ON tc.owner = o.owner AND tc.table_name = o.object_name
              WHERE o.object_type IN ('TABLE', 'VIEW') AND o.object_name LIKE ?".($this->esquema ? ' AND o.owner = ?' : '').'
              ORDER BY o.object_name, o.owner',
            $this->esquema ? ['%'.$trecho.'%', strtoupper($this->esquema)] : ['%'.$trecho.'%'],
        );
    }

    /** @return list<array<string, mixed>> */
    private function amostra(string $dono, string $tabela, int $n): array
    {
        // Dono e tabela vêm do dicionário e passaram pelo filtro de nome: seguros para montar o SQL.
        if (! preg_match('/^[A-Z0-9_$#]+$/', $dono)) {
            return [];
        }
        $linhas = $this->linhas("SELECT * FROM \"{$dono}\".\"{$tabela}\" WHERE ROWNUM <= ?", [min($n, 20)]);

        return array_map(fn (array $linha) => self::mascarar($linha), $linhas);
    }

    /**
     * @param  array<string, mixed>  $linha
     * @return array<string, mixed>
     */
    public static function mascarar(array $linha): array
    {
        foreach ($linha as $coluna => $valor) {
            if ($valor !== null && preg_match(self::SENSIVEIS, (string) $coluna)) {
                $texto = trim((string) $valor);
                $linha[$coluna] = $texto === '' ? '' : mb_substr($texto, 0, 2).'***';
            }
        }

        return $linha;
    }

    /**
     * @param  list<mixed>  $parametros
     * @return list<array<string, mixed>>
     */
    private function linhas(string $sql, array $parametros): array
    {
        return array_map(
            fn ($linha) => array_change_key_case((array) $linha, CASE_LOWER),
            $this->db->select($sql, $parametros),
        );
    }
}

<?php

namespace App\Erp;

/**
 * Relatório em Markdown do levantamento de tabelas do ERP (`horus:estrutura`): o arquivo que a
 * equipe do Horus lê para escrever as consultas. Sem acesso a banco aqui, para testar.
 */
final class RelatorioEstrutura
{
    /**
     * @param  array<string, list<string>>  $blocos  bloco → tabelas pedidas
     * @param  array<string, list<array<string, mixed>>>  $tabelas  tabela → resultado do dicionário (vazio = não achada)
     * @param  array<string, list<array<string, mixed>>>  $procuras  trecho → objetos encontrados
     */
    public static function markdown(array $blocos, array $tabelas, array $procuras, string $geradoEm): string
    {
        $md = ["# Estrutura do ERP para o Horus\n", "Gerado em {$geradoEm} pelo `php artisan horus:estrutura` (só leitura).\n"];

        $faltando = [];
        foreach ($blocos as $tabelasDoBloco) {
            foreach ($tabelasDoBloco as $t) {
                if (empty($tabelas[$t])) {
                    $faltando[] = $t;
                }
            }
        }
        if ($faltando) {
            $md[] = '**Não encontradas** (não existem com esse nome ou o usuário não tem acesso): '.implode(', ', array_unique($faltando))."\n";
        }

        foreach ($procuras as $trecho => $objetos) {
            $md[] = "## Tabelas com \"{$trecho}\" no nome\n";
            if (! $objetos) {
                $md[] = "Nenhuma.\n";

                continue;
            }
            $md[] = "| Tabela | Dono | Tipo | Linhas | Comentário |\n|---|---|---|---|---|";
            foreach ($objetos as $o) {
                $md[] = sprintf('| %s | %s | %s | %s | %s |', $o['object_name'], $o['owner'], $o['object_type'], self::numero($o['num_rows'] ?? null), self::celula($o['comments'] ?? null));
            }
            $md[] = '';
        }

        foreach ($blocos as $bloco => $tabelasDoBloco) {
            $md[] = "## {$bloco}\n";
            foreach ($tabelasDoBloco as $t) {
                foreach ($tabelas[$t] ?? [] as $info) {
                    $md[] = self::tabela($info);
                }
                if (empty($tabelas[$t])) {
                    $md[] = "### {$t}\n\nNão encontrada.\n";
                }
            }
        }

        return implode("\n", $md)."\n";
    }

    /** @param  array<string, mixed>  $info */
    private static function tabela(array $info): string
    {
        $md = ["### {$info['tabela']} ({$info['dono']}, ".strtolower((string) $info['tipo']).')', ''];
        $md[] = 'Linhas estimadas: '.self::numero($info['linhas_estimadas']).($info['estatistica_em'] ? " (estatística de {$info['estatistica_em']})" : '').'.';
        if ($info['comentario']) {
            $md[] = 'Comentário: '.self::celula($info['comentario']);
        }
        $md[] = '';
        $md[] = "| Coluna | Tipo | Nulo | Comentário |\n|---|---|---|---|";
        foreach ($info['colunas'] as $c) {
            $md[] = sprintf('| %s | %s | %s | %s |', $c['column_name'], self::tipo($c), ($c['nullable'] ?? 'Y') === 'Y' ? 'sim' : 'não', self::celula($c['comments'] ?? null));
        }
        if ($info['indices']) {
            $md[] = '';
            $md[] = 'Índices: '.implode('; ', array_map(
                fn ($i) => ($i['uniqueness'] === 'UNIQUE' ? 'único ' : '')."({$i['colunas']})",
                $info['indices'],
            )).'.';
        }
        if ($info['amostra']) {
            $colunas = array_keys($info['amostra'][0]);
            $md[] = '';
            $md[] = 'Amostra (dado pessoal mascarado):';
            $md[] = '';
            $md[] = '| '.implode(' | ', $colunas).' |';
            $md[] = '|'.str_repeat('---|', count($colunas));
            foreach ($info['amostra'] as $linha) {
                $md[] = '| '.implode(' | ', array_map(fn ($v) => self::celula($v), array_values($linha))).' |';
            }
        }
        $md[] = '';

        return implode("\n", $md);
    }

    /** @param  array<string, mixed>  $c */
    private static function tipo(array $c): string
    {
        $tipo = (string) $c['data_type'];
        if ($tipo === 'NUMBER' && $c['data_precision'] !== null) {
            return "NUMBER({$c['data_precision']}".((int) $c['data_scale'] > 0 ? ",{$c['data_scale']}" : '').')';
        }
        if (in_array($tipo, ['VARCHAR2', 'CHAR', 'NVARCHAR2', 'NCHAR'], true)) {
            return "{$tipo}({$c['data_length']})";
        }

        return $tipo;
    }

    private static function numero(mixed $n): string
    {
        return $n === null ? '?' : number_format((float) $n, 0, ',', '.');
    }

    private static function celula(mixed $v): string
    {
        if ($v === null) {
            return '';
        }

        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], trim((string) $v));
    }
}

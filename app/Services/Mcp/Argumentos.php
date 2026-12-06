<?php

namespace App\Services\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Regras comuns dos argumentos das tools (docs/133 §3.1 e §7): limite 1–200, página, datas
 * AAAA-MM-DD com janela máxima, origem (empresa, vendedor ou equipe) e nível de produto. O erro sai
 * como InvalidArgumentException com uma mensagem que o Claude entende e corrige.
 */
final class Argumentos
{
    public const LIMITE_MAXIMO = 200;

    public const JANELA_MAXIMA_DIAS = 366;

    public static function limite(?int $limite, int $padrao): int
    {
        return max(1, min(self::LIMITE_MAXIMO, $limite ?? $padrao));
    }

    /** @return array{limite: int, pagina: int, offset: int} */
    public static function paginacao(?int $limite, ?int $pagina, int $padrao): array
    {
        $limite = self::limite($limite, $padrao);
        $pagina = max(1, $pagina ?? 1);

        return ['limite' => $limite, 'pagina' => $pagina, 'offset' => ($pagina - 1) * $limite];
    }

    /** Bloco "paginacao" da resposta. total vem do COUNT(*) OVER () da consulta. */
    public static function blocoPaginacao(array $paginacao, int $total, int $nestaPagina): array
    {
        return [
            'pagina' => $paginacao['pagina'],
            'limite' => $paginacao['limite'],
            'total' => $total,
            'tem_mais' => $paginacao['offset'] + $nestaPagina < $total,
        ];
    }

    public static function data(?string $valor, string $campo): ?string
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }
        try {
            $data = CarbonImmutable::createFromFormat('!Y-m-d', trim($valor));
        } catch (\Throwable) {
            $data = false;
        }
        if ($data === false || $data->format('Y-m-d') !== trim($valor)) {
            throw new InvalidArgumentException("{$campo} precisa estar no formato AAAA-MM-DD (recebi \"{$valor}\").");
        }

        return $data->format('Y-m-d');
    }

    /** @return array{data_inicio: string, data_fim: string} */
    public static function periodo(?string $inicio, ?string $fim, int $maximoDias = self::JANELA_MAXIMA_DIAS): array
    {
        $inicio = self::data($inicio, 'data_inicio');
        $fim = self::data($fim, 'data_fim');
        if ($inicio === null || $fim === null) {
            throw new InvalidArgumentException('Informe data_inicio e data_fim (AAAA-MM-DD). Para períodos relativos, chame calcular_periodo antes.');
        }
        if ($inicio > $fim) {
            throw new InvalidArgumentException("data_inicio ({$inicio}) é depois de data_fim ({$fim}).");
        }
        $dias = CarbonImmutable::parse($inicio)->diffInDays(CarbonImmutable::parse($fim)) + 1;
        if ($dias > $maximoDias) {
            throw new InvalidArgumentException("O período tem {$dias} dias; o máximo é {$maximoDias}. Divida em partes menores.");
        }

        return ['data_inicio' => $inicio, 'data_fim' => $fim];
    }

    /**
     * empresa | vendedor | equipe → filtros codusur e codsupervisor.
     *
     * @return array{origem: string, codusur: ?int, codsupervisor: ?int}
     */
    public static function origem(?string $origem, ?int $codusur, ?int $codsupervisor, string $padrao = 'empresa'): array
    {
        $origem = $origem ?: $padrao;

        return match ($origem) {
            'empresa' => ['origem' => 'empresa', 'codusur' => null, 'codsupervisor' => null],
            'vendedor' => $codusur !== null
                ? ['origem' => 'vendedor', 'codusur' => $codusur, 'codsupervisor' => null]
                : throw new InvalidArgumentException('origem=vendedor precisa do codusur (use vendedores_listar para achar).'),
            'equipe' => $codsupervisor !== null
                ? ['origem' => 'equipe', 'codusur' => null, 'codsupervisor' => $codsupervisor]
                : throw new InvalidArgumentException('origem=equipe precisa do codsupervisor (use supervisores_listar para achar).'),
            default => throw new InvalidArgumentException("origem inválida: {$origem}. Use empresa, vendedor ou equipe."),
        };
    }

    /**
     * geral | departamento | secao | produto + código → filtros codepto, codsec e codprod.
     *
     * @return array{nivel: string, codepto: ?int, codsec: ?int, codprod: ?int}
     */
    public static function nivel(?string $nivel, ?int $codigo): array
    {
        $nivel = $nivel ?: 'geral';
        $filtros = ['nivel' => $nivel, 'codepto' => null, 'codsec' => null, 'codprod' => null];
        if ($nivel === 'geral') {
            return $filtros;
        }
        $coluna = ['departamento' => 'codepto', 'secao' => 'codsec', 'produto' => 'codprod'][$nivel]
            ?? throw new InvalidArgumentException("nivel inválido: {$nivel}. Use geral, departamento, secao ou produto.");
        if ($codigo === null) {
            throw new InvalidArgumentException("nivel={$nivel} precisa do codigo.");
        }
        $filtros[$coluna] = $codigo;

        return $filtros;
    }

    /** Uma das opções da lista (nulo ou vazio = o padrão). @param list<string> $opcoes */
    public static function opcao(?string $valor, array $opcoes, string $campo, string $padrao): string
    {
        $valor = filled($valor) ? trim($valor) : $padrao;
        if (! in_array($valor, $opcoes, true)) {
            throw new InvalidArgumentException("{$campo} inválido: {$valor}. Use ".implode(', ', $opcoes).'.');
        }

        return $valor;
    }

    /** Texto de busca: sem acento, maiúsculo, mínimo de letras. */
    public static function termo(?string $termo, int $minimo = 3): string
    {
        $termo = trim((string) $termo);
        if (mb_strlen($termo) < $minimo) {
            throw new InvalidArgumentException("Informe ao menos {$minimo} caracteres para buscar.");
        }

        return mb_strtoupper(Str::ascii($termo));
    }

    public static function valor(mixed $numero): float
    {
        return round((float) ($numero ?? 0), 2);
    }

    public static function inteiro(mixed $numero): ?int
    {
        return $numero === null || $numero === '' ? null : (int) $numero;
    }

    public static function texto(mixed $texto): ?string
    {
        $texto = trim((string) ($texto ?? ''));

        return $texto === '' ? null : $texto;
    }

    /** Data do Oracle (string ou DateTime) → AAAA-MM-DD, ou null. */
    public static function dia(mixed $data): ?string
    {
        if ($data === null || $data === '') {
            return null;
        }

        return CarbonImmutable::parse($data instanceof \DateTimeInterface ? $data->format('Y-m-d H:i:s') : (string) $data)->format('Y-m-d');
    }

    public static function percentual(float $parte, float $todo): ?float
    {
        return $todo == 0.0 ? null : round($parte / $todo * 100, 2);
    }
}

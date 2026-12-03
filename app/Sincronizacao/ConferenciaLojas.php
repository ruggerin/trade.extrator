<?php

namespace App\Sincronizacao;

/**
 * Cruza as lojas do Horus com os clientes do ERP (docs/129 §3.2). Na empresa de trade a loja é
 * cadastrada no Horus e tudo o que vem do ERP (pedidos, entregas, carteira) casa por
 * `codigo_externo` = código do cliente no ERP; loja que não casa simplesmente não recebe nada.
 *
 * Só leitura dos dois lados. Cada loja cai em uma situação; para a que não casou pelo código, a
 * conferência sugere o cliente do ERP com o mesmo CNPJ (quando há um só).
 */
final class ConferenciaLojas
{
    public const OK = 'ok';

    public const SEM_RCA = 'sem_rca';

    public const SEM_CODIGO = 'sem_codigo';

    public const CODIGO_REPETIDO = 'codigo_repetido';

    public const NAO_EXISTE_NO_ERP = 'nao_existe_no_erp';

    public const EXCLUIDO_NO_ERP = 'excluido_no_erp';

    /** Texto de cada situação, na ordem em que aparecem no resumo. */
    public const DESCRICAO = [
        self::OK => 'casou e tem RCA',
        self::SEM_RCA => 'casou, mas o cliente não tem RCA no ERP (fica sem carteira)',
        self::SEM_CODIGO => 'loja sem código do cliente no Horus',
        self::CODIGO_REPETIDO => 'código repetido em mais de uma loja do Horus',
        self::NAO_EXISTE_NO_ERP => 'código não existe no ERP',
        self::EXCLUIDO_NO_ERP => 'código existe, mas o cliente foi excluído no ERP',
    ];

    /** @var list<array<string, mixed>> uma linha por loja do Horus */
    public array $linhas = [];

    /** @var array<string, int> situação => quantas lojas */
    public array $totais = [];

    /**
     * @param  iterable<array<string, mixed>>  $lojasHorus  itens de GET /lojas
     * @param  iterable<array<string, mixed>>  $clientesErp  itens da consulta conferencia-lojas (já mapeados)
     */
    public static function cruzar(iterable $lojasHorus, iterable $clientesErp, bool $soAtivas = true): self
    {
        $clientes = [];
        $porCnpj = [];
        foreach ($clientesErp as $c) {
            $codigo = self::texto($c['codigo_externo'] ?? null);
            if ($codigo === null) {
                continue;
            }
            $clientes[$codigo] = $c;
            $cnpj = self::digitos($c['cnpj'] ?? null);
            if ($cnpj !== null && ($c['ativo'] ?? true) !== false) {
                $porCnpj[$cnpj][] = $codigo;
            }
        }

        $lojas = [];
        $usos = [];
        foreach ($lojasHorus as $l) {
            if ($soAtivas && ($l['ativo'] ?? true) === false) {
                continue;
            }
            $lojas[] = $l;
            if (($codigo = self::texto($l['codigo_externo'] ?? null)) !== null) {
                $usos[$codigo] = ($usos[$codigo] ?? 0) + 1;
            }
        }

        $conferencia = new self;
        $conferencia->totais = array_fill_keys(array_keys(self::DESCRICAO), 0);
        foreach ($lojas as $l) {
            $codigo = self::texto($l['codigo_externo'] ?? null);
            $cliente = $codigo !== null ? ($clientes[$codigo] ?? null) : null;
            $situacao = match (true) {
                $codigo === null => self::SEM_CODIGO,
                $usos[$codigo] > 1 => self::CODIGO_REPETIDO,
                $cliente === null => self::NAO_EXISTE_NO_ERP,
                ($cliente['ativo'] ?? true) === false => self::EXCLUIDO_NO_ERP,
                empty($cliente['vendedores']) => self::SEM_RCA,
                default => self::OK,
            };

            // Não casou pelo código: o CNPJ costuma achar o cliente certo (se for um só).
            $sugestao = null;
            if (in_array($situacao, [self::SEM_CODIGO, self::NAO_EXISTE_NO_ERP, self::EXCLUIDO_NO_ERP], true)) {
                $candidatos = array_values(array_diff($porCnpj[self::digitos($l['cnpj'] ?? null) ?? ''] ?? [], [$codigo]));
                $sugestao = count($candidatos) === 1 ? $candidatos[0] : null;
            }

            $conferencia->totais[$situacao]++;
            $conferencia->linhas[] = [
                'situacao' => $situacao,
                'loja' => (string) ($l['fantasia'] ?? $l['razao_social'] ?? ''),
                'cidade' => (string) ($l['cidade'] ?? ''),
                'cnpj_horus' => (string) ($l['cnpj'] ?? ''),
                'codigo_horus' => $codigo ?? '',
                'cliente_erp' => $cliente ? (string) ($cliente['fantasia'] ?? $cliente['razao_social'] ?? '') : '',
                'rcas_erp' => $cliente ? implode('|', (array) ($cliente['vendedores'] ?? [])) : '',
                'sugestao_codigo_pelo_cnpj' => $sugestao ?? '',
                'uuid_horus' => (string) ($l['uuid'] ?? ''),
            ];
        }

        return $conferencia;
    }

    public function total(): int
    {
        return count($this->linhas);
    }

    /** Lojas que recebem pedidos do ERP (casaram pelo código), com ou sem RCA. */
    public function casadas(): int
    {
        return $this->totais[self::OK] + $this->totais[self::SEM_RCA];
    }

    private static function texto(mixed $valor): ?string
    {
        $t = is_scalar($valor) ? trim((string) $valor) : '';

        return $t === '' ? null : $t;
    }

    private static function digitos(mixed $valor): ?string
    {
        $d = preg_replace('/\D/', '', is_scalar($valor) ? (string) $valor : '');

        return $d === '' ? null : $d;
    }
}

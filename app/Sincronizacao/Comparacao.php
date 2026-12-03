<?php

namespace App\Sincronizacao;

/**
 * Compara a leitura do ERP com o retrato da última execução bem-sucedida da rota: uma assinatura
 * (hash) por item, indexada pela chave do item. Só vai ao Horus o que é novo ou mudou; o que estava
 * no retrato e não veio agora "sumiu" (apagado no ERP ou fora do filtro da consulta).
 *
 * O retrato novo só deve ser gravado depois que o Horus respondeu: item recusado fica com a
 * assinatura antiga (ou sem nenhuma), para ir de novo na próxima execução.
 */
class Comparacao
{
    /** @var array<string, string> chave => assinatura lida agora */
    private array $lidos = [];

    /**
     * @param  list<string>  $campos  campos que formam a chave do item
     * @param  array<string, string>  $retrato  chave => assinatura da última execução
     */
    public function __construct(
        private readonly array $campos,
        private readonly array $retrato,
    ) {}

    /**
     * Itens a mandar: novos ou mudados (todos, com `$todos`). Anota a assinatura de cada item lido.
     *
     * @param  iterable<array<string, mixed>>  $itens
     * @return \Generator<int, array<string, mixed>>
     */
    public function filtrar(iterable $itens, bool $todos = false): \Generator
    {
        foreach ($itens as $item) {
            $chave = $this->chave($item);
            $assinatura = md5(json_encode($item, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
            $this->lidos[$chave] = $assinatura;
            if ($todos || ($this->retrato[$chave] ?? null) !== $assinatura) {
                yield $item;
            }
        }
    }

    /** Quantos itens lidos não mudaram (não foram mandados). Chamar depois de consumir o filtro. */
    public function semMudanca(bool $todos = false): int
    {
        return $todos ? 0 : count(array_intersect_assoc($this->lidos, $this->retrato));
    }

    /** @return list<string> chaves do retrato que não vieram nesta leitura */
    public function sumidos(): array
    {
        return array_keys(array_diff_key($this->retrato, $this->lidos));
    }

    /** O item que inativa um sumido no Horus: só os campos da chave e `ativo` = false. */
    public function inativo(string $chave): array
    {
        return array_combine($this->campos, explode(' × ', $chave, count($this->campos))) + ['ativo' => false];
    }

    public function totalRetrato(): int
    {
        return count($this->retrato);
    }

    /**
     * Retrato a gravar: o que foi lido agora, menos os recusados (voltam à assinatura antiga). Os
     * sumidos saem se foram inativados; retidos, continuam, para a conta da próxima execução.
     *
     * @param  list<array<string, mixed>>  $recusados  itens recusados pelo Horus
     * @return array<string, string>
     */
    public function retratoNovo(array $recusados, bool $sumidosInativados): array
    {
        $novo = $this->lidos;
        foreach ($recusados as $item) {
            $chave = $this->chave($item);
            if (! isset($this->lidos[$chave])) {
                continue;  // inativação recusada (ex.: nunca chegou ao Horus): sai do retrato igual
            }
            if (isset($this->retrato[$chave])) {
                $novo[$chave] = $this->retrato[$chave];
            } else {
                unset($novo[$chave]);
            }
        }
        if (! $sumidosInativados) {
            $novo += array_intersect_key($this->retrato, array_flip($this->sumidos()));
        }

        return $novo;
    }

    public function chave(array $item): string
    {
        return implode(' × ', array_map(fn (string $campo) => (string) ($item[$campo] ?? ''), $this->campos));
    }
}

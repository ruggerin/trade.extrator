<?php

namespace App\Sincronizacao;

/**
 * Compara a leitura do ERP com o retrato da última execução bem-sucedida da rota: uma assinatura
 * (hash) por item, indexada pela chave do item. Só vai ao Horus o que é novo ou mudou; o que estava
 * no retrato e não veio agora "sumiu" (apagado no ERP ou fora do filtro da consulta).
 *
 * O retrato novo só deve ser gravado depois que o Horus respondeu: item recusado fica com a
 * assinatura antiga (ou sem nenhuma), para ir de novo na próxima execução.
 *
 * Memória (chamado #35): rota grande (rotas de visita, créditos, centenas de milhares de itens)
 * estourava os 128 MB com o retrato, a leitura e as cópias das duas. Agora cada item lido SAI do
 * retrato e entra na leitura (o total fica perto de uma cópia só); o que sobra no retrato no fim é
 * o que sumiu. A assinatura antiga só fica guardada para o item que mudou (`$antigas`), que é o que
 * pode voltar recusado. O mesmo objeto serve para uma execução: `retratoNovo()` consome a leitura.
 */
class Comparacao
{
    /** @var array<string, string> chave => assinatura lida agora */
    private array $lidos = [];

    /**
     * Itens lidos que mudaram: chave => assinatura do retrato ('' = item novo, não estava lá).
     *
     * @var array<string, string>
     */
    private array $antigas = [];

    /** @var array<string, string> chave => assinatura da última execução, ainda não lida agora */
    private array $retrato;

    private readonly int $totalRetrato;

    /**
     * @param  list<string>  $campos  campos que formam a chave do item
     * @param  array<string, string>  $retrato  chave => assinatura da última execução
     */
    public function __construct(
        private readonly array $campos,
        array $retrato,
    ) {
        $this->retrato = $retrato;
        $this->totalRetrato = count($retrato);
    }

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
            $antiga = $this->antiga($chave);
            if (isset($this->retrato[$chave])) {
                unset($this->retrato[$chave]);
            }
            if ($antiga !== $assinatura && ! isset($this->antigas[$chave])) {
                $this->antigas[$chave] = $antiga ?? '';
            }
            $this->lidos[$chave] = $assinatura;
            if ($todos || $antiga !== $assinatura) {
                yield $item;
            }
        }
    }

    /** Quantos itens lidos não mudaram (não foram mandados). Chamar depois de consumir o filtro. */
    public function semMudanca(bool $todos = false): int
    {
        if ($todos) {
            return 0;
        }
        // Chave repetida na leitura pode ter mudado e voltado ao que era.
        $voltaram = 0;
        foreach ($this->antigas as $chave => $antiga) {
            if ($antiga === $this->lidos[$chave]) {
                $voltaram++;
            }
        }

        return count($this->lidos) - count($this->antigas) + $voltaram;
    }

    /** @return list<string> chaves do retrato que não vieram nesta leitura */
    public function sumidos(): array
    {
        return array_map('strval', array_keys($this->retrato));
    }

    /** O item que inativa um sumido no Horus: só os campos da chave e `ativo` = false. */
    public function inativo(string $chave): array
    {
        return array_combine($this->campos, explode(' × ', $chave, count($this->campos))) + ['ativo' => false];
    }

    public function totalRetrato(): int
    {
        return $this->totalRetrato;
    }

    /**
     * Retrato a gravar: o que foi lido agora, menos os recusados (voltam à assinatura antiga). Os
     * sumidos saem se foram inativados; retidos, continuam, para a conta da próxima execução.
     * Chamar uma vez, no fim: aproveita a própria leitura, sem copiar.
     *
     * @param  iterable<string>  $chavesRecusadas  chaves (`chave()`) dos itens recusados pelo Horus
     * @return array<string, string>
     */
    public function retratoNovo(iterable $chavesRecusadas, bool $sumidosInativados): array
    {
        $novo = $this->lidos;
        $this->lidos = [];
        foreach ($chavesRecusadas as $chave) {
            $chave = (string) $chave;
            if (! isset($novo[$chave])) {
                continue;  // inativação recusada (ex.: nunca chegou ao Horus): sai do retrato igual
            }
            $antiga = $this->antigas[$chave] ?? $novo[$chave];
            if ($antiga !== '') {
                $novo[$chave] = $antiga;
            } else {
                unset($novo[$chave]);
            }
        }
        if (! $sumidosInativados) {
            $novo += $this->retrato;
        }

        return $novo;
    }

    public function chave(array $item): string
    {
        return implode(' × ', array_map(fn (string $campo) => (string) ($item[$campo] ?? ''), $this->campos));
    }

    /** Assinatura do retrato para a chave (null = item novo), mesmo que ela já tenha sido lida. */
    private function antiga(string $chave): ?string
    {
        if (isset($this->retrato[$chave])) {
            return $this->retrato[$chave];
        }
        if (isset($this->antigas[$chave])) {
            return $this->antigas[$chave] === '' ? null : $this->antigas[$chave];
        }

        // Já lida e sem mudança: a assinatura lida é a do retrato.
        return $this->lidos[$chave] ?? null;
    }
}

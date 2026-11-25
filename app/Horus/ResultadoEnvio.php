<?php

namespace App\Horus;

/** Soma dos lotes de uma rota, com os itens recusados (para o log de quem corrige no ERP). */
class ResultadoEnvio
{
    public int $total = 0;

    public int $criados = 0;

    public int $atualizados = 0;

    public int $semMudanca = 0;

    /** @var list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}> */
    public array $recusados = [];

    public function __construct(public readonly string $rota) {}

    /** @param  array<string, mixed>  $resposta  @param  list<array<string, mixed>>  $lote */
    public function somar(array $resposta, array $lote): void
    {
        $this->total += (int) ($resposta['total'] ?? count($lote));
        $this->criados += (int) ($resposta['created'] ?? 0);
        $this->atualizados += (int) ($resposta['updated'] ?? 0);
        $this->semMudanca += (int) ($resposta['unchanged'] ?? 0);
        foreach ($resposta['results'] ?? [] as $r) {
            if (($r['result'] ?? null) === 'error') {
                $this->recusados[] = [
                    'codigo' => $r['codigo_externo'] ?? null,
                    'mensagem' => (string) ($r['message'] ?? 'Recusado.'),
                    'item' => $lote[((int) $r['item']) - 1] ?? [],
                ];
            }
        }
    }

    public function resumo(): string
    {
        return sprintf(
            '%s: %d enviados, %d criados, %d atualizados, %d sem mudança, %d recusados',
            $this->rota, $this->total, $this->criados, $this->atualizados, $this->semMudanca, count($this->recusados),
        );
    }
}

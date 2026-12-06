<?php

namespace App\Sincronizacao;

use App\Erp\Winthor\PedidoIncompleto;
use App\Erp\Winthor\PedidosWinthor;
use App\Horus\ClienteHorus;
use Throwable;

/**
 * O caminho de volta: pedido de venda do Horus para o ERP (docs/118 e docs/124 §2.9 no
 * repositório do Horus). Duas etapas, cada uma termina num `PUT /pedidos-venda/retorno`:
 *
 * 1. enviar: pedidos AGUARDANDO vão para a fila do Winthor. Gravou (ou já estava lá) = RECEBIDO;
 *    faltou dado = ERRO com a mensagem, para quem emitiu corrigir no Horus.
 * 2. acompanhar: pedidos RECEBIDO são conferidos na fila (importado = IMPORTADO com o NUMPED,
 *    rejeitado = ERRO com o motivo, excluído = CANCELADO_NO_ERP), e os IMPORTADO recentes têm a
 *    posição da PCPEDC conferida (POSICAO quando muda).
 *
 * Falha do banco para a etapa (o pedido continua AGUARDANDO no Horus e volta na próxima execução),
 * mas os retornos já apurados são enviados antes: o que foi gravado no Winthor não fica sem
 * RECEBIDO. Se o RECEBIDO se perder, a próxima execução acha o pedido na fila e manda de novo.
 *
 * Simulação: lê o Horus e o Winthor e monta as linhas, sem gravar no Winthor; o retorno vai com
 * `dry_run`, então o Horus valida e nada muda.
 */
class EnvioPedidos
{
    /** Retornos por chamada (limite do PUT /pedidos-venda/retorno). */
    private const LOTE_RETORNO = 100;

    /** Posições finais: pedido faturado ou cancelado não muda mais. */
    private const POSICOES_FINAIS = ['F', 'C'];

    public function __construct(
        private readonly ClienteHorus $horus,
        private readonly PedidosWinthor $winthor,
        private readonly Estado $estado,
        private readonly int $diasAcompanhando = 30,
    ) {}

    public function enviar(bool $simular = false): ResultadoPedidos
    {
        $resultado = new ResultadoPedidos('enviar');
        $retornos = [];
        $falha = null;

        try {
            foreach ($this->horus->ler('pedidos-venda', ['status_integracao' => 'AGUARDANDO']) as $pedido) {
                $resultado->lidos++;
                try {
                    $linhas = $this->winthor->linhas($pedido);
                } catch (PedidoIncompleto $e) {
                    $resultado->incompletos++;
                    $retornos[] = $this->erro($pedido['uuid'], $e->getMessage());

                    continue;
                }

                if ($simular) {
                    $resultado->exemplos[] = $linhas;
                } elseif ($this->winthor->gravar($linhas)) {
                    $resultado->gravados++;
                } else {
                    $resultado->jaNaFila++;
                }
                $retornos[] = ['uuid' => $pedido['uuid'], 'situacao' => 'RECEBIDO'];
            }
        } catch (Throwable $e) {
            $falha = $e;
        }

        return $this->concluir($resultado, $retornos, $simular, $falha);
    }

    public function acompanhar(bool $simular = false): ResultadoPedidos
    {
        $resultado = new ResultadoPedidos('acompanhar');
        $retornos = [];
        $falha = null;

        try {
            foreach ($this->horus->ler('pedidos-venda', ['status_integracao' => 'RECEBIDO']) as $pedido) {
                $resultado->lidos++;
                $situacao = $this->naFila($pedido);
                $retorno = $situacao ? $this->retornoDaFila($pedido['uuid'], $situacao) : null;
                if ($retorno) {
                    $retornos[] = $retorno;
                }
            }

            $desde = now()->subDays($this->diasAcompanhando)->toDateString();
            foreach ($this->horus->ler('pedidos-venda', ['status_integracao' => 'IMPORTADO', 'from' => $desde]) as $pedido) {
                if (in_array($pedido['posicao_erp'] ?? null, self::POSICOES_FINAIS, true) || blank($pedido['numero_pedido_erp'] ?? null)) {
                    continue;
                }
                $resultado->lidos++;
                $posicao = $this->winthor->posicao((string) $pedido['numero_pedido_erp']);
                if ($posicao !== null && $posicao !== ($pedido['posicao_erp'] ?? null)) {
                    $retornos[] = ['uuid' => $pedido['uuid'], 'situacao' => 'POSICAO', 'posicao_erp' => $posicao];
                }
            }
        } catch (Throwable $e) {
            $falha = $e;
        }

        return $this->concluir($resultado, $retornos, $simular, $falha);
    }

    /** @return array{importado: int, numped: ?string, observacao: ?string}|null */
    private function naFila(array $pedido): ?array
    {
        if (blank($pedido['numero'] ?? null) || blank($pedido['loja_cnpj'] ?? null)) {
            return null;
        }

        return $this->winthor->situacao((int) $pedido['numero'], (string) $pedido['loja_cnpj']);
    }

    /**
     * IMPORTADO da PCPEDCFV → situação do retorno. Importado = situação configurada com NUMPED
     * (PedidosWinthor::importado, chamado #40); pendente/processando = nada a dizer ainda.
     */
    private function retornoDaFila(string $uuid, array $situacao): ?array
    {
        if ($this->winthor->importado($situacao)) {
            return ['uuid' => $uuid, 'situacao' => 'IMPORTADO', 'numero_pedido_erp' => $situacao['numped']];
        }

        return match ($situacao['importado']) {
            PedidosWinthor::REJEITADO => $this->erro($uuid, $situacao['observacao'] ?? 'Rejeitado pelo Winthor, sem motivo informado.'),
            PedidosWinthor::EXCLUIDO => ['uuid' => $uuid, 'situacao' => 'CANCELADO_NO_ERP', 'mensagens' => [['tipo' => 'INFO', 'texto' => 'Excluído da fila de pedidos do Winthor.']]],
            default => null,
        };
    }

    private function erro(string $uuid, string $mensagem): array
    {
        return ['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagens' => [['tipo' => 'ERRO', 'texto' => mb_substr($mensagem, 0, 1000)]]];
    }

    /**
     * Manda os retornos apurados, mesmo se a etapa falhou no meio, e então relança a falha. Se o
     * retorno também falhar, a falha da etapa é a que sobe (a do retorno vai para o log).
     */
    private function concluir(ResultadoPedidos $resultado, array $retornos, bool $simular, ?Throwable $falha): ResultadoPedidos
    {
        if ($retornos) {
            try {
                $quando = now();
                $resultado->retorno = $this->horus->enviar('pedidos-venda/retorno', $retornos, self::LOTE_RETORNO, $simular,
                    aoRecusar: $simular ? null : fn (array $recusados) => $this->estado->registrarRecusados('pedidos-venda/retorno', $recusados, $quando));
            } catch (Throwable $e) {
                if (! $falha) {
                    throw $e;
                }
                report($e);
            }
        }
        if ($falha) {
            throw $falha;
        }

        return $resultado;
    }
}

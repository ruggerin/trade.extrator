<?php

namespace App\Sincronizacao;

use App\Console\Commands\SincronizarCommand;
use App\Erp\Winthor\AcompanhamentoWinthor;
use App\Erp\Winthor\PedidoIncompleto;
use App\Erp\Winthor\PedidosWinthor;
use App\Horus\ClienteHorus;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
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
 * 3. acompanhamento (docs/141, só com ERP_PEDIDOS_ACOMPANHAMENTO): pedidos IMPORTADO recentes têm
 *    as críticas e as faltas/cortes por item lidos do Winthor e enviados em
 *    `PUT /pedidos-venda/acompanhamento` (idempotente: o Horus devolve `unchanged` no reenvio).
 *    Pedido faturado/cancelado sai da leitura só depois de concluído (ver ESTADO_CONCLUIDOS).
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

    /** Pedidos por chamada do PUT /pedidos-venda/acompanhamento (limite da API). */
    private const LOTE_ACOMPANHAMENTO = 100;

    /**
     * Pedido em posição final (F/C) ainda é lido por este tempo depois da última mudança de posição:
     * a etapa acompanhar manda a posição F antes desta etapa rodar, e o faturado só sai com F.
     */
    private const HORAS_DEPOIS_DA_POSICAO_FINAL = 24;

    /**
     * Pedidos finais já concluídos no acompanhamento (uuid => quando), na pasta de estado. Um pedido
     * final só deixa de ser lido depois de uma leitura bem-sucedida, aceita pelo Horus, feita depois
     * das HORAS_DEPOIS_DA_POSICAO_FINAL. Assim o pedido que já estava em F quando a etapa foi ligada,
     * ou cuja leitura falhou por dias, ainda recebe o faturado e a NF (dentro dos N dias).
     */
    private const ESTADO_CONCLUIDOS = 'pedidos-venda-acompanhamento-concluidos';

    /** Falhas seguidas de consulta no Winthor que encerram a etapa (coluna que não existe etc.). */
    private const FALHAS_SEGUIDAS = 5;

    public function __construct(
        private readonly ClienteHorus $horus,
        private readonly PedidosWinthor $winthor,
        private readonly Estado $estado,
        private readonly int $diasAcompanhando = 30,
        private readonly ?AcompanhamentoWinthor $acompanhamento = null,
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

    /**
     * Críticas e faltas/cortes dos pedidos IMPORTADO dos últimos N dias (docs/141). O que não tem
     * novidade nenhuma no Winthor não vai; o resto vai sempre (a API compara e devolve unchanged).
     *
     * Erro de consulta num pedido (as consultas ainda "A VALIDAR NO WINTHOR") não para os outros: o
     * pedido fica para a próxima execução e a etapa termina com a falha resumida (só o código ORA-,
     * sem a mensagem do driver). FALHAS_SEGUIDAS erros seguidos encerram a leitura (a consulta está
     * errada para todos).
     */
    public function acompanhamento(bool $simular = false): ResultadoPedidos
    {
        $resultado = new ResultadoPedidos('acompanhamento');
        if (! $this->acompanhamento) {
            return $resultado;
        }
        $itens = [];
        $falha = null;
        $limiteFinal = now()->subHours(self::HORAS_DEPOIS_DA_POSICAO_FINAL);
        $concluidos = $this->estado->retrato(self::ESTADO_CONCLUIDOS);
        $paraConcluir = [];
        $falhas = 0;
        $seguidas = 0;
        $primeiroErro = null;

        try {
            $desde = now()->subDays($this->diasAcompanhando)->toDateString();
            foreach ($this->horus->ler('pedidos-venda', ['status_integracao' => 'IMPORTADO', 'from' => $desde]) as $pedido) {
                if (blank($pedido['numero_pedido_erp'] ?? null)) {
                    continue;
                }
                $final = in_array($pedido['posicao_erp'] ?? null, self::POSICOES_FINAIS, true);
                if ($final && isset($concluidos[$pedido['uuid']])) {
                    continue;
                }
                $resultado->lidos++;
                try {
                    $winthor = $this->acompanhamento->ler((string) $pedido['numero_pedido_erp']);
                    $seguidas = 0;
                } catch (QueryException $e) {
                    $falhas++;
                    $primeiroErro ??= SincronizarCommand::semCredenciais($e->getMessage());
                    if (++$seguidas >= self::FALHAS_SEGUIDAS) {
                        break;
                    }

                    continue;
                }
                $item = AcompanhamentoWinthor::payload($pedido, $winthor, $this->naFila($pedido));
                $posicaoEm = filled($pedido['posicao_erp_em'] ?? null) ? Carbon::parse($pedido['posicao_erp_em']) : null;
                if ($final && (! $posicaoEm || $posicaoEm->lt($limiteFinal))) {
                    $paraConcluir[$pedido['uuid']] = true;
                }
                if ($item) {
                    $itens[] = $item;
                    if ($simular && count($resultado->exemplos) < 1) {
                        $resultado->exemplos[] = $item;
                    }
                }
            }
        } catch (Throwable $e) {
            $falha = $e;
        }

        $enviado = true;
        $recusados = [];
        if ($itens) {
            try {
                $quando = now();
                $resultado->retorno = $this->horus->enviar('pedidos-venda/acompanhamento', $itens, self::LOTE_ACOMPANHAMENTO, $simular,
                    aoRecusar: $simular ? null : function (array $lote) use ($quando, &$recusados) {
                        foreach ($lote as $r) {
                            $recusados[(string) ($r['item']['uuid'] ?? '')] = true;
                        }
                        $this->estado->registrarRecusados('pedidos-venda/acompanhamento', $lote, $quando);
                    });
            } catch (Throwable $e) {
                $enviado = false;
                if (! $falha) {
                    throw $e;
                }
                report($e);
            }
        }
        if (! $simular && $enviado) {
            $this->concluirFinais($concluidos, array_diff_key($paraConcluir, $recusados));
        }
        if ($falha) {
            throw $falha;
        }
        if ($falhas) {
            throw new AcompanhamentoIncompleto("{$falhas} pedido(s) sem leitura no Winthor (ficam para a próxima execução): {$primeiroErro}");
        }

        return $resultado;
    }

    /**
     * Grava os pedidos finais concluídos e tira os mais antigos que os N dias acompanhados (já
     * saíram da leitura de qualquer jeito).
     *
     * @param  array<string, string>  $concluidos
     * @param  array<string, true>  $novos
     */
    private function concluirFinais(array $concluidos, array $novos): void
    {
        $limite = now()->subDays($this->diasAcompanhando + 1);
        $antes = count($concluidos);
        $concluidos = array_filter($concluidos, fn ($quando) => Carbon::parse($quando)->gte($limite));
        if (! $novos && count($concluidos) === $antes) {
            return;
        }
        $agora = now()->toIso8601String();
        foreach (array_keys($novos) as $uuid) {
            $concluidos[$uuid] = $agora;
        }
        $this->estado->gravarRetrato(self::ESTADO_CONCLUIDOS, $concluidos);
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

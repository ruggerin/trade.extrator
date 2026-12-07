<?php

namespace App\Sincronizacao;

use App\Erp\Winthor\ClienteIncompleto;
use App\Erp\Winthor\ClientesWinthor;
use App\Erp\Winthor\ErroDeDadoNoErp;
use App\Horus\ClienteHorus;
use Carbon\Carbon;
use Throwable;

/**
 * Cliente novo pedido pelo vendedor no Horus para a fila de clientes do ERP (docs/143 no
 * repositório do Horus), no mesmo desenho do envio de pedidos (EnvioPedidos). Duas etapas, cada uma
 * termina num `PUT /clientes-pendentes/retorno`:
 *
 * 1. enviar: clientes APROVADO vão para a fila do Winthor. Gravou (ou já estava lá) = RECEBIDO;
 *    faltou dado ou o Winthor recusou o dado = ERRO com a mensagem, para o gestor corrigir.
 * 2. acompanhar: clientes ENVIADO_ERP são conferidos na fila e na PCCLIENT: criado = INTEGRADO com o
 *    código do cliente (o Horus cria a loja), rejeitado = ERRO com a crítica.
 * 3. remover: clientes que o gestor recusou depois do erro no ERP (`remover_da_fila=1`) saem da fila
 *    do Winthor (a linha rejeitada tem dados pessoais e podia ser reprocessada fora do Horus) e
 *    voltam REMOVIDO. Se a linha já virou cliente, não apaga e o REMOVIDO leva o aviso com o CODCLI.
 *
 * Falha do banco para a etapa, mas os retornos já apurados são enviados antes. Simulação: lê o
 * Horus e o Winthor e monta os valores, sem gravar; o retorno vai com `dry_run`.
 */
class EnvioClientes
{
    private const LOTE_RETORNO = 100;

    private const ROTA = 'clientes-pendentes';

    public function __construct(
        private readonly ClienteHorus $horus,
        private readonly ClientesWinthor $winthor,
        private readonly Estado $estado,
        private readonly string $fuso = 'America/Sao_Paulo',
    ) {}

    public function enviar(bool $simular = false): ResultadoClientes
    {
        $resultado = new ResultadoClientes('enviar');
        $retornos = [];
        $falha = null;

        try {
            foreach ($this->horus->ler(self::ROTA, ['status' => 'APROVADO']) as $cliente) {
                $resultado->lidos++;
                try {
                    $valores = $this->winthor->valores($cliente);
                } catch (ClienteIncompleto $e) {
                    $resultado->incompletos++;
                    $retornos[] = $this->erro($cliente['uuid'], $e->getMessage());

                    continue;
                }

                if ($simular) {
                    $resultado->exemplos[] = $valores;
                } else {
                    try {
                        $this->winthor->gravar($valores) ? $resultado->gravados++ : $resultado->jaNaFila++;
                    } catch (ErroDeDadoNoErp $e) {
                        $resultado->recusadosPeloErp++;
                        $retornos[] = $this->erro($cliente['uuid'], $e->getMessage());

                        continue;
                    }
                }
                $retornos[] = ['uuid' => $cliente['uuid'], 'situacao' => 'RECEBIDO'];
            }
        } catch (Throwable $e) {
            $falha = $e;
        }

        return $this->concluir($resultado, $retornos, $simular, $falha);
    }

    public function acompanhar(bool $simular = false): ResultadoClientes
    {
        $resultado = new ResultadoClientes('acompanhar');
        $retornos = [];
        $falha = null;

        try {
            foreach ($this->horus->ler(self::ROTA, ['status' => 'ENVIADO_ERP']) as $cliente) {
                $resultado->lidos++;
                try {
                    $valores = $this->winthor->valores($cliente);
                } catch (ClienteIncompleto) {
                    continue;
                }
                $situacao = $this->winthor->situacao($valores, $this->desde($cliente));
                $retorno = match ($situacao['situacao'] ?? null) {
                    ClientesWinthor::INTEGRADO => ['uuid' => $cliente['uuid'], 'situacao' => 'INTEGRADO', 'codigo_cliente_erp' => $situacao['codcli']],
                    ClientesWinthor::ERRO => $this->erro($cliente['uuid'], $situacao['mensagem'] ?? 'Rejeitado pelo Winthor, sem motivo informado.'),
                    default => null,
                };
                if ($retorno) {
                    $resultado->integrados += $retorno['situacao'] === 'INTEGRADO' ? 1 : 0;
                    $retornos[] = $retorno;
                }
            }
        } catch (Throwable $e) {
            $falha = $e;
        }

        return $this->concluir($resultado, $retornos, $simular, $falha);
    }

    public function remover(bool $simular = false): ResultadoClientes
    {
        $resultado = new ResultadoClientes('remover');
        $retornos = [];
        $falha = null;

        try {
            foreach ($this->horus->ler(self::ROTA, ['remover_da_fila' => 1]) as $cliente) {
                $resultado->lidos++;
                $havia = $this->winthor->remover($this->winthor->chave($cliente), $simular);
                $retorno = ['uuid' => $cliente['uuid'], 'situacao' => 'REMOVIDO'];
                if (($havia['situacao'] ?? null) === ClientesWinthor::INTEGRADO) {
                    $resultado->jaEraCliente++;
                    $retorno['mensagens'] = [['tipo' => 'ALERTA', 'texto' => "Não tirado da fila do Winthor: já virou o cliente {$havia['codcli']}."]];
                } elseif ($havia) {
                    $resultado->removidos++;
                }
                $retornos[] = $retorno;
            }
        } catch (Throwable $e) {
            $falha = $e;
        }

        return $this->concluir($resultado, $retornos, $simular, $falha);
    }

    /** Início do dia do envio (ou da aprovação), no fuso da empresa: cliente da PCCLIENT só a partir dele. */
    private function desde(array $cliente): string
    {
        $quando = $cliente['enviado_erp_em'] ?? $cliente['aprovado_em'] ?? null;

        return ($quando ? Carbon::parse($quando) : Carbon::now())->setTimezone($this->fuso)->startOfDay()->format('Y-m-d H:i:s');
    }

    private function erro(string $uuid, string $mensagem): array
    {
        return ['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagens' => [['tipo' => 'ERRO', 'texto' => mb_substr($mensagem, 0, 1000)]]];
    }

    private function concluir(ResultadoClientes $resultado, array $retornos, bool $simular, ?Throwable $falha): ResultadoClientes
    {
        if ($retornos) {
            try {
                $quando = now();
                $resultado->retorno = $this->horus->enviar(self::ROTA.'/retorno', $retornos, self::LOTE_RETORNO, $simular,
                    aoRecusar: $simular ? null : fn (array $recusados) => $this->estado->registrarRecusados(self::ROTA.'/retorno', $recusados, $quando));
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

<?php

namespace App\Sincronizacao;

use App\Erp\ConsultaLojaErp;
use App\Horus\ClienteHorus;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * "Completar pelo ERP" do admin do Horus (docs/165 no repositório do Horus): lê a fila de consultas
 * (`GET /consultas-loja`, que reserva as pendentes para esta integração), faz um SELECT por código no
 * ERP e devolve tudo num `PUT /consultas-loja/retorno`.
 *
 * Nunca grava na loja (quem aplica é a pessoa, no admin) e não guarda nada na pasta de estado: a
 * consulta seguinte é outra pergunta. Os dados do cliente vão só no corpo do PUT; log, painel e console
 * recebem contagens e uuid (§6.5).
 */
class ConsultaLojas
{
    public const ROTA_FILA = 'consultas-loja';

    public const ROTA_RETORNO = 'consultas-loja/retorno';

    /** No Winthor, `PCCLIENT.CODCLI` é número (docs/165 §6.3). */
    private const CODIGO_VALIDO = '/^\d{1,10}$/';

    /**
     * ORA- de "não chegou ao banco" (listener, serviço, rede, login, sessão caída): a rodada inteira
     * com um desses = Oracle fora, e o comando sai com erro para o painel e o monitor avisarem.
     */
    private const ORA_CONEXAO = [
        'ORA-01017', 'ORA-01034', 'ORA-03113', 'ORA-03114', 'ORA-03135', 'ORA-12154', 'ORA-12170', 'ORA-12514',
        'ORA-12521', 'ORA-12528', 'ORA-12537', 'ORA-12541', 'ORA-12543', 'ORA-12545', 'ORA-12547', 'ORA-28000',
    ];

    public function __construct(
        private readonly ClienteHorus $horus,
        private readonly ConsultaLojaErp $erp,
        private readonly int $limite = 20,
        private readonly int $tentativas = 1,
    ) {}

    public function processar(bool $simular = false): ResultadoConsultas
    {
        $resultado = new ResultadoConsultas($simular);
        $filtros = ['limit' => max(1, min(50, $this->limite))] + ($simular ? ['simular' => 1] : []);

        $respostas = [];
        $falhasDeConexao = 0;
        $ora = null;
        foreach ($this->horus->ler(self::ROTA_FILA, $filtros) as $consulta) {
            $uuid = (string) ($consulta['uuid'] ?? '');
            if ($uuid === '') {
                continue;
            }
            $resultado->lidas++;
            [$resposta, $semConexao, $codigoOra] = $this->responder($uuid, trim((string) ($consulta['codigo_externo'] ?? '')));
            if ($semConexao) {
                $falhasDeConexao++;
                $ora ??= $codigoOra;
                // Oracle fora (ERP_CONSULTAR_LOJAS_TENTATIVAS): sem responder, a reserva vence e o Horus
                // devolve a consulta para a fila (docs/165 §4.2), que volta na rodada seguinte com
                // `tentativas` + 1. Na última tentativa responde ERRO com o código ORA-. Sem `tentativas`
                // na fila (Horus antigo) ou no --simular (não reserva), responde na hora, como antes.
                $tentativa = isset($consulta['tentativas']) ? (int) $consulta['tentativas'] : null;
                if (! $simular && $tentativa !== null && $tentativa < $this->tentativas) {
                    $resultado->adiadas++;

                    continue;
                }
            }
            $respostas[] = $resposta;
            match ($resposta['situacao']) {
                'ENCONTRADO' => $resultado->encontradas++,
                'NAO_ENCONTRADO' => $resultado->naoEncontradas++,
                default => $resultado->comErro++,
            };
            if ($simular) {
                $resultado->simulacao[] = ['uuid' => $uuid, 'situacao' => $resposta['situacao'], 'campos' => array_keys($resposta['dados'] ?? [])];
            }
        }

        if ($resultado->lidas > 0 && $falhasDeConexao === $resultado->lidas) {
            $resultado->erpIndisponivel = $ora ?? 'sem código ORA-';
        }
        if (! $respostas) {
            return $resultado;
        }

        $retorno = $this->horus->enviar(self::ROTA_RETORNO, $respostas, 50, $simular, self::chave($respostas, $simular));
        foreach ($retorno->recusados as $recusado) {
            $mensagem = $recusado['mensagem'];
            // A consulta expirou ou outra resposta chegou antes (a primeira vale, docs/165 §4.3): nada a fazer.
            if (preg_match('/expirad|j[áa] respondid/iu', $mensagem)) {
                $resultado->descartadas++;

                continue;
            }
            $resultado->recusadas[] = ['uuid' => $recusado['item']['uuid'] ?? $recusado['codigo'], 'mensagem' => $mensagem];
        }

        return $resultado;
    }

    /**
     * Uma resposta da fila. Erro do ERP vira `ERRO` só daquela consulta, com o código ORA- e nada mais
     * (o driver oci8 põe usuário e senha na mensagem).
     *
     * @return array{0: array<string, mixed>, 1: bool, 2: ?string} resposta, se foi falha de conexão, código ORA-
     */
    private function responder(string $uuid, string $codigo): array
    {
        if (preg_match(self::CODIGO_VALIDO, $codigo) !== 1) {
            return [['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagem' => 'No Winthor o código do cliente só tem números.'], false, null];
        }
        // Zero à esquerda (docs/165 §4.3): o Oracle acharia o cliente pelo número ('00123' = 123) e a
        // resposta voltaria com outro `codigo_externo`, que o Horus recusa. E a loja com '00123' nunca
        // casaria com o que o extrator manda (pedidos, carteira vão com o CODCLI, '123').
        $semZeros = ltrim($codigo, '0');
        if ($semZeros !== $codigo) {
            $mensagem = $semZeros === ''
                ? 'No Winthor não existe cliente com o código 0.'
                : "No Winthor o código do cliente não tem zero à esquerda. Troque o código da loja para {$semZeros} e consulte de novo.";

            return [['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagem' => $mensagem], false, null];
        }

        try {
            $dados = $this->erp->consultar($codigo);
        } catch (QueryException $e) {
            $ora = self::codigoOra($e);
            if ($ora !== null && in_array($ora, self::ORA_CONEXAO, true)) {
                return [['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagem' => "Sem conexão com o ERP ({$ora}). Tente de novo em alguns minutos."], true, $ora];
            }

            return [['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagem' => 'Erro ao consultar o ERP'.($ora ? " ({$ora})" : '').'. Conferir consulta-loja.sql.'], false, $ora];
        } catch (Throwable $e) {
            // Sem a consulta na pasta, driver que não sobe: nenhuma consulta da rodada passa.
            $ora = self::codigoOra($e);

            return [['uuid' => $uuid, 'situacao' => 'ERRO', 'mensagem' => 'Erro ao consultar o ERP'.($ora ? " ({$ora})" : '').'. Conferir a conexão e a consulta-loja.sql do extrator.'], true, $ora];
        }

        return $dados === null
            ? [['uuid' => $uuid, 'situacao' => 'NAO_ENCONTRADO'], false, null]
            : [['uuid' => $uuid, 'situacao' => 'ENCONTRADO', 'dados' => $dados], false, null];
    }

    /**
     * `Idempotency-Key` determinística (docs/165 §6.3): a mesma rodada repetida (o Horus caiu no meio e a
     * fila reentregou as mesmas consultas) não grava duas vezes; resposta diferente gera outra chave. A
     * simulação tem prefixo próprio para a resposta do dry_run não valer depois para a de verdade.
     *
     * @param  list<array<string, mixed>>  $respostas
     */
    public static function chave(array $respostas, bool $simular = false): string
    {
        $pares = array_map(fn ($r) => $r['uuid'].':'.$r['situacao'], $respostas);
        sort($pares);

        return 'consultas-loja-'.($simular ? 'simular-' : '').substr(sha1(implode('|', $pares)), 0, 16);
    }

    public static function codigoOra(Throwable $e): ?string
    {
        return preg_match('/ORA-\d+/', $e->getMessage(), $m) === 1 ? $m[0] : null;
    }
}

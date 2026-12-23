<?php

namespace App\Sincronizacao;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Horus\ResultadoEnvio;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Uma rota por vez, em um de dois modos (config `extrator.rotas`):
 *
 * - Incremental (`incremental`): lê do ERP o que mudou desde a última marca, manda para o Horus em
 *   lotes e só então avança a marca (docs/119 §4). A marca nova é o INÍCIO da leitura — o que mudar
 *   no ERP durante o envio entra na próxima execução.
 * - Comparada (`chave`): lê tudo, mas só manda o que é novo ou mudou desde a última execução
 *   (App\Sincronizacao\Comparacao). Com `sumido_inativa`, o que estava lá da última vez e não veio
 *   agora vai como `ativo` = false: apagado no ERP, ou saiu do filtro da consulta.
 *
 * Trava do sumiço: se sumir mais de SUMIDOS_MAX_PCT do retrato (e mais de SUMIDOS_MIN itens), nada
 * é inativado — consulta quebrada ou base errada não pode derrubar o cadastro inteiro. O resto da
 * rota vai normalmente; `--inativar-sumidos` confirma um sumiço grande de verdade.
 *
 * `so_lojas_do_horus` (empresa de trade, docs/125): o ERP tem milhares de clientes e o Horus só as
 * lojas atendidas; o item de loja que não está no Horus fica de fora (contado, não recusado). A
 * lista de lojas vem de `GET /lojas` uma vez por execução. Vale também nas rotas comparadas (a
 * carteira, docs/129): a loja de fora nem entra no retrato, e vai como nova quando chegar ao Horus.
 * O item aponta a loja por `codigo_externo_loja`, ou pelo campo de `campo_loja`.
 *
 * `so_produtos_do_horus` (mix do trade): o par cujo produto (`campo_produto`, padrão
 * `codigo_externo_produto`) não está no Horus fica de fora, contado e sem entrar no retrato: o Horus o
 * recusaria todo dia, e cada rodada mandaria de novo e gravaria de novo no log de recusados. Vai como
 * novo quando o produto chegar ao Horus. A lista vem de `GET /produtos` (escopo `produtos:ler`).
 *
 * `endpoint`: a rota da API, quando não é o nome da rota do extrator. A rede da loja da empresa de
 * trade (`lojas-rede`) vai para `PUT /lojas` só com o código e a rede.
 *
 * `completa` ignora a marca e o retrato (manda tudo, e o Horus devolve `unchanged` para o que não
 * mudou). Simulação (`dry_run`) não avança a marca nem grava o retrato.
 *
 * Recusados (chamado #35): os de cada lote vão para o log do dia assim que o Horus responde, sem
 * acumular a rota inteira na memória. Nas rotas comparadas fica só a chave de cada um, para o retrato.
 */
class Sincronizador
{
    public const SUMIDOS_MAX_PCT = 20;

    public const SUMIDOS_MIN = 10;

    /** @var array<string, true>|null códigos das lojas do Horus, lidos uma vez por execução */
    private ?array $lojasDoHorus = null;

    /** @var array<string, true>|null códigos dos produtos do Horus, lidos uma vez por execução */
    private ?array $produtosDoHorus = null;

    /** @var array<string, true> produtos novos lidos nesta execução (só eles levam embalagem, chamado #59) */
    private array $produtosNovos = [];

    public function __construct(
        private readonly FonteErp $fonte,
        private readonly ClienteHorus $horus,
        private readonly Estado $estado,
        private readonly array $rotas,
        private readonly ?CarbonInterface $primeiraCarga = null,
    ) {}

    /**
     * `ERP_PRIMEIRA_CARGA_DESDE` (chamado #58), ou null quando vazia. Data inválida derruba a execução
     * com a mensagem para quem opera, em vez de ler o histórico inteiro sem avisar.
     */
    public static function primeiraCargaDaConfiguracao(): ?CarbonInterface
    {
        $valor = config('extrator.erp.primeira_carga_desde');
        if ($valor === null || $valor === '') {
            return null;
        }
        $data = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $valor) === 1
            ? \Carbon\Carbon::createFromFormat('!Y-m-d', (string) $valor)
            : false;
        if (! $data || $data->format('Y-m-d') !== $valor) {
            throw new InvalidArgumentException('ERP_PRIMEIRA_CARGA_DESDE inválida: use AAAA-MM-DD (ex.: 2026-11-01).');
        }

        return $data;
    }

    /** @return list<string> */
    public function rotasConhecidas(): array
    {
        return array_keys($this->rotas);
    }

    public function sincronizar(string $rota, bool $completa = false, bool $simular = false, bool $inativarSumidos = false): ResultadoEnvio
    {
        $config = $this->rotas[$rota] ?? throw new InvalidArgumentException("Rota desconhecida: {$rota}.");
        $inicio = now();
        $lote = (int) $config['lote'];

        if (! isset($config['chave']) || ($config['incremental'] ?? false)) {
            $desde = ! $completa && ($config['incremental'] ?? false) ? $this->estado->marca($rota) : null;
            // Primeira carga e --completa de pedidos/entregas não voltam antes da data configurada.
            if (($config['primeira_carga'] ?? false) && $this->primeiraCarga !== null && ($desde === null || $desde->lt($this->primeiraCarga))) {
                $desde = $this->primeiraCarga;
            }
            $foraDoHorus = 0;
            $itens = $this->fonte->ler($config['consulta'] ?? $rota, $desde);
            if ($config['so_lojas_do_horus'] ?? false) {
                $itens = $this->soLojasDoHorus($itens, $foraDoHorus, $config['campo_loja'] ?? 'codigo_externo_loja');
            }
            if ($config['so_interno'] ?? []) {
                $itens = $this->semCamposInternos($itens, (array) $config['so_interno']);
            }
            $resultado = $this->horus->enviar($config['endpoint'] ?? $rota, $itens, $lote, $simular, aoRecusar: $this->registrador($rota, $inicio, $simular));
            $resultado->foraDoHorus = $foraDoHorus;
            if (($config['historico_loja_nova'] ?? false) && ($config['so_lojas_do_horus'] ?? false) && ! $completa) {
                $this->historicoDeLojasNovas($rota, $config, $lote, $simular, $inicio, $resultado);
            }
        } else {
            $resultado = $this->comparada($rota, $config, $lote, $completa, $simular, $inativarSumidos, $inicio);
        }

        if (! $simular) {
            $this->estado->avancar($rota, $inicio);
        }
        if ($resultado->rota !== $rota) {
            $resultado->nome = $rota;
        }

        return $resultado;
    }

    /**
     * Grava os recusados de cada lote no log do dia (nada na simulação) e, com `$chaves`, anota a
     * chave de cada um.
     *
     * @param  array<string, true>|null  $chaves
     */
    private function registrador(string $rota, CarbonInterface $inicio, bool $simular, ?Comparacao $comparacao = null, ?array &$chaves = null): callable
    {
        return function (array $recusados) use ($rota, $inicio, $simular, $comparacao, &$chaves): void {
            if (! $simular) {
                $this->estado->registrarRecusados($rota, $recusados, $inicio);
            }
            if ($comparacao) {
                foreach ($recusados as $r) {
                    $chaves[$comparacao->chave($r['item'])] = true;
                }
            }
        };
    }

    private function comparada(string $rota, array $config, int $lote, bool $completa, bool $simular, bool $inativarSumidos, CarbonInterface $inicio): ResultadoEnvio
    {
        // `retrato` troca o arquivo do retrato quando a chave da rota muda: o antigo, indexado pela
        // chave velha, faria tudo parecer sumido.
        $nomeRetrato = $config['retrato'] ?? $rota;
        $comparacao = new Comparacao((array) $config['chave'], $this->estado->retrato($nomeRetrato));
        $foraDoHorus = 0;
        $itens = $this->fonte->ler($config['consulta'] ?? $rota, null);
        if ($config['so_lojas_do_horus'] ?? false) {
            $itens = $this->soLojasDoHorus($itens, $foraDoHorus, $config['campo_loja'] ?? 'codigo_externo_loja');
        }
        $foraDoCatalogo = 0;
        if ($config['so_produtos_do_horus'] ?? false) {
            $itens = $this->soProdutosDoHorus($itens, $foraDoCatalogo, $config['campo_produto'] ?? 'codigo_externo_produto');
        }
        if ($config['so_produtos_novos'] ?? false) {
            $itens = $this->soProdutosNovos($itens, $config['campo_produto'] ?? 'codigo_externo_produto');
        }
        if ($config['so_interno'] ?? []) {
            $itens = $this->semCamposInternos($itens, (array) $config['so_interno']);
        }
        $endpoint = $config['endpoint'] ?? $rota;
        $mudaram = $comparacao->filtrar($itens, $completa);
        $chavesRecusadas = [];
        $aoRecusar = $this->registrador($rota, $inicio, $simular, $comparacao, $chavesRecusadas);
        $resultado = ($config['pares_vendedor_loja'] ?? false)
            ? $this->enviarParesPorLoja($endpoint, $mudaram, $lote, $simular, $aoRecusar)
            : $this->horus->enviar($endpoint, $mudaram, $lote, $simular, aoRecusar: $aoRecusar);
        $resultado->foraDoHorus = $foraDoHorus;
        $resultado->produtosForaDoHorus = $foraDoCatalogo;
        $resultado->iguais = $comparacao->semMudanca($completa);

        $sumidos = ($config['sumido_inativa'] ?? false) ? $comparacao->sumidos() : [];
        $inativou = false;
        if ($sumidos && ! $inativarSumidos && $this->sumicoGrande(count($sumidos), $comparacao->totalRetrato())) {
            $resultado->sumidosRetidos = count($sumidos);
        } elseif ($sumidos) {
            // Inativação recusada só vai para o log: o sumido sai do retrato do mesmo jeito.
            $inativos = $this->horus->enviar($endpoint, array_map(fn ($c) => $comparacao->inativo($c), $sumidos), $lote, $simular,
                aoRecusar: $this->registrador($rota, $inicio, $simular));
            $resultado->juntar($inativos);
            $resultado->inativados = count($sumidos) - $inativos->totalRecusados;
            $inativou = true;
        }

        if (! $simular) {
            // Sem `sumido_inativa` o sumido só sai do retrato (se voltar, vai como novo).
            $this->estado->gravarRetrato($nomeRetrato, $comparacao->retratoNovo(array_keys($chavesRecusadas), $inativou || ! ($config['sumido_inativa'] ?? false)));
        }

        return $resultado;
    }

    /**
     * Carteira (docs/129 F1): o ERP dá uma linha por loja com a lista (`vendedores`); a API quer um
     * par loja × vendedor por item e SUBSTITUI a carteira de cada loja que vem no lote. Por isso o
     * lote só fecha entre uma loja e outra: loja partida em dois lotes perderia no segundo o
     * vendedor mandado no primeiro. Loja sem nenhum RCA no ERP não manda nada (a API não esvazia
     * carteira; o vínculo antigo fica até a loja ganhar outro RCA).
     *
     * @param  iterable<array<string, mixed>>  $lojas
     */
    private function enviarParesPorLoja(string $rota, iterable $lojas, int $lote, bool $simular, callable $aoRecusar): ResultadoEnvio
    {
        $resultado = new ResultadoEnvio($rota);
        $pares = [];
        $despachar = function () use (&$pares, $rota, $simular, $resultado, $aoRecusar): void {
            if ($pares) {
                $resultado->juntar($this->horus->enviar($rota, $pares, count($pares), $simular, aoRecusar: $aoRecusar));
                $pares = [];
            }
        };
        foreach ($lojas as $loja) {
            foreach ((array) ($loja['vendedores'] ?? []) as $codigo) {
                $pares[] = ['codigo_externo_loja' => $loja['codigo_externo_loja'], 'codigo_externo_vendedor' => $codigo];
            }
            if (count($pares) >= $lote) {
                $despachar();
            }
        }
        $despachar();

        return $resultado;
    }

    /**
     * @param  iterable<array<string, mixed>>  $itens
     * @return \Generator<array<string, mixed>>
     */
    private function soLojasDoHorus(iterable $itens, int &$fora, string $campoLoja): \Generator
    {
        if ($this->lojasDoHorus === null) {
            $this->lojasDoHorus = [];
            foreach ($this->horus->ler('lojas', [], 500) as $loja) {
                if (($loja['codigo_externo'] ?? null) !== null) {
                    $this->lojasDoHorus[(string) $loja['codigo_externo']] = true;
                }
            }
        }
        foreach ($itens as $item) {
            if (isset($this->lojasDoHorus[(string) ($item[$campoLoja] ?? '')])) {
                yield $item;
            } else {
                $fora++;
            }
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $itens
     * @return \Generator<array<string, mixed>>
     */
    private function soProdutosDoHorus(iterable $itens, int &$fora, string $campoProduto): \Generator
    {
        $doHorus = $this->produtosDoHorus();
        foreach ($itens as $item) {
            if (isset($doHorus[(string) ($item[$campoProduto] ?? '')])) {
                yield $item;
            } else {
                $fora++;
            }
        }
    }

    /**
     * Catálogo do trade só com produto novo (chamado #59): passa só o item cujo produto ainda não está
     * no Horus e, no próprio produto, só o ativo (não cria produto já inativo no Winthor). A lista do
     * Horus é lida uma vez por execução, antes de criar. A embalagem só vai para o produto novo lido
     * nesta execução (o grupo `catalogo` roda produtos antes de embalagens): a do produto inativo no
     * Winthor, que não foi criado, voltaria recusada todo dia.
     *
     * @param  iterable<array<string, mixed>>  $itens
     * @return \Generator<array<string, mixed>>
     */
    private function soProdutosNovos(iterable $itens, string $campoProduto): \Generator
    {
        $doHorus = $this->produtosDoHorus();
        foreach ($itens as $item) {
            if (isset($doHorus[(string) ($item[$campoProduto] ?? '')])) {
                continue;
            }
            $codigo = (string) ($item[$campoProduto] ?? '');
            if ($campoProduto === 'codigo_externo') {
                if (($item['ativo'] ?? true) === false) {
                    continue;
                }
                $this->produtosNovos[$codigo] = true;
            } elseif (! isset($this->produtosNovos[$codigo])) {
                continue;
            }
            yield $item;
        }
    }

    /** @return array<string, true> códigos dos produtos do Horus (GET /produtos, escopo produtos:ler) */
    private function produtosDoHorus(): array
    {
        if ($this->produtosDoHorus === null) {
            $this->produtosDoHorus = [];
            foreach ($this->horus->ler('produtos', [], 500) as $produto) {
                if (($produto['codigo_externo'] ?? null) !== null) {
                    $this->produtosDoHorus[(string) $produto['codigo_externo']] = true;
                }
            }
        }

        return $this->produtosDoHorus;
    }

    /**
     * Tira os campos que a consulta traz só para uso do extrator (ex.: `codigo_externo_loja` das
     * entregas, usado no filtro `so_lojas_do_horus`). A API recusa campo desconhecido.
     *
     * @param  iterable<array<string, mixed>>  $itens
     * @param  list<string>  $campos
     */
    private function semCamposInternos(iterable $itens, array $campos): \Generator
    {
        $remover = array_flip($campos);
        foreach ($itens as $item) {
            yield array_diff_key($item, $remover);
        }
    }

    /**
     * Histórico da loja que entrou no Horus (`historico_loja_nova`, ERP_HISTORICO_LOJA_NOVA, docs/196
     * no repositório do Horus, chamado #112). Com `so_lojas_do_horus`, o pedido de loja que ainda não
     * estava no Horus fica de fora e a marca anda: quando a loja chega depois, os pedidos dela
     * anteriores à marca nunca vão, mas a entrega (lida pela data da entrega ou do fechamento da
     * carga, dias depois) vai, e o Horus a recusa ("envie o pedido antes da entrega").
     *
     * Aqui a rota guarda as lojas do Horus que já viu (retrato `<rota>-lojas-do-horus`); loja nova
     * desde a última execução faz a MESMA consulta da rota ser lida desde a primeira carga
     * (ERP_PRIMEIRA_CARGA_DESDE, ou o histórico inteiro sem ela, como no --completa) só para essas
     * lojas. Na primeira execução com a opção ligada só grava as lojas vistas (sem reenvio).
     * O que já está no Horus volta `unchanged`. Simulação não grava o retrato.
     */
    private function historicoDeLojasNovas(string $rota, array $config, int $lote, bool $simular, CarbonInterface $inicio, ResultadoEnvio $resultado): void
    {
        $atuais = $this->lojasDoHorus ?? [];
        if (! $atuais) {
            // Lista vazia (Horus sem lojas ou leitura sem resultado): não troca o retrato, senão
            // todas as lojas pareceriam novas na próxima vez.
            return;
        }
        $retrato = $rota.'-lojas-do-horus';
        $vistas = $this->estado->retrato($retrato);
        $novas = $vistas ? array_diff_key($atuais, $vistas) : [];

        if ($novas) {
            $campo = $config['campo_loja'] ?? 'codigo_externo_loja';
            $itens = (function () use ($config, $rota, $novas, $campo) {
                foreach ($this->fonte->ler($config['consulta'] ?? $rota, $this->primeiraCarga) as $item) {
                    if (isset($novas[(string) ($item[$campo] ?? '')])) {
                        yield $item;
                    }
                }
            })();
            if ($config['so_interno'] ?? []) {
                $itens = $this->semCamposInternos($itens, (array) $config['so_interno']);
            }
            $resultado->juntar($this->horus->enviar($config['endpoint'] ?? $rota, $itens, $lote, $simular, aoRecusar: $this->registrador($rota, $inicio, $simular)));
            $resultado->lojasNovas = count($novas);
        }

        if (! $simular) {
            $this->estado->gravarRetrato($retrato, array_map(fn () => '1', $atuais));
        }
    }

    private function sumicoGrande(int $sumidos, int $retrato): bool
    {
        return $sumidos > self::SUMIDOS_MIN && $sumidos * 100 > $retrato * self::SUMIDOS_MAX_PCT;
    }
}

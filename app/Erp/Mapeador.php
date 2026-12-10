<?php

namespace App\Erp;

use Carbon\Carbon;

/**
 * Linha do banco do ERP → item da API do Horus (docs/119 §5). As consultas já devolvem as colunas
 * com o nome do campo do Horus (ex.: `SELECT C.CODCLI AS CODIGO_EXTERNO`); aqui só se acerta o
 * tipo: texto aparado, número com ponto, sim/não, data, e campo vazio fora (a API não apaga
 * campo ausente, então vazio e ausente dão no mesmo).
 *
 * Convenções das consultas:
 * - `VENDEDOR_1`, `VENDEDOR_2`... viram a lista `vendedores` da loja (rotas `lojas`, `carteira` e a
 *   `consulta-loja` do "Completar pelo ERP");
 * - `PLANOS` da cobrança, `FILIAIS` do plano e `PLANOS_PERMITIDOS` da loja vêm separados por "|"
 *   (ex.: LISTAGG) e viram lista — vazio = lista vazia, que a API entende como "qualquer";
 * - em `pedidos`, uma linha por item: colunas `ITEM_*` são do item, as outras do cabeçalho, e as
 *   linhas do mesmo pedido vêm juntas (ORDER BY o número do pedido).
 */
final class Mapeador
{
    private const DECIMAIS = [
        'latitude', 'longitude', 'peso_kg', 'preco_tabela', 'desconto_maximo_pct', 'multiplo_venda',
        'valor_minimo', 'fator', 'estoque_disponivel', 'limite_credito', 'credito_disponivel', 'titulos_vencidos_valor',
        'preco_1', 'preco_2', 'preco_3', 'preco_4', 'preco_5', 'preco_6', 'preco_7', 'preco_minimo', 'valor',
        'valor_total', 'valor_lucro_total', 'quantidade', 'preco_unitario', 'subtotal', 'custo_unitario', 'valor_lucro',
        'valor_previsto', 'quantidade_prevista', 'percentual_comissao',
    ];

    private const INTEIROS = ['numero_checkouts', 'prazo_medio_dias', 'prazo_maximo_dias', 'coluna_preco', 'titulos_vencidos_qtd',
        'positivacao_prevista', 'mix_previsto', 'pedidos_previstos'];

    private const BOOLEANOS = [
        'ativo', 'aceita_fracao', 'padrao', 'exige_credito', 'bonificacao', 'bloqueado', 'venda_bloqueada',
        'aceita_venda_sem_estoque', 'exige_autorizacao',
    ];

    private const DATAS = ['data_pedido', 'data_previsao_entrega', 'faturado_em', 'emissao', 'vencimento', 'pago_em', 'proxima_visita',
        'cliente_desde', 'ultima_compra_em'];

    private const DATAS_HORA = ['data_entrega', 'atualizado_em', 'bloqueado_em'];

    /** Textos que o ERP grava com zeros/brancos mas são códigos: nunca viram número. */
    private const CODIGOS = ['codigo_externo', 'codigo_barras', 'codigo_externo_produto', 'codigo_externo_loja', 'codigo_externo_vendedor', 'codigo_externo_rede', 'codigo_supervisor', 'numero_pedido', 'numero_nf', 'cep', 'cnpj',
        'filial', 'regiao', 'plano_pagamento', 'cobranca', 'documento', 'parcela',
    ];

    /** Colunas que vêm separadas por "|" (LISTAGG) e viram lista, por rota. */
    private const LISTAS = ['cobrancas' => ['planos'], 'planos-pagamento' => ['filiais'], 'lojas' => ['planos_permitidos'], 'rotas' => ['dias']];

    /** @param  array<string, mixed>|object  $linha */
    public static function item(string $rota, array|object $linha): array
    {
        $item = [];
        $vendedores = [];
        foreach ((array) $linha as $coluna => $valor) {
            $campo = strtolower((string) $coluna);
            if (str_starts_with($campo, 'vendedor_')) {
                $codigo = self::texto($valor);
                if ($codigo !== null) {
                    $vendedores[] = $codigo;
                }

                continue;
            }
            // Coluna de lista presente e vazia = lista vazia (a amarração saiu do ERP), não ausente.
            if (in_array($campo, self::LISTAS[$rota] ?? [], true)) {
                $item[$campo] = array_values(array_filter(array_map('trim', explode('|', (string) $valor)), fn ($p) => $p !== ''));

                continue;
            }
            $convertido = self::converter($campo, $valor);
            if ($convertido !== null) {
                $item[$campo] = $convertido;
            }
        }
        if (in_array($rota, ['lojas', 'carteira', 'conferencia-lojas', 'consulta-loja'], true) && $vendedores) {
            $item['vendedores'] = array_values(array_unique($vendedores));
        }
        // Título aberto vai com pago_em vazio: se ele foi pago e o pagamento estornado no ERP, o
        // Horus reabre (campo ausente não mexeria).
        if ($rota === 'titulos' && ! isset($item['pago_em']) && array_key_exists('pago_em', array_change_key_case((array) $linha))) {
            $item['pago_em'] = '';
        }

        return $item;
    }

    /**
     * Pedidos: junta as linhas de item de cada pedido.
     *
     * @param  iterable<array<string, mixed>|object>  $linhas
     * @return \Generator<int, array<string, mixed>>
     */
    public static function pedidos(iterable $linhas): \Generator
    {
        $atual = null;
        foreach ($linhas as $linha) {
            $cabecalho = [];
            $itemLinha = [];
            foreach ((array) $linha as $coluna => $valor) {
                $campo = strtolower((string) $coluna);
                str_starts_with($campo, 'item_') ? $itemLinha[substr($campo, 5)] = $valor : $cabecalho[$campo] = $valor;
            }
            $pedido = self::item('pedidos', $cabecalho);
            if ($atual !== null && ($atual['numero_pedido'] ?? null) !== ($pedido['numero_pedido'] ?? null)) {
                yield $atual;
                $atual = null;
            }
            $atual ??= $pedido + ['itens' => []];
            $item = self::item('pedidos', $itemLinha);
            if ($item) {
                $atual['itens'][] = $item;
            }
        }
        if ($atual !== null) {
            yield $atual;
        }
    }

    private static function converter(string $campo, mixed $valor): mixed
    {
        if (in_array($campo, self::CODIGOS, true)) {
            return self::texto($valor);
        }
        if (in_array($campo, self::DECIMAIS, true)) {
            return self::decimal($valor);
        }
        if (in_array($campo, self::INTEIROS, true)) {
            $v = self::decimal($valor);

            return $v === null ? null : (int) round($v);
        }
        if (in_array($campo, self::BOOLEANOS, true)) {
            return self::booleano($valor);
        }
        if (in_array($campo, self::DATAS, true)) {
            $t = self::texto($valor);

            return $t === null ? null : Carbon::parse($t)->toDateString();
        }
        if (in_array($campo, self::DATAS_HORA, true)) {
            $t = self::texto($valor);

            return $t === null ? null : Carbon::parse($t, config('app.timezone'))->toIso8601String();
        }

        return self::texto($valor);
    }

    private static function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $t = trim((string) $valor);

        return $t === '' ? null : $t;
    }

    /** Oracle devolve "12,5" com NLS pt-BR, ".5" sem zero, ou número. */
    private static function decimal(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $t = self::texto($valor);
        if ($t === null) {
            return null;
        }
        $t = str_contains($t, ',') ? str_replace(['.', ','], ['', '.'], $t) : $t;

        return is_numeric($t) ? (float) $t : null;
    }

    /** S/N, 1/0, true/false. Sem valor = não manda (a API mantém o que tem). */
    private static function booleano(mixed $valor): ?bool
    {
        if (is_bool($valor)) {
            return $valor;
        }
        $t = strtoupper((string) self::texto($valor));

        return match ($t) {
            'S', 'SIM', '1', 'TRUE', 'T', 'Y' => true,
            'N', 'NAO', 'NÃO', '0', 'FALSE', 'F' => false,
            default => null,
        };
    }
}

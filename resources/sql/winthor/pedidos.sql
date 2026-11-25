-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Pedidos faturados (docs/54, 61): uma linha por item, as do mesmo pedido juntas (ORDER BY).
-- Só os alterados desde a última extração (:desde). ITEM_* = campos do item.
SELECT C.NUMPED    AS NUMERO_PEDIDO,
       C.CODCLI    AS CODIGO_EXTERNO_LOJA,
       C.DATA      AS DATA_PEDIDO,
       C.NUMNOTA   AS NUMERO_NF,
       C.DTENTREGA AS DATA_PREVISAO_ENTREGA,
       C.VLTOTAL   AS VALOR_TOTAL,
       CASE C.POSICAO WHEN 'F' THEN 'FATURADO' WHEN 'C' THEN 'CANCELADO' ELSE 'NAO_FATURADO' END AS STATUS_FATURAMENTO,
       C.DTFAT     AS FATURADO_EM,
       I.CODPROD   AS ITEM_CODIGO_EXTERNO_PRODUTO,
       PR.DESCRICAO AS ITEM_DESCRICAO_PRODUTO,
       I.QT        AS ITEM_QUANTIDADE,
       I.PVENDA    AS ITEM_PRECO_UNITARIO,
       I.QT * I.PVENDA AS ITEM_SUBTOTAL,
       I.VLCUSTOFIN AS ITEM_CUSTO_UNITARIO
  FROM PCPEDC C
  JOIN PCPEDI I    ON I.NUMPED = C.NUMPED
  JOIN PCPRODUT PR ON PR.CODPROD = I.CODPROD
 WHERE GREATEST(NVL(C.DTFAT, C.DATA), C.DATA) >= TO_DATE(:desde, 'YYYY-MM-DD HH24:MI:SS') - 1
 ORDER BY C.NUMPED, I.NUMSEQ

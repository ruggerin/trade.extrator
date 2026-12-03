-- Winthor (Oracle) → Horus. Conferida na base da Via Certa em 29/11/2026 (docs/125).
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Uma linha por item, as do mesmo pedido juntas (ORDER BY). Só o que mudou desde a última
-- extração (:desde, com 1 dia de folga: nota cancelada costuma cair no mesmo dia). ITEM_* = item.
--
-- 1) Pedidos (PCPEDC/PCPEDI). Situação de faturamento pela POSICAO; bonificação (CONDVENDA 5) vai
--    como BONIFICADO, para não somar no faturamento. Faturado usa VLATEND (com corte).
-- 2) Devoluções de cliente (PCESTCOM + PCNFENT + itens em PCMOV, CODOPER 'ED'): cada nota de
--    devolução vira um pedido "DEV-<transação>" com valor negativo e situação DEVOLVIDO (docs/61,
--    decisão 8). Quantidade positiva, preço e custo negativos: o lucro sai negativo e a soma do
--    faturamento já dá o líquido. A observação liga ao pedido de origem.
SELECT TO_CHAR(C.NUMPED) AS NUMERO_PEDIDO,
       C.CODCLI    AS CODIGO_EXTERNO_LOJA,
       C.CODUSUR   AS CODIGO_EXTERNO_VENDEDOR,
       C.DATA      AS DATA_PEDIDO,
       C.NUMNOTA   AS NUMERO_NF,
       C.DTENTREGA AS DATA_PREVISAO_ENTREGA,
       -- Faturado: o valor atendido (bate com a nota; VLTOTAL é o digitado, antes do corte).
       CASE WHEN C.POSICAO = 'F' THEN C.VLATEND ELSE C.VLTOTAL END AS VALOR_TOTAL,
       CASE
         WHEN C.POSICAO = 'C' THEN 'CANCELADO'
         WHEN C.CONDVENDA = 5 AND C.POSICAO = 'F' THEN 'BONIFICADO'
         WHEN C.POSICAO = 'F' THEN 'FATURADO'
         ELSE 'NAO_FATURADO'
       END         AS STATUS_FATURAMENTO,
       C.DTFAT     AS FATURADO_EM,
       CAST(NULL AS VARCHAR2(120)) AS OBSERVACAO,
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
   -- Item cortado por inteiro fica de fora: a API recusa quantidade zero.
   AND I.QT > 0
UNION ALL
SELECT 'DEV-' || E.NUMTRANSENT AS NUMERO_PEDIDO,
       S.CODCLI      AS CODIGO_EXTERNO_LOJA,
       E.CODUSUR     AS CODIGO_EXTERNO_VENDEDOR,
       E.DTESTORNO   AS DATA_PEDIDO,
       N.NUMNOTA     AS NUMERO_NF,
       CAST(NULL AS DATE) AS DATA_PREVISAO_ENTREGA,
       -N.VLTOTAL    AS VALOR_TOTAL,
       'DEVOLVIDO'   AS STATUS_FATURAMENTO,
       E.DTESTORNO   AS FATURADO_EM,
       'Devolução do pedido ' || S.NUMPED AS OBSERVACAO,
       M.CODPROD     AS ITEM_CODIGO_EXTERNO_PRODUTO,
       PR.DESCRICAO  AS ITEM_DESCRICAO_PRODUTO,
       M.QT          AS ITEM_QUANTIDADE,
       -M.PUNIT      AS ITEM_PRECO_UNITARIO,
       -(M.QT * M.PUNIT) AS ITEM_SUBTOTAL,
       -M.CUSTOFIN   AS ITEM_CUSTO_UNITARIO
  FROM PCESTCOM E
  JOIN PCNFENT N   ON N.NUMTRANSENT = E.NUMTRANSENT
  JOIN PCNFSAID S  ON S.NUMTRANSVENDA = E.NUMTRANSVENDA
  JOIN PCMOV M     ON M.NUMTRANSENT = E.NUMTRANSENT AND M.CODOPER = 'ED'
  JOIN PCPRODUT PR ON PR.CODPROD = M.CODPROD
 WHERE E.DTESTORNO >= TO_DATE(:desde, 'YYYY-MM-DD HH24:MI:SS') - 1
   AND M.QT > 0
 ORDER BY 1, 11

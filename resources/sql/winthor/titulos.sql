-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Títulos do contas a receber (docs/120 §4.2), para a ficha do cliente no app. PCPREST.
-- Vão os abertos (todos, a cada execução) e os pagos desde a última extração (:desde), com PAGO_EM:
-- pago sai da lista do vendedor. As mesmas cobranças fora do crédito (bonificação, devolução...).
SELECT P.DUPLIC || '-' || P.PREST AS CODIGO_EXTERNO,
       P.CODCLI                   AS CODIGO_EXTERNO_LOJA,
       P.DUPLIC                   AS DOCUMENTO,
       P.PREST                    AS PARCELA,
       P.DTEMISSAO                AS EMISSAO,
       P.DTVENC                   AS VENCIMENTO,
       P.VALOR                    AS VALOR,
       P.CODCOB                   AS COBRANCA,
       P.DTPAG                    AS PAGO_EM
  FROM PCPREST P
 -- DESD = título desdobrado em outros (sai com DTPAG, mas não foi pago): não é pagamento.
 WHERE P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
   AND (P.DTPAG IS NULL OR P.DTPAG >= :desde)

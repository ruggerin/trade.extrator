-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Preço por região nas 7 colunas (docs/120 §4.6). PCTABPR; o plano de pagamento escolhe a coluna.
-- Só o que mudou desde :desde (a carga completa de domingo manda tudo).
SELECT T.CODPROD    AS CODIGO_EXTERNO_PRODUTO,
       T.NUMREGIAO  AS REGIAO,
       T.PVENDA1    AS PRECO_1,
       T.PVENDA2    AS PRECO_2,
       T.PVENDA3    AS PRECO_3,
       T.PVENDA4    AS PRECO_4,
       T.PVENDA5    AS PRECO_5,
       T.PVENDA6    AS PRECO_6,
       T.PVENDA7    AS PRECO_7,
       T.PERDESCMAX AS DESCONTO_MAXIMO_PCT,
       T.DTULTALTPVENDA AS ATUALIZADO_EM
  FROM PCTABPR T
 WHERE T.PVENDA1 IS NOT NULL
   AND NVL(T.DTULTALTPVENDA, SYSDATE) >= :desde

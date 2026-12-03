-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Regiões de preço (docs/120 §4.6). PCREGIAO.
SELECT R.NUMREGIAO AS CODIGO_EXTERNO,
       R.REGIAO    AS DESCRICAO,
       CASE WHEN NVL(R.STATUS, 'A') = 'I' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCREGIAO R

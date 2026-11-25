-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Embalagens de venda (docs/120), da filial :filial.
SELECT E.CODPROD     AS CODIGO_EXTERNO_PRODUTO,
       E.CODAUXILIAR AS CODIGO_BARRAS,
       E.EMBALAGEM   AS DESCRICAO,
       E.UNIDADE     AS UNIDADE,
       E.QTUNIT      AS FATOR,
       CASE WHEN NVL(E.ENVIAFV, 'S') = 'N' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCEMBALAGEM E
 WHERE E.CODFILIAL = :filial
   AND E.CODAUXILIAR IS NOT NULL

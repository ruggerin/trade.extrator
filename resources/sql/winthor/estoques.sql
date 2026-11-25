-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Disponível = geral − reservado − bloqueado (docs/120), da filial :filial.
SELECT E.CODPROD AS CODIGO_EXTERNO_PRODUTO,
       NVL(E.QTESTGER, 0) - NVL(E.QTRESERV, 0) - NVL(E.QTBLOQUEADA, 0) AS DISPONIVEL
  FROM PCEST E
 WHERE E.CODFILIAL = :filial

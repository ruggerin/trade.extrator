-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Entregas (docs/54): pedido + data-hora da entrega. Ajuste para a tabela de canhoto/entrega da base.
SELECT C.NUMPED      AS NUMERO_PEDIDO,
       C.DTENTREGA   AS DATA_ENTREGA
  FROM PCPEDC C
 WHERE C.POSICAO = 'F'
   AND C.DTENTREGA IS NOT NULL
   AND C.DTENTREGA <= SYSDATE
   AND C.DTENTREGA >= TO_DATE(:desde, 'YYYY-MM-DD HH24:MI:SS') - 1

-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Entregas (docs/54): pedido + data-hora da entrega. Ajuste para a tabela de canhoto/entrega da base.
-- Só pedido da primeira carga em diante (:primeira_carga, ERP_PRIMEIRA_CARGA_DESDE; mesmo critério de
-- data do pedidos.sql): o pedido anterior nunca foi ao Horus e a entrega voltaria recusada (chamado #65).
-- CODIGO_EXTERNO_LOJA só serve ao filtro `so_lojas_do_horus` (empresa de trade, docs/125); a API ignora.
SELECT TO_CHAR(C.NUMPED) AS NUMERO_PEDIDO,
       C.CODCLI      AS CODIGO_EXTERNO_LOJA,
       C.DTENTREGA   AS DATA_ENTREGA
  FROM PCPEDC C
 WHERE C.POSICAO = 'F'
   AND C.DTENTREGA IS NOT NULL
   AND C.DTENTREGA <= SYSDATE
   AND C.DTENTREGA >= TO_DATE(:desde, 'YYYY-MM-DD HH24:MI:SS') - 1
   AND GREATEST(NVL(C.DTFAT, C.DATA), C.DATA) >= TO_DATE(:primeira_carga, 'YYYY-MM-DD') - 1

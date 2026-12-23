-- Winthor (Oracle) → Horus. Entregas pelo fechamento da carga (ERP_ENTREGA_CRITERIO=carga_fechada).
-- Conferida na base da Via Certa em 23/12/2026.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
--
-- Por que não a PCPEDC.DTENTREGA (entregas.sql): ela é a PREVISÃO de entrega. Quando vira o dia
-- previsto, o pedido faturado ia ao Horus como entregue tendo chegado ou não (pedido 374011009, carga
-- ainda aberta, avisado ao promotor como entregue). Aqui o pedido só é entregue quando a carga dele
-- fecha no Winthor (PCCARREG.DTFECHA), o critério de "entregue" do próprio ERP. A informação chega
-- mais tarde (mediana de 4 dias depois do faturamento na Via Certa), mas é a entrega confirmada.
--
-- DTFECHA só tem a data; a hora do fechamento fica em HORAFECHA/MINUTOFECHA (às vezes vazias: vai
-- 00:00). Nunca no futuro.
-- Folga de 3 dias sobre a marca (:desde): o fechamento pode ser lançado com a data de um dia
-- anterior. Reenviar a mesma entrega não grava de novo (o Horus responde "sem mudança").
-- Só pedido da primeira carga em diante (:primeira_carga, mesmo critério do pedidos.sql, chamado #65).
-- CODIGO_EXTERNO_LOJA só serve ao filtro `so_lojas_do_horus` (empresa de trade, docs/125); a API ignora.
SELECT TO_CHAR(C.NUMPED) AS NUMERO_PEDIDO,
       C.CODCLI          AS CODIGO_EXTERNO_LOJA,
       LEAST(K.DTFECHA + NVL(K.HORAFECHA, 0) / 24 + NVL(K.MINUTOFECHA, 0) / 1440, SYSDATE) AS DATA_ENTREGA
  FROM PCPEDC C
  JOIN PCCARREG K ON K.NUMCAR = C.NUMCAR
 WHERE C.POSICAO = 'F'
   AND NVL(C.NUMCAR, 0) > 0
   AND K.DTFECHA IS NOT NULL
   AND K.DTFECHA <= SYSDATE
   AND K.DTFECHA >= TRUNC(TO_DATE(:desde, 'YYYY-MM-DD HH24:MI:SS')) - 3
   AND GREATEST(NVL(C.DTFAT, C.DATA), C.DATA) >= TO_DATE(:primeira_carga, 'YYYY-MM-DD') - 1

-- Winthor (Oracle) → Horus. Mix comprado da loja (Praxis #566), para a empresa de trade: os produtos
-- que cada cliente comprou nos últimos :mix_meses meses (ERP_MIX_MESES, padrão 6) entram no mix da
-- loja no Horus (PUT /mix, sem `replace`: só acrescenta, nunca apaga o mix curado no admin).
-- O extrator manda só as lojas que já estão no Horus (so_lojas_do_horus) e só o par novo (chave
-- loja × produto); o par que deixou de ser comprado fica no mix (a rota não tem sumido_inativa).
-- O nome de cada coluna (AS ...) é o campo da API do Horus (ver app/Erp/Mapeador.php); a API recusa
-- campo desconhecido, então só as duas colunas.
--
-- Mesmo critério de pedidos.sql: só pedido faturado (POSICAO 'F'; cancelado fica de fora), sem
-- bonificação (CONDVENDA 5: a loja recebeu, não comprou), sem troca (CONDVENDA 11: reposição de
-- avaria, decisão do Ruggeri em 10/12/2026) e sem item cortado por inteiro (QT = 0).
-- Devolução não entra (é outra tabela, PCESTCOM/PCMOV) e não tira o produto do mix.
-- Filtro de data obrigatório: PCPEDC/PCPEDI são pesadas, nunca ler sem ele.
SELECT DISTINCT
       C.CODCLI  AS CODIGO_EXTERNO_LOJA,
       I.CODPROD AS CODIGO_EXTERNO_PRODUTO
  FROM PCPEDC C
  JOIN PCPEDI I ON I.NUMPED = C.NUMPED
 WHERE C.DATA >= ADD_MONTHS(TRUNC(SYSDATE), -:mix_meses)
   AND C.POSICAO = 'F'
   AND NVL(C.CONDVENDA, 0) NOT IN (5, 11)
   AND I.QT > 0
 ORDER BY 1, 2

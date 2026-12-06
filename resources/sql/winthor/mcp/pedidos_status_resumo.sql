-- MCP pedidos_status_resumo: pedidos de venda (PCPEDC) emitidos no período, por status:
-- L liberado, M montado, B bloqueado, P pendente, F faturado com a carga aberta, E entregue (faturado
-- com a carga fechada: PCCARREG.DTFECHA). Cancelados ficam fora. Valor: faturado = VLATEND (com
-- corte), os demais = VLTOTAL, como ../pedidos.sql. :codsupervisor = o gravado no pedido.
SELECT STATUS, COUNT(*) AS PEDIDOS, SUM(VALOR) AS VALOR, COUNT(DISTINCT CODCLI) AS CLIENTES
  FROM (SELECT CASE WHEN C.POSICAO = 'F' AND CR.DTFECHA IS NOT NULL THEN 'E' ELSE C.POSICAO END AS STATUS,
               CASE WHEN C.POSICAO = 'F' THEN C.VLATEND ELSE C.VLTOTAL END AS VALOR,
               C.CODCLI
          FROM PCPEDC C
          LEFT JOIN PCCARREG CR ON CR.NUMCAR = C.NUMCAR AND C.NUMCAR > 0
         WHERE C.DATA >= TO_DATE(:data_inicio, 'YYYY-MM-DD')
           AND C.DATA <  TO_DATE(:data_fim, 'YYYY-MM-DD') + 1
           AND C.POSICAO <> 'C'
           AND (:codsupervisor IS NULL OR C.CODSUPERVISOR = :codsupervisor)
           AND (:codusur IS NULL OR C.CODUSUR = :codusur))
 GROUP BY STATUS
 ORDER BY 3 DESC

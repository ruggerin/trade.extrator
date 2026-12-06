-- MCP pedidos_status_listar: os pedidos de pedidos_status_resumo.sql, um por linha, paginado.
-- :status = L | M | B | P | F | E, ou nulo para todos.
-- A CONFERIR na base: PCCARREG.DATAMON (data da montagem da carga).
SELECT X.*, COUNT(*) OVER () AS TOTAL_LINHAS
  FROM (SELECT C.NUMPED, CASE WHEN C.POSICAO = 'F' AND CR.DTFECHA IS NOT NULL THEN 'E' ELSE C.POSICAO END AS STATUS,
               C.CODCLI, CL.CLIENTE, C.CODUSUR, U.NOME AS VENDEDOR, C.CODSUPERVISOR,
               CASE WHEN C.POSICAO = 'F' THEN C.VLATEND ELSE C.VLTOTAL END AS VALOR,
               C.CODPLPAG, PL.DESCRICAO AS PLANO_PAGAMENTO, C.CONDVENDA,
               C.DATA AS EMITIDO_EM, CR.DATAMON AS MONTADO_EM, C.DTFAT AS FATURADO_EM, CR.DTFECHA AS FECHADO_EM,
               C.NUMCAR, C.NUMNOTA
          FROM PCPEDC C
          LEFT JOIN PCCARREG CR ON CR.NUMCAR = C.NUMCAR AND C.NUMCAR > 0
          LEFT JOIN PCCLIENT CL ON CL.CODCLI = C.CODCLI
          LEFT JOIN PCUSUARI U  ON U.CODUSUR = C.CODUSUR
          LEFT JOIN PCPLPAG PL  ON PL.CODPLPAG = C.CODPLPAG
         WHERE C.DATA >= TO_DATE(:data_inicio, 'YYYY-MM-DD')
           AND C.DATA <  TO_DATE(:data_fim, 'YYYY-MM-DD') + 1
           AND C.POSICAO <> 'C'
           AND (:codsupervisor IS NULL OR C.CODSUPERVISOR = :codsupervisor)
           AND (:codusur IS NULL OR C.CODUSUR = :codusur)) X
 WHERE (:status IS NULL OR X.STATUS = :status)
 ORDER BY X.EMITIDO_EM DESC, X.NUMPED DESC
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

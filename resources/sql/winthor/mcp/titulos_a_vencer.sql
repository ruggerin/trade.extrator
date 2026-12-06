-- MCP titulos_a_vencer: títulos em aberto que vencem de hoje até hoje + :dias, somados por dia e
-- cobrança (a tool soma por dia e por cobrança). Mesmas cobranças fora de titulos_buscar.sql.
SELECT TRUNC(P.DTVENC) AS DTVENC, P.CODCOB, MAX(B.COBRANCA) AS COBRANCA,
       COUNT(*) AS TITULOS, SUM(P.VALOR) AS VALOR
  FROM PCPREST P
  LEFT JOIN PCCOB B ON B.CODCOB = P.CODCOB
 WHERE P.DTPAG IS NULL
   AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
   AND P.DTVENC >= TRUNC(SYSDATE)
   AND P.DTVENC < TRUNC(SYSDATE) + :dias + 1
   AND (:codfilial IS NULL OR P.CODFILIAL = :codfilial)
   AND (:codcob IS NULL OR P.CODCOB = :codcob)
 GROUP BY TRUNC(P.DTVENC), P.CODCOB
 ORDER BY 1, 2

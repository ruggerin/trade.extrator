-- MCP receber_resumo: contas a receber em aberto por faixa de atraso, agrupado por :agrupar_por
-- (faixa_atraso = uma linha só; filial | supervisor | vendedor | cobranca). O supervisor é o do
-- vendedor do título (PCUSUARI.CODSUPERVISOR). Mesmas cobranças fora de titulos_buscar.sql.
SELECT CODIGO, MAX(NOME) AS NOME, COUNT(*) AS TITULOS, SUM(VALOR) AS TOTAL,
       SUM(CASE WHEN ATRASO <= 0 THEN VALOR ELSE 0 END) AS A_VENCER,
       SUM(CASE WHEN ATRASO BETWEEN 1 AND 30 THEN VALOR ELSE 0 END) AS ATE_30,
       SUM(CASE WHEN ATRASO BETWEEN 31 AND 60 THEN VALOR ELSE 0 END) AS DE_31_A_60,
       SUM(CASE WHEN ATRASO BETWEEN 61 AND 90 THEN VALOR ELSE 0 END) AS DE_61_A_90,
       SUM(CASE WHEN ATRASO > 90 THEN VALOR ELSE 0 END) AS ACIMA_DE_90
  FROM (SELECT P.VALOR, TRUNC(SYSDATE) - TRUNC(P.DTVENC) AS ATRASO,
               CASE :agrupar_por WHEN 'filial' THEN TO_CHAR(P.CODFILIAL)
                                 WHEN 'supervisor' THEN TO_CHAR(U.CODSUPERVISOR)
                                 WHEN 'vendedor' THEN TO_CHAR(P.CODUSUR)
                                 WHEN 'cobranca' THEN TO_CHAR(P.CODCOB)
                                 ELSE 'TODOS' END AS CODIGO,
               CASE :agrupar_por WHEN 'filial' THEN F.FANTASIA
                                 WHEN 'supervisor' THEN S.NOME
                                 WHEN 'vendedor' THEN U.NOME
                                 WHEN 'cobranca' THEN B.COBRANCA
                                 ELSE 'TODOS' END AS NOME
          FROM PCPREST P
          LEFT JOIN PCUSUARI U ON U.CODUSUR = P.CODUSUR
          LEFT JOIN PCSUPERV S ON S.CODSUPERVISOR = U.CODSUPERVISOR
          LEFT JOIN PCFILIAL F ON F.CODIGO = P.CODFILIAL
          LEFT JOIN PCCOB B ON B.CODCOB = P.CODCOB
         WHERE P.DTPAG IS NULL
           AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
           AND (:codfilial IS NULL OR P.CODFILIAL = :codfilial))
 GROUP BY CODIGO
 ORDER BY TOTAL DESC

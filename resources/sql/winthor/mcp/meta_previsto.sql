-- MCP meta: metas do período (PCMETA, mensal: DATA = dia 1 do mês). O mês de data_inicio entra
-- inteiro. TIPOMETA M geral, P produto, D departamento, S seção; :codigo = código do item.
-- Equipe = soma das metas dos RCAs do supervisor (PCUSUARI.CODSUPERVISOR atual).
SELECT TO_CHAR(M."DATA", 'YYYY-MM') AS MES,
       SUM(M.VLVENDAPREV) AS VALOR_PREVISTO,
       SUM(M.QTVENDAPREV) AS QUANTIDADE_PREVISTA,
       SUM(M.CLIPOSPREV)  AS POSITIVACAO_PREVISTA,
       MAX(M.MIXPREV)     AS MIX_PREVISTO,
       COUNT(DISTINCT M.CODUSUR) AS VENDEDORES
  FROM PCMETA M
  JOIN PCUSUARI U ON U.CODUSUR = M.CODUSUR
 WHERE M.TIPOMETA = :tipometa
   AND M."DATA" >= TRUNC(TO_DATE(:data_inicio, 'YYYY-MM-DD'), 'MM')
   AND M."DATA" <= TO_DATE(:data_fim, 'YYYY-MM-DD')
   AND (:codusur IS NULL OR M.CODUSUR = :codusur)
   AND (:codsupervisor IS NULL OR U.CODSUPERVISOR = :codsupervisor)
   AND (:codigo IS NULL OR M.CODIGO = :codigo)
 GROUP BY TO_CHAR(M."DATA", 'YYYY-MM')
 ORDER BY 1

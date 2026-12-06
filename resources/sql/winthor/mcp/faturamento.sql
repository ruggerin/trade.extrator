-- MCP faturamento (e totais de faturamento_por_cliente e o realizado de meta). Regras da rotina 1464:
-- - bruto = venda (PCMOV CODOPER 'S'), QTCONT x PUNITCONT, sem DTCANCEL;
-- - devolução = entrada de devolução (CODOPER 'ED'), pela data da nota de entrada (DTMOV);
-- - custo = CUSTOFIN x quantidade das vendas e bonificações (CODOPER 'SB'), menos o das devoluções.
-- A CONFERIR na base: se a bonificação é mesmo CODOPER 'SB' nesta versão do Winthor.
-- Filtros opcionais (nulo = sem filtro): :codusur, :codsupervisor (equipe atual do RCA), :codepto,
-- :codsec, :codprod, :codcli.
WITH MOV AS (
    SELECT M.CODOPER, M.CODCLI, M.CODPROD, M.NUMTRANSVENDA,
           NVL(M.QTCONT, 0) AS QT,
           ROUND(NVL(M.QTCONT, 0) * NVL(M.PUNITCONT, 0), 2) AS VALOR,
           NVL(M.QTCONT, 0) * NVL(M.CUSTOFIN, 0) AS CUSTO
      FROM PCMOV M
      JOIN PCPRODUT PR ON PR.CODPROD = M.CODPROD
      JOIN PCUSUARI U  ON U.CODUSUR = M.CODUSUR
     WHERE M.DTMOV >= TO_DATE(:data_inicio, 'YYYY-MM-DD')
       AND M.DTMOV <  TO_DATE(:data_fim, 'YYYY-MM-DD') + 1
       AND M.CODOPER IN ('S', 'SB', 'ED')
       AND M.DTCANCEL IS NULL
       AND (:codusur IS NULL OR M.CODUSUR = :codusur)
       AND (:codsupervisor IS NULL OR U.CODSUPERVISOR = :codsupervisor)
       AND (:codepto IS NULL OR PR.CODEPTO = :codepto)
       AND (:codsec IS NULL OR PR.CODSEC = :codsec)
       AND (:codprod IS NULL OR M.CODPROD = :codprod)
       AND (:codcli IS NULL OR M.CODCLI = :codcli)
)
SELECT NVL(SUM(CASE WHEN CODOPER = 'S'  THEN VALOR END), 0) AS FATURAMENTO_BRUTO,
       NVL(SUM(CASE WHEN CODOPER = 'ED' THEN VALOR END), 0) AS DEVOLUCAO,
       NVL(SUM(CASE WHEN CODOPER = 'SB' THEN VALOR END), 0) AS BONIFICACAO,
       NVL(SUM(CASE CODOPER WHEN 'S' THEN QT WHEN 'ED' THEN -QT END), 0) AS QUANTIDADE,
       NVL(SUM(CASE CODOPER WHEN 'ED' THEN -CUSTO ELSE CUSTO END), 0) AS CUSTO,
       COUNT(DISTINCT CASE WHEN CODOPER = 'S' THEN CODCLI END) AS CLIENTES_POSITIVADOS,
       COUNT(DISTINCT CASE WHEN CODOPER = 'S' THEN CODPROD END) AS MIX,
       COUNT(DISTINCT CASE WHEN CODOPER = 'S' THEN NUMTRANSVENDA END) AS NOTAS
  FROM MOV

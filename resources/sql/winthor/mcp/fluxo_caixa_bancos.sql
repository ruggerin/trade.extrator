-- MCP fluxo_caixa: recebido (PCPREST) e pago (PCLANC) por banco no período, com as mesmas regras de
-- fluxo_caixa.sql. Baixa sem banco sai com CODBANCO nulo.
SELECT M.CODBANCO, MAX(B.NOME) AS BANCO, SUM(M.RECEBIDO) AS RECEBIDO, SUM(M.PAGO) AS PAGO
  FROM (SELECT P.CODBANCO, NVL(P.VPAGO, P.VALOR) AS RECEBIDO, 0 AS PAGO
          FROM PCPREST P
         WHERE P.DTPAG BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999
           AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
           AND (:codfilial IS NULL OR P.CODFILIAL = :codfilial)
        UNION ALL
        SELECT L.CODBANCO, 0, NVL(L.VPAGO, L.VALOR)
          FROM PCLANC L
          LEFT JOIN PCCONTA CT ON CT.CODCONTA = L.CODCONTA
         WHERE L.DTPAGTO BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999
           AND L.DTESTORNO IS NULL
           AND (:grupos_fora IS NULL OR ',' || :grupos_fora || ',' NOT LIKE '%,' || CT.GRUPOCONTA || ',%')
           AND (:codfilial IS NULL OR L.CODFILIAL = :codfilial)) M
  LEFT JOIN PCBANCO B ON B.CODBANCO = M.CODBANCO
 GROUP BY M.CODBANCO
 ORDER BY SUM(M.RECEBIDO) + SUM(M.PAGO) DESC

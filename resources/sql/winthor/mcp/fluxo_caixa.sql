-- MCP fluxo_caixa: entradas (PCPREST) × saídas (PCLANC) de :data_inicio a :data_fim, por :agrupar_por
-- (dia | semana | mes; semana começa na segunda). Realizado = recebido/pago pela data de pagamento;
-- previsto = a receber/a pagar em aberto pelo vencimento. RECEBIDO_SEM_BANCO = baixas sem banco
-- (devoluções, acertos), dentro do recebido. Receber sem as cobranças fora de titulos_buscar.sql;
-- pagar sem cancelados e sem os grupos de :grupos_fora.
-- A CONFERIR no Winthor: PCPREST.CODBANCO e VPAGO; o resto como em pagar_lancamentos.sql.
SELECT PERIODO, SUM(RECEBIDO) AS RECEBIDO, SUM(RECEBIDO_SEM_BANCO) AS RECEBIDO_SEM_BANCO,
       SUM(A_RECEBER) AS A_RECEBER, SUM(PAGO) AS PAGO, SUM(A_PAGAR) AS A_PAGAR
  FROM (SELECT CASE :agrupar_por WHEN 'dia' THEN TRUNC(DATA) WHEN 'mes' THEN TRUNC(DATA, 'MM') ELSE TRUNC(DATA, 'IW') END AS PERIODO,
               RECEBIDO, RECEBIDO_SEM_BANCO, A_RECEBER, PAGO, A_PAGAR
  FROM (SELECT P.DTPAG AS DATA, NVL(P.VPAGO, P.VALOR) AS RECEBIDO,
               CASE WHEN P.CODBANCO IS NULL THEN NVL(P.VPAGO, P.VALOR) ELSE 0 END AS RECEBIDO_SEM_BANCO,
               0 AS A_RECEBER, 0 AS PAGO, 0 AS A_PAGAR
          FROM PCPREST P
         WHERE P.DTPAG BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999
           AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
           AND (:codfilial IS NULL OR P.CODFILIAL = :codfilial)
        UNION ALL
        SELECT P.DTVENC, 0, 0, P.VALOR, 0, 0
          FROM PCPREST P
         WHERE P.DTPAG IS NULL
           AND P.DTVENC BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999
           AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
           AND (:codfilial IS NULL OR P.CODFILIAL = :codfilial)
        UNION ALL
        SELECT L.DTPAGTO, 0, 0, 0, NVL(L.VPAGO, L.VALOR), 0
          FROM PCLANC L
          LEFT JOIN PCCONTA CT ON CT.CODCONTA = L.CODCONTA
         WHERE L.DTPAGTO BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999
           AND L.DTESTORNO IS NULL
           AND (:grupos_fora IS NULL OR ',' || :grupos_fora || ',' NOT LIKE '%,' || CT.GRUPOCONTA || ',%')
           AND (:codfilial IS NULL OR L.CODFILIAL = :codfilial)
        UNION ALL
        SELECT L.DTVENC, 0, 0, 0, 0, L.VALOR
          FROM PCLANC L
          LEFT JOIN PCCONTA CT ON CT.CODCONTA = L.CODCONTA
         WHERE L.DTPAGTO IS NULL
           AND L.DTVENC BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999
           AND L.DTESTORNO IS NULL
           AND (:grupos_fora IS NULL OR ',' || :grupos_fora || ',' NOT LIKE '%,' || CT.GRUPOCONTA || ',%')
           AND (:codfilial IS NULL OR L.CODFILIAL = :codfilial)))
 GROUP BY PERIODO
 ORDER BY PERIODO

-- MCP cliente_posicao_financeira: limite × títulos em aberto (PCPREST, mesmas cobranças fora do
-- crédito de ../titulos.sql). O limite disponível do Winthor também desconta pedidos não faturados:
-- aqui é só limite - títulos em aberto.
SELECT C.CODCLI, C.CLIENTE, C.LIMCRED AS LIMITE_CREDITO, NVL(C.BLOQUEIO, 'N') AS BLOQUEADO,
       NVL(T.EM_ABERTO, 0) AS EM_ABERTO, NVL(T.VENCIDO, 0) AS VENCIDO, NVL(T.TITULOS, 0) AS TITULOS,
       NVL(T.TITULOS_VENCIDOS, 0) AS TITULOS_VENCIDOS, T.MAIOR_ATRASO_DIAS, T.PROXIMO_VENCIMENTO
  FROM PCCLIENT C
  LEFT JOIN (SELECT P.CODCLI,
                    SUM(P.VALOR) AS EM_ABERTO,
                    SUM(CASE WHEN P.DTVENC < TRUNC(SYSDATE) THEN P.VALOR ELSE 0 END) AS VENCIDO,
                    COUNT(*) AS TITULOS,
                    SUM(CASE WHEN P.DTVENC < TRUNC(SYSDATE) THEN 1 ELSE 0 END) AS TITULOS_VENCIDOS,
                    MAX(CASE WHEN P.DTVENC < TRUNC(SYSDATE) THEN TRUNC(SYSDATE) - TRUNC(P.DTVENC) END) AS MAIOR_ATRASO_DIAS,
                    MIN(CASE WHEN P.DTVENC >= TRUNC(SYSDATE) THEN P.DTVENC END) AS PROXIMO_VENCIMENTO
               FROM PCPREST P
              WHERE P.CODCLI = :codcli
                AND P.DTPAG IS NULL
                AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
              GROUP BY P.CODCLI) T ON T.CODCLI = C.CODCLI
 WHERE C.CODCLI = :codcli

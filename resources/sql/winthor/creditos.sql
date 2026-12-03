-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Resumo de crédito e bloqueio (docs/120 §4.2): limite, disponível (limite − títulos em aberto),
-- vencido e o bloqueio do cliente no Winthor (PCCLIENT.BLOQUEIO, com motivo e data).
SELECT C.CODCLI AS CODIGO_EXTERNO_LOJA,
       C.LIMCRED AS LIMITE_CREDITO,
       C.LIMCRED - NVL(T.ABERTO, 0) AS CREDITO_DISPONIVEL,
       NVL(T.VENCIDO, 0) AS TITULOS_VENCIDOS_VALOR,
       NVL(T.QTD_VENCIDOS, 0) AS TITULOS_VENCIDOS_QTD,
       NVL(C.BLOQUEIO, 'N') AS BLOQUEADO,
       C.DTBLOQ AS BLOQUEADO_EM,
       C.OBS AS MOTIVO_BLOQUEIO
  FROM PCCLIENT C
  LEFT JOIN (SELECT P.CODCLI,
                    SUM(P.VALOR) AS ABERTO,
                    SUM(CASE WHEN P.DTVENC < TRUNC(SYSDATE) THEN P.VALOR ELSE 0 END) AS VENCIDO,
                    SUM(CASE WHEN P.DTVENC < TRUNC(SYSDATE) THEN 1 ELSE 0 END) AS QTD_VENCIDOS
               FROM PCPREST P
              WHERE P.DTPAG IS NULL
                AND P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC')
              GROUP BY P.CODCLI) T ON T.CODCLI = C.CODCLI
 WHERE C.DTEXCLUSAO IS NULL
   AND (C.LIMCRED IS NOT NULL OR NVL(C.BLOQUEIO, 'N') = 'S')

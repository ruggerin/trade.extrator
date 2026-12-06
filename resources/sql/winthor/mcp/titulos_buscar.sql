-- MCP titulos_buscar (e titulos_em_aberto_cliente): títulos do contas a receber (PCPREST), as mesmas
-- cobranças fora do crédito de ../titulos.sql. DESD = desdobrado: sai com DTPAG mas não foi pago.
-- :situacao = aberto | vencido | pago | todos. :periodo_campo = dtvenc | dtemissao | dtpag.
-- Os totais (TOTAL_*) são de tudo que passou no filtro, não só da página.
-- A CONFERIR no Winthor: P.LINHADIG (linha digitável do boleto) e P.VPAGO.
SELECT P.DUPLIC, P.PREST, P.CODCLI, C.CLIENTE, P.CODFILIAL, P.CODCOB, B.COBRANCA, P.CODUSUR,
       P.DTEMISSAO, P.DTVENC, P.DTPAG, P.VALOR, P.VPAGO AS VALOR_PAGO, P.LINHADIG AS LINHA_DIGITAVEL,
       CASE WHEN P.DTPAG IS NULL AND P.DTVENC < TRUNC(SYSDATE) THEN TRUNC(SYSDATE) - TRUNC(P.DTVENC)
            WHEN P.DTPAG IS NOT NULL AND P.DTPAG > P.DTVENC THEN TRUNC(P.DTPAG) - TRUNC(P.DTVENC)
            ELSE 0 END AS DIAS_ATRASO,
       COUNT(*) OVER () AS TOTAL_LINHAS,
       SUM(P.VALOR) OVER () AS TOTAL_VALOR,
       SUM(CASE WHEN P.DTPAG IS NULL AND P.DTVENC < TRUNC(SYSDATE) THEN P.VALOR ELSE 0 END) OVER () AS TOTAL_VENCIDO,
       SUM(CASE WHEN P.DTPAG IS NULL AND P.DTVENC < TRUNC(SYSDATE) THEN 1 ELSE 0 END) OVER () AS TOTAL_TITULOS_VENCIDOS
  FROM PCPREST P
  LEFT JOIN PCCLIENT C ON C.CODCLI = P.CODCLI
  LEFT JOIN PCCOB B ON B.CODCOB = P.CODCOB
 WHERE P.CODCOB NOT IN ('BNF', 'DEVP', 'DEVT', 'ESTR', 'CANC', 'DESD')
   AND (:codcli IS NULL OR P.CODCLI = :codcli)
   AND (:codfilial IS NULL OR P.CODFILIAL = :codfilial)
   AND (:codcob IS NULL OR P.CODCOB = :codcob)
   AND (:situacao = 'todos'
        OR (:situacao = 'pago' AND P.DTPAG IS NOT NULL)
        OR (:situacao = 'aberto' AND P.DTPAG IS NULL)
        OR (:situacao = 'vencido' AND P.DTPAG IS NULL AND P.DTVENC < TRUNC(SYSDATE)))
   AND (:data_inicio IS NULL
        OR CASE :periodo_campo WHEN 'dtemissao' THEN P.DTEMISSAO WHEN 'dtpag' THEN P.DTPAG ELSE P.DTVENC END
           BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999)
 ORDER BY P.DTVENC, P.DUPLIC, P.PREST
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

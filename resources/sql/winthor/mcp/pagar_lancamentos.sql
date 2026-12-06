-- MCP pagar_lancamentos: lançamentos do contas a pagar (PCLANC), com conta, grupo, parceiro e banco.
-- VALOR positivo = débito (o que se paga); negativo = crédito (estorno, juros/multa recebidos,
-- desconto obtido). :situacao = aberto | vencido | pago | todos; :tipo = debitos | creditos | todos.
-- :periodo_campo = dtvenc | dtpagto | dtemissao | dtcompetencia. :grupos_fora = "103,995" (vazio = nenhum).
-- Os totais (TOTAL_*) são de tudo que passou no filtro, não só da página.
-- A CONFERIR no Winthor: L.DTESTORNO (cancelado), L.DTEMISSAO, L.DTCOMPETENCIA, L.TIPOPARCEIRO
-- (F fornecedor, C cliente, R RCA) e L.VPAGO; PCCONTA.GRUPOCONTA e PCGRUPO.
SELECT L.RECNUM, L.CODFILIAL, L.CODCONTA, CT.CONTA, CT.GRUPOCONTA AS CODGRUPO, G.GRUPO,
       L.TIPOPARCEIRO, L.CODFORNEC,
       CASE L.TIPOPARCEIRO WHEN 'C' THEN C.CLIENTE WHEN 'R' THEN U.NOME ELSE F.FORNECEDOR END AS PARCEIRO,
       L.HISTORICO, L.NUMNOTA, L.DUPLIC, L.DTEMISSAO, L.DTVENC, L.DTPAGTO, L.DTCOMPETENCIA,
       L.VALOR, L.VPAGO AS VALOR_PAGO, L.CODBANCO, B.NOME AS BANCO,
       CASE WHEN L.DTPAGTO IS NULL AND L.DTVENC < TRUNC(SYSDATE) THEN TRUNC(SYSDATE) - TRUNC(L.DTVENC) ELSE 0 END AS DIAS_ATRASO,
       COUNT(*) OVER () AS TOTAL_LINHAS,
       SUM(CASE WHEN L.VALOR > 0 THEN L.VALOR ELSE 0 END) OVER () AS TOTAL_DEBITOS,
       SUM(CASE WHEN L.VALOR < 0 THEN L.VALOR ELSE 0 END) OVER () AS TOTAL_CREDITOS
  FROM PCLANC L
  LEFT JOIN PCCONTA CT ON CT.CODCONTA = L.CODCONTA
  LEFT JOIN PCGRUPO G ON G.CODGRUPO = CT.GRUPOCONTA
  LEFT JOIN PCFORNEC F ON F.CODFORNEC = L.CODFORNEC
  LEFT JOIN PCCLIENT C ON C.CODCLI = L.CODFORNEC AND L.TIPOPARCEIRO = 'C'
  LEFT JOIN PCUSUARI U ON U.CODUSUR = L.CODFORNEC AND L.TIPOPARCEIRO = 'R'
  LEFT JOIN PCBANCO B ON B.CODBANCO = L.CODBANCO
 WHERE L.DTESTORNO IS NULL
   AND (:grupos_fora IS NULL OR ',' || :grupos_fora || ',' NOT LIKE '%,' || CT.GRUPOCONTA || ',%')
   AND (:situacao = 'todos'
        OR (:situacao = 'pago' AND L.DTPAGTO IS NOT NULL)
        OR (:situacao = 'aberto' AND L.DTPAGTO IS NULL)
        OR (:situacao = 'vencido' AND L.DTPAGTO IS NULL AND L.DTVENC < TRUNC(SYSDATE)))
   AND (:tipo = 'todos' OR (:tipo = 'debitos' AND L.VALOR > 0) OR (:tipo = 'creditos' AND L.VALOR < 0))
   AND (:data_inicio IS NULL
        OR CASE :periodo_campo WHEN 'dtpagto' THEN L.DTPAGTO WHEN 'dtemissao' THEN L.DTEMISSAO
                               WHEN 'dtcompetencia' THEN L.DTCOMPETENCIA ELSE L.DTVENC END
           BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999)
   AND (:fornecedor IS NULL
        OR UPPER(CASE L.TIPOPARCEIRO WHEN 'C' THEN C.CLIENTE WHEN 'R' THEN U.NOME ELSE F.FORNECEDOR END) LIKE :fornecedor)
   AND (:codfornec IS NULL OR L.CODFORNEC = :codfornec)
   AND (:codgrupo IS NULL OR CT.GRUPOCONTA = :codgrupo)
   AND (:codconta IS NULL OR L.CODCONTA = :codconta)
   AND (:codfilial IS NULL OR L.CODFILIAL = :codfilial)
 ORDER BY L.DTVENC, L.RECNUM
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

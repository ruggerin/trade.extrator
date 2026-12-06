-- MCP pagar_resumo: contas a pagar (PCLANC) somado por :agrupar_por (grupo | conta | fornecedor |
-- filial | banco | semana | mes). A_PAGAR = só valores positivos; CREDITOS = negativos (estornos,
-- juros/multa recebidos, descontos obtidos). Pago conta o VPAGO. Mesmos filtros e "A CONFERIR" de
-- pagar_lancamentos.sql. TOTAL_* = soma de todos os grupos (antes do :limite).
SELECT CODIGO, NOME, LANCAMENTOS, A_PAGAR, CREDITOS, VENCIDO,
       COUNT(*) OVER () AS TOTAL_GRUPOS,
       SUM(LANCAMENTOS) OVER () AS TOTAL_LANCAMENTOS,
       SUM(A_PAGAR) OVER () AS TOTAL_A_PAGAR,
       SUM(CREDITOS) OVER () AS TOTAL_CREDITOS,
       SUM(VENCIDO) OVER () AS TOTAL_VENCIDO
  FROM (SELECT CODIGO, MAX(NOME) AS NOME, COUNT(*) AS LANCAMENTOS,
               SUM(CASE WHEN VALOR > 0 THEN VALOR ELSE 0 END) AS A_PAGAR,
               SUM(CASE WHEN VALOR < 0 THEN VALOR ELSE 0 END) AS CREDITOS,
               SUM(CASE WHEN VALOR > 0 AND DTPAGTO IS NULL AND DTVENC < TRUNC(SYSDATE) THEN VALOR ELSE 0 END) AS VENCIDO
          FROM (SELECT CASE WHEN L.DTPAGTO IS NOT NULL THEN NVL(L.VPAGO, L.VALOR) ELSE L.VALOR END AS VALOR,
                       L.DTPAGTO, L.DTVENC,
                       CASE :agrupar_por
                            WHEN 'conta' THEN TO_CHAR(L.CODCONTA)
                            WHEN 'fornecedor' THEN NVL(L.TIPOPARCEIRO, 'F') || '-' || L.CODFORNEC
                            WHEN 'filial' THEN TO_CHAR(L.CODFILIAL)
                            WHEN 'banco' THEN TO_CHAR(L.CODBANCO)
                            WHEN 'semana' THEN TO_CHAR(TRUNC(DT.DATA, 'IW'), 'YYYY-MM-DD')
                            WHEN 'mes' THEN TO_CHAR(DT.DATA, 'YYYY-MM')
                            ELSE TO_CHAR(CT.GRUPOCONTA) END AS CODIGO,
                       CASE :agrupar_por
                            WHEN 'conta' THEN CT.CONTA
                            WHEN 'fornecedor' THEN CASE L.TIPOPARCEIRO WHEN 'C' THEN C.CLIENTE WHEN 'R' THEN U.NOME ELSE F.FORNECEDOR END
                            WHEN 'filial' THEN FI.FANTASIA
                            WHEN 'banco' THEN B.NOME
                            WHEN 'semana' THEN 'Semana de ' || TO_CHAR(TRUNC(DT.DATA, 'IW'), 'DD/MM/YYYY')
                            WHEN 'mes' THEN TO_CHAR(DT.DATA, 'MM/YYYY')
                            ELSE G.GRUPO END AS NOME
                  FROM PCLANC L
                  CROSS JOIN LATERAL (SELECT CASE :periodo_campo WHEN 'dtpagto' THEN L.DTPAGTO WHEN 'dtemissao' THEN L.DTEMISSAO
                                                                 WHEN 'dtcompetencia' THEN L.DTCOMPETENCIA ELSE L.DTVENC END AS DATA
                                        FROM DUAL) DT
                  LEFT JOIN PCCONTA CT ON CT.CODCONTA = L.CODCONTA
                  LEFT JOIN PCGRUPO G ON G.CODGRUPO = CT.GRUPOCONTA
                  LEFT JOIN PCFORNEC F ON F.CODFORNEC = L.CODFORNEC
                  LEFT JOIN PCCLIENT C ON C.CODCLI = L.CODFORNEC AND L.TIPOPARCEIRO = 'C'
                  LEFT JOIN PCUSUARI U ON U.CODUSUR = L.CODFORNEC AND L.TIPOPARCEIRO = 'R'
                  LEFT JOIN PCFILIAL FI ON FI.CODIGO = L.CODFILIAL
                  LEFT JOIN PCBANCO B ON B.CODBANCO = L.CODBANCO
                 WHERE L.DTESTORNO IS NULL
                   AND (:grupos_fora IS NULL OR ',' || :grupos_fora || ',' NOT LIKE '%,' || CT.GRUPOCONTA || ',%')
                   AND (:situacao = 'todos'
                        OR (:situacao = 'pago' AND L.DTPAGTO IS NOT NULL)
                        OR (:situacao = 'aberto' AND L.DTPAGTO IS NULL)
                        OR (:situacao = 'vencido' AND L.DTPAGTO IS NULL AND L.DTVENC < TRUNC(SYSDATE)))
                   AND (:data_inicio IS NULL
                        OR DT.DATA BETWEEN TO_DATE(:data_inicio, 'YYYY-MM-DD') AND TO_DATE(:data_fim, 'YYYY-MM-DD') + 0.99999)
                   AND (:codgrupo IS NULL OR CT.GRUPOCONTA = :codgrupo)
                   AND (:codfilial IS NULL OR L.CODFILIAL = :codfilial))
         GROUP BY CODIGO)
 ORDER BY CASE WHEN :agrupar_por IN ('semana', 'mes') THEN CODIGO END, A_PAGAR DESC
 FETCH FIRST :limite ROWS ONLY

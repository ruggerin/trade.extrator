-- MCP cliente_mix: produtos que o cliente comprou nos últimos :dias, pela PCMOV (venda CODOPER 'S',
-- sem cancelamento; devolução e bonificação não entram). Valor = QTCONT x PUNITCONT, como a 1464.
-- :ordenar = valor_total | quantidade | ultima_compra | primeira_compra.
SELECT X.*, COUNT(*) OVER () AS TOTAL_LINHAS
  FROM (SELECT M.CODPROD, MAX(PR.DESCRICAO) AS PRODUTO, MAX(D.DESCRICAO) AS DEPARTAMENTO,
               SUM(M.QTCONT) AS QUANTIDADE,
               SUM(ROUND(M.QTCONT * M.PUNITCONT, 2)) AS VALOR_TOTAL,
               COUNT(DISTINCT M.NUMTRANSVENDA) AS NOTAS,
               MIN(M.DTMOV) AS PRIMEIRA_COMPRA, MAX(M.DTMOV) AS ULTIMA_COMPRA
          FROM PCMOV M
          JOIN PCPRODUT PR ON PR.CODPROD = M.CODPROD
          LEFT JOIN PCDEPTO D ON D.CODEPTO = PR.CODEPTO
         WHERE M.CODCLI = :codcli
           AND M.CODOPER = 'S'
           AND M.DTCANCEL IS NULL
           AND M.DTMOV >= TRUNC(SYSDATE) - :dias
         GROUP BY M.CODPROD) X
 ORDER BY CASE :ordenar
            WHEN 'quantidade' THEN X.QUANTIDADE
            WHEN 'ultima_compra' THEN X.ULTIMA_COMPRA - DATE '2000-01-01'
            WHEN 'primeira_compra' THEN DATE '2100-01-01' - X.PRIMEIRA_COMPRA
            ELSE X.VALOR_TOTAL
          END DESC NULLS LAST, X.CODPROD
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

-- MCP estoque_resumo: estoque somado por :agrupar_por (filial | departamento | secao | fornecedor |
-- produto), do maior valor a custo para o menor. Mesmos filtros e regras de estoque_produto.sql.
-- SEM_PRECO = com estoque e sem preço na região (entram com valor de venda 0).
-- TOTAL_* = soma de todos os grupos (antes do :limite); PRODUTOS conta produtos distintos no grupo.
SELECT CODIGO, NOME, PRODUTOS, COM_ESTOQUE, NEGATIVOS, SEM_PRECO, ESTOQUE, DISPONIVEL, VALOR_CUSTO, VALOR_VENDA,
       COUNT(*) OVER () AS TOTAL_GRUPOS,
       SUM(VALOR_CUSTO) OVER () AS TOTAL_VALOR_CUSTO,
       SUM(VALOR_VENDA) OVER () AS TOTAL_VALOR_VENDA
  FROM (SELECT CODIGO, MAX(NOME) AS NOME,
               COUNT(DISTINCT CODPROD) AS PRODUTOS,
               COUNT(DISTINCT CASE WHEN ESTOQUE > 0 THEN CODPROD END) AS COM_ESTOQUE,
               COUNT(DISTINCT CASE WHEN ESTOQUE < 0 THEN CODPROD END) AS NEGATIVOS,
               COUNT(DISTINCT CASE WHEN ESTOQUE > 0 AND PRECO = 0 THEN CODPROD END) AS SEM_PRECO,
               SUM(ESTOQUE) AS ESTOQUE, SUM(DISPONIVEL) AS DISPONIVEL,
               SUM(GREATEST(ESTOQUE, 0) * CUSTO) AS VALOR_CUSTO,
               SUM(GREATEST(ESTOQUE, 0) * PRECO) AS VALOR_VENDA
          FROM (SELECT E.CODPROD, NVL(E.QTESTGER, 0) AS ESTOQUE,
                       NVL(E.QTESTGER, 0) - NVL(E.QTRESERV, 0) - NVL(E.QTBLOQUEADA, 0) AS DISPONIVEL,
                       NVL(E.CUSTOFIN, 0) AS CUSTO, NVL(T.PVENDA, 0) AS PRECO,
                       CASE :agrupar_por WHEN 'filial' THEN TO_CHAR(E.CODFILIAL)
                                         WHEN 'secao' THEN TO_CHAR(P.CODSEC)
                                         WHEN 'fornecedor' THEN TO_CHAR(P.CODFORNEC)
                                         WHEN 'produto' THEN TO_CHAR(P.CODPROD)
                                         ELSE TO_CHAR(P.CODEPTO) END AS CODIGO,
                       CASE :agrupar_por WHEN 'filial' THEN FI.FANTASIA
                                         WHEN 'secao' THEN S.DESCRICAO
                                         WHEN 'fornecedor' THEN F.FORNECEDOR
                                         WHEN 'produto' THEN P.DESCRICAO
                                         ELSE D.DESCRICAO END AS NOME
                  FROM PCEST E
                  JOIN PCPRODUT P ON P.CODPROD = E.CODPROD
                  LEFT JOIN PCDEPTO D ON D.CODEPTO = P.CODEPTO
                  LEFT JOIN PCSECAO S ON S.CODSEC = P.CODSEC
                  LEFT JOIN PCFORNEC F ON F.CODFORNEC = P.CODFORNEC
                  LEFT JOIN PCFILIAL FI ON FI.CODIGO = E.CODFILIAL
                  LEFT JOIN PCTABPR T ON T.CODPROD = E.CODPROD AND T.NUMREGIAO = :numregiao
                 WHERE P.DTEXCLUSAO IS NULL
                   AND (:filiais IS NULL OR ',' || :filiais || ',' LIKE '%,' || E.CODFILIAL || ',%')
                   AND (:codepto IS NULL OR P.CODEPTO = :codepto)
                   AND (:codsec IS NULL OR P.CODSEC = :codsec)
                   AND (:codfornec IS NULL OR P.CODFORNEC = :codfornec)
                   AND (:situacao = 'todos'
                        OR (:situacao = 'com_estoque' AND NVL(E.QTESTGER, 0) > 0)
                        OR (:situacao = 'sem_estoque' AND NVL(E.QTESTGER, 0) <= 0)
                        OR (:situacao = 'negativo' AND NVL(E.QTESTGER, 0) < 0)))
         GROUP BY CODIGO)
 ORDER BY VALOR_CUSTO DESC
 FETCH FIRST :limite ROWS ONLY

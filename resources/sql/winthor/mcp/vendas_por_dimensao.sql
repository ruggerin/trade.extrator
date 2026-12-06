-- MCP vendas_por_dimensao: pedidos de venda normal (PCPEDC CONDVENDA 1, sem cancelados) emitidos no
-- período, por vendedor, supervisor (o gravado no pedido), filial ou departamento do produto.
-- Valor = itens (PCPEDI QT x PVENDA). :codigo filtra um item da dimensão.
SELECT CHAVE, MAX(NOME) AS NOME,
       SUM(VALOR) AS VALOR, COUNT(DISTINCT NUMPED) AS PEDIDOS, COUNT(DISTINCT CODCLI) AS CLIENTES,
       COUNT(*) OVER () AS TOTAL_LINHAS, SUM(SUM(VALOR)) OVER () AS VALOR_TOTAL
  FROM (SELECT CASE :dimensao
                 WHEN 'vendedor'   THEN TO_CHAR(C.CODUSUR)
                 WHEN 'supervisor' THEN TO_CHAR(C.CODSUPERVISOR)
                 WHEN 'filial'     THEN TO_CHAR(C.CODFILIAL)
                 ELSE TO_CHAR(PR.CODEPTO)
               END AS CHAVE,
               CASE :dimensao
                 WHEN 'vendedor'   THEN U.NOME
                 WHEN 'supervisor' THEN S.NOME
                 WHEN 'filial'     THEN NVL(F.FANTASIA, F.RAZAOSOCIAL)
                 ELSE D.DESCRICAO
               END AS NOME,
               C.NUMPED, C.CODCLI, NVL(I.QT, 0) * NVL(I.PVENDA, 0) AS VALOR
          FROM PCPEDC C
          JOIN PCPEDI I    ON I.NUMPED = C.NUMPED
          JOIN PCPRODUT PR ON PR.CODPROD = I.CODPROD
          LEFT JOIN PCDEPTO D  ON D.CODEPTO = PR.CODEPTO
          LEFT JOIN PCUSUARI U ON U.CODUSUR = C.CODUSUR
          LEFT JOIN PCSUPERV S ON S.CODSUPERVISOR = C.CODSUPERVISOR
          LEFT JOIN PCFILIAL F ON F.CODIGO = C.CODFILIAL
         WHERE C.DATA >= TO_DATE(:data_inicio, 'YYYY-MM-DD')
           AND C.DATA <  TO_DATE(:data_fim, 'YYYY-MM-DD') + 1
           AND C.CONDVENDA = 1
           AND C.POSICAO <> 'C') X
 WHERE (:codigo IS NULL OR CHAVE = :codigo)
 GROUP BY CHAVE
 ORDER BY 3 DESC
 FETCH FIRST :limite ROWS ONLY

-- MCP estoque_produto: estoque por produto × filial (rotina 105). PCEST + PCPRODUT, preço da região
-- :numregiao (PCTABPR.PVENDA). Disponível = gerencial − reservado − bloqueado (../produtos-filiais.sql).
-- Busca: :codigo (código), :termo_exato (código de barras ou de fábrica) ou :termo_like (descrição).
-- :filiais = lista "1,6" (vazio = todas). :situacao = todos | com_estoque | sem_estoque | negativo,
-- sobre o estoque gerencial. Valor a custo e a preço só do estoque positivo.
-- A CONFERIR no Winthor: PCEST.CUSTOFIN, QTPENDENTE, DTULTENT, DTULTSAIDA; PCPRODUT.CODFAB, CODFORNEC.
SELECT E.CODPROD, P.DESCRICAO, P.CODAUXILIAR AS CODIGO_BARRAS, P.CODFAB AS CODIGO_FABRICA,
       P.CODEPTO, D.DESCRICAO AS DEPARTAMENTO, P.CODSEC, S.DESCRICAO AS SECAO,
       P.CODFORNEC, F.FORNECEDOR, E.CODFILIAL,
       NVL(E.QTESTGER, 0) AS ESTOQUE,
       NVL(E.QTESTGER, 0) - NVL(E.QTRESERV, 0) - NVL(E.QTBLOQUEADA, 0) AS DISPONIVEL,
       NVL(E.QTRESERV, 0) AS RESERVADO, NVL(E.QTBLOQUEADA, 0) AS BLOQUEADO, NVL(E.QTPENDENTE, 0) AS PENDENTE,
       E.CUSTOFIN AS CUSTO, T.PVENDA AS PRECO,
       GREATEST(NVL(E.QTESTGER, 0), 0) * NVL(E.CUSTOFIN, 0) AS VALOR_CUSTO,
       GREATEST(NVL(E.QTESTGER, 0), 0) * T.PVENDA AS VALOR_VENDA,
       E.DTULTENT AS ULTIMA_ENTRADA, E.DTULTSAIDA AS ULTIMA_SAIDA,
       COUNT(*) OVER () AS TOTAL_LINHAS
  FROM PCEST E
  JOIN PCPRODUT P ON P.CODPROD = E.CODPROD
  LEFT JOIN PCDEPTO D ON D.CODEPTO = P.CODEPTO
  LEFT JOIN PCSECAO S ON S.CODSEC = P.CODSEC
  LEFT JOIN PCFORNEC F ON F.CODFORNEC = P.CODFORNEC
  LEFT JOIN PCTABPR T ON T.CODPROD = E.CODPROD AND T.NUMREGIAO = :numregiao
 WHERE P.DTEXCLUSAO IS NULL
   AND (:termo_like IS NULL OR P.CODPROD = :codigo OR TO_CHAR(P.CODAUXILIAR) = :termo_exato
        OR UPPER(P.CODFAB) = :termo_exato OR UPPER(P.DESCRICAO) LIKE :termo_like)
   AND (:filiais IS NULL OR ',' || :filiais || ',' LIKE '%,' || E.CODFILIAL || ',%')
   AND (:codepto IS NULL OR P.CODEPTO = :codepto)
   AND (:codsec IS NULL OR P.CODSEC = :codsec)
   AND (:codfornec IS NULL OR P.CODFORNEC = :codfornec)
   AND (:situacao = 'todos'
        OR (:situacao = 'com_estoque' AND NVL(E.QTESTGER, 0) > 0)
        OR (:situacao = 'sem_estoque' AND NVL(E.QTESTGER, 0) <= 0)
        OR (:situacao = 'negativo' AND NVL(E.QTESTGER, 0) < 0))
 ORDER BY P.DESCRICAO, E.CODFILIAL
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

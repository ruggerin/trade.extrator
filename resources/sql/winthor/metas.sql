-- Winthor (Oracle) → Horus: metas do RCA (PCMETA), docs/124 §2.2 no repositório do Horus.
-- Mês atual e o anterior (o anterior ainda recebe ajuste no começo do mês). Meta por filial é
-- somada: o Horus guarda por vendedor × mês × tipo × item.
-- TIPOMETA: M geral, D departamento, S seção, P produto; CODIGO = código do departamento, da seção
-- ou do produto. Departamento e seção vão pela DESCRICAO, igual departamentos.sql/secoes.sql.
-- A CONFERIR na base: se o CODIGO da meta S é o CODSEC (e o CODIGO2, o departamento), e se a
-- Boa Mesa usa outros tipos (F = fornecedor fica de fora até o Horus ter fornecedor).
SELECT M.CODUSUR AS CODIGO_EXTERNO_VENDEDOR,
       TO_CHAR(M.DATA, 'YYYY-MM') AS PERIODO,
       CASE M.TIPOMETA WHEN 'M' THEN 'GERAL' WHEN 'D' THEN 'DEPARTAMENTO' WHEN 'S' THEN 'SECAO' ELSE 'PRODUTO' END AS TIPO,
       CASE M.TIPOMETA WHEN 'D' THEN MAX(D.DESCRICAO) WHEN 'S' THEN MAX(DS.DESCRICAO) END AS DEPARTAMENTO,
       CASE M.TIPOMETA WHEN 'S' THEN MAX(S.DESCRICAO) END AS SECAO,
       CASE M.TIPOMETA WHEN 'P' THEN TO_CHAR(MAX(M.CODIGO)) END AS CODIGO_EXTERNO_PRODUTO,
       SUM(M.VLVENDAPREV) AS VALOR_PREVISTO,
       SUM(M.QTVENDAPREV) AS QUANTIDADE_PREVISTA,
       SUM(M.CLIPOSPREV)  AS POSITIVACAO_PREVISTA,
       MAX(M.MIXPREV)     AS MIX_PREVISTO,
       SUM(M.PEDIDOSPREV) AS PEDIDOS_PREVISTOS,
       'S' AS ATIVO
  FROM PCMETA M
  LEFT JOIN PCDEPTO D  ON M.TIPOMETA = 'D' AND D.CODEPTO = M.CODIGO
  LEFT JOIN PCSECAO S  ON M.TIPOMETA = 'S' AND S.CODSEC = M.CODIGO
  LEFT JOIN PCDEPTO DS ON DS.CODEPTO = S.CODEPTO
 WHERE M.TIPOMETA IN ('M', 'D', 'S', 'P')
   AND M.DATA >= ADD_MONTHS(TRUNC(SYSDATE, 'MM'), -1)
   AND M.DATA <  ADD_MONTHS(TRUNC(SYSDATE, 'MM'), 1)
 GROUP BY M.CODUSUR, TO_CHAR(M.DATA, 'YYYY-MM'), M.TIPOMETA,
          CASE WHEN M.TIPOMETA = 'M' THEN NULL ELSE M.CODIGO END

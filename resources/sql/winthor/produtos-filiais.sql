-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Produto em cada filial (docs/120 §4.7): estoque disponível (geral − reservado − bloqueado),
-- múltiplo, fração e venda proibida na filial. PCEST + PCPRODFILIAL.
-- MULTIPLO 0 vai vazio (chamado #35, como em produtos.sql): a API exige múltiplo > 0 e recusava a
-- linha inteira, estoque incluído. A validar com --simular.
SELECT E.CODPROD   AS CODIGO_EXTERNO_PRODUTO,
       E.CODFILIAL AS FILIAL,
       NVL(E.QTESTGER, 0) - NVL(E.QTRESERV, 0) - NVL(E.QTBLOQUEADA, 0) AS ESTOQUE_DISPONIVEL,
       NULLIF(PF.MULTIPLO, 0) AS MULTIPLO_VENDA,
       PF.ACEITAVENDAFRACAO AS ACEITA_FRACAO,
       PF.PROIBIDAVENDA     AS VENDA_BLOQUEADA
  FROM PCEST E
  LEFT JOIN PCPRODFILIAL PF ON PF.CODPROD = E.CODPROD AND PF.CODFILIAL = E.CODFILIAL

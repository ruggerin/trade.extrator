-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Produtos com o preço da região :regiao (ERP_REGIAO).
-- MULTIPLO_VENDA e ACEITA_FRACAO (docs/120): ajuste para a coluna da base (PCPRODUT ou PCPRODFILIAL).
SELECT P.CODPROD     AS CODIGO_EXTERNO,
       P.DESCRICAO   AS DESCRICAO,
       P.CODAUXILIAR AS CODIGO_BARRAS,
       D.DESCRICAO   AS DEPARTAMENTO,
       S.DESCRICAO   AS SECAO,
       M.MARCA       AS MARCA,
       P.PESOBRUTO   AS PESO_KG,
       T.PVENDA      AS PRECO_TABELA,
       T.PERDESCMAX  AS DESCONTO_MAXIMO_PCT,
       P.MULTIPLO    AS MULTIPLO_VENDA,
       P.ACEITAVENDAFRACAO AS ACEITA_FRACAO,
       CASE WHEN P.DTEXCLUSAO IS NOT NULL OR NVL(P.OBS2, ' ') = 'FL' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCPRODUT P
  LEFT JOIN PCDEPTO D ON D.CODEPTO = P.CODEPTO
  LEFT JOIN PCSECAO S ON S.CODSEC = P.CODSEC
  LEFT JOIN PCMARCA M ON M.CODMARCA = P.CODMARCA
  LEFT JOIN PCTABPR T ON T.CODPROD = P.CODPROD AND T.NUMREGIAO = :regiao

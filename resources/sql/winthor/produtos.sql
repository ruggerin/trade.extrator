-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Produtos com o preço da região :regiao (ERP_REGIAO).
-- MULTIPLO_VENDA e ACEITA_FRACAO (docs/120): ajuste para a coluna da base (PCPRODUT ou PCPRODFILIAL).
-- ATIVO (chamado #33): além de DTEXCLUSAO e OBS2 = 'FL', com :so_forca_vendas = 'S' só vale o produto
-- com ENVIARFORCAVENDAS = 'S' e com :so_revenda = 'S' só o com REVENDA = 'S' (ERP_PRODUTOS_SO_*).
-- Fica no ATIVO, e não no WHERE, para inativar no Horus o produto já enviado que deixou de valer.
-- Chamado #35: o DEPARTAMENTO é o da própria seção (PCSECAO.CODEPTO) quando o produto tem seção. A
-- seção no Horus pertence a um departamento, e o produto com o CODEPTO diferente do da seção (ex.:
-- seção BOLOS PRONTOS, produto em ALIMENTOS) era recusado. Sem seção, fica o CODEPTO do produto.
-- MULTIPLO 0 vai vazio (a API recusa múltiplo 0; vazio = a API mantém o que tem).
-- A validar com --simular (colunas conferidas no Winthor da Boa Mesa em 05/12).
SELECT P.CODPROD     AS CODIGO_EXTERNO,
       P.DESCRICAO   AS DESCRICAO,
       P.CODAUXILIAR AS CODIGO_BARRAS,
       D.DESCRICAO   AS DEPARTAMENTO,
       S.DESCRICAO   AS SECAO,
       M.MARCA       AS MARCA,
       P.PESOBRUTO   AS PESO_KG,
       T.PVENDA      AS PRECO_TABELA,
       T.PERDESCMAX  AS DESCONTO_MAXIMO_PCT,
       NULLIF(P.MULTIPLO, 0) AS MULTIPLO_VENDA,
       P.ACEITAVENDAFRACAO AS ACEITA_FRACAO,
       CASE WHEN P.DTEXCLUSAO IS NOT NULL OR NVL(P.OBS2, ' ') = 'FL'
              OR (:so_forca_vendas = 'S' AND NVL(P.ENVIARFORCAVENDAS, 'N') <> 'S')
              OR (:so_revenda = 'S' AND NVL(P.REVENDA, 'N') <> 'S')
            THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCPRODUT P
  LEFT JOIN PCSECAO S ON S.CODSEC = P.CODSEC
  LEFT JOIN PCDEPTO D ON D.CODEPTO = NVL(S.CODEPTO, P.CODEPTO)
  LEFT JOIN PCMARCA M ON M.CODMARCA = P.CODMARCA
  LEFT JOIN PCTABPR T ON T.CODPROD = P.CODPROD AND T.NUMREGIAO = :regiao

-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Filiais (docs/120 §4.1). PCFILIAL; ACEITA_VENDA_SEM_ESTOQUE = parâmetro da filial no Winthor
-- (conferir o nome da coluna na base; sem ela, apague a linha e a filial fica "não vende sem estoque").
SELECT F.CODIGO        AS CODIGO_EXTERNO,
       F.RAZAOSOCIAL   AS RAZAO_SOCIAL,
       F.FANTASIA      AS FANTASIA,
       F.CGC           AS CNPJ,
       F.UF            AS UF,
       F.ACEITAVENDASEMEST AS ACEITA_VENDA_SEM_ESTOQUE,
       CASE WHEN F.DTEXCLUSAO IS NOT NULL THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCFILIAL F
 WHERE F.CODIGO <> '99'

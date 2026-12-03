-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Tipos de venda (docs/121): no Winthor é o PCPEDC.CONDVENDA, uma lista fixa. Deixe só os que o
-- cliente usa no força de vendas. NATUREZA: VENDA | BONIFICACAO | TROCA.
SELECT '1' AS CODIGO_EXTERNO, 'Venda normal' AS DESCRICAO, 'VENDA' AS NATUREZA, 'N' AS EXIGE_AUTORIZACAO, 'S' AS PADRAO FROM DUAL
UNION ALL
SELECT '5', 'Bonificação', 'BONIFICACAO', 'S', 'N' FROM DUAL
UNION ALL
SELECT '11', 'Troca', 'TROCA', 'S', 'N' FROM DUAL

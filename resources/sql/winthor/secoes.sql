-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
SELECT S.DESCRICAO AS DESCRICAO,
       D.DESCRICAO AS DEPARTAMENTO
  FROM PCSECAO S
  JOIN PCDEPTO D ON D.CODEPTO = S.CODEPTO

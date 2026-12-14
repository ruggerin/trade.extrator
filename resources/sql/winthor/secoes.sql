-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- DISTINCT (chamado #61): o Horus identifica pelo nome, e dois códigos com o mesmo nome no Winthor
-- (ex.: ARCOR) davam "Nome repetido no lote". O produto aponta pelo nome, então os dois viram um só.
SELECT DISTINCT TRIM(S.DESCRICAO) AS DESCRICAO,
       TRIM(D.DESCRICAO) AS DEPARTAMENTO
  FROM PCSECAO S
  JOIN PCDEPTO D ON D.CODEPTO = S.CODEPTO

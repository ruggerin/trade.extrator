-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Ramos de atividade (chamado #35): o RAMO da PCATIVI, o mesmo texto que lojas.sql manda em
-- RAMO_ATIVIDADE (a API acha o ramo da loja pelo nome). Só os ramos que algum cliente usa
-- (PCCLIENT.CODATV1), sem a lista inteira do Winthor. Um nome só por ramo: dois CODATIV com o
-- mesmo RAMO (ou que só mudam em maiúscula/espaço) viram um item, senão a API recusa o repetido.
-- A validar com --simular.
SELECT MIN(TRIM(A.RAMO)) AS DESCRICAO,
       'S'               AS ATIVO
  FROM PCATIVI A
 WHERE TRIM(A.RAMO) IS NOT NULL
   AND EXISTS (SELECT 1 FROM PCCLIENT C WHERE C.CODATV1 = A.CODATIV)
 GROUP BY UPPER(TRIM(A.RAMO))

-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Cobranças (docs/120). PCCOB; PLANOS = planos aceitos pela cobrança, separados por "|".
-- Se a base não tiver a amarração cobrança × plano, apague a coluna PLANOS (aceita qualquer).
SELECT C.CODCOB            AS CODIGO_EXTERNO,
       C.COBRANCA          AS DESCRICAO,
       C.VLMINPEDIDO       AS VALOR_MINIMO,
       C.PRAZOMAXIMOVENDA  AS PRAZO_MAXIMO_DIAS,
       -- Dinheiro/cartão à vista não consome limite; boleto e cheque sim.
       CASE WHEN C.CODCOB IN ('D', 'DH', 'CART', 'BNF') THEN 'N' ELSE 'S' END AS EXIGE_CREDITO,
       CASE WHEN C.CODCOB = 'BNF' THEN 'S' ELSE 'N' END AS BONIFICACAO,
       (SELECT LISTAGG(CP.CODPLPAG, '|') WITHIN GROUP (ORDER BY CP.CODPLPAG)
          FROM PCCOBPLPAG CP WHERE CP.CODCOB = C.CODCOB) AS PLANOS,
       -- PCCOB não tem ATIVO: a cobrança que não vai para a força de vendas fica inativa no Horus.
       CASE WHEN NVL(C.ENVIACOBRANCAFV, 'S') = 'N' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCCOB C

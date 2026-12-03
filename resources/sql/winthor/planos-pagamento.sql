-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Planos de pagamento (docs/120). PCPLPAG.
SELECT P.CODPLPAG          AS CODIGO_EXTERNO,
       P.DESCRICAO         AS DESCRICAO,
       P.VLMINPEDIDO       AS VALOR_MINIMO,
       P.NUMDIAS           AS PRAZO_MEDIO_DIAS,
       P.NUMPR             AS COLUNA_PRECO,
       CASE WHEN NVL(P.NUMDIAS, 0) = 0 THEN 'A_VISTA' ELSE 'A_PRAZO' END AS TIPO,
       -- Filiais onde o plano vale, separadas por "|"; sem a amarração, apague (vale em todas).
       (SELECT LISTAGG(PF.CODFILIAL, '|') WITHIN GROUP (ORDER BY PF.CODFILIAL)
          FROM PCPLPAGFILIAL PF WHERE PF.CODPLPAG = P.CODPLPAG) AS FILIAIS,
       CASE WHEN NVL(P.STATUS, 'A') = 'I' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCPLPAG P

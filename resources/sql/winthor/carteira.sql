-- Winthor (Oracle) → Horus. Carteira loja × RCA (docs/129 F1), para a empresa de trade, que não
-- recebe o cadastro de clientes do ERP: só liga a loja que já está no Horus aos RCAs dela. Na força
-- de vendas a carteira vai junto com a loja (lojas.sql); esta rota não entra no grupo `cadastros`.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; VENDEDOR_n vira a lista de vendedores
-- da loja (app/Erp/Mapeador.php) e o extrator manda um par por vendedor.
SELECT C.CODCLI   AS CODIGO_EXTERNO_LOJA,
       C.CODUSUR1 AS VENDEDOR_1,
       C.CODUSUR2 AS VENDEDOR_2
  FROM PCCLIENT C
 WHERE C.DTEXCLUSAO IS NULL
 ORDER BY C.CODCLI

-- Winthor (Oracle) → conferência de códigos (docs/129 §3.2), só leitura. Não é rota de envio: o
-- comando `horus:conferir-lojas` cruza estes clientes com as lojas do Horus (GET /lojas) para
-- achar loja sem código, código que não existe no Winthor, cliente excluído e loja sem RCA.
-- Traz também os excluídos (ATIVO = N), para dizer "o código existe, mas o cliente foi excluído".
SELECT C.CODCLI   AS CODIGO_EXTERNO,
       C.CLIENTE  AS RAZAO_SOCIAL,
       NVL(C.FANTASIA, C.CLIENTE) AS FANTASIA,
       C.CGCENT   AS CNPJ,
       C.CODUSUR1 AS VENDEDOR_1,
       C.CODUSUR2 AS VENDEDOR_2,
       CASE WHEN C.DTEXCLUSAO IS NOT NULL THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCCLIENT C

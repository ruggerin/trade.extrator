-- Winthor (Oracle) → Horus: um cliente pelo código, para o "Completar pelo ERP" do admin (docs/165).
-- Só leitura, uma linha pela chave. :codcli = código pedido no admin (só números, o extrator confere).
-- O nome de cada coluna (AS ...) é o campo da resposta; VENDEDOR_n vira a lista `vendedores`.
-- Sem coordenadas, de propósito: a localização da loja é de campo (docs/124, docs/151).
SELECT C.CODCLI                                AS CODIGO_EXTERNO,
       TRIM(C.CLIENTE)                         AS RAZAO_SOCIAL,
       NVL(TRIM(C.FANTASIA), TRIM(C.CLIENTE))  AS FANTASIA,
       REGEXP_REPLACE(C.CGCENT, '[^0-9]', '')  AS CNPJ,
       TRIM(C.ENDERENT)                        AS ENDERECO,
       TRIM(C.NUMEROENT)                       AS NUMERO,
       TRIM(C.BAIRROENT)                       AS BAIRRO,
       TRIM(C.MUNICENT)                        AS CIDADE,
       TRIM(C.ESTENT)                          AS UF,
       REGEXP_REPLACE(C.CEPENT, '[^0-9]', '')  AS CEP,
       C.CODREDE                               AS CODIGO_EXTERNO_REDE,
       TRIM(R.DESCRICAO)                       AS REDE,
       TRIM(A.RAMO)                            AS RAMO_ATIVIDADE,
       C.CODUSUR1                              AS VENDEDOR_1,
       C.CODUSUR2                              AS VENDEDOR_2,
       CASE WHEN C.DTEXCLUSAO IS NOT NULL THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCCLIENT C
  LEFT JOIN PCREDECLIENTE R ON R.CODREDE = C.CODREDE
  LEFT JOIN PCATIVI A       ON A.CODATIV = C.CODATV1
 WHERE C.CODCLI = :codcli

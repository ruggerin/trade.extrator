-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Clientes. VENDEDOR_n = RCAs da carteira (substitui a carteira da loja no Horus).
-- PLANO_PAGAMENTO e COBRANCA = padrão do cliente (envie planos e cobranças antes).
-- LATITUDE/LONGITUDE são obrigatórias para criar a loja (check-in por GPS): ajuste para a coluna
-- de coordenadas da base; cliente sem coordenada volta recusado no log.
SELECT C.CODCLI       AS CODIGO_EXTERNO,
       C.CLIENTE      AS RAZAO_SOCIAL,
       NVL(C.FANTASIA, C.CLIENTE) AS FANTASIA,
       C.CGCENT       AS CNPJ,
       C.ENDERENT     AS ENDERECO,
       C.NUMEROENT    AS NUMERO,
       C.BAIRROENT    AS BAIRRO,
       C.MUNICENT     AS CIDADE,
       C.ESTENT       AS UF,
       C.CEPENT       AS CEP,
       C.TELENT       AS TELEFONE,
       C.EMAIL        AS EMAIL,
       C.LATITUDE     AS LATITUDE,
       C.LONGITUDE    AS LONGITUDE,
       R.DESCRICAO    AS REDE,
       A.RAMO         AS RAMO_ATIVIDADE,
       C.CODUSUR1     AS VENDEDOR_1,
       C.CODUSUR2     AS VENDEDOR_2,
       C.CODPLPAG     AS PLANO_PAGAMENTO,
       C.CODCOB       AS COBRANCA,
       CASE WHEN C.DTEXCLUSAO IS NOT NULL THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCCLIENT C
  LEFT JOIN PCREDECLIENTE R ON R.CODREDE = C.CODREDE
  LEFT JOIN PCATIVI A       ON A.CODATIV = C.CODATV1

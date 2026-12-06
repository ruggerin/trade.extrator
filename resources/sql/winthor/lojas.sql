-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- Clientes. VENDEDOR_n = RCAs da carteira (substitui a carteira da loja no Horus).
-- PLANO_PAGAMENTO e COBRANCA = padrão do cliente (envie planos e cobranças antes).
-- LATITUDE/LONGITUDE são obrigatórias para criar a loja (check-in por GPS): ajuste para a coluna
-- de coordenadas da base; cliente sem coordenada volta recusado no log.
SELECT C.CODCLI       AS CODIGO_EXTERNO,
       C.CLIENTE      AS RAZAO_SOCIAL,
       -- Fantasia em branco (só espaços) também cai para a razão social: NVL não pega espaço.
       NVL(TRIM(C.FANTASIA), TRIM(C.CLIENTE)) AS FANTASIA,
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
       C.CODREDE      AS CODIGO_EXTERNO_REDE,
       A.RAMO         AS RAMO_ATIVIDADE,
       C.CODUSUR1     AS VENDEDOR_1,
       C.CODUSUR2     AS VENDEDOR_2,
       C.CODPLPAG     AS PLANO_PAGAMENTO,
       C.CODCOB       AS COBRANCA,
       C.CODFILIALNF  AS FILIAL,
       PR.NUMREGIAO   AS REGIAO,
       -- Planos que o cliente pode usar, separados por "|"; vazio = qualquer plano.
       (SELECT LISTAGG(PC.CODPLPAG, '|') WITHIN GROUP (ORDER BY PC.CODPLPAG)
          FROM PCPLPAGCLI PC WHERE PC.CODCLI = C.CODCLI) AS PLANOS_PERMITIDOS,
       -- Cadastro para a ficha do vendedor (docs/123 §2 do Horus). A CONFERIR na base: nomes das
       -- colunas nesta versão, e onde fica o comprador (PCCONTATO ou campos do cliente).
       C.TIPOFJ         AS TIPO_PESSOA,
       C.IEENT          AS INSCRICAO_ESTADUAL,
       C.COMPLEMENTOENT AS COMPLEMENTO,
       C.PONTOREFER     AS PONTO_REFERENCIA,
       -- Chamado #35: EMAILNFE é digitado livre no Winthor: vários e-mails (separados por ; , espaço ou quebra de
       -- linha) e lixo ("nao tem", "S", "@"). Vai o primeiro e-mail; sem formato de e-mail, vai vazio
       -- (a API recusaria a loja inteira por causa deste campo).
       CASE WHEN REGEXP_LIKE(REGEXP_SUBSTR(C.EMAILNFE, '[^;,[:space:]]+', 1, 1),
                             '^[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}$')
            THEN REGEXP_SUBSTR(C.EMAILNFE, '[^;,[:space:]]+', 1, 1) END AS EMAIL_NFE,
       C.DTCADASTRO     AS CLIENTE_DESDE,
       C.DTULTCOMP      AS ULTIMA_COMPRA_EM,
       TRIM(C.OBS || ' ' || C.OBS2 || ' ' || C.OBS3) AS OBSERVACAO_COMERCIAL,
       CASE WHEN C.DTEXCLUSAO IS NOT NULL THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCCLIENT C
  LEFT JOIN PCATIVI A       ON A.CODATIV = C.CODATV1
  LEFT JOIN PCPRACA PR      ON PR.CODPRACA = C.CODPRACA

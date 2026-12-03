-- Winthor (Oracle) → Horus: rede da loja, para a empresa de trade (EXTRATOR_PERFIL=trade), que
-- cadastra as lojas no Horus. Vai para PUT /lojas só com o código e a rede, e só das lojas que já
-- estão no Horus: o resto do cadastro não muda. Conferido na base da Via Certa (PCCLIENT.CODREDE).
-- Cliente que sai da rede no Winthor continua com a rede antiga no Horus: tire pelo admin.
SELECT C.CODCLI            AS CODIGO_EXTERNO,
       TRIM(R.DESCRICAO)   AS REDE
  FROM PCCLIENT C
  JOIN PCREDECLIENTE R ON R.CODREDE = C.CODREDE
 WHERE TRIM(R.DESCRICAO) IS NOT NULL

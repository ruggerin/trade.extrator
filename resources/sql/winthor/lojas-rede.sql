-- Winthor (Oracle) → Horus: rede da loja, para a empresa de trade (EXTRATOR_PERFIL=trade), que
-- cadastra as lojas no Horus. Vai para PUT /lojas só com o código e a rede, e só das lojas que já
-- estão no Horus: o resto do cadastro não muda. Conferido na base da Via Certa (PCCLIENT.CODREDE).
-- Cliente que sai da rede no Winthor continua com a rede antiga no Horus: tire pelo admin.
-- A rede vai pelo código (CODREDE), o mesmo que a rota `redes` manda como chave da rede.
SELECT C.CODCLI            AS CODIGO_EXTERNO,
       C.CODREDE           AS CODIGO_EXTERNO_REDE
  FROM PCCLIENT C
  JOIN PCREDECLIENTE R ON R.CODREDE = C.CODREDE
 WHERE TRIM(R.DESCRICAO) IS NOT NULL

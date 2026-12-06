-- Winthor (Oracle) → Horus: rede de clientes (PCREDECLIENTE). Conferido na base da Via Certa.
-- O código (CODREDE) é a chave: a API acha a rede por ele e o nome a renomeia. Rede que já estava
-- no Horus só pelo nome ganha o código na primeira carga. Rede apagada do Winthor vai inativa.
SELECT R.CODREDE         AS CODIGO_EXTERNO,
       TRIM(R.DESCRICAO) AS DESCRICAO
  FROM PCREDECLIENTE R
 WHERE TRIM(R.DESCRICAO) IS NOT NULL

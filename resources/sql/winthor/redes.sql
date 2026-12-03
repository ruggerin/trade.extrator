-- Winthor (Oracle) → Horus: rede de clientes (PCREDECLIENTE). Conferido na base da Via Certa.
-- A API casa a rede pelo nome (sem diferença de maiúscula ou espaço nas pontas): o nome é a chave.
-- Rede apagada do Winthor vai como inativa no Horus.
SELECT DISTINCT TRIM(R.DESCRICAO) AS DESCRICAO
  FROM PCREDECLIENTE R
 WHERE TRIM(R.DESCRICAO) IS NOT NULL

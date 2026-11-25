-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
SELECT S.CODSUPERVISOR AS CODIGO_EXTERNO,
       S.NOME          AS NOME,
       S.EMAIL         AS EMAIL,
       CASE WHEN NVL(S.POSICAO, 'A') = 'I' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCSUPERV S

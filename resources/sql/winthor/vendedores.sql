-- Winthor (Oracle) → Horus. Colunas SUGERIDAS (docs/119 §5, estudo do MaxPedido):
-- conferir na base do cliente antes da primeira carga e rodar com --simular.
-- O nome de cada coluna (AS ...) é o campo da API do Horus; ver app/Erp/Mapeador.php.
-- RCAs. Só os que vendem (tipo de vendedor a confirmar na base).
SELECT U.CODUSUR       AS CODIGO_EXTERNO,
       U.NOME          AS NOME,
       U.TELEFONE1     AS TELEFONE,
       U.EMAIL         AS EMAIL,
       U.CODSUPERVISOR AS CODIGO_SUPERVISOR,
       CASE WHEN U.DTTERMINO IS NOT NULL OR NVL(U.BLOQUEIO, 'N') = 'S' THEN 'N' ELSE 'S' END AS ATIVO
  FROM PCUSUARI U

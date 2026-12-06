-- MCP rota_clientes: roteiro de visita (PCROTACLI, conferida na base: ver ../rotas.sql). DIASEMANA
-- é texto sem acento (SEGUNDA..SABADO); PERIODICIDADE em dias ('7', '15', '30'); DTPROXVISITA é
-- recalculada pelo Winthor todo dia. Vigente = DTINICIO..DTFINAL contém hoje.
-- A CONFERIR na base: a coluna da sequência da visita no dia (ainda não entra).
SELECT X.*, COUNT(*) OVER () AS TOTAL_LINHAS
  FROM (SELECT DISTINCT R.CODUSUR, U.NOME AS VENDEDOR, R.CODCLI, C.CLIENTE, C.FANTASIA, C.MUNICENT AS MUNICIPIO,
               UPPER(TRIM(R.DIASEMANA)) AS DIASEMANA, NVL(TRIM(R.PERIODICIDADE), '7') AS PERIODICIDADE,
               TRUNC(R.DTPROXVISITA) AS PROXIMA_VISITA, TRUNC(R.DTINICIO) AS VIGENCIA_INICIO, TRUNC(R.DTFINAL) AS VIGENCIA_FIM
          FROM PCROTACLI R
          LEFT JOIN PCUSUARI U ON U.CODUSUR = R.CODUSUR
          LEFT JOIN PCCLIENT C ON C.CODCLI = R.CODCLI
         WHERE R.CODUSUR IS NOT NULL
           AND R.CODCLI IS NOT NULL
           AND (:codcli IS NULL OR R.CODCLI = :codcli)
           AND (:codusur IS NULL OR R.CODUSUR = :codusur)
           AND (:diasemana IS NULL OR UPPER(TRIM(R.DIASEMANA)) = :diasemana)
           AND (:data_visita IS NULL OR TRUNC(R.DTPROXVISITA) = TO_DATE(:data_visita, 'YYYY-MM-DD'))
           AND (:somente_vigentes = 0
                OR (NVL(R.DTINICIO, SYSDATE) <= SYSDATE AND NVL(R.DTFINAL, SYSDATE) >= TRUNC(SYSDATE)))) X
 ORDER BY X.CODUSUR, X.DIASEMANA, X.CLIENTE
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

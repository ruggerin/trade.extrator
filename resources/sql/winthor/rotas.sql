-- Winthor (Oracle) → Horus: rota de visita do RCA (PCROTACLI), docs/124 §2.1 no repositório do Horus.
-- Um item por par RCA × cliente. Conferido na base real (Oracle 19c):
-- - DIASEMANA é texto sem acento (SEGUNDA..SABADO): as três primeiras letras viram o dia do Horus;
-- - PERIODICIDADE é o intervalo em dias, em texto ('7', '15', '30');
-- - DTPROXVISITA é recalculada pelo Winthor todo dia (~03:00): na quinzenal/mensal ela é a visita;
-- - sem chave única (há linhas repetidas): o GROUP BY junta;
-- - DTINICIO/DTFINAL = vigência. Par todo fora da vigência vai como ATIVO = N (sai da rota do Horus).
-- Par apagado da PCROTACLI não aparece aqui e continua no Horus: tire pelo admin, ou inative no ERP.
-- A rota vai inteira a cada execução (não é incremental): o DTMXSALTER muda todo dia no recálculo.
SELECT R.CODUSUR AS CODIGO_EXTERNO_VENDEDOR,
       R.CODCLI  AS CODIGO_EXTERNO_LOJA,
       LISTAGG(DISTINCT CASE WHEN R.VIGENTE = 'S' AND R.SEMANAL = 'S' THEN SUBSTR(R.DIASEMANA, 1, 3) END, '|')
         WITHIN GROUP (ORDER BY SUBSTR(R.DIASEMANA, 1, 3)) AS DIAS,
       MIN(CASE WHEN R.VIGENTE = 'S' AND R.SEMANAL = 'N' THEN TRUNC(R.DTPROXVISITA) END) AS PROXIMA_VISITA,
       MAX(R.VIGENTE) AS ATIVO
  FROM (SELECT P.CODUSUR, P.CODCLI, UPPER(TRIM(P.DIASEMANA)) AS DIASEMANA, P.DTPROXVISITA, P.DTFINAL,
               CASE WHEN NVL(TRIM(P.PERIODICIDADE), '7') = '7' THEN 'S' ELSE 'N' END AS SEMANAL,
               CASE WHEN NVL(P.DTINICIO, SYSDATE) <= SYSDATE AND NVL(P.DTFINAL, SYSDATE) >= TRUNC(SYSDATE)
                    THEN 'S' ELSE 'N' END AS VIGENTE
          FROM PCROTACLI P
         WHERE P.CODUSUR IS NOT NULL
           AND P.CODCLI IS NOT NULL) R
 GROUP BY R.CODUSUR, R.CODCLI
-- Vencido há mais de 90 dias já saiu da rota numa carga anterior: não precisa ir de novo.
HAVING MAX(R.VIGENTE) = 'S' OR MAX(R.DTFINAL) >= TRUNC(SYSDATE) - 90
 ORDER BY R.CODUSUR, R.CODCLI

-- MCP vendedores_listar: RCAs ativos (mesmo critério da rota `vendedores`), com o supervisor.
-- :termo = '%PARTE DO NOME%' ou nulo; :codigo = código exato ou nulo; :codsupervisor ou nulo.
SELECT U.CODUSUR       AS CODUSUR,
       U.NOME          AS NOME,
       U.CODSUPERVISOR AS CODSUPERVISOR,
       S.NOME          AS SUPERVISOR
  FROM PCUSUARI U
  LEFT JOIN PCSUPERV S ON S.CODSUPERVISOR = U.CODSUPERVISOR
 WHERE U.DTTERMINO IS NULL
   AND NVL(U.BLOQUEIO, 'N') <> 'S'
   AND (:termo IS NULL OR UPPER(U.NOME) LIKE :termo OR U.CODUSUR = :codigo)
   AND (:codsupervisor IS NULL OR U.CODSUPERVISOR = :codsupervisor)
 ORDER BY U.NOME

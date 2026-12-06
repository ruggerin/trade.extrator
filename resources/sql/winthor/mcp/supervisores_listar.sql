-- MCP supervisores_listar: supervisores ativos (mesmo critério da rota `supervisores`).
SELECT S.CODSUPERVISOR AS CODSUPERVISOR,
       S.NOME          AS NOME
  FROM PCSUPERV S
 WHERE NVL(S.POSICAO, 'A') <> 'I'
 ORDER BY S.NOME

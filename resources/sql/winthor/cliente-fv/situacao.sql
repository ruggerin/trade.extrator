-- Situação do cliente novo na fila de clientes do Winthor (PCCLIENTFV), docs/143. Uma linha (ou
-- nenhuma, se não está na fila) com as colunas que o extrator entende:
--   SITUACAO  PENDENTE (ainda na fila), INTEGRADO (virou cliente) ou ERRO (a rotina recusou)
--   CODCLI    código do cliente criado na PCCLIENT (obrigatório em INTEGRADO)
--   MENSAGEM  crítica da rotina, para o gestor corrigir no Horus
--
-- A VALIDAR NO WINTHOR: se a rotina devolve o CODCLI na própria fila, em que coluna fica a crítica
-- e quais valores de IMPORTADO quer dizer rejeitado. Abaixo, a mesma convenção da PCPEDCFV
-- (3 = rejeitado, OBSERVACAO_PC = motivo). Binds: :cgcent (com máscara), :cnpj (só dígitos) e
-- :referencia ("Horus <uuid>", gravado no começo da OBS pelo inserir.sql).
--
-- Só a linha DESTE pedido: o CNPJ pode repetir na empresa (chamado #36) e a fila pode guardar linhas
-- antigas do mesmo CNPJ (outro cadastro, outro canal, já importadas, com outro CODCLI). Filtrar só
-- pelo CNPJ ligaria o pedido novo a um cliente antigo. A VALIDAR NO WINTHOR: se a rotina reescreve a
-- OBS; se a fila tiver coluna própria para a referência externa, troque o filtro da OBS por ela (e
-- faça o mesmo no excluir.sql).
SELECT CASE
           WHEN F.CODCLI IS NOT NULL THEN 'INTEGRADO'
           WHEN F.IMPORTADO = 3 THEN 'ERRO'
           ELSE 'PENDENTE'
       END             AS SITUACAO,
       F.CODCLI        AS CODCLI,
       F.OBSERVACAO_PC AS MENSAGEM
  FROM PCCLIENTFV F
 WHERE F.CGCENT = :cgcent
   AND F.OBS LIKE :referencia || '%'

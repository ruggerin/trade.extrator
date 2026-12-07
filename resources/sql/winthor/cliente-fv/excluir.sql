-- Tira da fila de clientes do Winthor (PCCLIENTFV) a linha deste pedido: a rejeitada, para gravar a
-- versão corrigida no Horus (o mesmo que o envio de pedidos faz na PCPEDCFV), ou a de um cadastro
-- que o gestor recusou depois do erro (etapa remover). docs/143.
-- A chave é o CNPJ com máscara (:cgcent) mais a referência do Horus no começo da OBS (:referencia),
-- a mesma do situacao.sql: nunca apaga linha de outro cadastro do mesmo CNPJ.
-- A VALIDAR NO WINTHOR: a chave da fila (ver situacao.sql).
DELETE FROM PCCLIENTFV WHERE CGCENT = :cgcent AND OBS LIKE :referencia || '%'

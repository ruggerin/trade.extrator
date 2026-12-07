-- Tira da fila de clientes do Winthor (PCCLIENTFV) a linha rejeitada, para gravar a versão
-- corrigida no Horus (o mesmo que o envio de pedidos faz na PCPEDCFV). docs/143.
-- A VALIDAR NO WINTHOR: a chave da fila (aqui o CNPJ com máscara, :cgcent).
DELETE FROM PCCLIENTFV WHERE CGCENT = :cgcent

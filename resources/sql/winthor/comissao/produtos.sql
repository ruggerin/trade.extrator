-- A VALIDAR NO WINTHOR. Comissão prevista do vendedor (docs/156 §4 e docs/163 no repositório do
-- Horus). Não rodou em nenhuma base. Só roda com ERP_COMISSAO=true, junto com a rota `produtos`:
-- o extrator acrescenta o PERCENTUAL_COMISSAO ao item do produto com o mesmo CODIGO_EXTERNO. Se a
-- coluna não existir, registra o código ORA- e manda o produto sem o percentual.
--
-- Hipótese (Via Certa, horus:estrutura de 28/11/2026): PCPRODUT.PCOMREP1 = % de comissão do produto
-- para o representante (amostra 2,5 / 2,5 / 4). PCOMINT1 e PCOMEXT1 são para vendedor interno e
-- externo; a escolha pelo PCUSUARI.TIPOVEND (R/I/E) é suposta. Conferir com o cliente qual coluna
-- vale (pergunta 1 do docs/156 §3), e se a PCTABPR (por região) ou a PCEMBALAGEM têm precedência.
-- Uma linha por produto: CODIGO_EXTERNO e PERCENTUAL_COMISSAO (0 a 100). Vazio = não informado.
SELECT P.CODPROD  AS CODIGO_EXTERNO,
       P.PCOMREP1 AS PERCENTUAL_COMISSAO
  FROM PCPRODUT P
 WHERE P.PCOMREP1 IS NOT NULL

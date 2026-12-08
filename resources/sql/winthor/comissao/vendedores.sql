-- A VALIDAR NO WINTHOR. Comissão prevista do vendedor (docs/156 §4 e docs/163 no repositório do
-- Horus). Não rodou em nenhuma base. Só roda com ERP_COMISSAO=true, junto com a rota `vendedores`:
-- o extrator acrescenta o PERCENTUAL_COMISSAO ao vendedor com o mesmo CODIGO_EXTERNO. Se a coluna
-- não existir, registra o código ORA- e manda o vendedor sem o percentual.
--
-- Hipótese: PCUSUARI.PERCENT = % de comissão do RCA (veio vazio nas 3 linhas da Via Certa). No
-- Horus, o % do vendedor só vale para o produto sem % próprio. Só ligar se a regra do cliente for
-- mesmo um percentual por vendedor (pergunta 1 do docs/156 §3).
SELECT U.CODUSUR AS CODIGO_EXTERNO,
       U.PERCENT AS PERCENTUAL_COMISSAO
  FROM PCUSUARI U
 WHERE U.PERCENT IS NOT NULL

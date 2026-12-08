-- A VALIDAR NO WINTHOR. Comissão prevista do vendedor (docs/156 §4 fase 1 e docs/163 no
-- repositório do Horus): o % de comissão que o Winthor aplicou em cada item do pedido importado.
-- Não rodou em nenhuma base. Só roda com ERP_COMISSAO=true, no acompanhamento (docs/141); se a
-- coluna não existir, o extrator registra o código ORA- e segue sem o percentual.
--
-- Hipótese (Via Certa): PCPEDI.PERCOM (NOT NULL, amostra 5 / 5 / 5) é o % que a regra da empresa
-- escolheu na importação. Mesmo produto em mais de um NUMSEQ: se todos tiverem o mesmo PERCOM, vai
-- esse; se forem diferentes, vai vazio e o log do extrator mostra os percentuais por NUMSEQ.
SELECT I.CODPROD AS CODPROD,
       I.NUMSEQ  AS NUMSEQ,
       I.PERCOM  AS PERCOM
  FROM PCPEDI I
 WHERE I.NUMPED = :numped
 ORDER BY I.NUMSEQ

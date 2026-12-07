-- Acompanhamento do pedido de venda (docs/141 no repositório do Horus): situação do pedido no
-- Winthor que vira crítica no Horus (bloqueio e cancelamento), pelo NUMPED da PCPEDCFV.
--
-- Colunas: todas existem na PCPEDC da Via Certa (horus:estrutura de 28/11/2026).
-- A VALIDAR NO WINTHOR (Boa Mesa), o significado:
--   - POSICAO 'B' = bloqueado e 'C' = cancelado (as mesmas letras que o MCP já lê).
--   - MOTIVOPOSICAO: "motivo da posição do pedido" (texto); CODMOTIVO: "código do motivo do
--     bloqueio"; BLOQFINANCEIRO / BLOQCOMERCIAL = 'S' no bloqueio financeiro / comercial.
--   - Não há data do bloqueio confirmada: a crítica vai sem hora e o Horus usa a da chegada.
SELECT C.POSICAO        AS POSICAO,
       C.MOTIVOPOSICAO  AS MOTIVOPOSICAO,
       C.CODMOTIVO      AS CODMOTIVO,
       C.BLOQFINANCEIRO AS BLOQFINANCEIRO,
       C.BLOQCOMERCIAL  AS BLOQCOMERCIAL
  FROM PCPEDC C
 WHERE C.NUMPED = :numped

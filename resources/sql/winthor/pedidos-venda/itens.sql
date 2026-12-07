-- Acompanhamento do pedido de venda (docs/141 no repositório do Horus): itens do pedido que a
-- fila de força de vendas gerou no Winthor (PCPEDC/PCPEDI), pelo NUMPED que voltou na PCPEDCFV.
-- Uma linha por item do Winthor (o mesmo produto pode ter mais de um NUMSEQ: o extrator soma).
--
-- Colunas: todas existem na base da Via Certa (horus:estrutura de 28/11/2026). A coluna é o nome
-- do campo que o extrator usa (minúsculas), não um campo da API.
-- A VALIDAR NO WINTHOR (Boa Mesa), o significado:
--   - QT: quantidade atendida, já descontado o corte. Indício na Via Certa: o pedidos.sql tira
--     QT = 0 ("item cortado por inteiro") e VLATEND bate com os itens (docs/125).
--   - QTFALTA: quantidade que faltou na importação (sem estoque). Só vira motivo do corte.
--   - CORTE = 'S': o item sofreu corte (comentário da coluna no dicionário do Winthor).
--   - POSICAO 'F' = faturado; NUMNOTA e DTFAT = nota do pedido (os mesmos do pedidos.sql).
--   - Pedido desmembrado (um PCPEDCFV gerando mais de um PCPEDC) não é tratado: só o NUMPED da
--     fila é lido.
SELECT I.CODPROD   AS CODPROD,
       I.NUMSEQ    AS NUMSEQ,
       I.QT        AS QT,
       COALESCE(I.QTFALTA, 0) AS QTFALTA,
       I.CORTE     AS CORTE,
       C.POSICAO   AS POSICAO,
       C.NUMNOTA   AS NUMNOTA,
       C.DTFAT     AS DTFAT
  FROM PCPEDC C
  JOIN PCPEDI I ON I.NUMPED = C.NUMPED
 WHERE C.NUMPED = :numped
 ORDER BY I.NUMSEQ

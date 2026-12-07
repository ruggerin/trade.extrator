-- A VALIDAR NO WINTHOR. Não rodou em nenhuma base: nem a tabela nem as colunas estão no
-- horus:estrutura da Via Certa. Só roda com ERP_PEDIDOS_MOTIVOS_CORTE=true; se a tabela ou a
-- coluna não existir, o extrator registra o código ORA- e segue sem motivo.
--
-- Motivo do corte por item (docs/141). Hipótese a conferir na Boa Mesa, rodando antes
-- `php artisan horus:estrutura` com estas tabelas:
--   - PCCORTEI: itens cortados (NUMPED, CODPROD, QTCORTADA, CODMOTIVO);
--   - PCMOTCORTE (ou PCTABMOT): descrição do motivo (CODMOTIVO, DESCRICAO).
-- Ajuste os nomes aqui antes de ligar. A consulta precisa devolver CODPROD, CODMOTIVO e MOTIVO
-- (uma linha por produto; havendo mais de uma, vale a primeira).
SELECT CI.CODPROD     AS CODPROD,
       CI.CODMOTIVO   AS CODMOTIVO,
       M.DESCRICAO    AS MOTIVO
  FROM PCCORTEI CI
  LEFT JOIN PCMOTCORTE M ON M.CODMOTIVO = CI.CODMOTIVO
 WHERE CI.NUMPED = :numped

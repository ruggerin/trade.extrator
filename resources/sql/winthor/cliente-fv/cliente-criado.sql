-- Cliente novo já criado no cadastro do Winthor (PCCLIENT), docs/143: para quando a fila não
-- devolve o CODCLI, ou a rotina apaga a linha depois de importar. Uma linha com CODCLI, ou nenhuma.
--
-- O CNPJ pode repetir na PCCLIENT (chamado #36: a Boa Mesa tem o mesmo CNPJ em mais de um CODCLI),
-- então só vale cliente cadastrado a partir do envio, e o mais novo.
-- A VALIDAR NO WINTHOR: DTCADASTRO preenchida pela rotina de importação da fila.
-- Binds: :cnpj (só dígitos) e :desde (AAAA-MM-DD HH:MM:SS, o dia do envio).
SELECT MAX(C.CODCLI) AS CODCLI
  FROM PCCLIENT C
 WHERE REPLACE(REPLACE(REPLACE(C.CGCENT, '.', ''), '/', ''), '-', '') = :cnpj
   AND C.DTCADASTRO >= :desde

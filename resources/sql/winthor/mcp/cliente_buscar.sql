-- MCP cliente_buscar: por código, CPF/CNPJ (só dígitos) ou parte do nome/fantasia.
-- :codcli, :documento e :nome chegam nulos quando não se aplicam; :nome = '%PARTE%'.
-- :incluir_excluidos = 1 traz também os excluídos (DTEXCLUSAO).
SELECT C.CODCLI     AS CODCLI,
       C.CLIENTE    AS CLIENTE,
       C.FANTASIA   AS FANTASIA,
       C.CGCENT     AS CNPJ,
       C.MUNICENT   AS MUNICIPIO,
       C.ESTENT     AS UF,
       C.CODUSUR1   AS CODUSUR,
       U.NOME       AS VENDEDOR,
       NVL(C.BLOQUEIO, 'N') AS BLOQUEADO,
       C.DTULTCOMP  AS ULTIMA_COMPRA,
       C.DTEXCLUSAO AS EXCLUIDO_EM
  FROM PCCLIENT C
  LEFT JOIN PCUSUARI U ON U.CODUSUR = C.CODUSUR1
 WHERE (:incluir_excluidos = 1 OR C.DTEXCLUSAO IS NULL)
   AND (C.CODCLI = :codcli
        OR REGEXP_REPLACE(C.CGCENT, '[^0-9]', '') = :documento
        OR UPPER(C.CLIENTE) LIKE :nome
        OR UPPER(C.FANTASIA) LIKE :nome)
 ORDER BY C.CLIENTE
 FETCH FIRST :limite ROWS ONLY

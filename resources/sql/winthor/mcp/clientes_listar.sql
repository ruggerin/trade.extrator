-- MCP clientes_listar: carteira com filtros. Todos os filtros são opcionais (nulo = sem filtro).
-- :codusur = vendedor 1 ou 2; :codsupervisor = supervisor do vendedor 1; :municipio = '%PARTE%';
-- :bloqueado = 'S' | 'N'; :sem_compra_dias = sem compra há mais de N dias ou nunca comprou.
SELECT C.CODCLI, C.CLIENTE, C.FANTASIA, C.MUNICENT AS MUNICIPIO, C.ESTENT AS UF,
       C.CODUSUR1 AS CODUSUR, U.NOME AS VENDEDOR, C.CODPRACA, PR.PRACA,
       NVL(C.BLOQUEIO, 'N') AS BLOQUEADO, C.LIMCRED AS LIMITE_CREDITO,
       C.DTCADASTRO AS CADASTRADO_EM, C.DTULTCOMP AS ULTIMA_COMPRA,
       COUNT(*) OVER () AS TOTAL_LINHAS
  FROM PCCLIENT C
  LEFT JOIN PCUSUARI U ON U.CODUSUR = C.CODUSUR1
  LEFT JOIN PCPRACA PR ON PR.CODPRACA = C.CODPRACA
 WHERE (:incluir_excluidos = 1 OR C.DTEXCLUSAO IS NULL)
   AND (:codusur IS NULL OR C.CODUSUR1 = :codusur OR C.CODUSUR2 = :codusur)
   AND (:codsupervisor IS NULL OR U.CODSUPERVISOR = :codsupervisor)
   AND (:codpraca IS NULL OR C.CODPRACA = :codpraca)
   AND (:municipio IS NULL OR UPPER(C.MUNICENT) LIKE :municipio)
   AND (:bloqueado IS NULL OR NVL(C.BLOQUEIO, 'N') = :bloqueado)
   AND (:sem_compra_dias IS NULL OR C.DTULTCOMP IS NULL OR C.DTULTCOMP < TRUNC(SYSDATE) - :sem_compra_dias)
   AND (:cadastrados_desde IS NULL OR C.DTCADASTRO >= TO_DATE(:cadastrados_desde, 'YYYY-MM-DD'))
 ORDER BY C.CLIENTE
OFFSET :pular ROWS FETCH NEXT :limite ROWS ONLY

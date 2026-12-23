-- Cliente novo do Horus na fila de clientes da força de vendas do Winthor (PCCLIENTFV), docs/143
-- no repositório do Horus. Usado por `horus:enviar-clientes` (App\Erp\Winthor\ClientesWinthor).
--
-- A VALIDAR NO WINTHOR: a estrutura da PCCLIENTFV não está documentada no docs/124, nem no
-- extrator, nem no ImportaFácil (C:\Projetos\inbounddoc não grava cliente). Os nomes abaixo são os
-- da PCCLIENT (os mesmos que lojas.sql lê), supondo que a fila espelha o cadastro, como a
-- PCPEDCFV espelha a PCPEDC. Antes de ligar ERP_GRAVAR_CLIENTES:
--   1. `php artisan horus:estrutura` lista as colunas, tipos e obrigatórias da PCCLIENTFV;
--   2. ajuste esta lista (tire o que não existir, inclua o que for NOT NULL sem padrão);
--   3. rode `php artisan horus:enviar-clientes --simular` e confira as linhas montadas;
--   4. teste com um cliente aprovado e confira na rotina do Winthor que importa a fila.
--
-- Valores (binds) que o extrator entrega; use só os que precisar, os outros são ignorados:
--   :uuid             uuid do pedido no Horus
--   :referencia       "Horus <uuid>": vai no COMEÇO da :obs e é a chave da linha na fila junto com o
--                     CGCENT (situacao.sql, excluir.sql). Se a fila tiver coluna própria para a
--                     referência externa, grave :referencia nela e troque o filtro nos outros SQL.
--   :cgcent           CNPJ/CPF COM máscara (07.552.901/0013-79) — A VALIDAR: a base guarda com máscara?
--   :cnpj             CNPJ/CPF só dígitos
--   :tipofj           J ou F
--   :cliente          razão social          :fantasia      fantasia (cai para a razão)
--   :ieent            inscrição estadual (vazio = ISENTO abaixo)
--   :enderent :numeroent :complementoent :bairroent :municent :estent :cepent (só dígitos)
--   :codcidade        código IBGE do município (A VALIDAR: a PCCLIENT usa o código da PCCIDADE)
--   :telent :email :emailnfe :pontorefer
--   :codusur1         RCA de quem pediu (ou ERP_CLIENTE_RCA_PADRAO)
--   :codplpag :codcob :codfilialnf              condições sugeridas (vazio = nulo)
--   :numregiao        região sugerida no Horus. NÃO vai no INSERT: no Winthor a região do cliente sai
--                     da praça (PCPRACA.NUMREGIAO), e a praça é a do .env. A região escolhida no Horus
--                     fica só na loja do Horus (docs/143 §9); inclua NUMREGIAO se a fila aceitar.
--   :codpraca         ERP_CLIENTE_PRACA_PADRAO (A VALIDAR: a PCCLIENT exige praça)
--   :codatv1          ERP_CLIENTE_ATIVIDADE_PADRAO (o Horus não tem o código do ramo do ERP)
--   :latitude :longitude                        GPS de quando o vendedor pediu
--   :obs              referência do Horus + observação do vendedor + contato + CNAE (até 4000)
--   :dtinclusao       data e hora da aprovação, no fuso da empresa (AAAA-MM-DD HH:MM:SS)
--   :importado        1 = pendente (mesma convenção da PCPEDCFV — A VALIDAR)
--   :codrede          só com ERP_CLIENTE_ENVIAR_REDE=true (docs/197 no Horus): código da rede no ERP
--                     (PCREDECLIENTE.CODREDE) da rede escolhida no Horus; nulo sem rede ou com rede só do
--                     Horus (o nome vai na :obs). Não precisa pôr aqui: ligado, o extrator acrescenta CODREDE e
--                     :codrede no fim das duas listas DESTE arquivo (com os seus ajustes). Para outro
--                     formato, crie inserir-com-rede.sql nesta pasta, que passa a ser usado no lugar.
--                     A VALIDAR NO WINTHOR: a PCCLIENTFV tem CODREDE e a importação a leva à PCCLIENT?
INSERT INTO PCCLIENTFV (
    CGCENT, TIPOFJ, CLIENTE, FANTASIA, IEENT,
    ENDERENT, NUMEROENT, COMPLEMENTOENT, BAIRROENT, MUNICENT, ESTENT, CEPENT,
    TELENT, EMAIL, EMAILNFE, PONTOREFER,
    CODUSUR1, CODPLPAG, CODCOB, CODFILIALNF, CODPRACA, CODATV1,
    LATITUDE, LONGITUDE, OBS, DTINCLUSAO, IMPORTADO
) VALUES (
    :cgcent, :tipofj, UPPER(:cliente), UPPER(:fantasia), COALESCE(:ieent, 'ISENTO'),
    UPPER(:enderent), :numeroent, UPPER(:complementoent), UPPER(:bairroent), UPPER(:municent), :estent, :cepent,
    :telent, :email, :emailnfe, :pontorefer,
    :codusur1, :codplpag, :codcob, :codfilialnf, :codpraca, :codatv1,
    :latitude, :longitude, :obs, :dtinclusao, :importado
)

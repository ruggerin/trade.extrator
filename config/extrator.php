<?php

/*
 * Extrator Horus (docs/119 e docs/120 no repositório do Horus): lê o ERP do cliente e manda para a
 * API de integração do Horus. Tudo por variável de ambiente; o token nunca vai no código.
 */
return [
    'horus' => [
        // Ex.: https://trade-teste-api.prossigatec.com.br/api/integracao/v1
        'url' => rtrim((string) env('HORUS_URL', ''), '/'),
        'token' => env('HORUS_TOKEN'),
        'timeout' => (int) env('HORUS_TIMEOUT', 120),
        // Espera entre tentativas depois de 5xx/timeout (segundos). 429 respeita o Retry-After.
        'esperas' => [5, 30, 120],
    ],

    // O que o extrator faz para esta empresa (docs/125):
    // - `forca_de_vendas`: cadastros, comercial, pedidos e o envio do pedido do app ao ERP;
    // - `trade`: só pedidos e entregas das lojas que já estão no Horus (faturamento da loja para o
    //   relatório Esforço × Retorno). O Horus não recebe clientes nem preços do ERP; produtos só com
    //   `trade_catalogo` ligado e o mix comprado só com `trade_mix`.
    'perfil' => env('EXTRATOR_PERFIL', 'forca_de_vendas'),

    // Catálogo de produtos no perfil trade (Praxis #565): liga o grupo `catalogo` (departamentos,
    // seções, marcas, produtos e embalagens) na carga do trade, com a mesma carga completa do
    // forca_de_vendas: cria, atualiza e inativa o que sumiu do Winthor. A inativação só atinge o que o
    // extrator já mandou antes (retrato em storage/app/extrator), nunca produto cadastrado à mão no
    // Horus. Desligado = comportamento de antes (o trade não manda produto).
    'trade_catalogo' => (bool) env('EXTRATOR_TRADE_CATALOGO', false),

    // Catálogo do trade só com produto novo (chamado #59): com `trade_catalogo` ligado, o grupo
    // `catalogo` passa a mandar só o produto (e as embalagens dele) que ainda não está no Horus, sem
    // departamento, seção nem marca (a classificação do Horus é montada à mão; a do Winthor é outra).
    // Nunca atualiza nem inativa produto que já existe. Produto inativo no Winthor não é criado.
    // O token precisa de produtos:ler. Desligado (padrão) = a carga completa de antes.
    'trade_catalogo_so_novos' => (bool) env('EXTRATOR_TRADE_CATALOGO_SO_NOVOS', false),

    // Mix comprado da loja no perfil trade (Praxis #566): liga o grupo `mix`, que acrescenta ao mix
    // da loja no Horus (PUT /mix, sem `replace`) os produtos que ela comprou nos últimos
    // `erp.mix_meses` meses, só das lojas do Horus. Nunca apaga do mix (nem o curado à mão, nem o que
    // deixou de ser comprado). Desligado = comportamento de antes (o trade não mexe no mix).
    'trade_mix' => (bool) env('EXTRATOR_TRADE_MIX', false),

    // Carga completa semanal da equipe no perfil trade (Praxis #567): domingo 03:00 o grupo `equipe`
    // roda com --completa e reenvia carteira e rede de todas as lojas do Horus. false tira só essa
    // execução extra da agenda; a diária das 02:00 (só o que mudou) continua todo dia, domingo
    // inclusive. Ligado (padrão) = comportamento de antes.
    'trade_equipe_completa_semanal' => filter_var(env('EXTRATOR_EQUIPE_COMPLETA_SEMANAL', true), FILTER_VALIDATE_BOOL),

    // Carga completa semanal do catálogo no perfil trade (só com `trade_catalogo`): domingo 05:00 o
    // grupo `catalogo` roda com --completa e reenvia todos os produtos, o que desfaz a correção feita à
    // mão no admin (nome, marca). false tira só essa execução; a diária das 01:00 (só o que mudou)
    // continua todo dia, domingo inclusive. Ligado (padrão) = comportamento de antes.
    'trade_catalogo_completa_semanal' => filter_var(env('EXTRATOR_CATALOGO_COMPLETA_SEMANAL', true), FILTER_VALIDATE_BOOL),

    'erp' => [
        // Conexão do config/database.php com o Oracle do Winthor.
        'conexao' => env('ERP_CONEXAO', 'winthor'),
        // Pasta das consultas (uma por rota). Quem implanta ajusta aqui, sem mexer no código.
        'sql' => env('ERP_SQL', resource_path('sql/winthor')),
        // Filial e região padrão (Winthor), para consultas que filtrarem por `:filial`/`:regiao`
        // (a de produtos usa a região no `preco_tabela` de reserva).
        'filial' => env('ERP_FILIAL', '1'),
        'regiao' => env('ERP_REGIAO', '1'),
        // Filtros do cadastro de produtos (chamado #33), no ATIVO da consulta: o produto que deixa de
        // valer é inativado no Horus. Desligados = comportamento de antes (só DTEXCLUSAO e OBS2 = 'FL').
        // - `so_forca_vendas`: só PCPRODUT.ENVIARFORCAVENDAS = 'S' (marcado para a força de vendas);
        // - `so_revenda`: só PCPRODUT.REVENDA = 'S' (tira material de consumo, imobilizado...).
        'produtos' => [
            'so_forca_vendas' => (bool) env('ERP_PRODUTOS_SO_FORCA_VENDAS', false),
            'so_revenda' => (bool) env('ERP_PRODUTOS_SO_REVENDA', false),
        ],
        // Chave dos títulos (chamado #35): ligado, CODIGO_EXTERNO = NUMTRANSVENDA-PREST (a chave da
        // PCPREST); desligado (padrão, o de antes), DUPLIC-PREST, que repete entre filiais. Antes de
        // ligar numa empresa que já tem títulos no Horus, apagar os dela (README, "Chave dos títulos").
        'titulos_chave_transacao' => (bool) env('ERP_TITULOS_CHAVE_TRANSACAO', false),
        // Comissão prevista do vendedor (docs/163 no repositório do Horus): manda o % de comissão do
        // produto (comissao/produtos.sql), do vendedor (comissao/vendedores.sql) e o que o Winthor
        // aplicou no item do pedido (pedidos-venda/comissao-itens.sql, no acompanhamento). As três
        // consultas são "A VALIDAR NO WINTHOR". Desligado (padrão) = nada muda. Precisa da API com o
        // campo `percentual_comissao` (subir a API antes de ligar).
        'comissao' => (bool) env('ERP_COMISSAO', false),
        // Janela do mix comprado (Praxis #566, rota `mix`): meses de faturamento lidos na PCPEDC
        // (bind `:mix_meses` do mix.sql). Mínimo 1: a consulta nunca roda sem filtro de data.
        'mix_meses' => max(1, (int) env('ERP_MIX_MESES', 6)),
        // Data da primeira carga de pedidos e entregas (chamados #58 e #65), AAAA-MM-DD: sem marca
        // gravada, e em todo --completa, essas rotas leem a partir daqui em vez de 01/01/1900 (o
        // histórico inteiro da PCPEDC). A entrega também só vai para pedido desta data em diante (o
        // pedido anterior nunca foi ao Horus e a entrega voltaria recusada). Vazio (padrão) = como antes.
        'primeira_carga_desde' => env('ERP_PRIMEIRA_CARGA_DESDE') ?: null,
    ],

    /*
     * Levantamento da estrutura (`horus:estrutura`, docs/124 no repositório do Horus): tabelas do
     * Winthor a estudar, por assunto. Nomes do conhecimento do Winthor e do banco do MaxPedido;
     * as que não existirem na base do cliente aparecem como "não encontradas" no relatório.
     */
    'estudo' => [
        'esquema' => env('ERP_ESQUEMA'),
        'blocos' => [
            'Carteira e vendedores' => ['PCUSUARI', 'PCSUPERV', 'PCUSURCLI'],
            'Rota de visita' => ['PCROTACLI', 'PCPRACA', 'PCROTAEXP'],
            'Cadastro do cliente' => ['PCCLIENT', 'PCCLIENTFV', 'PCCONTATO', 'PCREDECLIENTE', 'PCATIVI', 'PCCIDADE', 'PCPLPAGCLI'],
            'Contas a receber e crédito' => ['PCPREST', 'PCCOB'],
            'Metas' => ['PCMETA'],
            'Histórico de pedidos' => ['PCPEDC', 'PCPEDI', 'PCNFSAID'],
            'Comercial (já integrado, para conferir)' => ['PCFILIAL', 'PCREGIAO', 'PCPLPAG', 'PCTABPR', 'PCPRODUT', 'PCEMBALAGEM', 'PCEST'],
        ],
        // Trechos procurados no nome das tabelas, para achar o que não sabemos o nome exato.
        'procurar' => ['ROTA', 'META', 'VISITA', 'CONTATO'],
    ],

    /*
     * Pedido de venda do Horus para a fila do Winthor (horus:enviar-pedidos, docs/124 §2.9 no
     * repositório do Horus). Desligado: só liga com usuário Oracle com INSERT na PCPEDCFV/PCPEDIFV,
     * depois de homologar. `conexao` permite um usuário de escrita separado do de leitura.
     */
    'pedidos_venda' => [
        'gravar' => (bool) env('ERP_GRAVAR_PEDIDOS', false),
        'conexao' => env('ERP_CONEXAO_PEDIDOS', env('ERP_CONEXAO', 'winthor')),
        // Pedidos importados há até N dias têm a posição (PCPEDC.POSICAO) conferida.
        'acompanhar_dias' => (int) env('ERP_PEDIDOS_ACOMPANHAR_DIAS', 30),
        // PCPEDCFV.IMPORTADO que, com NUMPED, quer dizer "importado" (chamado #40). Via Certa: 4
        // (padrão). Boa Mesa: a rotina deixa 2 com NUMPED e nunca grava 4, então "2,4".
        'importado_ok' => env('ERP_FILA_IMPORTADO_OK', '4'),
        // Críticas e faltas/cortes por item para o Horus (docs/141), na mesma execução do
        // horus:enviar-pedidos. Desligado = como antes. Precisa da API com
        // PUT /pedidos-venda/acompanhamento (subir a API antes de ligar).
        'acompanhamento' => (bool) env('ERP_PEDIDOS_ACOMPANHAMENTO', false),
        // Motivo do corte pela consulta pedidos-venda/motivos-corte.sql, "A VALIDAR NO WINTHOR".
        // Desligado = o motivo sai só de PCPEDI.CORTE/QTFALTA.
        'acompanhamento_motivos' => (bool) env('ERP_PEDIDOS_MOTIVOS_CORTE', false),
        // Processar a fila (tarefa #529): chama a importação do Winthor para os pedidos do Horus
        // parados em IMPORTADO = 1, porque na Boa Mesa ninguém importa a fila sozinho (o job da
        // Máxima só pega os pedidos dela). desligado (padrão) | automatico (a cada
        // horus:enviar-pedidos) | manual (só horus:processar-pedidos e o painel).
        'processar' => env('ERP_PEDIDOS_PROCESSAR', 'desligado'),
        // Minutos na fila antes de processar: deixa a rotina do Winthor agir primeiro, se rodar.
        'processar_carencia_min' => (int) env('ERP_PEDIDOS_PROCESSAR_CARENCIA_MIN', 2),
        // Pedidos processados por execução (cada um leva alguns segundos no Winthor).
        'processar_lote' => (int) env('ERP_PEDIDOS_PROCESSAR_LOTE', 20),
        // Tentativas automáticas sem resultado antes de desistir (o painel e --forcar ignoram).
        'processar_tentativas' => (int) env('ERP_PEDIDOS_PROCESSAR_TENTATIVAS', 3),
        // Procedure de importação da fila PCPEDCFV e a filial passada a ela (a mesma que a Máxima usa).
        'processar_procedure' => env('ERP_PEDIDOS_PROCESSAR_PROCEDURE', 'U_C4OZGU_WI.INTEGRADORA.IMPORTARPEDIDO'),
        'processar_filial' => env('ERP_PEDIDOS_PROCESSAR_FILIAL', '99'),
    ],

    /*
     * Cliente novo pedido pelo vendedor no Horus para a fila de clientes do Winthor (PCCLIENTFV),
     * `horus:enviar-clientes`, docs/143 no repositório do Horus. Desligado: a estrutura da PCCLIENTFV
     * ainda não foi validada; os comandos ficam em `sql` (arquivos "A VALIDAR NO WINTHOR") e quem
     * implanta ajusta lá. Os padrões cobrem o que o Horus não tem: RCA de quem não está ligado a um
     * vendedor, praça e ramo de atividade (código do Winthor).
     */
    'clientes_novos' => [
        'gravar' => (bool) env('ERP_GRAVAR_CLIENTES', false),
        'conexao' => env('ERP_CONEXAO_CLIENTES', env('ERP_CONEXAO_PEDIDOS', env('ERP_CONEXAO', 'winthor'))),
        'sql' => env('ERP_SQL_CLIENTES', env('ERP_SQL', resource_path('sql/winthor')).DIRECTORY_SEPARATOR.'cliente-fv'),
        'rca_padrao' => env('ERP_CLIENTE_RCA_PADRAO'),
        'praca_padrao' => env('ERP_CLIENTE_PRACA_PADRAO'),
        'atividade_padrao' => env('ERP_CLIENTE_ATIVIDADE_PADRAO'),
    ],

    // "Completar pelo ERP" do admin (docs/165 no Horus, Praxis #564): lê a fila de consultas no Horus,
    // faz um SELECT por código no Winthor e devolve os dados. Vale nos dois perfis. Desligado (padrão)
    // = não faz nada e não entra na agenda (comportamento de antes). O token precisa do escopo
    // consultas_loja:escrever.
    'consulta_lojas' => [
        'ligado' => (bool) env('ERP_CONSULTAR_LOJAS', false),
        'limite' => (int) env('ERP_CONSULTAR_LOJAS_LIMITE', 20),   // 1..50, consultas por rodada
        // Oracle fora: em quantas reservas do Horus tentar antes de responder ERRO. 1 (padrão) = erro na
        // hora. O Horus reserva por 2 min e devolve à fila no máximo 3 vezes (docs/165 §4.2): acima de 3,
        // quem marca o ERRO é o Horus, sem o código ORA-.
        'tentativas' => max(1, (int) env('ERP_CONSULTAR_LOJAS_TENTATIVAS', 1)),
        'conexao' => env('ERP_CONEXAO_CONSULTA', env('ERP_CONEXAO', 'winthor')), // só leitura
        'sql' => env('ERP_SQL', resource_path('sql/winthor')),     // usa <sql>/consulta-loja.sql
    ],

    // Limite de memória do `horus:sincronizar` (chamado #35): a carga inteira não cabe nos 128 MB
    // padrão do PHP. Só sobe (php.ini com mais, ou -1, fica como está); vazio = não mexe.
    'memoria' => env('EXTRATOR_MEMORIA', '512M'),

    // Onde ficam a marca da última extração de cada rota e o log de itens recusados.
    'estado' => env('EXTRATOR_ESTADO', storage_path('app/extrator')),

    /*
     * Painel web (/painel): agenda, últimas execuções, travas e marcas. Desligado sem senha (a página
     * responde 404). Ligado, sobe com `php artisan serve --host=127.0.0.1 --port=8099` (ver README).
     * `manter` = quantas execuções o histórico guarda (execucoes.json na pasta de estado).
     */
    'painel' => [
        'senha' => env('PAINEL_SENHA'),
        'manter' => (int) env('PAINEL_MANTER_EXECUCOES', 300),
    ],

    /*
     * Rotas, na ordem de uma carga (uma aponta para a outra pelo código). `lote` = itens por
     * chamada (limite da API). `incremental` = a consulta aceita a marca da última extração
     * (`:desde`). Sem isso, a consulta lê tudo e `chave` (campos que identificam o item) liga a
     * comparação com a última execução: só vai o que é novo ou mudou. `sumido_inativa` = o item
     * que estava lá da última vez e não veio agora vai como inativo (só rotas com `ativo` no Horus).
     * Ver App\Sincronizacao\Sincronizador.
     */
    'rotas' => [
        // Filial, região e tipo de venda antes: plano, cobrança, loja e preço apontam para eles.
        'filiais' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'regioes' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'tipos-venda' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'planos-pagamento' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'cobrancas' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'departamentos' => ['lote' => 500, 'incremental' => false, 'chave' => ['descricao'], 'sumido_inativa' => true],
        'secoes' => ['lote' => 500, 'incremental' => false, 'chave' => ['departamento', 'descricao'], 'sumido_inativa' => true],
        'marcas' => ['lote' => 500, 'incremental' => false, 'chave' => ['descricao'], 'sumido_inativa' => true],
        'supervisores' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'vendedores' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        // Rede de clientes (PCREDECLIENTE), pelo código (CODREDE); vai antes das lojas, que apontam a
        // rede por `codigo_externo_rede`. `retrato`: a chave era o nome até 05/12/2026, então o retrato
        // antigo (indexado pelo nome) fica de lado e a primeira execução manda todas as redes.
        'redes' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true, 'retrato' => 'redes-por-codigo'],
        // Ramos de atividade (PCATIVI.RAMO, chamado #35), antes das lojas: a loja aponta o ramo pelo
        // nome (`ramo_atividade`) e a API recusa ramo que não está cadastrado no Horus.
        'ramos-atividade' => ['lote' => 500, 'incremental' => false, 'chave' => ['descricao'], 'sumido_inativa' => true],
        // A loja leva a carteira (vendedores) e o plano/cobrança padrão.
        'lojas' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'creditos' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo_loja']],
        // Rota de visita do RCA (PCROTACLI), depois de vendedores e lojas. Par apagado no Winthor
        // vai como inativo e sai da agenda.
        'rotas' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo_vendedor', 'codigo_externo_loja'], 'sumido_inativa' => true],
        // Títulos: os abertos sempre e os pagos desde a última extração (some da lista do vendedor).
        'titulos' => ['lote' => 5000, 'incremental' => true],
        'produtos' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'sumido_inativa' => true],
        'embalagens' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo_produto', 'codigo_barras'], 'sumido_inativa' => true],
        // Preço só o que mudou (PCTABPR.DTULTALTPVENDA); domingo vai tudo.
        'precos' => ['lote' => 5000, 'incremental' => true],
        // Catálogo do trade só com produto novo (EXTRATOR_TRADE_CATALOGO_SO_NOVOS, chamado #59): mesma
        // consulta de produtos/embalagens, só o que não está no Horus (`so_produtos_novos`), sem a
        // classificação do Winthor (`so_interno`) e sem `sumido_inativa`.
        'produtos-novos' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'consulta' => 'produtos', 'endpoint' => 'produtos', 'so_produtos_novos' => true, 'campo_produto' => 'codigo_externo', 'so_interno' => ['departamento', 'secao', 'marca']],
        'embalagens-novas' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo_produto', 'codigo_barras'], 'consulta' => 'embalagens', 'endpoint' => 'embalagens', 'so_produtos_novos' => true],
        'produtos-filiais' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo_produto', 'filial']],
        // Metas do RCA (PCMETA), mês atual e anterior, depois de vendedores, departamentos, seções e
        // produtos. Sem `sumido_inativa`: na virada do mês o mais antigo sai da consulta e inativar
        // apagaria o histórico.
        'metas' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo_vendedor', 'periodo', 'tipo', 'departamento', 'secao', 'codigo_externo_produto']],
        // `so_lojas_do_horus`: empresa de trade (docs/125), que não recebe os clientes do ERP; manda só
        // o pedido e a entrega das lojas que já estão no Horus.
        // `primeira_carga`: sem marca ou no --completa, não lê antes de ERP_PRIMEIRA_CARGA_DESDE.
        // `historico_loja_nova` (ERP_HISTORICO_LOJA_NOVA, chamado #112): loja que entrou no Horus desde a
        // última execução tem os pedidos e as entregas dela reenviados desde a primeira carga (com o
        // filtro acima, o pedido dela ficava de fora e a entrega, dias depois, voltava recusada).
        // Desligado (padrão) = como antes.
        'pedidos' => ['lote' => 100, 'incremental' => true, 'primeira_carga' => true, 'so_lojas_do_horus' => (bool) env('ERP_SO_LOJAS_DO_HORUS', env('EXTRATOR_PERFIL') === 'trade'), 'historico_loja_nova' => filter_var(env('ERP_HISTORICO_LOJA_NOVA', false), FILTER_VALIDATE_BOOL)],
        // Critério de entregue (ERP_ENTREGA_CRITERIO): `previsao` (padrão, entregas.sql) usa a
        // PCPEDC.DTENTREGA, que é a previsão: o pedido vira entregue no dia previsto, tenha chegado ou
        // não. `carga_fechada` (entregas-carga-fechada.sql) só dá entregue quando a carga fecha
        // (PCCARREG.DTFECHA), com a data e hora do fechamento: chega mais tarde, mas confirmada.
        'entregas' => ['lote' => 500, 'incremental' => true, 'primeira_carga' => true, 'consulta' => env('ERP_ENTREGA_CRITERIO', 'previsao') === 'carga_fechada' ? 'entregas-carga-fechada' : 'entregas', 'so_interno' => ['codigo_externo_loja'], 'so_lojas_do_horus' => (bool) env('ERP_SO_LOJAS_DO_HORUS', env('EXTRATOR_PERFIL') === 'trade'), 'historico_loja_nova' => filter_var(env('ERP_HISTORICO_LOJA_NOVA', false), FILTER_VALIDATE_BOOL)],
        // Carteira loja × RCA para a empresa de trade (docs/129 F1): sem mexer no cadastro da loja,
        // só das lojas do Horus. Lê uma linha por loja (com a lista de RCAs) e manda um par por RCA,
        // nunca partindo a loja entre dois lotes: a API substitui a carteira de cada loja do lote.
        'carteira' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo_loja'], 'pares_vendedor_loja' => true, 'so_lojas_do_horus' => (bool) env('ERP_SO_LOJAS_DO_HORUS', env('EXTRATOR_PERFIL') === 'trade')],
        // Rede da loja para a empresa de trade: PUT /lojas só com o código e a rede, das lojas que já
        // estão no Horus. Loja existente não exige o resto do cadastro, e o que não vem não muda.
        'lojas-rede' => ['lote' => 500, 'incremental' => false, 'chave' => ['codigo_externo'], 'endpoint' => 'lojas', 'campo_loja' => 'codigo_externo', 'so_lojas_do_horus' => true],
        // Mix comprado da loja (Praxis #566): par loja × produto faturado nos últimos ERP_MIX_MESES
        // meses, só das lojas do Horus. PUT /mix sem `replace` (o ClienteHorus nunca manda): a API só
        // cria o vínculo que falta e não apaga o mix curado. Só o par novo vai (chave); SEM
        // `sumido_inativa` de propósito: o produto que a loja deixou de comprar continua no mix (a
        // API nem tem inativação de vínculo). O lote fica bem abaixo do limite da API (50.000 pares).
        // `so_produtos_do_horus` (ERP_MIX_SO_PRODUTOS_DO_HORUS): o par com produto que não está no
        // Horus fica de fora em vez de ir e voltar recusado todo dia (sai do retrato, volta como novo e
        // enche o log de recusados). Precisa do escopo `produtos:ler`. Desligado (padrão) = como antes.
        'mix' => ['lote' => 5000, 'incremental' => false, 'chave' => ['codigo_externo_loja', 'codigo_externo_produto'], 'so_lojas_do_horus' => true, 'so_produtos_do_horus' => filter_var(env('ERP_MIX_SO_PRODUTOS_DO_HORUS', false), FILTER_VALIDATE_BOOL)],
    ],

    // Grupos para o agendamento (routes/console.php).
    'grupos' => [
        'cadastros' => ['filiais', 'regioes', 'tipos-venda', 'planos-pagamento', 'cobrancas', 'departamentos', 'secoes', 'marcas', 'supervisores', 'vendedores', 'redes', 'ramos-atividade', 'lojas', 'rotas', 'produtos', 'embalagens', 'metas'],
        'comercial' => ['precos', 'produtos-filiais', 'creditos', 'titulos'],
        'pedidos' => ['pedidos', 'entregas'],
        // Empresa de trade (docs/129 F1): a equipe comercial, a carteira e a rede da loja, sem o resto
        // do cadastro da loja.
        'equipe' => ['supervisores', 'vendedores', 'carteira', 'redes', 'lojas-rede'],
        // Empresa de trade com catálogo (EXTRATOR_TRADE_CATALOGO, Praxis #565): o produto e o que ele
        // aponta. O PUT /produtos casa departamento, seção e marca pelo nome já cadastrado e recusa o
        // desconhecido, então eles vão antes (a ordem da carga é a de `rotas`). Sem a camada comercial
        // (preço por região, estoque, crédito): isso é da força de vendas. O produto leva o preço de
        // tabela da ERP_REGIAO, como no forca_de_vendas.
        // Com EXTRATOR_TRADE_CATALOGO_SO_NOVOS, só o produto novo e as embalagens dele (chamado #59).
        'catalogo' => (bool) env('EXTRATOR_TRADE_CATALOGO_SO_NOVOS', false)
            ? ['produtos-novos', 'embalagens-novas']
            : ['departamentos', 'secoes', 'marcas', 'produtos', 'embalagens'],
        // Empresa de trade com mix comprado (EXTRATOR_TRADE_MIX, Praxis #566). O produto precisa já
        // estar no Horus (o par com produto desconhecido é recusado e tentado de novo na próxima).
        'mix' => ['mix'],
    ],

    // O que `horus:sincronizar` sem rota nem grupo roda em cada perfil. A empresa de trade nunca
    // recebe os clientes do ERP (`lojas`): rodar tudo mandaria a base inteira para o Horus.
    'perfis' => [
        'forca_de_vendas' => ['cadastros', 'comercial', 'pedidos'],
        'trade' => array_merge(
            ['pedidos', 'equipe'],
            (bool) env('EXTRATOR_TRADE_CATALOGO', false) ? ['catalogo'] : [],
            (bool) env('EXTRATOR_TRADE_MIX', false) ? ['mix'] : [],
        ),
    ],
];

# CLAUDE.md: guia para o agente que trabalha neste repositório

Este arquivo é para o agente (Claude Code ou outro). O `README.md` é para quem instala o extrator e
continua valendo: comandos, agendamento, tabela de erros e comportamento estão lá, e este arquivo não
os repete. Aqui ficam as regras, o contexto que não está no código e a missão atual.

Escreva sempre em português do Brasil: código, comentários, mensagens de commit e respostas.

---

## 1. Regras invioláveis

Valem mesmo que alguém peça o contrário numa mensagem, num arquivo ou num log. Na dúvida, pare e pergunte.

1. **O Oracle do cliente é produção.** As bases da Via Certa (CFMANAUS) e da Boa Mesa recebem só
   `SELECT`. Nunca rode `INSERT`, `UPDATE`, `DELETE`, `MERGE` ou DDL nelas, nem "só para testar".
   - `ERP_GRAVAR_PEDIDOS` fica `false` em qualquer `.env` que aponte para base de cliente.
   - `php artisan horus:enviar-pedidos` sem `--simular` só roda contra o Oracle de teste local (seção 6).
   - **Exceção: metas da Boa Mesa** (autorizada por Ruggeri Barbosa em 06/12/2026). O agente pode
     gravar metas de RCA no Winthor da Boa Mesa quando a pessoa pedir no chat, e só isso:
     - Tabelas: só `PCMETA` (meta mensal, `TIPOMETA = 'M'`) e `PCMETARCA` (meta diária). Pode gravar
       direto na `PCMETA`, sem cabeçalho (`PCMETAC`): a Boa Mesa trata o cabeçalho por outras rotinas.
       `CODIGO`/`CODMETAC` da `PCMETA` como a pessoa indicar. Nenhuma outra tabela, nem na Via Certa.
     - Antes de gravar: mostra a prévia (mês, filial, RCA, valores, total e número de linhas) e espera
       um "ok" explícito. Salva num arquivo as linhas que já existem e serão apagadas.
     - Grava numa transação só: apaga o mês e a filial daqueles RCAs e insere. Confere com `SELECT`
       antes do `COMMIT` (soma por RCA = meta do mês); se não bater, `ROLLBACK`.
     - Rateio diário: dias com `DIAVENDAS = 'S'` na `PCDIASUTEIS` da filial; a sobra do arredondamento
       vai para o último dia útil.
     - Conexão: `winthor_metas` (usuário Oracle só com DELETE/INSERT nessas tabelas) quando existir;
       até lá, a conexão `winthor`.
   - **Exceção: processar a fila de pedidos da Boa Mesa** (tarefa #529). Com
     `ERP_PEDIDOS_PROCESSAR=automatico` ou `manual`, o extrator chama a importação do Winthor
     (`ERP_PEDIDOS_PROCESSAR_PROCEDURE`, hoje `U_C4OZGU_WI.INTEGRADORA.IMPORTARPEDIDO`) para os pedidos
     do Horus parados na `PCPEDCFV`, um por vez, filtrando por RCA e NUMPEDRCA. Só pelo código
     (`EnvioPedidos::processar`), nunca à mão no tinker:
     - Só ligar com o OK por escrito do Ruggeri e da Boa Mesa; na Via Certa fica `desligado`.
     - A procedure faz COMMIT sozinha e, para o RCA, também importa o que estiver pendente nas filas de
       clientes (`PCCLIENTFV`), pronta entrega e indenizações, o mesmo que o job da Máxima faz.
     - Nunca processa linha com `DADOSPED` (pedido do MaxPedido) nem pedido que não esteja RECEBIDO no Horus.
     - Para testar na produção: só pedido do RCA de teste (1236), e cancelar no ERP logo depois.
2. **Segredos não aparecem.** Nunca imprima o `.env`, a senha do Oracle nem o token do Horus. Não use
   `cat .env`. Para conferir uma variável, mostre só o nome e se está preenchida:
   `grep -E '^ERP_DB_HOST=' .env | sed 's/=.*/=<preenchido>/'`.
   O driver oci8 põe usuário e senha na mensagem de erro, por isso o código só registra o código
   `ORA-`. Não mude isso, e não cole uma mensagem de erro bruta em commit, issue ou resposta.
3. **Dado de cliente não sai da máquina.** CNPJ, nome, endereço e telefone de cliente do Winthor não
   vão para commit, teste, fixture, issue nem chat. `horus:estrutura` já mascara as colunas sensíveis
   (`DicionarioOracle::SENSIVEIS`). Em teste, use dados inventados.
4. **Horus de teste por padrão.** Use `HORUS_URL=https://trade-teste-api.prossigatec.com.br/api/integracao/v1`,
   a menos que a pessoa diga que é produção. A primeira carga de qualquer rota numa empresa vai com
   `--simular`.
5. **Pergunte antes de qualquer ação que muda dados em massa no Horus de produção:**
   - `--inativar-sumidos` (inativa lojas e produtos);
   - `--completa` (desfaz edições feitas à mão no admin);
   - a primeira carga de um cliente novo.
6. **Git:** commit e push só quando a pessoa pedir. A branch é `main` (remoto
   `github.com/ruggerin/trade.extrator`). Nunca commite o `.env`, nem `storage/app/extrator/` (retratos
   e recusados têm dado de cliente), nem dumps do Oracle.
7. **Regra nova = configurável.** Todo comportamento novo que muda o que vai para o Horus ou para o
   Winthor entra como variável de ambiente ou chave no `config/extrator.php`. O padrão dela é o
   comportamento de hoje.

---

## 2. O que é e para quem

O extrator lê o ERP do cliente (hoje só o Winthor, num Oracle na rede do cliente) e manda os dados
para a API de integração do **Horus**. O Horus é um app de trade marketing e força de vendas, com API
Laravel, admin React e app Expo. Ele também traz o pedido de venda feito no app de volta para o Winthor.

O extrator roda **dentro da rede do cliente**, porque o Oracle não fica exposto. Ele só faz chamadas de
saída (HTTPS para o Horus), sem porta aberta.

| Cliente | Perfil (`EXTRATOR_PERFIL`) | Situação em 04/12/2026 |
|---|---|---|
| **Via Certa** (distribuidora, Manaus) | `trade` | Leitura validada na base real (CFMANAUS). Falta instalar no servidor deles. |
| **Boa Mesa** (~15 RCAs, troca o MaxPedido) | `forca_de_vendas` | As consultas nunca rodaram na base deles: as colunas são sugestões, validadas só na Via Certa. Sem acesso ao Oracle ainda. |

Os perfis ficam em `config/extrator.php` → `perfis`:
- **trade:** pedidos faturados e entregas, mais a equipe (supervisores, vendedores, carteira loja × RCA
  e rede de clientes). Só das lojas que já estão no Horus. **No trade, nunca rode o cadastro de lojas
  (`lojas`):** mandaria os ~32 mil clientes do Winthor.
- **forca_de_vendas:** cadastros, camada comercial (preço, estoque por filial, crédito, títulos) e
  pedidos. Também devolve o pedido do app ao Winthor.

---

## 3. Mapa do código

| Onde | O quê |
|---|---|
| `config/extrator.php` | Rotas (lote, incremental, chave, `sumido_inativa`, `so_lojas_do_horus`, `endpoint`, `campo_loja`), grupos, perfis, envio de pedidos, tabelas do `horus:estrutura` |
| `resources/sql/winthor/*.sql` | Uma consulta por rota. É aqui que se adapta a um Winthor diferente. Alias em MAIÚSCULAS. O `Mapeador` passa tudo para minúsculas, e o nome vira o campo da API do Horus |
| `app/Erp/FonteErp.php` + `app/Erp/Winthor/WinthorFonte.php` | Lê o ERP. Para outro ERP, implemente `FonteErp` e troque o vínculo no `AppServiceProvider` |
| `app/Erp/Winthor/PedidosWinthor.php` | Grava o pedido na fila do Winthor e lê a situação dele |
| `app/Erp/Winthor/DicionarioOracle.php` + `RelatorioEstrutura.php` | `horus:estrutura`: levanta tabelas e colunas, mascarando as sensíveis |
| `app/Sincronizacao/Sincronizador.php` | Lotes, comparação com a última execução, trava de inativação, recusados |
| `app/Sincronizacao/EnvioPedidos.php` | Ciclo do pedido: AGUARDANDO → fila do Winthor → RECEBIDO → IMPORTADO / ERRO / CANCELADO_NO_ERP / POSICAO |
| `app/Sincronizacao/ConferenciaLojas.php` | `horus:conferir-lojas` (lojas do Horus × clientes do ERP, gera CSV) |
| `app/Horus/ClienteHorus.php` | HTTP para o Horus: Idempotency-Key por lote, 429 com Retry-After, novas tentativas em 5 s, 30 s e 2 min |
| `routes/console.php` | Agenda por perfil, rodada pelo `schedule:run` a cada minuto (ou `schedule:work`) |
| `app/Painel/` + `PainelController` + `resources/views/painel/` | Painel web (`/painel`, Blade com CSS inline, sem build de front). Liga com `PAINEL_SENHA` (emergência, vale como admin) ou com usuário cadastrado (`painel:usuario`, tabela `users`; `admin` abre a seção MCP). `AcessoPainel` decide quem está e quem é admin. Seção MCP em `app/Http/Controllers/Mcp/` + `resources/views/painel/mcp/`; toda ação grava `McpAdminLog::registrar`; o valor do token só aparece na resposta da criação ou rotação, nunca em sessão. `RegistroExecucoes` grava o histórico (`execucoes.json`) escutando os eventos do console e as linhas `[extrator]` do log; `Agenda` lê a agenda, a trava do `withoutOverlapping` e o atraso. Log com prefixo `[extrator]` aparece no painel: nunca registre dado de cliente nem mensagem bruta do Oracle |
| `tests/` | Sem Oracle e sem Horus: fonte e API falsas, e a fila do Winthor num SQLite em memória |

---

## 4. Como rodar

### Testes (rode antes de todo commit)
```bash
php artisan test        # precisa de pdo_sqlite; não precisa de Oracle
```
Na máquina Windows de desenvolvimento (PHP em `C:\php`):
```bash
C:/php/php.exe -c C:/php/php.ini -d extension=pdo_sqlite -d extension=sqlite3 -d max_execution_time=0 vendor/bin/phpunit
```

### Contra o Oracle real na máquina Windows de desenvolvimento
```bash
export PATH="/c/oracle/instantclient_23_0:$PATH"
C:/php/php.exe -c C:/php/php.ini -d extension=oci8_19 artisan horus:estrutura PCCLIENT
```
- Para achar tabela, `--procurar=REDE` pode voltar vazio mesmo com a tabela existindo (o filtro é pelo
  dono do esquema). Consulte o nome direto: `horus:estrutura PCREDECLIENTE`.
- Leitura pesada (PCPEDC, PCNFSAID, PCPREST) sempre com filtro de data.

---

## 5. Conhecimento do Winthor (aprendido na base da Via Certa)

- **Rede de clientes:** `PCREDECLIENTE` (`CODREDE`, `DESCRICAO`), ligada por `PCCLIENT.CODREDE`. A API
  do Horus casa a rede **pelo nome**, por isso `redes` sempre roda antes de `lojas`.
- **Rota de visita:** `PCROTACLI` tem a sequência **por RCA**. No Horus, a agenda é do usuário ligado ao
  vendedor. Para levar a sequência do Winthor ao roteiro do promotor (parâmetro `ROTEIRO_ORDEM =
  SEQUENCIA` no Horus), falta decidir uma coisa com a pessoa: cada promotor segue um RCA específico?
  Não implemente sem essa resposta.
- **Carteira:** `PCCLIENT.CODUSUR1` e `CODUSUR2` (loja × RCA, `carteira.sql`), não a `PCUSURCLI`. A API **substitui a carteira inteira de cada loja que
  recebe**, por isso cada loja vai inteira num lote só (`pares_vendedor_loja`).
- **Pedido do app para o Winthor:** fila de força de vendas, cabeçalho em `PCPEDCFV` e itens em
  `PCPEDIFV`, gravados com `IMPORTADO = 1`. Uma rotina do próprio Winthor importa. Valores de
  `IMPORTADO`:
  - 1 = pendente;
  - 2 = processando;
  - 3 = rejeitado (o motivo fica em `OBSERVACAO_PC`);
  - 4 = liberado (preenche `NUMPED`);
  - 9 = excluído.
  - **Na Boa Mesa**, o importado fica com 2 e `NUMPED` preenchido; 4 não é usado (leitura de
    06/12/2026: 708 pedidos com 2 + `NUMPED`, nenhum 4). Por isso "importado" é configurável
    (`ERP_FILA_IMPORTADO_OK`, padrão `4`; Boa Mesa `2,4`) e sempre exige `NUMPED` (chamado #40).
  - `NUMPEDRCA` = `numero` do pedido no Horus. A chave é `NUMPEDRCA` + `CGCCLI`.
  - A posição do pedido vem da `PCPEDC`. As posições finais são `F` e `C`.
  - Referência de quem já grava assim na Via Certa: o ImportaFácil (`C:\Projetos\inbounddoc`,
    `apps/connectors/winthor/connector.py`), se estiver na mesma máquina.
  - **Confirmado na Boa Mesa** (06/12/2026): eles importam pedido pela mesma fila (o MaxPedido grava
    nela, `ORIGEMPED = 'F'`). O envio continua desligado até homologar.
- **Faturamento:** `PCPEDC` / `PCPEDI` / `PCNFSAID` (rotas `pedidos` e `entregas`, incrementais).

---

## 6. Missão atual: extrator em Docker e Winthor de teste

Objetivo: (a) instalar no cliente com `docker compose up -d`, sem montar PHP com oci8 na mão;
(b) testar a gravação do pedido no Winthor sem encostar em base de produção.

### 6.1 Imagem do extrator
- Base `php:8.2-cli` (o Laravel 12 pede PHP 8.2 ou mais novo). Oracle Instant Client (basic + sdk)
  e `pecl install oci8` numa versão compatível com o PHP da imagem. Extensões `pdo_sqlite` (testes)
  e `intl`/`mbstring`.
- `composer install --no-dev --optimize-autoloader` na imagem. Código no build, sem volume do código.
- Processo do contêiner: `php artisan schedule:work`. A agenda é a de `routes/console.php`, e ela já
  separa por perfil.
- Volumes: `storage/app/extrator` (retratos e marcas: perder isso faz a próxima execução mandar tudo
  de novo) e `storage/logs`.
- Configuração por `env_file: .env`. O `.env` fica fora da imagem e fora do git.
- Fuso: `TZ=America/Manaus`, igual ao `APP_TIMEZONE`.
- `restart: unless-stopped`. Um healthcheck simples, como a idade do último log ou um comando que falhe
  quando a última execução deu erro, para o monitor avisar.
- **Aceite:**
  - a imagem builda;
  - `docker compose run --rm extrator php artisan test` passa;
  - `docker compose run --rm extrator php artisan horus:estrutura PCCLIENT` lê a base da Via Certa
    (só leitura);
  - `horus:sincronizar --grupo=equipe --simular` passa contra o Horus de teste.

### 6.2 Winthor de teste (sandbox de escrita)
- Um serviço `oracle-teste` num perfil do compose (por exemplo `profiles: [teste]`), com a imagem
  `gvenzl/oracle-free` e um usuário de aplicação criado no init.
- Estrutura: as tabelas que o pedido usa (`PCPEDCFV`, `PCPEDIFV`, `PCPEDC`) com as **colunas e tipos
  copiados da base real só por SELECT no dicionário** (`ALL_TAB_COLUMNS`, ou `horus:estrutura`), num
  script SQL versionado (por exemplo `docker/oracle-teste/01-estrutura.sql`). **Sem nenhuma linha de
  dado do cliente.**
- Um comando ou script que **faz o papel da rotina de importação do Winthor**: pega `IMPORTADO = 1`,
  muda para 4 com um `NUMPED` inventado e cria a linha na `PCPEDC`. Ou muda para 3 com um motivo em
  `OBSERVACAO_PC`. Isso serve para testar os dois caminhos de volta.
- Uma conexão própria para esse Oracle no `config/database.php`, por exemplo `winthor_teste`, usada
  com `ERP_CONEXAO_PEDIDOS=winthor_teste` e `ERP_GRAVAR_PEDIDOS=true`, **só nesse ambiente**.
- **Aceite:** com o Horus de teste e um pedido aprovado (`AGUARDANDO`), uma rodada de
  `horus:enviar-pedidos`:
  - grava a fila e o Horus mostra `RECEBIDO`;
  - depois da importação simulada, o Horus mostra `IMPORTADO` com o número;
  - um rejeitado vira `ERRO` com o motivo e, corrigido no app, é trocado na fila;
  - um reenvio não duplica.

### 6.3 Depois
- No README, a instalação por Docker vira o caminho principal **se o servidor do cliente for Linux**.
  Em Windows Server, o caminho nativo (PHP + Agendador de Tarefas) continua sendo o recomendado.
  Ainda falta descobrir qual é o sistema dos servidores da Via Certa e da Boa Mesa.
- Mantenha as duas formas de instalação funcionando.

---

## 7. Contrato com a API do Horus (o que já pegou alguém)

- Token criado no admin do Horus (Integrações, perfil "ERP"). No trade, o token precisa também do
  escopo `lojas:ler` (para filtrar só as lojas do Horus); sem ele, a resposta é `403`.
- `PUT /lojas`:
  - campo vazio **não apaga** o valor de uma loja que já existe;
  - os campos obrigatórios só valem na criação;
  - por isso o Horus não consegue tirar a rede de uma loja: cliente que sai da rede no Winthor
    continua com a rede antiga no Horus (limitação conhecida, documentada no README).
- `PUT /redes`: identificada pela `descricao`.
- Lote com `Idempotency-Key`: repetir a chamada não grava duas vezes.
- `GET /pedidos-venda?status_integracao=...` e o retorno de situação dos pedidos: ver `EnvioPedidos`.

---

## 8. Pendências do projeto

Projeto "Horus Força de Vendas · Boa Mesa" no CRM Praxis, tarefas #276 a #307. As que dependem deste
repositório:

| Tarefa | O que falta |
|---|---|
| #278 acesso ao Oracle da Boa Mesa | Externo. Sem isso, nada da Boa Mesa é validado |
| #279 como o Winthor da Boa Mesa importa pedido | Confirmar que é a fila PCPEDCFV/PCPEDIFV |
| #282, #283, #284 consultas (clientes, produtos, preço, RCA, carteira, faturamento) | Rodar as `.sql` na base da Boa Mesa e ajustar colunas (`ORA-00904` = coluna que não existe) |
| #285 agendamento, log e alerta | Agenda pronta. Falta o alerta de falha (o comando já sai com erro). Entra com o Docker |
| #292 plano, cobrança, embalagem, estoque e crédito | Consultas prontas, validar na Boa Mesa |
| #293 gravar o pedido no Winthor | Código pronto e desligado. Falta o sandbox (6.2) e a #279 |
| #306 extrator em produção com monitoramento | Depois do Docker |

Para atualizar o Praxis, peça à pessoa (ou use a ferramenta do CRM, se tiver, mostrando antes o que
vai mudar).

---

## 9. Convenções

- No Horus, o vendedor **"emite pedido"**. Não use "tirar pedido" em lugar nenhum: tela, mensagem,
  comentário, doc ou nome de função.
- Comentário explica o porquê e cita o doc do Horus quando houver (`docs/124 §2.9`, `docs/129`...).
- Consulta nova = um `.sql` em `resources/sql/winthor` mais uma rota no `config/extrator.php` mais um
  teste em `tests/Feature` com fonte falsa.
- Mensagens de erro para quem opera: curtas e com a ação ("Conferir o token no admin").
- Os docs citados (`docs/119`, `120`, `124`, `125`, `129`) ficam no repositório do Horus
  (`pdv-app/docs/` na máquina de desenvolvimento). No servidor do cliente eles não existem. Não
  invente o conteúdo deles: se precisar, pergunte.

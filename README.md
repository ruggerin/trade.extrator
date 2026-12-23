# Extrator Horus

Programa que roda no servidor do cliente, lê o ERP (Winthor) e manda os dados para a **API de
integração do Horus** (`/api/integracao/v1`). Só linha de comando e agendamento: não tem tela nem
banco próprio. O estado (até onde já mandou) e o log dos itens recusados ficam em arquivos JSON em
`storage/app/extrator`.

O contrato da API está no guia do extrator (`docs/119-GUIA-DO-EXTRATOR-ERP.md` no repositório do
Horus) e, sempre atualizado, em `GET /docs/integracao` no servidor do Horus.

## Qual perfil usar

O perfil vem do `.env` (`EXTRATOR_PERFIL`) e decide o que o extrator manda.

| Perfil | Para quem | O que manda | O que **não** manda |
|---|---|---|---|
| `trade` | Empresa de trade marketing (promotores). Ex.: Via Certa | Pedidos faturados e entregas (a cada 15 min). Equipe: supervisores, vendedores, carteira loja × RCA, redes de clientes e a rede de cada loja (todo dia 02:00, domingo 03:00 carga completa). Opcional, com `EXTRATOR_TRADE_CATALOGO=true`: o catálogo de produtos (departamentos, seções, marcas, produtos e embalagens). Opcional, com `EXTRATOR_TRADE_MIX=true`: o mix comprado de cada loja (produtos faturados nos últimos `ERP_MIX_MESES` meses), só acrescentando ao mix. | O resto do cadastro das lojas: a empresa cadastra no Horus. Tudo vai **só das lojas que já estão no Horus**, casadas por `codigo_externo` = `CODCLI`. |
| `forca_de_vendas` (padrão) | Distribuidora com vendedores emitindo pedido no app | Cadastros (filiais, regiões, planos, cobranças, departamentos, seções, marcas, supervisores, vendedores, redes, lojas com a rede, produtos, embalagens), comercial (preços, estoque, crédito, títulos) e pedidos/entregas. Opcional: pedido de venda do Horus para o Winthor. | — |

## Instalação

### 1. O que o servidor precisa

- Acesso de rede ao Oracle do Winthor e à internet (HTTPS para a API do Horus).
- **PHP 8.2 ou mais novo** com as extensões `oci8`, `mbstring`, `openssl`, `curl` e `json`.
- **Oracle Instant Client** compatível com o `oci8` (mesmo esquema do Quasar Extrator: se ele já
  roda no servidor, o PHP e o Instant Client dele servem).
- **Composer**.

Confira com `php -m`: a lista precisa ter `oci8`.

### 2. Copiar o código

```bash
git clone https://github.com/ruggerin/trade.extrator.git horus-extrator
cd horus-extrator
composer install --no-dev
cp .env.example .env          # no Windows: copy .env.example .env
php artisan key:generate
```

Sem acesso ao repositório, copie a pasta do projeto **sem** a `vendor/`, a `storage/app/extrator/` e
o `.env` (o `.env` de outro lugar tem senha) e rode os mesmos comandos a partir do `composer install`.

### 3. Criar o token no Horus

No admin do Horus, com um usuário ADMIN: **Integrações → Nova integração**.

1. Escolha o perfil **ERP**.
2. **Perfil `trade`:** mude para **Personalizado** e marque também **`lojas:ler`**. O extrator lê
   `GET /lojas` para saber quais lojas já existem no Horus; o perfil ERP pronto não traz esse escopo,
   e sem ele tudo para com **403**.
3. **"Completar pelo ERP"** (opcional, `ERP_CONSULTAR_LOJAS=true`): o token precisa do escopo
   **`consultas_loja:escrever`** ("Consulta de loja no ERP"). Token que já existe não ganha o escopo
   sozinho: edite a integração e marque.
4. Salve. O token aparece **uma vez só**: copie direto para o `.env` do servidor. Ele nunca vai para
   o código nem para mensagem.

### 4. Preencher o `.env`

```dotenv
# Horus
HORUS_URL=https://<api do horus do cliente>/api/integracao/v1
HORUS_TOKEN=<token do passo 3>

# trade ou forca_de_vendas
EXTRATOR_PERFIL=trade
# Só no trade: true manda também o catálogo de produtos (ver "Catálogo de produtos no trade")
EXTRATOR_TRADE_CATALOGO=false
# Só no trade com catálogo: true só CRIA o produto que falta no Horus, sem departamento, seção e
# marca, e nunca atualiza nem inativa os que já existem (token com produtos:ler). Via Certa: true
EXTRATOR_TRADE_CATALOGO_SO_NOVOS=false
# Só no trade: true acrescenta ao mix da loja o que ela comprou (ver "Mix comprado no trade")
EXTRATOR_TRADE_MIX=false
ERP_MIX_MESES=6
# Só no trade com mix: true manda só os pares de produtos que já estão no Horus (token com produtos:ler)
ERP_MIX_SO_PRODUTOS_DO_HORUS=false
# Só no trade: false tira a carga completa da equipe de domingo (ver "Carga completa semanal da equipe")
EXTRATOR_EQUIPE_COMPLETA_SEMANAL=true
# Só no trade com catálogo: false tira a carga completa do catálogo de domingo (ver "Catálogo de produtos no trade")
EXTRATOR_CATALOGO_COMPLETA_SEMANAL=true
# Os dois perfis: true responde o "Completar pelo ERP" do admin (ver "Completar a loja pelo ERP");
# o token precisa do escopo consultas_loja:escrever
ERP_CONSULTAR_LOJAS=false

# Oracle do Winthor: usuário SÓ DE LEITURA
ERP_DB_HOST=
ERP_DB_PORT=1521
ERP_DB_SERVICE_NAME=      # ou ERP_DB_DATABASE com o SID
ERP_DB_USERNAME=
ERP_DB_PASSWORD=
# ERP_ESQUEMA=WINTHOR     # só se a base tiver cópias das tabelas em outros esquemas

# Fuso do ERP
APP_TIMEZONE=America/Manaus

# Os dois perfis: pedidos e entregas só a partir desta data na primeira carga e no --completa
# (AAAA-MM-DD; vazio = o histórico inteiro, desde 1900). Preencha antes da primeira carga.
ERP_PRIMEIRA_CARGA_DESDE=2026-11-01

# Só no forca_de_vendas
ERP_FILIAL=1
ERP_REGIAO=1
ERP_PRODUTOS_SO_FORCA_VENDAS=false  # true: só PCPRODUT.ENVIARFORCAVENDAS = 'S'; o resto vai inativo (Boa Mesa: true)
ERP_PRODUTOS_SO_REVENDA=false       # true: só PCPRODUT.REVENDA = 'S'; o resto vai inativo (Boa Mesa: true)
ERP_TITULOS_CHAVE_TRANSACAO=false   # true: título = NUMTRANSVENDA-PREST; ligar só com o passo "Chave dos títulos" (Boa Mesa: true)
ERP_GRAVAR_PEDIDOS=false  # deixe false até homologar (ver "Pedido de venda do Horus para o Winthor")
ERP_GRAVAR_CLIENTES=false # deixe false até validar a PCCLIENTFV (ver "Cliente novo do Horus para o Winthor")

# Limite de memória do horus:sincronizar (só sobe; o padrão do PHP, 128M, não aguenta a carga inteira)
EXTRATOR_MEMORIA=512M
```

### 5. Conferir antes de mandar qualquer coisa

Nada nesta etapa grava no Horus nem no Winthor.

1. **Estrutura do ERP.** As consultas ficam em `resources/sql/winthor/` (uma por rota) e foram
   escritas pelo guia: as colunas podem ter outro nome na base do cliente. Levante as tabelas:

   ```bash
   php artisan horus:estrutura PCPEDC PCPEDI PCCLIENT PCUSUARI PCSUPERV
   ```

   Gera `storage/app/extrator/estrutura-*.md` com colunas, índices e 3 linhas de exemplo por tabela
   (nome, documento, telefone, e-mail e endereço mascarados). Se uma consulta não bater, mande esse
   arquivo para a equipe do Horus ou ajuste o `.sql`: o nome de cada coluna (`AS ...`) é o campo da API.

2. **Lojas do Horus × clientes do ERP** (perfil `trade`):

   ```bash
   php artisan horus:conferir-lojas
   ```

   Mostra quantas lojas do Horus casam com um cliente do ERP e grava um CSV (abre no Excel) com as que
   não casam: sem código, código que não existe, cliente excluído, código repetido, sem RCA. Quando
   dá, sugere o código certo pelo CNPJ. **Loja que não casa não recebe pedido nem RCA**: mande o CSV
   ao cliente para acertar o código externo no Horus e rode de novo.

3. **Simulação** (o Horus valida e responde, mas não grava):

   ```bash
   # trade
   php artisan horus:sincronizar --grupo=equipe --simular
   php artisan horus:sincronizar --grupo=pedidos --simular
   php artisan horus:sincronizar --grupo=catalogo --simular   # só com EXTRATOR_TRADE_CATALOGO=true
   php artisan horus:sincronizar --grupo=mix --simular        # só com EXTRATOR_TRADE_MIX=true

   # forca_de_vendas
   php artisan horus:sincronizar --simular
   ```

### 6. Primeira carga

Antes, preencha `ERP_PRIMEIRA_CARGA_DESDE` (por exemplo, o 1º dia do mês anterior). Sem ela, a primeira
leitura de pedidos e entregas (e todo `--completa` dessas rotas) lê a `PCPEDC` desde 1900: na Via
Certa isso passou de 15 minutos. Com ela, também não vai entrega de pedido anterior à data, que o
Horus recusaria por não conhecer o pedido. Os outros incrementais (títulos e preços) não usam a data.

Empresa de trade (`ERP_SO_LOJAS_DO_HORUS`): o pedido de loja que ainda não está no Horus fica de fora.
Quando a loja entra depois, os pedidos dela anteriores à marca não vão sozinhos, mas a entrega (lida
pela data da entrega ou do fechamento da carga) vai, e o Horus responde "Pedido N não encontrado:
envie o pedido antes da entrega" (chamado #112). Para isso, ligue `ERP_HISTORICO_LOJA_NOVA=true`:
a cada execução de `pedidos` e `entregas`, a loja nova no Horus tem o histórico dela reenviado desde
`ERP_PRIMEIRA_CARGA_DESDE` (a primeira execução com a opção só anota as lojas vistas). No Horus, o
parâmetro `ENTREGA_AGUARDA_PEDIDO` guarda a entrega que chegar antes do pedido (resposta `pending`,
contada no resumo como "aguardando o pedido no Horus") em vez de recusar.

```bash
php artisan horus:sincronizar --completa
```

Confira no admin do Horus (Integrações → a integração → Requisições) e na tela de pedidos de uma loja.

### 7. Agendar

O agendamento fica no próprio projeto (`routes/console.php`). O sistema só precisa chamar
`php artisan schedule:run` **a cada minuto**.

**Windows (Agendador de Tarefas)**, num prompt como administrador, ajustando os caminhos:

```bat
schtasks /Create /TN "Extrator Horus" /SC MINUTE /MO 1 /RU SYSTEM ^
  /TR "\"C:\php\php.exe\" \"C:\horus-extrator\artisan\" schedule:run"
```

**Linux (cron)**, com `crontab -e` do usuário que é dono da pasta:

```cron
* * * * * cd /opt/horus-extrator && php artisan schedule:run >> /dev/null 2>&1
```

Confira o que vai rodar e quando com `php artisan schedule:list`.

| Perfil | Rotina |
|---|---|
| ambos | `--grupo=pedidos` a cada 15 min. Com `ERP_CONSULTAR_LOJAS=true`, também `horus:consultar-lojas` todo minuto (sem ela, nem entra na agenda) |
| `trade` | `--grupo=equipe` todo dia 02:00; `--completa` domingo 03:00 (sai da agenda com `EXTRATOR_EQUIPE_COMPLETA_SEMANAL=false`). Com `EXTRATOR_TRADE_CATALOGO=true`, também `--grupo=catalogo` todo dia 01:00 (`--completa` domingo 05:00, sai da agenda com `EXTRATOR_CATALOGO_COMPLETA_SEMANAL=false`). Com `EXTRATOR_TRADE_MIX=true`, também `--grupo=mix` todo dia 04:00 (sem carga completa) |
| `forca_de_vendas` | `--grupo=cadastros` todo dia 02:00 (`--completa` domingo 03:00); `--grupo=comercial` a cada 30 min; `horus:enviar-pedidos` e `horus:enviar-clientes` a cada 5 min (não fazem nada com `ERP_GRAVAR_PEDIDOS=false` / `ERP_GRAVAR_CLIENTES=false`) |

### 8. Painel (opcional)

Uma página para acompanhar sem abrir o log. Ela mostra:
- cada tarefa da agenda, com a última execução (hora, duração, OK ou falhou) e a próxima;
- as tarefas **travadas** e as **atrasadas**, com o botão **Destravar**;
- as últimas execuções, com o resumo de cada uma;
- a última extração por rota;
- a quantidade de itens recusados nos últimos 7 dias.

**Travada** quer dizer que um processo morreu no meio (servidor reiniciado, processo derrubado). A trava
do agendador ficou presa e ele pula a tarefa sem avisar até ela expirar, o que pode levar até 6 horas.
"Destravar" solta a trava, e a tarefa volta no próximo horário dela.

**Atrasada** quer dizer que a tarefa não rodou no horário. Quase sempre é o `schedule:run` do passo 7
que parou.

1. Defina quem entra. Sem nenhum dos dois, o painel não existe (a página responde 404).
   - **Usuários com e-mail** (recomendado; precisa do banco SQLite do extrator, ver "Servidor MCP"):
     ```bash
     php artisan painel:usuario ana@cliente.com.br --admin   # pede a senha (mínimo 10 caracteres)
     ```
     `--admin` abre a seção MCP. Outras opções: `--senha` (trocar a senha), `--sem-admin`, `--remover`.
   - **Senha de emergência**: `PAINEL_SENHA=uma-senha-forte` no `.env`. Entra deixando o e-mail vazio,
     vale como administrador e aparece na auditoria como `PAINEL_SENHA`.

   Login: 5 tentativas por minuto por e-mail e IP.
2. Suba o servidor da página, que fica separado do agendador:
   ```bash
   php artisan serve --host=127.0.0.1 --port=8099 --no-reload
   ```
   Para subir junto com o Windows, num prompt como administrador:
   ```bat
   schtasks /Create /TN "Extrator Horus - painel" /SC ONSTART /RU SYSTEM ^
     /TR "\"C:\php\php.exe\" \"C:\horus-extrator\artisan\" serve --host=127.0.0.1 --port=8099 --no-reload"
   ```
3. Abra `http://127.0.0.1:8099` no próprio servidor e entre.

Com `MCP_HABILITADO=true`, os administradores veem também as abas do MCP:

| Aba | O que tem |
|---|---|
| MCP | Tokens valendo, chamadas e erros em 7 dias, quem mais usa, tools mais usadas, últimas falhas |
| Tokens | Criar (o valor aparece uma vez, com a configuração do Claude pronta), editar grupos e tools, validade, gerar novo valor, revogar, reativar, importar os do `.env` |
| Tools | Por grupo, com argumentos e uso em 30 dias; ligar e desligar para todos |
| Uso | Cada chamada, com filtro por pessoa, tool, período e erro. Grava os argumentos, nunca a resposta |
| Auditoria | Quem criou, alterou, revogou e desligou o quê |

Com `127.0.0.1`, só o próprio servidor abre a página. Para abrir de outro computador da rede, troque por
`--host=0.0.0.0` e libere a porta 8099 no firewall **só para a rede interna**. A página é HTTP simples:
não exponha essa porta para a internet.

O histórico fica em `storage/app/extrator/execucoes.json` (as últimas 300 execuções;
`PAINEL_MANTER_EXECUCOES` muda o número). Ele começa a ser gravado com ou sem o painel ligado.

## Servidor MCP (opcional)

O Claude dos gestores consulta o Winthor pelo extrator, só com SELECT (plano completo no docs/133 do
Horus). Desligado por padrão: sem `MCP_HABILITADO=true`, `/mcp` responde 404.

1. Habilite `pdo_sqlite` e `sqlite3` no `php.ini`. No `.env`: `DB_CONNECTION=sqlite` (o arquivo padrão é
   `database/database.sqlite`). O Oracle do cliente nunca recebe escrita: tokens, uso e auditoria ficam
   nesse SQLite.
2. `php artisan migrate --force`
3. `MCP_HABILITADO=true` no `.env`.
4. Crie o administrador: `php artisan painel:usuario voce@cliente.com.br --admin`.
5. No painel, aba Tokens: um token por pessoa, com os grupos que ela pode consultar.

Para a internet, publique só o caminho `/mcp` (Cloudflare Tunnel, docs/133 D9). O painel fica na rede
interna.

## Quando dá erro

Log em `storage/logs/laravel.log`. Itens recusados pelo Horus em
`storage/app/extrator/recusados-AAAA-MM-DD.jsonl`. O comando termina com erro quando alguma rota falha,
para o monitor avisar; uma rota que falha não impede as outras.

| Sinal | Causa provável | O que fazer |
|---|---|---|
| "HORUS_URL tem que terminar em /api/integracao/v1" | `HORUS_URL` só com o host | Completar com `/api/integracao/v1` no `.env` |
| "ERP_PRIMEIRA_CARGA_DESDE inválida" | Data fora do formato | `AAAA-MM-DD` (ex.: `2026-11-01`) |
| `Horus 401` | Token errado, revogado ou pausado | Conferir no admin (Integrações) e gerar outro |
| `Horus 403` | Falta escopo no token | No `trade`, quase sempre `lojas:ler` (passo 3); no `horus:consultar-lojas`, `consultas_loja:escrever` |
| `Horus 422` em toda a rota | Campo obrigatório faltando na consulta | Ler a mensagem; ajustar o `.sql` da rota |
| `ORA-12541` / `ORA-12514` | Oracle inacessível ou serviço errado | Host, porta e `ERP_DB_SERVICE_NAME` |
| `ORA-01017` | Usuário ou senha do Oracle | `ERP_DB_USERNAME` / `ERP_DB_PASSWORD` |
| `ORA-00904` / `ORA-00942` | Coluna ou tabela não existe nessa base | `horus:estrutura` e ajustar o `.sql` |
| `Call to undefined function oci_connect` | Extensão `oci8` não carregada | `php.ini` e Instant Client no `PATH` |
| "sumiram do ERP e NÃO foram inativados" | Trava de inativação (ver abaixo) | Conferir a consulta; depois `--inativar-sumidos` |

Erro do Oracle aparece só com o código `ORA-` no console e no log, porque a mensagem do driver traz a
string de conexão com usuário e senha.

## Comandos

```bash
php artisan horus:sincronizar                     # as rotas do perfil (no trade, nunca o cadastro de lojas)
php artisan horus:sincronizar lojas produtos      # só essas (sempre na ordem da carga)
php artisan horus:sincronizar --grupo=comercial   # um grupo
php artisan horus:sincronizar --completa          # ignora a última extração
php artisan horus:sincronizar --simular           # valida no Horus sem gravar
php artisan horus:conferir-lojas                  # lojas do Horus × clientes do ERP (só leitura, gera CSV)
php artisan horus:estrutura [TABELAS...]          # levanta a estrutura do ERP (só leitura)
php artisan horus:estrutura --procurar=ROTA       # tabelas com ROTA no nome
php artisan horus:enviar-pedidos [--simular]      # pedido de venda do Horus para o Winthor
php artisan horus:enviar-clientes [--simular]     # cliente novo pedido pelo vendedor para o Winthor
php artisan horus:consultar-lojas [--simular]     # responde o "Completar pelo ERP" do admin (só leitura no ERP)
```

## Como se comporta

- **Lotes** no limite de cada rota, com `Idempotency-Key` por lote: repetir não grava duas vezes.
- **429**: espera o `Retry-After`. **5xx/sem conexão**: tenta de novo em 5 s, 30 s e 2 min, com a mesma
  chave. **409** (o Horus ainda grava a tentativa anterior do mesmo lote, depois de um timeout aqui):
  espera e repete com a mesma chave. **401/403/422**: para a rota na hora (não adianta repetir) e
  mostra o motivo do Horus.
- **Uma execução por rota**: se outra execução já está mandando a rota (a carga feita à mão e o
  agendador, por exemplo), esta pula a rota com aviso e segue para as outras. A trava é um arquivo
  `trava-<rota>.lock` na pasta de estado, solto pelo sistema quando o processo termina (mesmo
  derrubado no meio).
- **Memória**: o `horus:sincronizar` sobe o limite do PHP para `EXTRATOR_MEMORIA` (padrão `512M`), sem
  depender do `php.ini` do servidor ou do contêiner. Só sobe: limite maior no `php.ini` fica. As rotas
  grandes (títulos, rotas de visita, crédito) são lidas item a item, e os recusados de cada lote vão
  para o log na hora (na memória fica só a contagem e uma amostra para a tela).
- **Só o que mudou**, de dois jeitos:
  - **Incremental** (pedidos, entregas, títulos, preços): a consulta lê só o que mudou desde a
    marca. A marca só avança depois que o Horus aceitou, e é a hora do início da leitura.
  - **Comparada** (os cadastros e a equipe, com `chave` no config): a consulta lê tudo, e o extrator
    compara cada item com a última execução (`storage/app/extrator/retrato-<rota>.json`). Só vai o
    que é novo ou mudou. Item recusado vai de novo na próxima.
- **O que sumiu do ERP vai como inativo** nas rotas com `sumido_inativa` (lojas, produtos,
  vendedores, rotas, embalagens...): apagado no Winthor, ou saiu do filtro da consulta.
  - **Trava:** se sumir mais de 20% do que veio da última vez (e mais de 10 itens), nada é
    inativado, o resto da rota vai normalmente, e o comando termina com erro para o monitor avisar.
    Conferida a consulta, `php artisan horus:sincronizar <rota> --inativar-sumidos` confirma.
  - Crédito e estoque por filial não têm `ativo` no Horus: o sumido só sai do retrato.
- **Carga completa** (`--completa`, domingo às 3h) manda tudo, mudado ou não. Desfaz no Horus o que
  alguém editou à mão num cadastro que vem do ERP.
- **Retrato apagado** (pasta de estado limpa): a próxima execução manda tudo de novo, sem inativar
  nada, e volta a comparar.
- **Itens recusados** não derrubam o lote: vão para `storage/app/extrator/recusados-AAAA-MM-DD.jsonl`
  para alguém corrigir no ERP.
- **Ramos de atividade** (`ramos-atividade`, o `RAMO` da `PCATIVI` dos ramos que algum cliente usa):
  vão antes das lojas, porque a loja aponta o ramo pelo nome e a API recusa ramo não cadastrado.
- **Rede de clientes** (`PCREDECLIENTE`): `redes` manda as redes com o código (`CODREDE`), que é a
  chave na API, sempre antes das lojas; as lojas apontam a rede pelo código (`codigo_externo_rede`).
  Rede que já estava no Horus só pelo nome ganha o código na primeira carga. Precisa da API com o
  código da rede (docs/132 do Horus). No `trade`, `lojas-rede` manda `PUT /lojas` só com o
  código da loja e o da rede, das lojas que já estão no Horus: o resto do cadastro não muda. Cliente que sai da
  rede no Winthor continua com a rede antiga no Horus; tire pelo admin.
- **Catálogo de produtos no `trade`** (`EXTRATOR_TRADE_CATALOGO`, Praxis #565): desligado (padrão),
  o trade não manda produto nenhum, como antes. Ligado, o grupo `catalogo` entra na carga do perfil
  e na agenda: departamentos, seções e marcas antes (o `PUT /produtos` casa esses três pelo nome já
  cadastrado e recusa o que não conhece), depois produtos e embalagens. É a mesma carga do
  `forca_de_vendas`: cria, atualiza e inativa o que sumiu do Winthor ou saiu do filtro
  (`ERP_PRODUTOS_SO_FORCA_VENDAS`, `ERP_PRODUTOS_SO_REVENDA`). **Na Via Certa, ligar junto
  `ERP_PRODUTOS_SO_REVENDA=true`** (só produto de revenda; decisão de 10/12/2026). A inativação só atinge o que o
  extrator já mandou antes (o retrato), nunca o produto cadastrado à mão no Horus, e passa pela
  mesma trava de sumiço grande. O produto leva o preço de tabela da `ERP_REGIAO`. Primeira carga:
  `php artisan horus:sincronizar --grupo=catalogo --simular` e confira antes de ligar.
  **Classificação feita à mão no Horus** (Via Certa: o departamento do Winthor é a indústria):
  `EXTRATOR_TRADE_CATALOGO_SO_NOVOS=true` (chamado #59) troca o grupo por `produtos-novos` e
  `embalagens-novas`. Vai só o produto ativo que ainda não está no Horus (lido em `GET /produtos`,
  escopo `produtos:ler`), sem departamento, seção e marca (classifique no admin), e as embalagens
  dele. Produto que já existe nunca é atualizado nem inativado. A carga
  completa de domingo 05:00 reenvia todos os produtos e desfaz a correção feita à mão no admin (nome,
  marca); se a empresa corrige produto no admin, `EXTRATOR_CATALOGO_COMPLETA_SEMANAL=false` tira só
  essa execução (a diária das 01:00 continua e manda o que mudou no Winthor).
- **Mix comprado no `trade`** (`EXTRATOR_TRADE_MIX`, Praxis #566): desligado (padrão), o trade não
  mexe no mix, como antes. Ligado, o grupo `mix` lê na `PCPEDC`/`PCPEDI` os pares loja × produto
  faturados (`POSICAO = 'F'`, sem bonificação, sem troca (`CONDVENDA` 5 e 11) e sem item cortado por inteiro) nos últimos
  `ERP_MIX_MESES` meses (padrão 6, mínimo 1) e manda `PUT /mix` **sem `replace`**: a API só cria o
  vínculo que falta e nunca apaga o mix curado no admin. Vai só das lojas que já estão no Horus e só
  o par novo (comparado com a última execução). O produto que a loja deixou de comprar **continua no
  mix**: o extrator nunca tira nada. O produto precisa já estar no Horus (cadastrado à mão ou pelo
  `EXTRATOR_TRADE_CATALOGO`); o par com produto desconhecido é recusado, vai para o log de recusados
  e é tentado de novo na próxima execução (todo dia, com um registro por par no log). Quando o Horus
  tem só parte dos produtos, ligue `ERP_MIX_SO_PRODUTOS_DO_HORUS=true`: o extrator lê `GET /produtos`
  (escopo `produtos:ler`) e deixa de fora, sem mandar nem registrar como recusado, o par de produto que
  não está no Horus; ele vai como novo quando o produto for cadastrado. Não há carga completa na agenda de propósito: ela mandaria
  todos os pares de novo e devolveria ao mix o produto que alguém tirou à mão. Um par tirado à mão só
  volta se a loja parar de comprar e voltar a comprar depois. O token precisa do escopo
  `mix:escrever`. Primeira carga: `php artisan horus:sincronizar --grupo=mix --simular`.
- **Carga completa semanal da equipe no `trade`** (`EXTRATOR_EQUIPE_COMPLETA_SEMANAL`, Praxis #567):
  ligada (padrão), domingo 03:00 o grupo `equipe` roda com `--completa` e reenvia supervisores,
  vendedores, carteira e rede de todas as lojas do Horus, mesmo sem mudança no Winthor. Com `false`,
  essa execução extra sai da agenda e só ela: a diária das 02:00 (só o que mudou) continua rodando
  todo dia, domingo inclusive, então a sincronização incremental não perde nada. Não trocamos a
  completa por uma segunda execução incremental às 03:00 porque ela repetiria a das 02:00 sem nada
  novo para mandar. O que se perde com `false` é a "faxina" semanal: edição feita à mão no admin
  (carteira ou rede de uma loja) só é desfeita quando a loja muda no Winthor. Para forçar uma carga
  completa de vez em quando: `php artisan horus:sincronizar --grupo=equipe --completa` (pergunte
  antes, porque desfaz edições feitas à mão).
- **Perfil `trade`:** cada loja vai inteira num lote, porque a API substitui a carteira de cada loja
  que recebe. Se a loja perde todos os RCAs no ERP, o Horus não é esvaziado: o vínculo antigo continua
  até a loja ganhar outro RCA.

## Chave dos títulos (`ERP_TITULOS_CHAVE_TRANSACAO`)

O código do título no Horus (`codigo_externo`) era `DUPLIC-PREST`. O número da duplicata é por filial
e repete, e a API recusa o "repetido no lote" (chamado #35). Com `ERP_TITULOS_CHAVE_TRANSACAO=true` o
código passa a ser `NUMTRANSVENDA-PREST`, a chave da `PCPREST`. O padrão continua o de antes.

A API grava o título pelo código (upsert) e nada dá baixa num código que parou de vir. Por isso, numa
empresa que **já recebeu títulos**, ligar a chave sem limpar antes deixa cada título aberto duas vezes
na ficha do cliente, e o registro antigo fica aberto para sempre, mesmo depois de pago. Siga estes
passos, nesta ordem, na hora da troca:

1. Pare o agendador do extrator (Agendador de Tarefas / cron) e confira que nenhum
   `horus:sincronizar` está rodando (o painel mostra).
2. No banco do Horus, apague os títulos da empresa (nada referencia a tabela `titulos`; o `id` da
   empresa está no admin):

   ```sql
   -- conferir antes: SELECT COUNT(*) FROM titulos WHERE empresa_id = <id da empresa>;
   DELETE FROM titulos WHERE empresa_id = <id da empresa>;
   ```

3. Ligue a chave no `.env` do extrator: `ERP_TITULOS_CHAVE_TRANSACAO=true` (e
   `php artisan config:clear`, se a configuração estiver em cache).
4. Confira e mande os títulos:

   ```bash
   php artisan horus:sincronizar titulos --simular
   php artisan horus:sincronizar titulos
   ```

   Todos os abertos vão a cada execução, então a carga normal já repõe a ficha do cliente. Os pagos
   antigos (que não aparecem no app) só voltam com `--completa`, que lê a `PCPREST` inteira.
5. Religue o agendador.

## Pedido de venda do Horus para o Winthor

Só no perfil `forca_de_vendas`, e **desligado por padrão**.

```bash
php artisan horus:enviar-pedidos --simular        # monta as linhas e mostra a primeira; não grava nada
php artisan horus:enviar-pedidos                  # grava (só com ERP_GRAVAR_PEDIDOS=true)
```

O caminho de volta (docs/124 §2.9 do Horus): os pedidos aprovados no Horus (`AGUARDANDO`) vão para a
fila de força de vendas do Winthor (`PCPEDCFV`/`PCPEDIFV`, `IMPORTADO = 1`), e a importação do
Winthor (rotina 2596) transforma em pedido. Onde ela não roda sozinha, o extrator processa a fila
(ver "Processar a fila" abaixo). Gravou = `RECEBIDO` no Horus; faltou dado (CNPJ da loja, código do vendedor...) = `ERRO`
com a mensagem. Depois o comando confere a fila: liberado vira `IMPORTADO` com o número do pedido
no Winthor, rejeitado vira `ERRO` com o motivo (`OBSERVACAO_PC`), excluído vira `CANCELADO_NO_ERP`, e
a posição da `PCPEDC` vai ao Horus quando muda.

- "Liberado" depende da base: o pedido conta como importado quando o `IMPORTADO` está em
  `ERP_FILA_IMPORTADO_OK` **e** o `NUMPED` está preenchido. Padrão `4` (Via Certa). Na Boa Mesa o
  Winthor deixa `2` com `NUMPED` e nunca grava `4`: use `ERP_FILA_IMPORTADO_OK=2,4`. Sem isso o
  pedido entra no Winthor e fica parado em `RECEBIDO` no Horus (chamado #40).
- O número do pedido no Winthor (`NUMPEDRCA`) é o `numero` do pedido no Horus, igual no reenvio:
  pedido que já está na fila não é gravado de novo. O rejeitado é trocado pelo corrigido.
- Precisa de um usuário Oracle com `INSERT` na `PCPEDCFV`/`PCPEDIFV` (`ERP_CONEXAO_PEDIDOS` se for
  outra conexão). **Homologar antes de ligar; nunca testar gravação numa base de produção.**
- **Excluído no Winthor**: na Boa Mesa, cancelar o pedido apaga a linha da `PCPEDC` e a fila
  continua `IMPORTADO = 2`. Pedido `IMPORTADO` cujo número não está na `PCPEDC` em duas leituras
  seguidas (estado em `retrato-pedidos-venda-sumidos-do-erp.json`) vai ao Horus como
  `CANCELADO_NO_ERP`.
- **Observações**: a observação do pedido vai para `OBS1`/`OBS2` (50 caracteres cada) e a de entrega
  para `OBSENTREGA1..3` (75 cada); o que passar disso fica de fora.
- **Críticas e faltas/cortes** (docs/141 do Horus, `ERP_PEDIDOS_ACOMPANHAMENTO=true`, padrão
  desligado): terceira etapa do mesmo comando. Para os pedidos `IMPORTADO` dos últimos
  `ERP_PEDIDOS_ACOMPANHAR_DIAS` dias, lê `PCPEDI` (atendido, corte, falta), `PCPEDC` (bloqueio,
  cancelamento, NF) e o `OBSERVACAO_PC` da fila, e manda em `PUT /pedidos-venda/acompanhamento`
  (o Horus devolve `unchanged` no reenvio). As consultas ficam em
  `resources/sql/winthor/pedidos-venda/`, com o que falta conferir marcado "A VALIDAR NO WINTHOR".
  O motivo do corte pela tabela de cortes (`motivos-corte.sql`) só roda com
  `ERP_PEDIDOS_MOTIVOS_CORTE=true`; se a tabela não existir, registra o código `ORA-` e segue.
  Ligar só depois da API do Horus com a rota nova, e conferir antes com `--simular`.
  Pedido faturado/cancelado sai da leitura só depois de uma leitura aceita pelo Horus passadas
  24 h da posição final (marca em `retrato-pedidos-venda-acompanhamento-concluidos.json` na pasta
  de estado); ao ligar, os já faturados dos últimos N dias são lidos uma vez. Erro de consulta num
  pedido não para os outros e vai para o log só com o código `ORA-`.


### Processar a fila (tarefa #529)

Na Boa Mesa ninguém importa a fila sozinho para os nossos pedidos: o job da Máxima
(`MAXSOLUCOES.PROCESSA_INTEGRADORA_PC_V2`) só pega as linhas com `DADOSPED` (pedidos do MaxPedido) e a
rotina 2596 não roda em modo automático. Sem processar, o pedido fica `RECEBIDO` até alguém abrir a 2596.

```bash
php artisan horus:processar-pedidos --simular      # lista os parados que seriam processados
php artisan horus:processar-pedidos                # processa (respeita carência e tentativas)
php artisan horus:processar-pedidos --pedido=2 --forcar   # um pedido, agora
php artisan horus:processar-pedidos --parados=15   # monitoramento: sai com erro se houver parado há 15+ min
```

- `ERP_PEDIDOS_PROCESSAR`: `desligado` (padrão), `automatico` (etapa entre enviar e acompanhar no
  `horus:enviar-pedidos`, a cada 5 min) ou `manual` (só o comando e o painel).
- Só processa pedido `RECEBIDO` no Horus cuja linha está com `IMPORTADO = 1`, `ORIGEMPED = 'F'` e sem
  `DADOSPED`, na fila há mais de `ERP_PEDIDOS_PROCESSAR_CARENCIA_MIN` minutos (relógio do Oracle).
  Até `ERP_PEDIDOS_PROCESSAR_LOTE` por execução, um por chamada.
- A chamada: `BEGIN <procedure>(1, TRUNC(SYSDATE), TRUNC(SYSDATE), <filial>, NULL, <RCA>, <NUMPEDRCA>); END;`
  (tipo de leitura 1 = `IMPORTADO = 1` dos últimos 365 dias por `DTINCLUSAO`). A procedure faz COMMIT
  e, para o RCA, também importa as filas de clientes, pronta entrega e indenizações.
- O resultado volta ao Horus na mesma execução: `IMPORTADO` com o número, ou `ERRO` com a crítica
  (`IMPORTADO = 3`). Sem resultado (continua `1`, ou a procedure deu erro), a tentativa fica em
  `retrato-pedidos-venda-processar-tentativas.json`; depois de `ERP_PEDIDOS_PROCESSAR_TENTATIVAS` o
  automático para de tentar (o pedido continua `RECEBIDO`; o painel e `--forcar` ainda processam).
- Painel: aba **Pedidos** (só com o processamento ligado) lista os parados, com idade e tentativas, e
  tem "Processar agora" por pedido e "Processar todos" (só administrador; fica na auditoria).
- Uma execução por vez (trava na pasta de estado): o agendador espera se o painel estiver processando.

## Cliente novo do Horus para o Winthor

Só no perfil `forca_de_vendas`, e **desligado por padrão** (docs/143 do Horus).

```bash
php artisan horus:estrutura PCCLIENTFV            # colunas, tipos e obrigatórias da fila na base
php artisan horus:enviar-clientes --simular       # monta os valores e mostra o primeiro; não grava nada
php artisan horus:enviar-clientes                 # grava (só com ERP_GRAVAR_CLIENTES=true)
```

O vendedor pede o cadastro no app, o gestor aprova, e o comando grava os clientes `APROVADO` na fila
de clientes da força de vendas do Winthor (`PCCLIENTFV`). Gravou = `RECEBIDO` no Horus; faltou dado
ou o Winthor recusou o dado (ORA-01400, ORA-12899...) = `ERRO` com a mensagem, só daquele cliente.
Depois confere: com o `CODCLI` na fila (ou o cliente já criado na `PCCLIENT` com o mesmo CNPJ a
partir do dia do envio) = `INTEGRADO`, e o Horus cria a loja com esse código; rejeitado = `ERRO`.
Por fim tira da fila a linha dos cadastros que o gestor recusou depois do erro no ERP
(`remover_da_fila=1`) e responde `REMOVIDO`; se a linha já virou cliente, não apaga e avisa o `CODCLI`.

- **A estrutura da `PCCLIENTFV` não está confirmada.** As colunas não estão no código: ficam em
  `resources/sql/winthor/cliente-fv/` (`inserir.sql`, `situacao.sql`, `cliente-criado.sql`,
  `excluir.sql`), marcadas "A VALIDAR NO WINTHOR". Ajuste lá (ou aponte `ERP_SQL_CLIENTES` para outra
  pasta) depois do `horus:estrutura`. O cabeçalho de `inserir.sql` lista todos os valores disponíveis.
- O que o Horus não tem vem do `.env`: `ERP_CLIENTE_PRACA_PADRAO`, `ERP_CLIENTE_ATIVIDADE_PADRAO` e
  `ERP_CLIENTE_RCA_PADRAO` (para quem pediu sem estar ligado a um vendedor e sem o gestor informar o
  vendedor ao aprovar). A região sugerida no Horus não vai: no Winthor ela sai da praça do `.env`.
- A chave na fila é o CNPJ **mais** a referência `Horus <uuid>` no começo da `OBS` (o CNPJ pode
  repetir, chamado #36, e a fila pode ter linhas antigas do mesmo CNPJ): o pedido que já está lá não é
  gravado de novo; o rejeitado é trocado pelo corrigido; linha de outro cadastro nunca é usada nem
  apagada. Precisa de `INSERT`/`DELETE` na `PCCLIENTFV` (`ERP_CONEXAO_CLIENTES`; sem ela, a conexão
  dos pedidos). **Validar numa base de homologação antes de ligar.**

## Completar a loja pelo ERP (`ERP_CONSULTAR_LOJAS`)

Os dois perfis, **desligado por padrão** (docs/165 do Horus, Praxis #564). No admin do Horus, quem
edita a loja clica em **"Completar pelo ERP"** e digita o código do cliente. O Horus põe a consulta
numa fila; o extrator (que só faz chamadas de saída) lê a fila a cada minuto, faz **um `SELECT` por
código** no Winthor (`resources/sql/winthor/consulta-loja.sql`, bind `:codcli`) e devolve os dados.
O admin mostra Horus × ERP campo a campo e a pessoa escolhe o que aplicar.

```bash
php artisan horus:consultar-lojas --simular   # lê a fila sem reservar, consulta o Winthor, mostra só os
                                              # nomes dos campos e valida a resposta no Horus (dry_run)
php artisan horus:consultar-lojas             # responde (só com ERP_CONSULTAR_LOJAS=true)
```

| Variável | Padrão | O quê |
|---|---|---|
| `ERP_CONSULTAR_LOJAS` | `false` | Liga a tarefa (todo minuto). Desligada, não entra na agenda. **O token precisa do escopo `consultas_loja:escrever`** (passo 3) |
| `ERP_CONSULTAR_LOJAS_LIMITE` | `20` | Consultas por rodada (1 a 50) |
| `ERP_CONSULTAR_LOJAS_TENTATIVAS` | `1` | Oracle fora: em quantas rodadas tentar antes de responder erro. `1` = erro na hora. Com mais, o extrator não responde, a reserva do Horus vence (~2 min) e a consulta volta à fila; na última tentativa vai o erro com o código `ORA-`. O Horus devolve à fila no máximo 3 vezes: acima disso quem marca o erro é ele |
| `ERP_CONEXAO_CONSULTA` | `ERP_CONEXAO` | Conexão do Oracle (só leitura; nenhuma permissão nova no usuário do Winthor) |

- **O extrator nunca grava na loja** (não chama `PUT /lojas` aqui): quem aplica é a pessoa, no admin.
  Coordenadas nunca vão (a localização da loja é de campo); coluna a mais no `.sql` fica fora.
- Código com letra volta como erro sem ir ao banco ("No Winthor o código do cliente só tem números.");
  erro do Oracle volta só com o código `ORA-`.
- Log e painel só com contagens: "consultas de loja: 3 (2 encontradas, 1 não encontrada, 0 com erro)".
  Nem o código do cliente, nem nome, CNPJ ou endereço. Fila vazia não escreve nada e some do
  histórico do painel. Nada fica em `storage/app/extrator`.
- O comando sai com erro (o painel e o monitor avisam) em `401`/`403` do Horus (token ou escopo),
  Oracle fora do ar em todas as consultas da rodada ou Horus fora depois das tentativas.
- Rodada repetida (o Horus caiu no meio) vai com a mesma `Idempotency-Key` e não grava duas vezes;
  resposta para consulta expirada ou já respondida é descartada.

## Desenvolvimento

```bash
php artisan test
```

Os testes não precisam de Oracle nem do Horus: a fonte do ERP e a API são falsas nos testes, e o
envio de pedidos grava num SQLite em memória com as tabelas da fila do Winthor (precisa da extensão
`pdo_sqlite`). Para outro ERP, implemente `App\Erp\FonteErp` e troque o vínculo em
`AppServiceProvider`.

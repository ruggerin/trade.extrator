# Extrator Horus

Programa que roda no servidor do cliente, lê o ERP (Winthor, no primeiro cliente) e manda os dados para
a **API de integração do Horus** (`/api/integracao/v1`). O contrato da API está no guia do extrator
(`docs/119-GUIA-DO-EXTRATOR-ERP.md` no repositório do Horus) e, sempre atualizado, em
`GET /docs/integracao` no servidor do Horus.

Só linha de comando e agendamento: não tem tela nem banco próprio. O estado (até onde já mandou) e o
log dos itens recusados ficam em arquivos JSON em `storage/app/extrator`.

## O que manda

| Grupo | Rotas (nesta ordem) | Quando |
|---|---|---|
| `cadastros` | filiais, regioes, tipos-venda, planos-pagamento, cobrancas, departamentos, secoes, marcas, supervisores, vendedores, lojas (com a carteira e o plano/cobrança padrão), produtos (com preço), embalagens | todo dia 02:00; domingo 03:00 carga completa |
| `comercial` | precos (só o que mudou), produtos-filiais (estoque, múltiplo e venda bloqueada por filial), creditos (com bloqueio do cliente), titulos (abertos e pagos desde a última vez) | a cada 30 min |
| `pedidos` | pedidos (faturados), entregas | a cada 15 min, só o que mudou |
| `equipe` | supervisores, vendedores, carteira (loja × RCA) | **só no perfil `trade`**: todo dia 02:00; domingo 03:00 carga completa |

**Perfil `trade`** (`EXTRATOR_PERFIL=trade`, docs/125 e docs/129): a empresa de trade cadastra as lojas
no Horus. O extrator manda só `pedidos` e `equipe`, sempre só das lojas que já estão no Horus (lidas
em `GET /lojas`, casadas por `codigo_externo` = `CODCLI`). Ele nunca manda `lojas`, e a carteira só
liga a loja aos RCAs (`CODUSUR1`/`CODUSUR2`). Cada loja vai inteira num lote, porque a API substitui
a carteira de cada loja que recebe. Se a loja perde todos os RCAs no ERP, o Horus não é esvaziado:
o vínculo antigo continua até a loja ganhar outro RCA.

Ainda **não** faz: importar no Winthor o pedido de venda tirado no app (fila `GET /pedidos-venda` e
`PUT /pedidos-venda/retorno`). Depende de confirmar como o Winthor do cliente importa pedido de força
de vendas.

## Instalação no servidor do cliente

1. PHP 8.2+ com a extensão `oci8` e o **Oracle Instant Client** (o mesmo esquema do Quasar Extrator).
2. `composer install --no-dev` e `cp .env.example .env` e `php artisan key:generate`.
3. Preencher no `.env`:
   - `HORUS_URL` e `HORUS_TOKEN` (token criado por um ADMIN no Horus, tela **Integrações**, perfil
     **ERP**; aparece uma vez; nunca vai para o código);
   - `ERP_DB_*` com um usuário **só de leitura** do Oracle;
   - `ERP_REGIAO` (região do `preco_tabela` de reserva do produto; o preço de verdade vai por `precos`,
     todas as regiões) e `ERP_FILIAL` (só se alguma consulta filtrar por `:filial`);
   - `APP_TIMEZONE` (fuso do ERP; padrão `America/Manaus`).
4. **Conferir as consultas** em `resources/sql/winthor/` (uma por rota). As colunas são sugestões do
   guia: ajuste para a base do cliente. O nome de cada coluna (`AS ...`) é o campo da API do Horus.
5. **Empresa de trade:** antes de tudo, `php artisan horus:conferir-lojas` (só leitura). Ele mostra
   quantas lojas do Horus casam com um cliente do ERP e grava um CSV com as que não casam: sem
   código, código que não existe, cliente excluído, código repetido, sem RCA. Quando dá, sugere o
   código certo pelo CNPJ. Mande o CSV ao cliente para acertar os códigos no Horus.
6. Testar sem gravar nada no Horus: `php artisan horus:sincronizar --simular` (no trade:
   `--grupo=equipe --simular` e `--grupo=pedidos --simular`).
7. Primeira carga: `php artisan horus:sincronizar --completa`.
8. Agendar `php artisan schedule:run` a cada minuto (cron no Linux; Agendador de Tarefas no Windows).

## Comandos

```bash
php artisan horus:sincronizar                     # todas as rotas
php artisan horus:sincronizar lojas produtos      # só essas (sempre na ordem da carga)
php artisan horus:sincronizar --grupo=comercial   # um grupo
php artisan horus:sincronizar --completa          # ignora a última extração
php artisan horus:sincronizar --simular           # valida no Horus sem gravar
php artisan horus:conferir-lojas                  # trade: lojas do Horus × clientes do ERP (só leitura, gera CSV)
```

Erro de conexão com o Oracle aparece só com o código `ORA-` no console e no log: a mensagem do
driver traz a string de conexão com usuário e senha.

O comando termina com erro quando alguma rota falha (ERP fora do ar, token revogado, tentativas
esgotadas), para o monitor avisar. Uma rota que falha não impede as outras.

### Pedido de venda do Horus para o Winthor

```bash
php artisan horus:enviar-pedidos --simular        # monta as linhas e mostra a primeira; não grava nada
php artisan horus:enviar-pedidos                  # grava (só com ERP_GRAVAR_PEDIDOS=true)
```

O caminho de volta (docs/124 §2.9 do Horus): os pedidos aprovados no Horus (`AGUARDANDO`) vão para a
fila de força de vendas do Winthor (`PCPEDCFV`/`PCPEDIFV`, `IMPORTADO = 1`), e o Winthor importa
sozinho. Gravou = `RECEBIDO` no Horus; faltou dado (CNPJ da loja, código do vendedor...) = `ERRO`
com a mensagem. Depois o comando confere a fila: liberado vira `IMPORTADO` com o número do pedido
no Winthor, rejeitado vira `ERRO` com o motivo (`OBSERVACAO_PC`), excluído vira `CANCELADO_NO_ERP`, e
a posição da `PCPEDC` vai ao Horus quando muda.

- O número do pedido no Winthor (`NUMPEDRCA`) é o `numero` do pedido no Horus, igual no reenvio:
  pedido que já está na fila não é gravado de novo. O rejeitado é trocado pelo corrigido.
- **Desligado por padrão.** Precisa de um usuário Oracle com `INSERT` na `PCPEDCFV`/`PCPEDIFV`
  (`ERP_CONEXAO_PEDIDOS` se for outra conexão). Homologar antes de ligar; nunca testar gravação
  numa base de produção.
- Agendado a cada 5 minutos (`routes/console.php`); sem `ERP_GRAVAR_PEDIDOS`, não faz nada.

### Levantar a estrutura do ERP (antes de escrever ou conferir consultas)

```bash
php artisan horus:estrutura                       # tabelas e buscas do config (extrator.estudo)
php artisan horus:estrutura PCROTACLI PCMETA      # só essas
php artisan horus:estrutura --procurar=ROTA       # tabelas com ROTA no nome
php artisan horus:estrutura --amostra=0           # sem linhas de exemplo
```

Gera um Markdown na pasta de estado (`storage/app/extrator/estrutura-*.md`) com colunas, tipos,
comentários, índices, linhas estimadas e 3 linhas de exemplo por tabela, com nome, documento,
telefone, e-mail, endereço e observação mascarados. Só leitura; não manda nada para o Horus. O
arquivo é o que a equipe do Horus precisa para escrever as consultas (docs/124 do Horus).
`ERP_ESQUEMA` limita a um dono (ex.: `WINTHOR`) quando a base tem cópias em outros esquemas.

## Como se comporta

- **Lotes** no limite de cada rota, com `Idempotency-Key` por lote: repetir não grava duas vezes.
- **429**: espera o `Retry-After`. **5xx/sem conexão**: tenta de novo em 5 s, 30 s e 2 min, com a mesma
  chave. **401/403/422**: para a rota na hora (não adianta repetir) e mostra o motivo do Horus.
- **Só o que mudou**, de dois jeitos:
  - **Incremental** (pedidos, entregas, títulos, preços): a consulta lê só o que mudou desde a
    marca. A marca só avança depois que o Horus aceitou, e é a hora do início da leitura.
  - **Comparada** (os cadastros, com `chave` no config): a consulta lê tudo, e o extrator compara
    cada item com a última execução (`storage/app/extrator/retrato-<rota>.json`). Só vai o que é
    novo ou mudou. Item recusado vai de novo na próxima.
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
- **Itens recusados** (ex.: loja sem coordenada) não derrubam o lote: vão para
  `storage/app/extrator/recusados-AAAA-MM-DD.jsonl` para alguém corrigir no ERP.

## Desenvolvimento

```bash
php artisan test
```

Os testes não precisam de Oracle nem do Horus: a fonte do ERP e a API são falsas nos testes, e o
envio de pedidos grava num SQLite em memória com as tabelas da fila do Winthor (precisa da extensão
`pdo_sqlite`). Para
outro ERP, implemente `App\Erp\FonteErp` e troque o vínculo em `AppServiceProvider`.

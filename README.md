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
| `cadastros` | planos-pagamento, cobrancas, departamentos, secoes, marcas, supervisores, vendedores, lojas (com a carteira e o plano/cobrança padrão), produtos (com preço), embalagens | todo dia 02:00; domingo 03:00 carga completa |
| `comercial` | estoques, creditos | a cada 30 min |
| `pedidos` | pedidos (faturados), entregas | a cada 15 min, só o que mudou |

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
   - `ERP_FILIAL` (estoque) e `ERP_REGIAO` (tabela de preço);
   - `APP_TIMEZONE` (fuso do ERP; padrão `America/Manaus`).
4. **Conferir as consultas** em `resources/sql/winthor/` (uma por rota). As colunas são sugestões do
   guia: ajuste para a base do cliente. O nome de cada coluna (`AS ...`) é o campo da API do Horus.
5. Testar sem gravar nada no Horus: `php artisan horus:sincronizar --simular`.
6. Primeira carga: `php artisan horus:sincronizar --completa`.
7. Agendar `php artisan schedule:run` a cada minuto (cron no Linux; Agendador de Tarefas no Windows).

## Comandos

```bash
php artisan horus:sincronizar                     # todas as rotas
php artisan horus:sincronizar lojas produtos      # só essas (sempre na ordem da carga)
php artisan horus:sincronizar --grupo=comercial   # um grupo
php artisan horus:sincronizar --completa          # ignora a última extração
php artisan horus:sincronizar --simular           # valida no Horus sem gravar
```

O comando termina com erro quando alguma rota falha (ERP fora do ar, token revogado, tentativas
esgotadas), para o monitor avisar. Uma rota que falha não impede as outras.

## Como se comporta

- **Lotes** no limite de cada rota, com `Idempotency-Key` por lote: repetir não grava duas vezes.
- **429**: espera o `Retry-After`. **5xx/sem conexão**: tenta de novo em 5 s, 30 s e 2 min, com a mesma
  chave. **401/403/422**: para a rota na hora (não adianta repetir) e mostra o motivo do Horus.
- **Só o que mudou** em pedidos e entregas: a marca de cada rota só avança depois que o Horus aceitou,
  e é a hora do início da leitura. As outras rotas vão inteiras; o Horus devolve `unchanged` para o
  que não mudou e não grava nada.
- **Itens recusados** (ex.: loja sem coordenada) não derrubam o lote: vão para
  `storage/app/extrator/recusados-AAAA-MM-DD.jsonl` para alguém corrigir no ERP.

## Desenvolvimento

```bash
php artisan test
```

Os testes não precisam de Oracle nem do Horus: a fonte do ERP e a API são falsas nos testes. Para
outro ERP, implemente `App\Erp\FonteErp` e troque o vínculo em `AppServiceProvider`.

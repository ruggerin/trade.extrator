<?php

namespace App\Erp\Winthor;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Cliente novo pedido pelo vendedor no Horus (docs/143 no repositório do Horus) na fila de clientes
 * da força de vendas do Winthor, a PCCLIENTFV: a rotina de importação do Winthor cria o cliente na
 * PCCLIENT, como faz com o pedido da PCPEDCFV.
 *
 * A estrutura da PCCLIENTFV NÃO está confirmada (não está no docs/124, nem aqui, nem no ImportaFácil).
 * Por isso as colunas não ficam no código: os comandos SQL moram em resources/sql/winthor/cliente-fv
 * (inserir, situacao, cliente-criado, excluir), marcados "A VALIDAR NO WINTHOR", e quem implanta
 * ajusta lá. O código só monta os valores (binds) e entende a resposta normalizada da situação.
 *
 * A chave na fila é o CNPJ (:cgcent) MAIS a referência do Horus (:referencia, "Horus <uuid>", que
 * vai no começo da OBS): o CNPJ pode repetir na empresa (chamado #36) e a fila pode ter linhas antigas
 * do mesmo CNPJ (de outro cadastro, de outro canal, já importadas); só a linha deste pedido conta.
 * Gravar de novo não duplica (salvo depois de rejeitado, quando a linha é trocada pela versão
 * corrigida).
 *
 * Rede (docs/197 no Horus): com ERP_CLIENTE_ENVIAR_REDE ligado, o cliente vai para a fila com a rede
 * escolhida no cadastro, pelo código da rede no ERP (:codrede = `rede_codigo_externo`, o CODREDE da
 * PCREDECLIENTE que o próprio extrator mandou ao Horus). O INSERT é o próprio inserir.sql da pasta (com
 * os ajustes que a base já fez nele) com CODREDE / :codrede no fim das listas; se a pasta tiver um
 * inserir-com-rede.sql, ele é usado no lugar (para a base que precisa de outro formato).
 * Rede criada só no Horus (sem código) ou cadastro sem rede: :codrede vai nulo (cliente sem rede) e,
 * no primeiro caso, o nome da rede vai na OBS para o cadastro do ERP acertar à mão. Desligado (padrão):
 * o mesmo inserir.sql de antes, sem rede.
 */
class ClientesWinthor
{
    public const PENDENTE = 'PENDENTE';

    public const INTEGRADO = 'INTEGRADO';

    public const ERRO = 'ERRO';

    /**
     * Erros do Oracle que são do dado de um cliente (coluna obrigatória vazia, valor grande demais,
     * número inválido, chave estrangeira, data inválida): voltam ao Horus como ERRO só daquele
     * cliente. Qualquer outro erro do banco para a etapa (o cliente fica para a próxima execução).
     */
    private const ERROS_DE_DADO = ['ORA-00001', 'ORA-01400', 'ORA-01438', 'ORA-01722', 'ORA-01830', 'ORA-01858', 'ORA-01861', 'ORA-02291', 'ORA-12899'];

    /** OBS da PCCLIENT costuma ser curta; o texto vai inteiro só até este limite. */
    private const LIMITE_OBS = 4000;

    /**
     * @param  array{rca?: ?string, praca?: ?string, atividade?: ?string}  $padroes  valores do .env para
     *                                                                            o que o Horus não tem
     */
    public function __construct(
        private readonly string $conexao,
        private readonly string $pastaSql,
        private readonly string $filialPadrao,
        private readonly string $fuso,
        private readonly array $padroes = [],
        private readonly bool $enviarRede = false,
    ) {}

    public static function daConfiguracao(): self
    {
        return new self(
            (string) config('extrator.clientes_novos.conexao'),
            (string) config('extrator.clientes_novos.sql'),
            (string) config('extrator.erp.filial'),
            (string) config('app.timezone'),
            [
                'rca' => config('extrator.clientes_novos.rca_padrao'),
                'praca' => config('extrator.clientes_novos.praca_padrao'),
                'atividade' => config('extrator.clientes_novos.atividade_padrao'),
            ],
            (bool) config('extrator.clientes_novos.enviar_rede'),
        );
    }

    /**
     * Valores para os SQL da fila, de um cliente lido em `GET /clientes-pendentes`.
     *
     * @param  array<string, mixed>  $cliente
     * @return array<string, scalar|null>
     *
     * @throws ClienteIncompleto com o que falta, para voltar ao Horus como ERRO
     */
    public function valores(array $cliente): array
    {
        $texto = fn (string $campo) => filled($cliente[$campo] ?? null) ? trim((string) $cliente[$campo]) : null;
        $padrao = fn (string $chave) => filled($this->padroes[$chave] ?? null) ? trim((string) $this->padroes[$chave]) : null;

        $cnpj = preg_replace('/\D/', '', (string) ($cliente['cnpj'] ?? ''));
        $rca = $texto('vendedor_codigo_externo') ?? $padrao('rca');
        $faltando = array_keys(array_filter([
            'CNPJ/CPF' => ! in_array(strlen($cnpj), [11, 14], true),
            'razão social' => $texto('razao_social') === null,
            'endereço' => $texto('endereco') === null,
            'cidade' => $texto('cidade') === null,
            'UF' => $texto('uf') === null,
            'código do vendedor (RCA) de quem pediu' => $rca === null,
        ]));
        if ($faltando) {
            throw new ClienteIncompleto('Falta para gravar no Winthor: '.implode(', ', $faltando).'.');
        }

        $aprovado = filled($cliente['aprovado_em'] ?? null) ? Carbon::parse($cliente['aprovado_em']) : Carbon::now();
        $codrede = $this->enviarRede ? $texto('rede_codigo_externo') : null;
        $redeSoNoHorus = $this->enviarRede && $codrede === null && $texto('rede_descricao') !== null;
        // A referência vai primeiro: o corte do tamanho da OBS nunca a apaga.
        $obs = implode(' | ', array_filter([
            self::referencia($cliente),
            $texto('observacao'),
            filled($cliente['contato_nome'] ?? null) ? 'Contato: '.trim($cliente['contato_nome'].' '.($cliente['contato_telefone'] ?? '')) : null,
            filled($cliente['cnae'] ?? null) ? 'CNAE '.$cliente['cnae'] : null,
            $redeSoNoHorus ? 'Rede: '.$texto('rede_descricao').' (sem código no ERP)' : null,
        ]));

        return [
            ...$this->chave($cliente),
            'tipofj' => $texto('tipo_pessoa') ?? (strlen($cnpj) === 14 ? 'J' : 'F'),
            'cliente' => $texto('razao_social'),
            'fantasia' => $texto('fantasia') ?? $texto('razao_social'),
            'ieent' => $texto('inscricao_estadual'),
            'enderent' => $texto('endereco'),
            'numeroent' => $texto('numero'),
            'complementoent' => $texto('complemento'),
            'bairroent' => $texto('bairro'),
            'municent' => $texto('cidade'),
            'estent' => strtoupper((string) $texto('uf')),
            'cepent' => filled($cliente['cep'] ?? null) ? preg_replace('/\D/', '', (string) $cliente['cep']) : null,
            'codcidade' => $texto('codigo_ibge'),
            'telent' => $texto('telefone'),
            'email' => $texto('email'),
            'emailnfe' => $texto('email_nfe'),
            'pontorefer' => $texto('ponto_referencia'),
            'codusur1' => $rca,
            'codplpag' => $texto('plano_pagamento_codigo_externo'),
            'codcob' => $texto('cobranca_codigo_externo'),
            'codfilialnf' => $texto('filial_codigo_externo') ?? $this->filialPadrao,
            'numregiao' => $texto('regiao_codigo_externo'),
            'codpraca' => $padrao('praca'),
            'codatv1' => $padrao('atividade'),
            'latitude' => isset($cliente['latitude']) ? (string) $cliente['latitude'] : null,
            'longitude' => isset($cliente['longitude']) ? (string) $cliente['longitude'] : null,
            'codrede' => $codrede,
            'obs' => mb_substr($obs, 0, self::LIMITE_OBS),
            'dtinclusao' => $aprovado->setTimezone($this->fuso)->format('Y-m-d H:i:s'),
            'importado' => 1,
        ];
    }

    /**
     * Só o que identifica a linha deste pedido na fila (para tirar da fila um cadastro recusado, que
     * não precisa estar completo).
     *
     * @param  array<string, mixed>  $cliente
     * @return array{uuid: string, referencia: string, cgcent: string, cnpj: string}
     */
    public function chave(array $cliente): array
    {
        $cnpj = preg_replace('/\D/', '', (string) ($cliente['cnpj'] ?? ''));

        return [
            'uuid' => (string) ($cliente['uuid'] ?? ''),
            'referencia' => self::referencia($cliente),
            'cgcent' => (string) ($cliente['cnpj_formatado'] ?? self::formatar($cnpj)),
            'cnpj' => $cnpj,
        ];
    }

    /**
     * Tira da fila a linha de um cadastro que o gestor recusou depois do erro no ERP (a linha
     * rejeitada fica lá, com dados pessoais). Se a linha já virou cliente, não apaga: devolve a
     * situação (INTEGRADO com o CODCLI) para o Horus avisar.
     *
     * @param  array<string, scalar|null>  $chave  de chave()
     * @return array{situacao: string, codcli: ?string, mensagem: ?string}|null o que havia na fila
     */
    public function remover(array $chave, bool $simular = false): ?array
    {
        return $this->banco()->transaction(function () use ($chave, $simular) {
            $existente = $this->situacao($chave);
            if ($existente && $existente['situacao'] !== self::INTEGRADO && ! $simular) {
                $this->executar('excluir', $chave, 'delete');
            }

            return $existente;
        });
    }

    /**
     * Grava na fila. Já está lá: não grava de novo (reenvio, ou retorno anterior que não chegou ao
     * Horus), salvo se foi rejeitado, quando troca pela versão corrigida.
     *
     * @param  array<string, scalar|null>  $valores
     * @return bool se gravou
     *
     * @throws ErroDeDadoNoErp quando o Winthor recusa o dado deste cliente
     */
    public function gravar(array $valores): bool
    {
        try {
            return $this->banco()->transaction(function () use ($valores) {
                $existente = $this->situacao($valores);
                if ($existente && $existente['situacao'] !== self::ERRO) {
                    return false;
                }
                if ($existente) {
                    $this->executar('excluir', $valores, 'delete');
                }
                $this->executar('inserir', $valores, 'insert', $this->sqlDeInserir());

                return true;
            });
        } catch (QueryException $e) {
            $erro = collect(self::ERROS_DE_DADO)->first(fn (string $codigo) => str_contains($e->getMessage(), $codigo));
            if ($erro) {
                throw new ErroDeDadoNoErp('O Winthor recusou o cadastro: '.self::mensagemDoBanco($e), previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Situação na fila (situacao.sql) e, se a fila não diz o código, o cliente já criado na PCCLIENT
     * (cliente-criado.sql, só cadastrado a partir de `$desde`). Null = não está na fila nem foi criado.
     *
     * @param  array<string, scalar|null>  $valores
     * @return array{situacao: string, codcli: ?string, mensagem: ?string}|null
     */
    public function situacao(array $valores, ?string $desde = null): ?array
    {
        $linha = $this->executar('situacao', $valores, 'select')[0] ?? null;
        $fila = null;
        if ($linha) {
            $linha = array_change_key_case((array) $linha, CASE_LOWER);
            $situacao = strtoupper(trim((string) ($linha['situacao'] ?? '')));
            $fila = [
                'situacao' => in_array($situacao, [self::INTEGRADO, self::ERRO], true) ? $situacao : self::PENDENTE,
                'codcli' => filled($linha['codcli'] ?? null) ? trim((string) $linha['codcli']) : null,
                'mensagem' => filled($linha['mensagem'] ?? null) ? trim((string) $linha['mensagem']) : null,
            ];
            if ($fila['situacao'] === self::INTEGRADO && $fila['codcli'] === null) {
                $fila['situacao'] = self::PENDENTE;
            }
        }

        if ($desde !== null && ($fila === null || $fila['situacao'] === self::PENDENTE) && $this->temSql('cliente-criado')) {
            $criado = $this->executar('cliente-criado', $valores + ['desde' => $desde], 'select')[0] ?? null;
            $codcli = $criado ? (array_change_key_case((array) $criado, CASE_LOWER)['codcli'] ?? null) : null;
            if (filled($codcli)) {
                return ['situacao' => self::INTEGRADO, 'codcli' => trim((string) $codcli), 'mensagem' => null];
            }
        }

        return $fila;
    }

    /**
     * Roda um SQL da pasta com só os binds que ele usa (o PDO recusa bind a mais). Comentários `--`
     * saem antes, e o que está entre aspas não conta como bind (ex.: 'HH24:MI:SS').
     *
     * @param  array<string, scalar|null>  $valores
     */
    private function executar(string $nome, array $valores, string $tipo, ?string $sql = null): mixed
    {
        $sql ??= $this->sql($nome);
        $semTexto = preg_replace("/'(?:[^']|'')*'/", "''", $sql);
        preg_match_all('/(?<![:\w]):([a-z_][a-z0-9_]*)/i', $semTexto, $m);
        $binds = [];
        foreach (array_unique($m[1]) as $bind) {
            $chave = strtolower($bind);
            if (! array_key_exists($chave, $valores)) {
                throw new RuntimeException("O SQL {$nome}.sql usa :{$bind}, que o extrator não entrega (ver o cabeçalho de inserir.sql).");
            }
            $binds[$bind] = $valores[$chave];
        }

        return match ($tipo) {
            'select' => $this->banco()->select($sql, $binds),
            'insert' => $this->banco()->insert($sql, $binds),
            'delete' => $this->banco()->delete($sql, $binds),
        };
    }

    private function sql(string $nome): string
    {
        $caminho = rtrim($this->pastaSql, '/\\').DIRECTORY_SEPARATOR.$nome.'.sql';
        if (! is_file($caminho)) {
            throw new RuntimeException("Falta o SQL {$caminho} (docs/143).");
        }
        $linhas = array_filter(
            array_map(fn (string $l) => preg_replace('/--.*$/', '', $l), file($caminho)),
            fn (string $l) => trim($l) !== '',
        );

        return rtrim(trim(implode('', $linhas)), ';');
    }

    /**
     * O INSERT da fila. Desligado o ERP_CLIENTE_ENVIAR_REDE: o inserir.sql, como antes. Ligado: o
     * inserir-com-rede.sql, se a pasta tiver um; senão o MESMO inserir.sql (com os ajustes de colunas que a
     * base fez nele, no lugar ou na pasta ERP_SQL_CLIENTES) com CODREDE e :codrede no fim das duas listas.
     * Assim ligar a rede não troca o SQL já validado por uma cópia genérica. Se o inserir.sql já usa
     * :codrede, vai como está.
     */
    public function sqlDeInserir(): string
    {
        if (! $this->enviarRede) {
            return $this->sql('inserir');
        }
        if ($this->temSql('inserir-com-rede')) {
            return $this->sql('inserir-com-rede');
        }
        $sql = $this->sql('inserir');
        if (preg_match('/(?<![:\w]):codrede\b/i', $sql)) {
            return $sql;
        }
        // INSERT INTO <tabela> (<colunas sem parênteses>) VALUES (<valores>) — o último ")" fecha os valores.
        $padrao = '/^(\s*INSERT\s+INTO\s+[^\s(]+\s*\()([^()]*?)(\s*\)\s*VALUES\s*\()(.*?)(\s*\)\s*)$/is';
        if (! preg_match($padrao, $sql, $m)) {
            throw new RuntimeException('ERP_CLIENTE_ENVIAR_REDE ligado, mas o inserir.sql não está no formato INSERT INTO ... (colunas) VALUES (valores): '
                .'inclua CODREDE / :codrede nele ou crie o inserir-com-rede.sql na mesma pasta (docs/197).');
        }

        return $m[1].$m[2].', CODREDE'.$m[3].$m[4].', :codrede'.$m[5];
    }

    private function temSql(string $nome): bool
    {
        return is_file(rtrim($this->pastaSql, '/\\').DIRECTORY_SEPARATOR.$nome.'.sql');
    }

    /** "Horus <uuid>": o que liga a linha da fila a este pedido (vai na OBS). */
    private static function referencia(array $cliente): string
    {
        return 'Horus '.($cliente['uuid'] ?? '');
    }

    private static function formatar(string $digitos): string
    {
        return match (strlen($digitos)) {
            14 => vsprintf('%s.%s.%s/%s-%s', [substr($digitos, 0, 2), substr($digitos, 2, 3), substr($digitos, 5, 3), substr($digitos, 8, 4), substr($digitos, 12, 2)]),
            11 => vsprintf('%s.%s.%s-%s', [substr($digitos, 0, 3), substr($digitos, 3, 3), substr($digitos, 6, 3), substr($digitos, 9, 2)]),
            default => $digitos,
        };
    }

    /** A mensagem do Oracle sem o SQL e os binds que o Laravel junta (podem ter dados do cliente). */
    private static function mensagemDoBanco(QueryException $e): string
    {
        $mensagem = $e->getPrevious()?->getMessage() ?? $e->getMessage();

        return trim(mb_substr(preg_replace('/\s*\(Connection:.*$/s', '', $mensagem), 0, 500));
    }

    private function banco(): ConnectionInterface
    {
        return DB::connection($this->conexao);
    }
}

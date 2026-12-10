<?php

namespace App\Erp\Winthor;

use App\Erp\ConsultaLojaErp;
use App\Erp\Mapeador;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Um cliente do Winthor pelo `CODCLI`, para o "Completar pelo ERP" (docs/165 §6.3). Lê
 * `<sql>/consulta-loja.sql` (uma linha, bind `:codcli`) na conexão `extrator.consulta_lojas.conexao`,
 * só leitura.
 *
 * Só saem os campos do §5.1: coluna a mais no `.sql` (uma coordenada, um telefone) fica fora em vez
 * de ir ao Horus, que recusaria a resposta inteira (e a localização da loja é de campo, docs/124).
 */
class ConsultaLojaWinthor implements ConsultaLojaErp
{
    /** Campos da resposta, na ordem da tabela do docs/165 §5.1. */
    public const CAMPOS = [
        'codigo_externo', 'razao_social', 'fantasia', 'cnpj', 'endereco', 'numero', 'bairro', 'cidade', 'uf', 'cep',
        'codigo_externo_rede', 'rede', 'ramo_atividade', 'vendedores', 'ativo',
    ];

    public const ARQUIVO = 'consulta-loja';

    public function __construct(private readonly string $pastaSql, private readonly string $conexao) {}

    public static function daConfiguracao(): self
    {
        return new self((string) config('extrator.consulta_lojas.sql'), (string) config('extrator.consulta_lojas.conexao'));
    }

    public function consultar(string $codigo): ?array
    {
        $linha = DB::connection($this->conexao)->selectOne($this->consulta(), ['codcli' => $codigo]);

        return $linha === null ? null : self::dados((array) $linha);
    }

    /**
     * Linha do banco → `dados` da resposta: minúsculas, `VENDEDOR_n` → `vendedores` (sem 0, vazio nem
     * repetido, como a rota `carteira`), textos aparados, vazio fora, `ativo` como "S"/"N".
     *
     * @param  array<string, mixed>  $linha
     * @return array<string, mixed>
     */
    public static function dados(array $linha): array
    {
        $item = Mapeador::item(self::ARQUIVO, $linha);
        if (isset($item['vendedores'])) {
            $item['vendedores'] = array_values(array_filter($item['vendedores'], fn ($v) => ltrim((string) $v, '0') !== ''));
            if (! $item['vendedores']) {
                unset($item['vendedores']);
            }
        }
        // O Mapeador entende `ativo` como sim/não; a resposta leva "S"/"N" (docs/165 §5.1).
        if (array_key_exists('ativo', $item)) {
            $item['ativo'] = $item['ativo'] ? 'S' : 'N';
        }

        $dados = [];
        foreach (self::CAMPOS as $campo) {
            if (isset($item[$campo])) {
                $dados[$campo] = $item[$campo];
            }
        }

        return $dados;
    }

    public function consulta(): string
    {
        $arquivo = rtrim($this->pastaSql, '/\\').DIRECTORY_SEPARATOR.self::ARQUIVO.'.sql';
        if (! is_file($arquivo)) {
            throw new RuntimeException('Consulta '.self::ARQUIVO.'.sql não encontrada na pasta das consultas (ERP_SQL).');
        }
        // Sem o ";" final (o Oracle recusa) e sem os comentários de linha, como no WinthorFonte.
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($arquivo));

        return rtrim(trim((string) $sql), ';');
    }
}

<?php

namespace App\Sincronizacao;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * O que o extrator lembra entre uma execução e outra, em arquivos JSON na pasta de estado
 * (`EXTRATOR_ESTADO`): a marca da última extração bem-sucedida de cada rota (docs/119 §4 — só
 * avança depois que a API respondeu), o retrato das rotas comparadas (o que foi mandado da última
 * vez) e o log dos itens recusados, para quem corrige no ERP.
 */
class Estado
{
    public function __construct(private readonly string $pasta) {}

    public static function daConfiguracao(): self
    {
        return new self((string) config('extrator.estado'));
    }

    public function marca(string $rota): ?CarbonInterface
    {
        $marcas = $this->ler('marcas.json');

        return isset($marcas[$rota]) ? Carbon::parse($marcas[$rota]) : null;
    }

    public function avancar(string $rota, CarbonInterface $quando): void
    {
        $marcas = $this->ler('marcas.json');
        $marcas[$rota] = $quando->toIso8601String();
        $this->gravar('marcas.json', $marcas);
    }

    /**
     * Retrato da última leitura bem-sucedida de uma rota (App\Sincronizacao\Comparacao): chave do
     * item => assinatura.
     *
     * @return array<string, string>
     */
    public function retrato(string $rota): array
    {
        return $this->ler('retrato-'.$rota.'.json');
    }

    /** @param  array<string, string>  $retrato */
    public function gravarRetrato(string $rota, array $retrato): void
    {
        $this->gravar('retrato-'.$rota.'.json', $retrato);
    }

    /** @param  list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}>  $recusados */
    public function registrarRecusados(string $rota, array $recusados, CarbonInterface $quando): void
    {
        if (! $recusados) {
            return;
        }
        $this->garantirPasta();
        $linhas = array_map(fn ($r) => json_encode(['em' => $quando->toIso8601String(), 'rota' => $rota, ...$r], JSON_UNESCAPED_UNICODE), $recusados);
        file_put_contents($this->caminho('recusados-'.$quando->format('Y-m-d').'.jsonl'), implode("\n", $linhas)."\n", FILE_APPEND | LOCK_EX);
    }

    private function ler(string $arquivo): array
    {
        $caminho = $this->caminho($arquivo);

        return is_file($caminho) ? (array) json_decode((string) file_get_contents($caminho), true) : [];
    }

    private function gravar(string $arquivo, array $dados): void
    {
        $this->garantirPasta();
        // Grava num temporário e troca: o arquivo nunca fica pela metade se o processo cair.
        $temporario = $this->caminho($arquivo.'.tmp');
        file_put_contents($temporario, json_encode($dados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($temporario, $this->caminho($arquivo));
    }

    private function garantirPasta(): void
    {
        if (! is_dir($this->pasta)) {
            mkdir($this->pasta, 0775, true);
        }
    }

    private function caminho(string $arquivo): string
    {
        return rtrim($this->pasta, '/\\').DIRECTORY_SEPARATOR.$arquivo;
    }
}

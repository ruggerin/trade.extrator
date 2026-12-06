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
     * Marca de todas as rotas (painel): rota => última extração bem-sucedida.
     *
     * @return array<string, CarbonInterface>
     */
    public function marcas(): array
    {
        return array_map(fn ($quando) => Carbon::parse($quando), $this->ler('marcas.json'));
    }

    /**
     * Quantos itens cada rota teve recusados por dia, nos últimos `$dias` dias (painel). Só a
     * contagem: o conteúdo tem dado de cliente e fica no arquivo, para quem corrige no ERP.
     *
     * @return array<string, array<string, int>> dia (Y-m-d) => rota => quantidade, mais recente primeiro
     */
    public function contagemRecusados(int $dias, ?CarbonInterface $hoje = null): array
    {
        $hoje ??= Carbon::now();
        $contagem = [];
        for ($i = 0; $i < $dias; $i++) {
            $dia = $hoje->copy()->subDays($i)->format('Y-m-d');
            $caminho = $this->caminho('recusados-'.$dia.'.jsonl');
            if (! is_file($caminho)) {
                continue;
            }
            // Linha a linha: o arquivo do dia pode ter centenas de MB (uma rota inteira recusada) e
            // file() estourava a memória do painel.
            $arquivo = fopen($caminho, 'r');
            if ($arquivo === false) {
                continue;
            }
            while (($linha = fgets($arquivo)) !== false) {
                if (trim($linha) === '') {
                    continue;
                }
                $rota = (string) (json_decode($linha, true)['rota'] ?? '?');
                $contagem[$dia][$rota] = ($contagem[$dia][$rota] ?? 0) + 1;
            }
            fclose($arquivo);
        }

        return $contagem;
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

    /**
     * Grava item a item, sem montar o JSON inteiro na memória (chamado #35: retrato de centenas de
     * milhares de itens). Mesmo formato de antes (objeto JSON chave => assinatura).
     *
     * @param  array<string, string>  $retrato
     */
    public function gravarRetrato(string $rota, array $retrato): void
    {
        $this->garantirPasta();
        $arquivo = 'retrato-'.$rota.'.json';
        $temporario = $this->caminho($arquivo.'.tmp');
        $saida = fopen($temporario, 'wb');
        flock($saida, LOCK_EX);
        fwrite($saida, '{');
        $primeiro = true;
        foreach ($retrato as $chave => $assinatura) {
            fwrite($saida, ($primeiro ? '' : ',')."\n    ".json_encode((string) $chave, JSON_UNESCAPED_UNICODE).': '.json_encode($assinatura, JSON_UNESCAPED_UNICODE));
            $primeiro = false;
        }
        fwrite($saida, $primeiro ? '}' : "\n}");
        flock($saida, LOCK_UN);
        fclose($saida);
        rename($temporario, $this->caminho($arquivo));
    }

    /**
     * Trava da rota (chamado #35): duas execuções da mesma rota ao mesmo tempo (a carga feita à mão e
     * o agendador) mandavam os mesmos lotes juntas e brigavam pela marca e pelo retrato. É um
     * `flock` num arquivo da pasta de estado: o sistema solta sozinho quando o processo termina,
     * mesmo morto no meio (sem trava presa até expirar). Devolve a função que solta, ou null se
     * outra execução está com a rota.
     *
     * @return (callable(): void)|null
     */
    public function travar(string $rota): ?callable
    {
        $this->garantirPasta();
        $trava = @fopen($this->caminho('trava-'.$rota.'.lock'), 'c');
        if ($trava === false) {
            return null;
        }
        if (! flock($trava, LOCK_EX | LOCK_NB)) {
            fclose($trava);

            return null;
        }

        return function () use ($trava): void {
            if (is_resource($trava)) {
                flock($trava, LOCK_UN);
                fclose($trava);
            }
        };
    }

    /** @param  list<array{codigo: ?string, mensagem: string, item: array<string, mixed>}>  $recusados */
    public function registrarRecusados(string $rota, array $recusados, CarbonInterface $quando): void
    {
        if (! $recusados) {
            return;
        }
        $this->garantirPasta();
        // Linha a linha (chamado #35): sem montar o texto do lote inteiro na memória.
        $saida = fopen($this->caminho('recusados-'.$quando->format('Y-m-d').'.jsonl'), 'ab');
        flock($saida, LOCK_EX);
        $em = $quando->toIso8601String();
        foreach ($recusados as $r) {
            fwrite($saida, json_encode(['em' => $em, 'rota' => $rota, ...$r], JSON_UNESCAPED_UNICODE)."\n");
        }
        flock($saida, LOCK_UN);
        fclose($saida);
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

<?php

namespace App\Horus;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Cliente da API de integração do Horus (docs/119 §2-§3): leitura paginada e PUT em lotes, `Idempotency-Key` por
 * lote, nova tentativa em 429 (Retry-After), 409 (lote ainda em processamento) e 5xx/timeout (espera
 * crescente, mesma chave), parada em 401/403/422 (não adianta repetir). O resultado item a item
 * volta somado.
 */
class ClienteHorus
{
    /** @var callable(int): void */
    private $dormir;

    public function __construct(
        private readonly string $url,
        private readonly string $token,
        private readonly int $timeout = 120,
        private readonly array $esperas = [5, 30, 120],
        ?callable $dormir = null,
    ) {
        $this->dormir = $dormir ?? fn (int $segundos) => sleep($segundos);
    }

    public static function daConfiguracao(): self
    {
        $url = (string) config('extrator.horus.url');
        $token = (string) config('extrator.horus.token');
        if ($url === '' || $token === '') {
            throw new ErroHorus('Configure HORUS_URL e HORUS_TOKEN no .env do extrator.');
        }
        // Só o host dava "Horus 404: The route lojas could not be found" em todo comando (chamado #62).
        $caminho = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        if (preg_match('#/api/integracao/v\d+$#', $caminho) !== 1) {
            throw new ErroHorus('HORUS_URL tem que terminar em /api/integracao/v1 (ex.: https://api.do.horus/api/integracao/v1). Conferir o .env do extrator.');
        }

        return new self($url, $token, (int) config('extrator.horus.timeout'), (array) config('extrator.horus.esperas'));
    }

    /**
     * Manda todos os itens da rota em lotes de `$tamanhoLote`. `$aoRecusar` recebe os recusados de
     * cada lote assim que o Horus responde (ver ResultadoEnvio).
     *
     * @param  iterable<array<string, mixed>>  $itens
     */
    public function enviar(string $rota, iterable $itens, int $tamanhoLote, bool $simular = false, ?string $prefixoChave = null, ?callable $aoRecusar = null): ResultadoEnvio
    {
        $resultado = new ResultadoEnvio($rota, $aoRecusar);
        $prefixo = $prefixoChave ?? $rota.'-'.now()->format('YmdHis').'-'.Str::lower(Str::random(6));
        $lote = [];
        $numero = 0;

        foreach ($itens as $item) {
            $lote[] = $item;
            if (count($lote) >= $tamanhoLote) {
                $resultado->somar($this->enviarLote($rota, $lote, $simular, $prefixo.'-'.(++$numero)), $lote);
                $lote = [];
            }
        }
        if ($lote) {
            $resultado->somar($this->enviarLote($rota, $lote, $simular, $prefixo.'-'.(++$numero)), $lote);
        }

        return $resultado;
    }

    /**
     * Lê uma listagem da API (GET com `next_cursor`), página a página.
     *
     * @param  array<string, scalar>  $filtros
     * @return \Generator<int, array<string, mixed>>
     */
    public function ler(string $rota, array $filtros = [], int $porPagina = 100): \Generator
    {
        $cursor = null;
        do {
            $consulta = $filtros + ['limit' => $porPagina] + ($cursor ? ['cursor' => $cursor] : []);
            $pagina = $this->comRetentativa(fn () => Http::withToken($this->token)
                ->acceptJson()
                ->timeout($this->timeout)
                ->get($this->url.'/'.ltrim($rota, '/'), $consulta));

            yield from $pagina['data'] ?? [];
            $cursor = $pagina['next_cursor'] ?? null;
        } while ($cursor);
    }

    /** @return array<string, mixed> resposta da API */
    private function enviarLote(string $rota, array $lote, bool $simular, string $chave): array
    {
        $caminho = '/'.ltrim($rota, '/').($simular ? '?dry_run=1' : '');

        return $this->comRetentativa(fn () => Http::withToken($this->token)
            ->acceptJson()
            ->timeout($this->timeout)
            ->withHeaders(['Idempotency-Key' => $chave])
            ->put($this->url.$caminho, ['items' => array_values($lote)]));
    }

    /** @return array<string, mixed> */
    private function comRetentativa(callable $chamada): array
    {
        $tentativa = 0;
        while (true) {
            try {
                $resposta = $chamada();
            } catch (ConnectionException $e) {
                $this->esperarOuDesistir($tentativa++, null, 'Sem conexão com o Horus: '.$e->getMessage());

                continue;
            }

            if ($resposta->successful()) {
                return (array) $resposta->json();
            }
            if ($resposta->status() === 429) {
                $this->esperarOuDesistir($tentativa++, max(1, (int) $resposta->header('Retry-After')), 'Limite de requisições do Horus (429).');

                continue;
            }
            // 409 da Idempotency-Key (chamado #35): a tentativa anterior deste mesmo lote (que deu
            // timeout aqui) ainda está rodando no Horus. Esperar e repetir com a mesma chave devolve a
            // resposta dela quando terminar, sem gravar duas vezes.
            if ($resposta->status() === 409) {
                $espera = (int) ($this->esperas[$tentativa] ?? 0);
                $this->esperarOuDesistir($tentativa++, max($espera, (int) $resposta->header('Retry-After'), 1), 'O Horus ainda está processando este lote (409).');

                continue;
            }
            if ($resposta->serverError()) {
                $this->esperarOuDesistir($tentativa++, null, "Horus respondeu {$resposta->status()}.");

                continue;
            }

            throw new ErroHorus($this->detalhe($resposta), $resposta->status());
        }
    }

    private function esperarOuDesistir(int $tentativa, ?int $segundos, string $motivo): void
    {
        if ($tentativa >= count($this->esperas)) {
            throw new ErroHorus($motivo.' Desisti depois de '.($tentativa + 1).' tentativas.');
        }
        ($this->dormir)($segundos ?? (int) $this->esperas[$tentativa]);
    }

    /** "problem details" da API (docs/119 §2): title + detail + o primeiro erro de campo. */
    private function detalhe(Response $resposta): string
    {
        $corpo = (array) $resposta->json();
        $erros = collect($corpo['errors'] ?? [])->flatten()->first();

        return trim(sprintf('Horus %d: %s %s %s', $resposta->status(), $corpo['title'] ?? '', $corpo['detail'] ?? ($corpo['message'] ?? ''), $erros ?? ''));
    }
}

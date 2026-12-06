<?php

namespace App\Services\Mcp;

use PhpMcp\Server\Registry;
use Throwable;

/** Tools que o servidor expõe, lidas do registro do php-mcp, com o grupo de cada uma (pela pasta). */
class CatalogoMcp
{
    /** @var list<array{nome: string, descricao: string, grupo: ?string, parametros: array<string, array>, obrigatorios: list<string>}>|null */
    private ?array $tools = null;

    /** @return list<array{nome: string, descricao: string, grupo: ?string, parametros: array<string, array>, obrigatorios: list<string>}> */
    public function listar(): array
    {
        if ($this->tools !== null) {
            return $this->tools;
        }
        try {
            $registro = app(Registry::class);
            $tools = $registro->getTools();
        } catch (Throwable) {
            return [];
        }

        $saida = [];
        foreach ($tools as $nome => $schema) {
            $handler = $registro->getTool((string) $nome)?->handler;
            $classe = is_array($handler) ? (is_object($handler[0]) ? get_class($handler[0]) : (string) $handler[0]) : '';
            $saida[] = [
                'nome' => (string) ($schema->name ?? $nome),
                'descricao' => trim((string) ($schema->description ?? '')),
                'grupo' => $classe !== '' ? GruposMcp::daClasse($classe) : null,
                'parametros' => (array) ($schema->inputSchema['properties'] ?? []),
                'obrigatorios' => array_values((array) ($schema->inputSchema['required'] ?? [])),
            ];
        }
        usort($saida, fn ($a, $b) => [array_search($a['grupo'], array_keys(GruposMcp::ROTULOS), true), $a['nome']]
            <=> [array_search($b['grupo'], array_keys(GruposMcp::ROTULOS), true), $b['nome']]);

        return $this->tools = $saida;
    }

    public function grupoDe(string $tool): ?string
    {
        foreach ($this->listar() as $t) {
            if ($t['nome'] === $tool) {
                return $t['grupo'];
            }
        }

        return null;
    }

    public function existe(string $tool): bool
    {
        return in_array($tool, array_column($this->listar(), 'nome'), true);
    }
}

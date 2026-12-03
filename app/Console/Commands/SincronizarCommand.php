<?php

namespace App\Console\Commands;

use App\Erp\FonteErp;
use App\Horus\ClienteHorus;
use App\Horus\ErroHorus;
use App\Sincronizacao\Estado;
use App\Sincronizacao\Sincronizador;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `php artisan horus:sincronizar` — manda o ERP para o Horus, rota a rota, na ordem da carga.
 *
 *   horus:sincronizar                     as rotas do perfil (config extrator.perfis), só o que mudou
 *   horus:sincronizar lojas produtos      só essas
 *   horus:sincronizar --grupo=comercial   um grupo do config (cadastros, comercial, pedidos, equipe)
 *   horus:sincronizar --completa          ignora a marca (carga inteira)
 *   horus:sincronizar --simular           dry_run: valida no Horus sem gravar nada
 *   horus:sincronizar --inativar-sumidos  confirma um sumiço grande (ver Sincronizador)
 *
 * Uma rota que falha (ERP fora, 401/403, tentativas esgotadas) não impede as outras; o comando
 * termina com erro para o agendador/monitor avisar.
 */
class SincronizarCommand extends Command
{
    protected $signature = 'horus:sincronizar {rotas?* : rotas na ordem desejada; vazio = as do perfil}
        {--grupo= : cadastros, comercial, pedidos ou equipe}
        {--completa : manda tudo, ignorando a última extração}
        {--simular : valida no Horus sem gravar}
        {--inativar-sumidos : inativa no Horus o que sumiu do ERP mesmo quando é muita coisa}';

    protected $description = 'Envia os dados do ERP para o Horus (API de integração)';

    public function handle(FonteErp $fonte): int
    {
        try {
            $sincronizador = new Sincronizador($fonte, ClienteHorus::daConfiguracao(), Estado::daConfiguracao(), (array) config('extrator.rotas'));
        } catch (ErroHorus $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rotas = $this->rotasPedidas($sincronizador->rotasConhecidas());
        if ($rotas === null) {
            return self::INVALID;
        }

        $falhou = false;
        foreach ($rotas as $rota) {
            try {
                $resultado = $sincronizador->sincronizar($rota, (bool) $this->option('completa'), (bool) $this->option('simular'), (bool) $this->option('inativar-sumidos'));
                if ($resultado->sumidosRetidos) {
                    // O resto da rota foi; o sumiço fica esperando alguém conferir.
                    $falhou = true;
                    $this->warn($resultado->resumo());
                    Log::warning('[extrator] '.$resultado->resumo());
                } else {
                    $this->info($resultado->resumo());
                    Log::info('[extrator] '.$resultado->resumo());
                }
                foreach (array_slice($resultado->recusados, 0, 5) as $r) {
                    $this->warn("  {$r['codigo']}: {$r['mensagem']}");
                }
            } catch (Throwable $e) {
                $falhou = true;
                $mensagem = self::semCredenciais($e->getMessage());
                $this->error("{$rota}: {$mensagem}");
                Log::error("[extrator] {$rota} falhou", ['erro' => $mensagem]);
            }
        }

        return $falhou ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Erro do driver Oracle (oci_connect) traz a string de conexão com usuário e senha: no console e
     * no log vai só o código ORA-.
     */
    public static function semCredenciais(string $mensagem): string
    {
        if (preg_match('/oci_|ORA-\d+|DESCRIPTION\s*=/i', $mensagem)) {
            preg_match('/ORA-\d+[^"(]*/', $mensagem, $ora);

            return 'Falha no ERP: '.trim($ora[0] ?? 'erro de conexão com o Oracle').' (detalhes omitidos: podem conter a senha).';
        }

        return $mensagem;
    }

    /** @param  list<string>  $conhecidas  @return list<string>|null */
    private function rotasPedidas(array $conhecidas): ?array
    {
        $pedidas = (array) $this->argument('rotas');
        if ($grupo = $this->option('grupo')) {
            $pedidas = (array) config("extrator.grupos.{$grupo}", []);
            if (! $pedidas) {
                $this->error("Grupo desconhecido: {$grupo}.");

                return null;
            }
        }
        $desconhecidas = array_diff($pedidas, $conhecidas);
        if ($desconhecidas) {
            $this->error('Rota(s) desconhecida(s): '.implode(', ', $desconhecidas).'. Conhecidas: '.implode(', ', $conhecidas).'.');

            return null;
        }

        // Sem rota nem grupo: as rotas do perfil (no trade, nunca o cadastro de lojas do ERP).
        if (! $pedidas) {
            $perfil = (string) config('extrator.perfil');
            $grupos = config("extrator.perfis.{$perfil}");
            if (! is_array($grupos)) {
                $this->error("Perfil desconhecido: {$perfil}. Use forca_de_vendas ou trade em EXTRATOR_PERFIL.");

                return null;
            }
            $pedidas = array_merge(...array_map(fn ($g) => (array) config("extrator.grupos.{$g}", []), $grupos));
        }

        // Sempre na ordem da carga (config), mesmo que pedidas fora de ordem.
        return array_values(array_intersect($conhecidas, $pedidas));
    }
}

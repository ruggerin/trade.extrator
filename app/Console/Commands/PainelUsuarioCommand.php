<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Usuários do painel (docs/133 D4). Cria, troca a senha, dá ou tira o administrador (que abre a seção
 * MCP) e remove. A `PAINEL_SENHA` continua valendo como acesso de emergência.
 */
class PainelUsuarioCommand extends Command
{
    protected $signature = 'painel:usuario
                            {email : E-mail de login}
                            {--nome= : Nome (ao criar; padrão = parte antes do @)}
                            {--senha : Pede uma senha nova (sempre pedida ao criar)}
                            {--admin : Administrador: abre a seção MCP (tokens, tools, uso)}
                            {--sem-admin : Tira o administrador}
                            {--remover : Apaga o usuário}';

    protected $description = 'Cria ou altera um usuário do painel do extrator';

    public function handle(): int
    {
        try {
            $pronto = Schema::hasColumn('users', 'admin');
        } catch (Throwable) {
            $pronto = false;
        }
        if (! $pronto) {
            $this->error('Banco do extrator não está pronto. Confira DB_CONNECTION=sqlite e pdo_sqlite, e rode php artisan migrate.');

            return self::FAILURE;
        }

        $email = mb_strtolower(trim((string) $this->argument('email')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('E-mail inválido.');

            return self::FAILURE;
        }
        $usuario = User::where('email', $email)->first();

        if ($this->option('remover')) {
            if (! $usuario) {
                $this->error("{$email} não está cadastrado.");

                return self::FAILURE;
            }
            $usuario->delete();
            $this->info("{$email} removido do painel.");

            return self::SUCCESS;
        }

        $senha = null;
        if (! $usuario || $this->option('senha')) {
            $senha = (string) $this->secret('Senha (mínimo 10 caracteres)');
            if (mb_strlen($senha) < 10) {
                $this->error('Senha curta: use 10 caracteres ou mais.');

                return self::FAILURE;
            }
            if ($senha !== (string) $this->secret('Repita a senha')) {
                $this->error('As senhas não conferem.');

                return self::FAILURE;
            }
        }

        $criando = ! $usuario;
        $usuario ??= new User(['email' => $email, 'name' => $this->option('nome') ?: strstr($email, '@', true)]);
        if ($senha !== null) {
            $usuario->password = $senha;  // o cast "hashed" do User guarda só o hash
        }
        if ($this->option('admin')) {
            $usuario->admin = true;
        } elseif ($this->option('sem-admin')) {
            $usuario->admin = false;
        }
        $usuario->save();

        $papel = $usuario->admin ? 'administrador (abre a seção MCP)' : 'usuário (só o painel da extração)';
        $this->info(($criando ? "{$email} criado" : "{$email} atualizado").": {$papel}. Entra em /painel com e-mail e senha.");

        return self::SUCCESS;
    }
}

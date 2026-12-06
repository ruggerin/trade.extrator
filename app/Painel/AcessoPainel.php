<?php

namespace App\Painel;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Quem pode entrar no painel (docs/133 D4).
 *
 * - Usuários do painel (tabela `users`, criados com `php artisan painel:usuario`). Só quem tem
 *   `admin` abre a seção MCP.
 * - `PAINEL_SENHA`: acesso de emergência, sem e-mail. Vale como administrador e aparece na auditoria
 *   como "PAINEL_SENHA".
 *
 * Sem senha e sem usuário cadastrado, o painel não existe (404).
 */
final class AcessoPainel
{
    public const EMERGENCIA = 'PAINEL_SENHA';

    public static function senhaDeEmergencia(): ?string
    {
        $senha = config('extrator.painel.senha');

        return blank($senha) ? null : (string) $senha;
    }

    public static function temUsuarios(): bool
    {
        try {
            return Schema::hasTable('users') && User::query()->exists();
        } catch (Throwable) {
            return false;  // sem pdo_sqlite ou sem migration: só a senha de emergência
        }
    }

    public static function ligado(): bool
    {
        return self::senhaDeEmergencia() !== null || self::temUsuarios();
    }

    public static function logado(): bool
    {
        return Auth::check() || (bool) session('painel.emergencia');
    }

    public static function admin(): bool
    {
        return (bool) session('painel.emergencia') || (bool) (Auth::user()?->admin ?? false);
    }

    /** Nome que vai para a auditoria e para o topo do painel. */
    public static function quem(): string
    {
        return Auth::user()?->email ?? (session('painel.emergencia') ? self::EMERGENCIA : 'sistema');
    }
}

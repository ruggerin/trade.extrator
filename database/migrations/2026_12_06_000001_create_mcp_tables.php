<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servidor MCP (docs/133 no repositório do Horus): tokens, tools desligadas, uso e auditoria do painel.
 * Fica no SQLite do extrator; o Oracle do cliente nunca recebe escrita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->boolean('admin')->default(false);
        });

        Schema::create('mcp_tokens', function (Blueprint $t): void {
            $t->id();
            $t->string('nome', 60)->unique();
            $t->char('token_hash', 64)->unique();   // sha256: o token em si não é guardado
            $t->string('prefixo', 12);              // começo do token, para reconhecer na lista
            $t->json('grupos');                     // grupos de tools liberados
            $t->json('tools')->nullable();          // null = todas dos grupos; lista = só essas
            $t->boolean('ativo')->default(true);
            $t->dateTime('expira_em')->nullable();
            $t->dateTime('ultimo_uso_em')->nullable();
            $t->string('observacao', 255)->nullable();
            $t->string('criado_por', 100)->nullable();
            $t->dateTime('revogado_em')->nullable();
            $t->timestamps();
        });

        Schema::create('mcp_tools_config', function (Blueprint $t): void {
            $t->string('nome', 100)->primary();     // sem linha = ligada
            $t->boolean('ativo')->default(true);
            $t->string('observacao', 255)->nullable();
            $t->string('alterado_por', 100)->nullable();
            $t->timestamps();
        });

        Schema::create('mcp_logs', function (Blueprint $t): void {
            $t->id();
            $t->string('usuario', 60)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('sessao_id', 100)->nullable();
            $t->string('metodo', 60)->nullable();
            $t->string('tool', 100)->nullable();
            $t->json('argumentos')->nullable();     // nunca a resposta: tem dados de cliente
            $t->unsignedInteger('duracao_ms')->nullable();
            $t->unsignedInteger('bytes')->nullable();
            $t->boolean('erro')->default(false);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tool', 'created_at']);
            $t->index(['usuario', 'created_at']);
        });

        Schema::create('mcp_admin_log', function (Blueprint $t): void {
            $t->id();
            $t->string('usuario', 100);
            $t->string('acao', 40);
            $t->string('alvo', 100)->nullable();
            $t->json('dados')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_admin_log');
        Schema::dropIfExists('mcp_logs');
        Schema::dropIfExists('mcp_tools_config');
        Schema::dropIfExists('mcp_tokens');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('admin'));
    }
};

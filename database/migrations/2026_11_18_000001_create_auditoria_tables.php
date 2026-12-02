<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unidades', function (Blueprint $t) {
            $t->id();
            $t->string('nome');
            $t->string('slug')->unique();
            $t->string('unimed_codigo', 20)->unique();
            $t->string('prestador_nome')->nullable();
            $t->string('klingo_chave', 40);
            $t->timestamps();
        });

        Schema::create('operadoras', function (Blueprint $t) {
            $t->id();
            $t->string('nome');
            $t->string('klingo_nome', 60);
            $t->timestamps();
        });

        Schema::create('procedimento_mapa', function (Blueprint $t) {
            $t->id();
            $t->string('origem', 10);
            $t->string('chave', 120);
            $t->string('classe', 40);
            $t->timestamps();
            $t->unique(['origem', 'chave']);
        });

        Schema::create('janelas_faturamento', function (Blueprint $t) {
            $t->id();
            $t->foreignId('operadora_id')->constrained('operadoras')->cascadeOnDelete();
            $t->string('competencia', 7);
            $t->string('nome');
            $t->date('inicio');
            $t->date('fim');
            $t->date('pagamento_previsto')->nullable();
            $t->timestamps();
            $t->index(['operadora_id', 'competencia']);
        });

        Schema::create('importacoes', function (Blueprint $t) {
            $t->id();
            $t->string('tipo', 20);
            $t->foreignId('unidade_id')->constrained('unidades');
            $t->string('nome_original');
            $t->char('sha256', 64);
            $t->string('caminho');
            $t->unsignedInteger('linhas')->default(0);
            $t->date('periodo_inicio')->nullable();
            $t->date('periodo_fim')->nullable();
            $t->date('data_referencia')->nullable();
            $t->json('avisos')->nullable();
            $t->foreignId('importado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['tipo', 'sha256']);
            $t->index(['tipo', 'unidade_id']);
        });

        Schema::create('klingo_atendimentos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('importacao_id')->constrained('importacoes')->cascadeOnDelete();
            $t->unsignedInteger('linha');
            $t->date('data');
            $t->string('id_atend', 40)->nullable();
            $t->string('operadora', 60)->nullable();
            $t->string('paciente');
            $t->string('profissional');
            $t->string('procedimento_original');
            $t->string('classe', 60);
            $t->string('especialidade')->nullable();
            $t->unsignedSmallInteger('qtd');
            $t->decimal('valor', 12, 2)->default(0);
            $t->index(['importacao_id', 'data']);
            $t->index('id_atend');
        });

        Schema::create('rastreabilidade_guias', function (Blueprint $t) {
            $t->id();
            $t->foreignId('importacao_id')->constrained('importacoes')->cascadeOnDelete();
            $t->unsignedInteger('linha');
            $t->date('data');
            $t->string('guia', 30);
            $t->string('carteira', 30)->nullable();
            $t->string('beneficiario');
            $t->date('nascimento')->nullable();
            $t->string('cod_procedimento', 20)->nullable();
            $t->string('procedimento_original')->nullable();
            $t->string('classe', 60);
            $t->unsignedSmallInteger('quant');
            $t->string('profissional');
            $t->dateTime('checkin')->nullable();
            $t->dateTime('checkout')->nullable();
            $t->index(['importacao_id', 'data']);
            $t->index('guia');
        });

        Schema::create('conferencias', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unidade_id')->constrained('unidades');
            $t->foreignId('operadora_id')->constrained('operadoras');
            $t->foreignId('janela_id')->nullable()->constrained('janelas_faturamento')->nullOnDelete();
            $t->string('competencia', 7);
            $t->unsignedInteger('versao');
            $t->unsignedTinyInteger('prazo_dias');
            $t->json('klingo_importacoes');
            $t->json('rastreabilidade_importacoes');
            $t->json('resumo');
            $t->foreignId('executado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['unidade_id', 'operadora_id', 'competencia']);
        });

        Schema::create('conferencia_itens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conferencia_id')->constrained('conferencias')->cascadeOnDelete();
            $t->string('status', 30);
            $t->date('data');
            $t->string('paciente')->nullable();
            $t->string('beneficiario')->nullable();
            $t->string('profissional')->nullable();
            $t->string('classe', 60)->nullable();
            $t->string('classe_unimed', 60)->nullable();
            $t->unsignedInteger('qtd_klingo')->default(0);
            $t->unsignedInteger('qtd_unimed')->default(0);
            $t->decimal('valor_klingo', 12, 2)->nullable();
            $t->decimal('valor_diferenca', 12, 2)->nullable();
            $t->unsignedBigInteger('klingo_atendimento_id')->nullable();
            $t->string('id_atend', 40)->nullable();
            $t->json('guias')->nullable();
            $t->boolean('nome_aproximado')->default(false);
            $t->boolean('alerta_tempo')->default(false);
            $t->integer('duracao_min')->nullable();
            $t->integer('duracao_esperada_min')->nullable();
            $t->string('motivo')->nullable();
            $t->index(['conferencia_id', 'status']);
            $t->index(['conferencia_id', 'data']);
        });
    }

    public function down(): void
    {
        foreach (['conferencia_itens', 'conferencias', 'rastreabilidade_guias', 'klingo_atendimentos', 'importacoes', 'janelas_faturamento', 'procedimento_mapa', 'operadoras', 'unidades'] as $tabela) {
            Schema::dropIfExists($tabela);
        }
    }
};

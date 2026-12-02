<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Uma remessa = um prestador (unidade) numa competência do demonstrativo da Unimed. Reemissão da Unimed
        // vira nova versão; as anteriores ficam e só a vigente é lida pelas telas.
        Schema::create('demonstrativo_remessas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unidade_id')->constrained('unidades');
            $t->string('competencia', 7);
            $t->string('prestador_codigo', 20);
            $t->string('prestador_nome');
            $t->unsignedInteger('versao');
            $t->boolean('vigente')->default(true);
            $t->string('arquivo_nome');
            $t->char('arquivo_sha256', 64);
            $t->string('arquivo_caminho');
            // Hash do conteúdo numérico (guia, item, data, quantidade e valores), não do arquivo: o mesmo demonstrativo
            // em .xls e em CSV do pipeline é a mesma remessa.
            $t->char('conteudo_sha256', 64);
            $t->unsignedInteger('itens')->default(0);
            $t->unsignedInteger('guias')->default(0);
            $t->decimal('vl_apresentado', 14, 2)->default(0);
            $t->decimal('vl_liberado', 14, 2)->default(0);
            $t->decimal('vl_glosa', 14, 2)->default(0);
            $t->date('dt_inicio')->nullable();
            $t->date('dt_fim')->nullable();
            $t->json('resumo')->nullable();
            $t->timestamp('ligado_em')->nullable();
            $t->foreignId('importado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['unidade_id', 'competencia', 'versao']);
            $t->index(['unidade_id', 'competencia', 'vigente']);
        });

        Schema::create('demonstrativo_itens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('remessa_id')->constrained('demonstrativo_remessas')->cascadeOnDelete();
            $t->unsignedInteger('linha');
            $t->string('guia', 30)->nullable();
            $t->string('item_codigo', 30)->nullable();
            $t->string('item_descricao')->nullable();
            $t->string('conta', 30)->nullable();
            $t->string('lote', 30)->nullable();
            $t->date('dt_item')->nullable();
            // Quantidade LIBERADA: zera quando a glosa é total, então não serve para contar sessões apresentadas.
            $t->decimal('qt_item', 10, 4)->default(0);
            $t->decimal('vl_apresentado', 12, 2)->default(0);
            $t->decimal('vl_liberado', 12, 2)->default(0);
            $t->decimal('vl_glosa', 12, 2)->default(0);
            $t->string('situacao', 10);
            $t->string('carteira', 30)->nullable();
            $t->string('beneficiario')->nullable();
            $t->string('medico')->nullable();
            // Ligação com a etapa 1 (derivada; refeita por "Religar", nunca altera os valores do demonstrativo).
            $t->string('ligacao', 10)->default('sem_rast');
            $t->unsignedBigInteger('rast_id')->nullable();
            $t->unsignedBigInteger('conferencia_item_id')->nullable();
            $t->integer('duracao_min')->nullable();
            $t->integer('duracao_esperada_min')->nullable();
            $t->boolean('alerta_tempo')->default(false);
            // O nome completo do demonstrativo não é o do paciente do Klingo que a etapa 1 pareou a esta guia.
            $t->boolean('pessoa_diferente')->default(false);
            // A mesma guia aparece em mais de uma linha da remessa.
            $t->boolean('guia_repetida')->default(false);
            $t->index(['remessa_id', 'situacao']);
            $t->index(['remessa_id', 'guia']);
            $t->index(['remessa_id', 'item_codigo']);
        });

        Schema::create('demonstrativo_motivos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('demonstrativo_itens')->cascadeOnDelete();
            $t->string('tipo', 12)->default('ocorrencia');
            $t->string('codigo', 20)->nullable();
            $t->text('descricao')->nullable();
            $t->index('codigo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demonstrativo_motivos');
        Schema::dropIfExists('demonstrativo_itens');
        Schema::dropIfExists('demonstrativo_remessas');
    }
};

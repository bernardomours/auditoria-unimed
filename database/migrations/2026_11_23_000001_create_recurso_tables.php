<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Seção «PG RECURSO DE GLOSAS» do demonstrativo em PDF: recursos de glosas de competências anteriores que a Unimed
        // pagou (ou não) agora. Uma remessa = um prestador numa competência do demonstrativo, versionada pelo conteúdo
        // como as remessas do demonstrativo de produção (reemissão vira nova versão; a anterior fica).
        Schema::create('recurso_remessas', function (Blueprint $t) {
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
            $t->char('conteudo_sha256', 64);
            $t->unsignedInteger('itens')->default(0);
            $t->unsignedInteger('guias')->default(0);
            $t->decimal('vl_apresentado', 14, 2)->default(0);
            $t->decimal('vl_liberado', 14, 2)->default(0);
            // Datas dos recursos (a data que a Unimed põe em cada linha da seção), não a dos atendimentos.
            $t->date('dt_inicio')->nullable();
            $t->date('dt_fim')->nullable();
            $t->json('resumo')->nullable();
            $t->foreignId('importado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['unidade_id', 'competencia', 'versao']);
            $t->index(['unidade_id', 'competencia', 'vigente']);
        });

        // Só fatos do arquivo. A ligação com a glosa original (pela guia) é derivada e calculada ao abrir a tela: assim
        // ela nunca fica velha quando o demonstrativo da competência da glosa é importado depois do recurso.
        Schema::create('recurso_itens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('remessa_id')->constrained('recurso_remessas')->cascadeOnDelete();
            $t->unsignedInteger('linha');
            $t->string('guia', 30);
            $t->string('conta', 30)->nullable();
            $t->string('item_descricao')->nullable();
            $t->date('dt_item')->nullable();
            $t->decimal('qt_item', 10, 4)->default(0);
            $t->decimal('vl_apresentado', 12, 2)->default(0);
            $t->decimal('vl_liberado', 12, 2)->default(0);
            $t->decimal('vl_glosa', 12, 2)->default(0);
            $t->decimal('prorata', 12, 2)->default(0);
            $t->string('situacao', 14);
            $t->string('beneficiario')->nullable();
            $t->index(['remessa_id', 'guia']);
            $t->index(['remessa_id', 'situacao']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurso_itens');
        Schema::dropIfExists('recurso_remessas');
    }
};

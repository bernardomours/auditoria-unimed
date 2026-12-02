<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo dos códigos de glosa da Unimed. O código e a descrição vêm do demonstrativo; a avaliação
        // (cabe recurso? causa mais comum? orientação) é da gerência e nasce em branco, "a avaliar": o sistema
        // não decide regra de negócio por conta própria.
        Schema::create('glosa_motivos', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 20)->unique();
            $t->text('descricao')->nullable();
            $t->string('cabe_recurso', 10)->nullable();
            $t->string('causa', 20)->nullable();
            $t->text('orientacao')->nullable();
            $t->foreignId('avaliado_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('avaliado_em')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('glosa_motivos');
    }
};

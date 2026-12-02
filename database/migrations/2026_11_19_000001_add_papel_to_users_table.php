<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'papel')) {
            return;
        }

        // Quem entrar daqui em diante nasce com o menor acesso (gerencia).
        Schema::table('users', function (Blueprint $table) {
            $table->string('papel', 20)->default('gerencia')->after('password');
        });

        // Os usuários que já existem foram criados por quem administra o sistema
        // (auditoria:usuario): viram admin, senão ninguém conseguiria abrir a tela de usuários.
        DB::table('users')->update(['papel' => 'admin']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'papel')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('papel');
            });
        }
    }
};

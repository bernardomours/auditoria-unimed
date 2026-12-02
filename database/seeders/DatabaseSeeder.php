<?php

namespace Database\Seeders;

use App\Enums\Papel;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ReferenciaSeeder::class);

        // Usuário de desenvolvimento, só em ambiente local e só se o .env trouxer e-mail e senha.
        // Em produção o acesso é criado por: php artisan auditoria:usuario {email}
        $email = env('AUDITORIA_USER_EMAIL');
        $senha = env('AUDITORIA_USER_PASSWORD');
        if (app()->environment('local') && $email && $senha) {
            $usuario = User::firstOrNew(['email' => $email]);
            $usuario->name = 'Acesso local';
            $usuario->password = $senha;
            $usuario->papel = Papel::Admin;
            $usuario->save();
        }
    }
}

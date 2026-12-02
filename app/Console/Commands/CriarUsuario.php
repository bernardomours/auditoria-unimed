<?php

namespace App\Console\Commands;

use App\Enums\Papel;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CriarUsuario extends Command
{
    protected $signature = 'auditoria:usuario {email : E-mail de acesso} {--nome= : Nome exibido} {--papel= : admin ou gerencia (usuário novo: admin; usuário existente: mantém o atual)}';

    protected $description = 'Cria (ou troca a senha/o papel de) um usuário de acesso ao sistema de auditoria';

    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        if (Validator::make(['email' => $email], ['email' => 'email'])->fails()) {
            $this->error('E-mail inválido.');

            return self::FAILURE;
        }

        $papel = null;
        if ($this->option('papel') !== null) {
            $papel = Papel::tryFrom((string) $this->option('papel'));
            if ($papel === null) {
                $this->error('Papel inválido. Use admin ou gerencia.');

                return self::FAILURE;
            }
        }

        $senha = $this->secret('Senha (mínimo 12 caracteres)');
        if (! is_string($senha) || mb_strlen($senha) < 12) {
            $this->error('A senha precisa ter pelo menos 12 caracteres.');

            return self::FAILURE;
        }
        if ($senha !== $this->secret('Repita a senha')) {
            $this->error('As senhas não conferem.');

            return self::FAILURE;
        }

        $usuario = User::query()->firstOrNew(['email' => $email]);
        $existia = $usuario->exists;

        $usuario->name = $this->option('nome') ?: ($usuario->name ?: ucfirst(strstr($email, '@', true)));
        $usuario->password = $senha; // o cast "hashed" grava o hash
        // Este comando é o caminho de recuperação (e do primeiro acesso): sem --papel,
        // quem é novo nasce admin e quem já existe fica como está.
        $usuario->papel = $papel ?? ($existia ? $usuario->papel : Papel::Admin);
        $usuario->save();

        $this->info(($existia ? 'Usuário atualizado' : 'Usuário criado').' (papel: '.$usuario->papel->rotulo().').');

        return self::SUCCESS;
    }
}

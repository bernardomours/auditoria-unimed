<?php

namespace App\Enums;

enum Papel: string
{
    case Admin = 'admin';
    case Gerencia = 'gerencia';

    public function rotulo(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Gerencia => 'Gerência',
        };
    }

    public function descricao(): string
    {
        return match ($this) {
            self::Admin => 'Acessa tudo, inclusive a gestão de usuários.',
            self::Gerencia => 'Acessa tudo, menos a gestão de usuários.',
        };
    }

    /** Classe do selo na listagem. */
    public function tom(): string
    {
        return match ($this) {
            self::Admin => 'roxo',
            self::Gerencia => 'info',
        };
    }
}

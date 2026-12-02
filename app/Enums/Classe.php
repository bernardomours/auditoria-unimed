<?php

namespace App\Enums;

/**
 * Classe de procedimento: a chave que os dois sistemas têm em comum depois de traduzidos.
 * Klingo diz o procedimento por texto, a Unimed por código; ambos viram uma destas classes
 * pela tabela procedimento_mapa. Procedimento fora da tabela vira "DESC:<texto>" e nunca casa.
 */
enum Classe: string
{
    case AbaClinica = 'ABA_CLINICA';
    case AbaEscolar = 'ABA_ESCOLAR';
    case AbaDomiciliar = 'ABA_DOMICILIAR';
    case DenverClinica = 'DENVER_CLINICA';
    case DenverDomiciliar = 'DENVER_DOMICILIAR';
    case Psicomotricidade = 'PSICOMOTRICIDADE';
    case Psicopedagogia = 'PSICOPEDAGOGIA';
    case Fonoaudiologia = 'FONOAUDIOLOGIA';

    public function rotulo(): string
    {
        return match ($this) {
            self::AbaClinica => 'ABA · Clínica',
            self::AbaEscolar => 'ABA · Escolar',
            self::AbaDomiciliar => 'ABA · Domiciliar',
            self::DenverClinica => 'Denver · Clínica',
            self::DenverDomiciliar => 'Denver · Domiciliar',
            self::Psicomotricidade => 'Psicomotricidade',
            self::Psicopedagogia => 'Psicopedagogia',
            self::Fonoaudiologia => 'Fonoaudiologia',
        };
    }

    public static function rotuloDe(?string $classe): string
    {
        if ($classe === null || $classe === '') {
            return '—';
        }
        if (str_starts_with($classe, 'DESC:')) {
            return 'Sem mapeamento: '.substr($classe, 5);
        }

        return self::tryFrom($classe)?->rotulo() ?? $classe;
    }

    /**
     * Minutos esperados por sessão: ABA e Denver 60, demais 40 (regra da plataforma para convênio que não é Humana).
     * Medido na rastreabilidade de 2026: ABA ~56 min, Denver ~55-62, fono e psicopedagogia ~33, psicomotricidade ~33.
     */
    public static function minutosPorSessao(?string $classe): int
    {
        return $classe !== null && (str_starts_with($classe, 'ABA') || str_starts_with($classe, 'DENVER')) ? 60 : 40;
    }

    public static function mapeada(?string $classe): bool
    {
        return $classe !== null && self::tryFrom($classe) !== null;
    }
}

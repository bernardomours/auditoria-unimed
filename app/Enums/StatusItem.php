<?php

namespace App\Enums;

enum StatusItem: string
{
    case Confirmado = 'confirmado';
    case ProfissionalDiferente = 'profissional_diferente';
    case QtdDiverge = 'qtd_diverge';
    case ProcedimentoDiferente = 'procedimento_diferente';
    case NaoRegistrado = 'nao_registrado';
    case Pendente = 'pendente';
    case SemArquivo = 'sem_arquivo';
    case SemKlingo = 'sem_klingo';
    case Indeterminado = 'indeterminado';

    public function rotulo(): string
    {
        return match ($this) {
            self::Confirmado => 'Confirmado',
            self::ProfissionalDiferente => 'Profissional diferente',
            self::QtdDiverge => 'Quantidade diverge',
            self::ProcedimentoDiferente => 'Procedimento diferente',
            self::NaoRegistrado => 'Não registrado',
            self::Pendente => 'Pendente',
            self::SemArquivo => 'Sem arquivo do dia',
            self::SemKlingo => 'Sem lançamento no Klingo',
            self::Indeterminado => 'Indeterminado',
        };
    }

    public function descricao(): string
    {
        return match ($this) {
            self::Confirmado => 'Atendimento do Klingo encontrado na rastreabilidade, com a mesma quantidade.',
            self::ProfissionalDiferente => 'Encontrado, mas a Unimed registrou outro profissional.',
            self::QtdDiverge => 'Encontrado, mas com número de sessões diferente.',
            self::ProcedimentoDiferente => 'Encontrado, mas em outro procedimento ou ambiente (muda o valor).',
            self::NaoRegistrado => 'No Klingo, sem guia na rastreabilidade mesmo após o prazo de espera.',
            self::Pendente => 'No Klingo, ainda dentro do prazo de espera pela rastreabilidade.',
            self::SemArquivo => 'No Klingo, mas não há rastreabilidade importada para o dia: não dá para concluir.',
            self::SemKlingo => 'Guia registrada pela Unimed sem atendimento correspondente no Klingo.',
            self::Indeterminado => 'Mais de um paciente combina com o nome truncado: precisa de decisão humana.',
        };
    }

    /** Sufixo da classe CSS que dá a cor (a cor nunca é o único sinal: o rótulo está sempre escrito). */
    public function tom(): string
    {
        return match ($this) {
            self::Confirmado => 'ok',
            self::ProfissionalDiferente, self::QtdDiverge, self::ProcedimentoDiferente => 'aviso',
            self::NaoRegistrado => 'erro',
            self::Pendente => 'info',
            self::SemArquivo => 'neutro',
            self::SemKlingo => 'roxo',
            self::Indeterminado => 'ambar',
        };
    }

    /** @return list<self> */
    public static function divergencias(): array
    {
        return [self::ProfissionalDiferente, self::QtdDiverge, self::ProcedimentoDiferente];
    }

    /** Ordem de apresentação: do mais grave para o resolvido. */
    public static function ordenados(): array
    {
        return [
            self::NaoRegistrado, self::SemKlingo, self::Indeterminado, self::QtdDiverge,
            self::ProcedimentoDiferente, self::ProfissionalDiferente, self::Pendente,
            self::SemArquivo, self::Confirmado,
        ];
    }
}

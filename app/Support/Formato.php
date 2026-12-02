<?php

namespace App\Support;

use DateTimeImmutable;

/** Formatação em português do Brasil para as telas e o CSV. */
final class Formato
{
    private const MESES = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    public static function moeda(?float $valor): string
    {
        if ($valor === null) {
            return '—';
        }
        $texto = 'R$ '.number_format(abs($valor), 2, ',', '.');

        return $valor < -0.004 ? '−'.$texto : $texto;
    }

    public static function numero(int|float|null $valor): string
    {
        return number_format((float) $valor, 0, ',', '.');
    }

    public static function percentual(?float $fracao, int $casas = 1): string
    {
        return $fracao === null ? '—' : number_format($fracao * 100, $casas, ',', '.').'%';
    }

    public static function data(?string $iso, string $formato = 'd/m/Y'): string
    {
        return $iso ? (new DateTimeImmutable($iso))->format($formato) : '—';
    }

    /** '2026-10' -> 'outubro de 2026' */
    public static function competencia(string $competencia): string
    {
        [$ano, $mes] = array_map('intval', explode('-', $competencia));

        return (self::MESES[$mes] ?? '?').' de '.$ano;
    }

    public static function diaSemana(string $iso): string
    {
        return ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'][(int) (new DateTimeImmutable($iso))->format('w')];
    }

    /** CSV aberto no Excel interpreta "=", "+", "-" e "@" no início como fórmula: neutraliza. */
    public static function textoCsv(?string $valor): string
    {
        $valor = (string) $valor;

        return preg_match('/^[=+\-@\t\r]/', $valor) ? "'".$valor : $valor;
    }
}

<?php

namespace App\Services\Auditoria;

use Illuminate\Support\Str;

/**
 * Funções puras de texto, data e número usadas pelos leitores e pelo motor.
 * Str::ascii() em vez de iconv //TRANSLIT: o iconv depende do locale do servidor.
 */
final class Normalizador
{
    public static function texto(?string $valor): string
    {
        $s = Str::ascii((string) $valor);

        return trim((string) preg_replace('/\s+/', ' ', mb_strtoupper($s)));
    }

    /** Texto do procedimento do Klingo, sem espaço em volta dos hifens ("PSICOLOGIA- ABA -" vira "PSICOLOGIA-ABA-"). */
    public static function procedimentoKlingo(?string $valor): string
    {
        return (string) preg_replace('/\s*-\s*/', '-', self::texto($valor));
    }

    public static function cabecalho(?string $valor): string
    {
        return self::texto(str_replace("\u{FEFF}", '', (string) $valor));
    }

    /** Aceita dd/mm/aaaa e aaaa-mm-dd, com ou sem hora. Devolve aaaa-mm-dd ou null. */
    public static function data(?string $valor): ?string
    {
        $v = trim((string) $valor);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})#', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return "$m[3]-$m[2]-$m[1]";
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "$m[1]-$m[2]-$m[3]";
        }

        return null;
    }

    /** Competência como "AAAA-MM". Aceita "2026-08-01", "2026-08", "08/2026" e "01/08/2026". Inválida vira null. */
    public static function competencia(?string $valor): ?string
    {
        $v = trim((string) $valor);
        if (preg_match('#^(\d{4})-(0[1-9]|1[0-2])(?:-\d{2})?$#', $v, $m)) {
            return "$m[1]-$m[2]";
        }
        if (preg_match('#^(0?[1-9]|1[0-2])/(\d{4})$#', $v, $m)) {
            return sprintf('%s-%02d', $m[2], (int) $m[1]);
        }
        $dia = self::data($v);

        return $dia !== null ? substr($dia, 0, 7) : null;
    }

    /** Aceita dd/mm/aaaa hh:mm[:ss] e aaaa-mm-dd hh:mm[:ss]. Devolve aaaa-mm-dd hh:mm:ss ou null. */
    public static function dataHora(?string $valor): ?string
    {
        $v = trim((string) $valor);
        $dia = self::data($v);
        if ($dia === null) {
            return null;
        }
        if (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*$/', $v, $m)) {
            return sprintf('%s %02d:%02d:%02d', $dia, (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
        }

        return $dia.' 00:00:00';
    }

    /** "1.234,50" -> 1234.5; "180,00" -> 180.0. Vazio ou inválido vira 0. */
    public static function decimal(?string $valor): float
    {
        $v = trim((string) $valor);
        if ($v === '') {
            return 0.0;
        }
        $v = preg_replace('/[^\d,.\-]/', '', $v);
        if (str_contains($v, ',')) {
            $v = str_replace('.', '', $v);
            $v = str_replace(',', '.', $v);
        }

        return is_numeric($v) ? (float) $v : 0.0;
    }

    public static function inteiro(?string $valor): int
    {
        return (int) round(self::decimal($valor));
    }
}

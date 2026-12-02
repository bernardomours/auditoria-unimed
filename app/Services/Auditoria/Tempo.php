<?php

namespace App\Services\Auditoria;

use App\Enums\Classe;

/**
 * Regra do "tempo muito curto", num lugar só: a conferência (etapa 1) e a ligação do demonstrativo (etapa 2) a usam,
 * para o alerta de uma não divergir do outro. Medida contra o demonstrativo de jan–ago/2026 (19.531 guias): as 208
 * glosas CM107 (tempo de execução insuficiente) têm todas duração ≤ 2,5% do esperado; com 50% o alerta pega as mesmas
 * 208 e erra em 56 guias que a Unimed não glosou.
 */
final class Tempo
{
    /** Sessão que dura menos que esta fração do tempo esperado é alertada. */
    public const FRACAO_MINIMA = 0.5;

    /** Minutos entre check-in e check-out; nulo se faltar um dos dois ou se o check-out não for posterior. */
    public static function duracaoMin(?string $checkin, ?string $checkout): ?int
    {
        if (! $checkin || ! $checkout) {
            return null;
        }
        $segundos = strtotime($checkout) - strtotime($checkin);

        return $segundos > 0 ? intdiv($segundos, 60) : null;
    }

    public static function esperadaMin(int $quant, ?string $classe): int
    {
        return $quant * Classe::minutosPorSessao($classe);
    }

    /** Sem check-out válido também é alerta: a Unimed não tem como medir a sessão. */
    public static function alerta(?int $duracaoMin, int $esperadaMin): bool
    {
        return $duracaoMin === null || $duracaoMin < $esperadaMin * self::FRACAO_MINIMA;
    }
}

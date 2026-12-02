<?php

namespace App\Services\Auditoria;

use App\Models\JanelaFaturamento;
use DateTimeImmutable;

/**
 * Competência e período dos atendimentos, pelo calendário oficial de produção médica da Unimed: a competência de
 * setembro/2026 reúne os atendimentos de 21/07 a 20/08 (a janela de «digitação pelo portal» e «importação XML/TISS») e
 * é paga em 02/11.
 *
 * Sem calendário cadastrado para a competência, vale a REGRA que os calendários de 2025 e 2026 seguem sem exceção (21 de
 * M-2 a 20 de M-1, pagamento dia 02 de M+2), marcada como `calendario = false` para a tela pedir conferência. Cair no mês
 * de calendário (como fazia antes) jogaria os atendimentos de 21/11/2026 em diante na competência errada.
 */
final class PeriodoDaCompetencia
{
    /** @return array{inicio: string, fim: string, pagamento: ?string, calendario: bool} datas em AAAA-MM-DD */
    public static function de(string $competencia): array
    {
        $janelas = JanelaFaturamento::query()->where('competencia', $competencia)->get();
        $portal = $janelas->filter(fn (JanelaFaturamento $j) => self::ehPortal($j->nome));
        if ($portal->isNotEmpty()) {
            return [
                'inicio' => $portal->map(fn (JanelaFaturamento $j) => $j->inicio->toDateString())->min(),
                'fim' => $portal->map(fn (JanelaFaturamento $j) => $j->fim->toDateString())->max(),
                'pagamento' => $janelas->filter(fn (JanelaFaturamento $j) => $j->pagamento_previsto !== null)->map(fn (JanelaFaturamento $j) => $j->pagamento_previsto->toDateString())->max(),
                'calendario' => true,
            ];
        }
        $mes = new DateTimeImmutable($competencia.'-01');

        return [
            'inicio' => $mes->modify('-2 months')->format('Y-m-21'),
            'fim' => $mes->modify('-1 month')->format('Y-m-20'),
            'pagamento' => $mes->modify('+2 months')->format('Y-m-02'),
            'calendario' => false,
        ];
    }

    /** Competência a que um dia de atendimento pertence: a janela do portal que o contém; sem calendário, a regra. */
    public static function competenciaDe(string $data): string
    {
        $j = JanelaFaturamento::query()->whereDate('inicio', '<=', $data)->whereDate('fim', '>=', $data)->orderBy('competencia')->get()
            ->first(fn (JanelaFaturamento $x) => self::ehPortal($x->nome));
        if ($j) {
            return $j->competencia;
        }
        $dia = new DateTimeImmutable($data);
        $primeiro = $dia->modify('first day of this month');

        return $primeiro->modify((int) $dia->format('j') >= 21 ? '+2 months' : '+1 month')->format('Y-m');
    }

    private static function ehPortal(string $nome): bool
    {
        return (bool) preg_match('/portal|xml/i', $nome);
    }
}

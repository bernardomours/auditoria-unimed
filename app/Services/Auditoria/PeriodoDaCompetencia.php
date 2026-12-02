<?php

namespace App\Services\Auditoria;

use App\Models\JanelaFaturamento;

/**
 * Competência e período dos atendimentos, pelo calendário oficial de produção médica da Unimed: a competência de
 * setembro/2026 reúne os atendimentos de 21/07 a 20/08 (a janela de «digitação pelo portal» e «importação XML/TISS») e
 * é paga em 02/11. Sem calendário cadastrado para a competência, vale o mês de calendário (comportamento antigo).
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

        return ['inicio' => $competencia.'-01', 'fim' => date('Y-m-t', strtotime($competencia.'-01')), 'pagamento' => null, 'calendario' => false];
    }

    /** Competência a que um dia de atendimento pertence (janela do portal que o contém); sem calendário, o mês. */
    public static function competenciaDe(string $data): string
    {
        $j = JanelaFaturamento::query()->whereDate('inicio', '<=', $data)->whereDate('fim', '>=', $data)->orderBy('competencia')->get()
            ->first(fn (JanelaFaturamento $x) => self::ehPortal($x->nome));

        return $j?->competencia ?? substr($data, 0, 7);
    }

    private static function ehPortal(string $nome): bool
    {
        return (bool) preg_match('/portal|xml/i', $nome);
    }
}

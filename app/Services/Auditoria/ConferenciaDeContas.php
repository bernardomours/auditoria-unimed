<?php

namespace App\Services\Auditoria;

/**
 * Prova de que a conferência não perdeu nem duplicou nada: roda em TODA execução, com os mesmos arrays que
 * o motor recebeu e os itens que ele devolveu. Mesmo espírito do "resíduo zero" da plataforma.
 *
 *  1. cada atendimento do Klingo aparece em exatamente um item;
 *  2. as sessões do Klingo somam o mesmo valor antes e depois;
 *  3. o valor do Klingo soma o mesmo (centavo a centavo);
 *  4. cada guia da rastreabilidade do período aparece em algum item, e nenhuma guia inventada;
 *  5. as sessões da Unimed somam o mesmo (as de nome ambíguo entram pelas guias candidatas).
 *
 * Isto prova que nada sumiu. Não prova que o PAREAMENTO está certo: isso é medido contra um gabarito
 * independente (nome completo da guia nas "guias não apresentadas") fora da aplicação.
 */
final class ConferenciaDeContas
{
    /**
     * @param  list<array<string, mixed>>  $klingo  entrada do motor
     * @param  list<array<string, mixed>>  $rast  entrada do motor
     * @param  list<array<string, mixed>>  $itens  saída do motor
     * @return list<array{nome: string, esperado: string, obtido: string, ok: bool, detalhe: ?string}>
     */
    public static function verificar(array $klingo, array $rast, array $itens): array
    {
        $contas = [];

        $idsK = array_map('strval', array_column($klingo, 'id'));
        $idsItens = array_map('strval', array_values(array_filter(array_column($itens, 'klingo_atendimento_id'), fn ($v) => $v !== null)));
        sort($idsK);
        sort($idsItens);
        $repetidos = array_keys(array_filter(array_count_values($idsItens), fn (int $n) => $n > 1));
        $faltam = array_diff($idsK, $idsItens);
        $contas[] = self::conta(
            'Cada atendimento do Klingo aparece uma vez',
            count($idsK), count($idsItens), $idsK === $idsItens,
            $idsK === $idsItens ? null : (count($faltam).' sumiram, '.count($repetidos).' repetidos'),
        );

        $sessoesK = array_sum(array_column($klingo, 'qtd'));
        $sessoesItens = array_sum(array_column($itens, 'qtd_klingo'));
        $contas[] = self::conta('Sessões do Klingo', $sessoesK, $sessoesItens, $sessoesK === $sessoesItens);

        $valorK = round(array_sum(array_column($klingo, 'valor')), 2);
        $valorItens = round(array_sum(array_map(fn ($v) => (float) ($v ?? 0), array_column($itens, 'valor_klingo'))), 2);
        $contas[] = self::conta('Valor do Klingo', number_format($valorK, 2, ',', '.'), number_format($valorItens, 2, ',', '.'), abs($valorK - $valorItens) < 0.005);

        $guiasR = array_values(array_unique(array_map('strval', array_column($rast, 'guia'))));
        $guiasI = [];
        foreach ($itens as $i) {
            foreach ($i['guias'] ?? [] as $g) {
                $guiasI[(string) $g] = true;
            }
        }
        $semItem = array_diff($guiasR, array_keys($guiasI));
        $inventadas = array_diff(array_keys($guiasI), $guiasR);
        $contas[] = self::conta(
            'Cada guia da Unimed aparece em algum item',
            count($guiasR), count($guiasI), $semItem === [] && $inventadas === [],
            ($semItem === [] && $inventadas === []) ? null : (count($semItem).' guias sem item (ex.: '.implode(', ', array_slice($semItem, 0, 3)).'), '.count($inventadas).' guias que não existem'),
        );

        $qtdPorGuia = [];
        foreach ($rast as $r) {
            $qtdPorGuia[(string) $r['guia']] = $r['qtd'];
        }
        $guiasAmbiguas = [];
        $sessoesU = 0;
        foreach ($itens as $i) {
            if ($i['status'] === 'indeterminado') {
                foreach ($i['guias'] ?? [] as $g) {
                    $guiasAmbiguas[(string) $g] = true;
                }
            } else {
                $sessoesU += $i['qtd_unimed'];
            }
        }
        foreach (array_keys($guiasAmbiguas) as $g) {
            $sessoesU += $qtdPorGuia[$g] ?? 0;
        }
        $sessoesR = array_sum($qtdPorGuia);
        $contas[] = self::conta('Sessões da Unimed', $sessoesR, $sessoesU, $sessoesR === $sessoesU);

        return $contas;
    }

    /** @param  list<array{ok: bool}>  $contas */
    public static function todasBatem(array $contas): bool
    {
        foreach ($contas as $c) {
            if (! $c['ok']) {
                return false;
            }
        }

        return true;
    }

    private static function conta(string $nome, int|string $esperado, int|string $obtido, bool $ok, ?string $detalhe = null): array
    {
        return ['nome' => $nome, 'esperado' => (string) $esperado, 'obtido' => (string) $obtido, 'ok' => $ok, 'detalhe' => $detalhe];
    }
}

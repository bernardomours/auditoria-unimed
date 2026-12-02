<?php

namespace App\Services\Auditoria;

use App\Models\DemonstrativoRemessa;
use Illuminate\Support\Facades\DB;

/**
 * Liga cada linha do demonstrativo à etapa 1 pela GUIA. Diferente do Klingo (que casa por nome), a guia é chave
 * exata: a mesma numeração está na rastreabilidade e no demonstrativo.
 *
 *   completa : a guia está na rastreabilidade E num atendimento do Klingo que a etapa 1 pareou (conferência mais recente);
 *   so_rast  : a Unimed registrou a guia, mas a etapa 1 não a ligou a nenhum atendimento do Klingo;
 *   sem_rast : a guia não está em nenhuma rastreabilidade importada (ou a etapa 1 ainda não rodou para o período).
 *
 * O resultado é derivado: nunca altera os valores do demonstrativo e pode ser refeito a qualquer momento.
 */
final class LigacaoPorGuia
{
    /** Situações da conferência que carregam um atendimento do Klingo pareado a guias da Unimed. */
    private const PAREADOS = ['confirmado', 'profissional_diferente', 'qtd_diverge', 'procedimento_diferente'];

    public const COLUNAS_PADRAO = [
        'ligacao' => 'sem_rast', 'rast_id' => null, 'conferencia_item_id' => null,
        'duracao_min' => null, 'duracao_esperada_min' => null, 'alerta_tempo' => false, 'pessoa_diferente' => false,
    ];

    /**
     * Colunas de um item do demonstrativo a partir da entrada do mapa da sua guia (ou nulo se a guia não está no mapa).
     * `pessoa_diferente` compara o nome COMPLETO do demonstrativo com o paciente do Klingo pareado pela etapa 1: é a
     * checagem independente de que a guia ligou a pessoa certa (a rastreabilidade só tem o nome truncado).
     *
     * @param  array<string, mixed>|null  $entrada
     * @return array<string, mixed>
     */
    public static function colunas(?array $entrada, ?string $beneficiario): array
    {
        if ($entrada === null) {
            return self::COLUNAS_PADRAO;
        }
        $paciente = $entrada['paciente_klingo'] ?? null;
        unset($entrada['paciente_klingo']);
        $entrada['pessoa_diferente'] = $paciente !== null && Nomes::mesmaPessoa($beneficiario, $paciente) === false;

        return $entrada;
    }

    /**
     * @param  list<string>  $guias
     * @return array{mapa: array<string, array<string, mixed>>, conferencias: list<int>}
     */
    public function mapear(int $unidadeId, array $guias, ?string $dtIni, ?string $dtFim): array
    {
        // Sempre texto: array_keys() devolve guia numérica como inteiro, e o MySQL compara coluna de texto com inteiro
        // convertendo a coluna (perde o índice e pode casar guias diferentes).
        $guias = array_values(array_unique(array_map('strval', array_filter($guias, fn ($g) => $g !== null && $g !== ''))));
        if ($guias === []) {
            return ['mapa' => [], 'conferencias' => []];
        }

        // Rastreabilidade: vale a guia do arquivo mais recente (importação de maior id), como na conferência.
        $rast = [];
        foreach (array_chunk($guias, 500) as $bloco) {
            $linhas = DB::table('rastreabilidade_guias as r')
                ->join('importacoes as i', 'i.id', '=', 'r.importacao_id')
                ->where('i.tipo', 'rastreabilidade')->where('i.unidade_id', $unidadeId)->whereIn('r.guia', $bloco)
                ->orderBy('r.importacao_id')->orderBy('r.linha')
                ->get(['r.id', 'r.guia', 'r.classe', 'r.quant', 'r.checkin', 'r.checkout']);
            foreach ($linhas as $l) {
                $rast[$l->guia] = $l;
            }
        }

        // Conferência da etapa 1: a mais recente de cada competência da unidade.
        $ultimas = [];
        foreach (DB::table('conferencias')->where('unidade_id', $unidadeId)->orderBy('id')->get(['id', 'operadora_id', 'competencia']) as $c) {
            $ultimas[$c->operadora_id.'|'.$c->competencia] = (int) $c->id;
        }
        $conferencias = array_values($ultimas);

        $pareados = [];
        if ($conferencias !== []) {
            $itens = DB::table('conferencia_itens')->whereIn('conferencia_id', $conferencias)
                ->whereNotNull('klingo_atendimento_id')->whereIn('status', self::PAREADOS)
                ->when($dtIni, fn ($q, $d) => $q->where('data', '>=', $d))->when($dtFim, fn ($q, $d) => $q->where('data', '<=', $d))
                ->get(['id', 'guias', 'paciente']);
            foreach ($itens as $i) {
                foreach (json_decode((string) $i->guias, true) ?: [] as $g) {
                    $pareados[(string) $g] = ['id' => (int) $i->id, 'paciente' => $i->paciente];
                }
            }
        }

        $mapa = [];
        foreach ($guias as $g) {
            $r = $rast[$g] ?? null;
            $c = $pareados[$g] ?? null;
            if ($r === null && $c === null) {
                continue;
            }
            $duracao = $r ? Tempo::duracaoMin($r->checkin, $r->checkout) : null;
            $esperada = $r ? Tempo::esperadaMin((int) $r->quant, $r->classe) : null;
            $mapa[$g] = [
                'ligacao' => $c !== null ? 'completa' : 'so_rast',
                'rast_id' => $r?->id,
                'conferencia_item_id' => $c['id'] ?? null,
                'duracao_min' => $duracao,
                'duracao_esperada_min' => $esperada,
                'alerta_tempo' => $r ? Tempo::alerta($duracao, (int) $esperada) : false,
                'paciente_klingo' => $c['paciente'] ?? null,
            ];
        }

        return ['mapa' => $mapa, 'conferencias' => $conferencias];
    }

    /** Refaz a ligação dos itens já gravados da remessa e devolve a contagem por situação. */
    public function religar(DemonstrativoRemessa $remessa): array
    {
        $guias = DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->whereNotNull('guia')->distinct()->pluck('guia')->map(fn ($g) => (string) $g)->all();
        ['mapa' => $mapa, 'conferencias' => $conferencias] = $this->mapear(
            $remessa->unidade_id, $guias, $remessa->dt_inicio?->toDateString(), $remessa->dt_fim?->toDateString(),
        );

        DB::transaction(function () use ($remessa, $mapa) {
            DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->update(self::COLUNAS_PADRAO);
            // Por item (não por guia): o nome do beneficiário é do item e entra na comparação de pessoa.
            DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->whereNotNull('guia')->orderBy('id')
                ->select(['id', 'guia', 'beneficiario'])->chunkById(500, function ($itens) use ($mapa) {
                    foreach ($itens as $i) {
                        if (isset($mapa[$i->guia])) {
                            DB::table('demonstrativo_itens')->where('id', $i->id)->update(self::colunas($mapa[$i->guia], $i->beneficiario));
                        }
                    }
                });
        });

        $stats = $this->contar($remessa->id);
        $resumo = $remessa->resumo ?? [];
        $resumo['ligacao'] = $stats + ['conferencias' => $conferencias];
        $remessa->forceFill(['resumo' => $resumo, 'ligado_em' => now()])->save();

        return $stats;
    }

    /** @return array{completa: int, so_rast: int, sem_rast: int, itens: int} */
    public function contar(int $remessaId): array
    {
        $porLigacao = DB::table('demonstrativo_itens')->where('remessa_id', $remessaId)->selectRaw('ligacao, count(*) as n')->groupBy('ligacao')->pluck('n', 'ligacao');
        $stats = ['completa' => (int) ($porLigacao['completa'] ?? 0), 'so_rast' => (int) ($porLigacao['so_rast'] ?? 0), 'sem_rast' => (int) ($porLigacao['sem_rast'] ?? 0)];
        $stats['itens'] = array_sum($stats);

        return $stats;
    }
}

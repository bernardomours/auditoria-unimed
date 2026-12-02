<?php

namespace App\Services\Auditoria;

use App\Models\DemonstrativoItem;
use App\Models\RecursoItem;
use App\Models\RecursoRemessa;
use Illuminate\Support\Collection;

/**
 * Liga cada recurso pago à GLOSA ORIGINAL, pela guia (chave exata), e confere o que dá para conferir sem inventar:
 * o valor do recurso contra o valor glosado, o nome do beneficiário contra o do demonstrativo da glosa, a conta e a
 * repetição da guia. O resultado é derivado e calculado ao abrir a tela, nunca gravado: assim ele nunca fica velho
 * quando o demonstrativo da competência da glosa é importado depois do recurso.
 *
 * A ambiguidade nunca é decidida: se a guia tem mais de uma glosa e nem a conta nem o valor desempatam, o recurso
 * fica «ambígua» e sem glosa ligada (mesma postura do cruzamento da etapa 1).
 */
final class ConferenciaDeRecursos
{
    /** Nenhuma glosa com esta guia nos demonstrativos importados da unidade. */
    public const SEM_GLOSA = 'sem_glosa';

    /** Exatamente uma glosa (ou uma só depois de a conta ou o valor desempatarem). */
    public const UNICA = 'unica';

    /** Mais de uma glosa da guia e nada que desempate. */
    public const AMBIGUA = 'ambigua';

    /** Rótulo curto, dica e tom de cada alerta que a tela pode mostrar. */
    public const ALERTAS = [
        'sem_glosa' => ['erro', 'sem glosa original', 'Nenhum demonstrativo importado desta unidade tem glosa nesta guia. Importe o demonstrativo da competência da glosa ou confira a guia.'],
        'ambigua' => ['erro', 'glosa ambígua', 'A guia tem mais de uma glosa nos demonstrativos e nem a conta nem o valor do recurso desempatam. Nenhuma foi escolhida.'],
        'valor_maior' => ['erro', 'recurso maior que a glosa', 'O valor do recurso (apresentado + liberado) é maior que o valor glosado na origem.'],
        'pessoa_diferente' => ['erro', 'pessoa diferente', 'O nome do beneficiário no recurso não é o do demonstrativo da glosa original.'],
        'repetida' => ['aviso', 'guia repetida', 'A mesma guia aparece em mais de uma linha de recurso (nesta ou em outra competência): confira se não foi paga em duplicidade.'],
        'valor_menor' => ['aviso', 'recurso menor que a glosa', 'O valor do recurso (apresentado + liberado) é menor que o valor glosado na origem: a clínica recorreu só de parte, ou parte não veio.'],
        'conta_diferente' => ['aviso', 'conta diferente', 'A conta do recurso não é a da glosa original.'],
    ];

    /**
     * @return list<array<string, mixed>> uma entrada por item de recurso, na ordem do arquivo
     */
    public function analisar(RecursoRemessa $remessa): array
    {
        /** @var Collection<int, RecursoItem> $itens */
        $itens = $remessa->itens()->orderBy('linha')->get();
        // Sempre texto: array_keys()/pluck de guia numérica pode virar inteiro, e o MySQL compara coluna de texto com
        // inteiro convertendo a coluna (perde o índice e pode casar guias diferentes).
        $guias = $itens->pluck('guia')->map(fn ($g) => (string) $g)->unique()->values()->all();
        $glosas = $this->glosasDasGuias($remessa->unidade_id, $guias);
        $emOutras = $this->guiasEmOutrasRemessas($remessa, $guias);
        $porGuia = $itens->countBy(fn (RecursoItem $i) => (string) $i->guia);

        $saida = [];
        foreach ($itens as $item) {
            $guia = (string) $item->guia;
            $candidatas = $glosas[$guia] ?? [];
            [$ligacao, $glosa] = $this->escolher($item, $candidatas);
            $recursado = $item->valorRecursado();

            $alertas = [];
            if ($ligacao === self::SEM_GLOSA) {
                $alertas[] = 'sem_glosa';
            } elseif ($ligacao === self::AMBIGUA) {
                $alertas[] = 'ambigua';
            }
            $valor = null;
            if ($glosa !== null) {
                $dif = round($recursado - $glosa->vl_glosa, 2);
                $valor = abs($dif) < 0.005 ? 'igual' : ($dif > 0 ? 'maior' : 'menor');
                if ($valor !== 'igual') {
                    $alertas[] = 'valor_'.$valor;
                }
                if (Nomes::mesmaPessoa($item->beneficiario, $glosa->beneficiario) === false) {
                    $alertas[] = 'pessoa_diferente';
                }
                if ($item->conta !== null && $glosa->conta !== null && $item->conta !== $glosa->conta) {
                    $alertas[] = 'conta_diferente';
                }
            }
            $repetidaEm = $emOutras[$guia] ?? [];
            $repetida = ($porGuia[$guia] ?? 0) > 1 || $repetidaEm !== [];
            if ($repetida) {
                $alertas[] = 'repetida';
            }

            $saida[] = [
                'item' => $item,
                'ligacao' => $ligacao,
                'glosa' => $glosa,
                'competencia_glosa' => $glosa?->competencia_glosa,
                'candidatas' => count($candidatas),
                'motivos' => $glosa ? $glosa->motivos->where('tipo', 'ocorrencia')->pluck('codigo')->filter()->unique()->values()->all() : [],
                'valor_recursado' => $recursado,
                'valor_glosa' => $glosa?->vl_glosa,
                'valor' => $valor,
                'repetida_em' => $repetidaEm,
                'alertas' => $alertas,
            ];
        }

        return $saida;
    }

    /**
     * Totais para os cartões e as origens dos recursos (de que competência e de que motivo vêm).
     *
     * @param  list<array<string, mixed>>  $analise
     * @return array<string, mixed>
     */
    public function resumir(RecursoRemessa $remessa, array $analise): array
    {
        $r = [
            'itens' => count($analise), 'guias' => count(array_unique(array_map(fn ($a) => (string) $a['item']->guia, $analise))),
            'apresentado' => 0.0, 'liberado' => 0.0, 'recursado' => 0.0,
            'glosa_ligada' => 0.0, 'liberado_ligado' => 0.0, 'ligados' => 0,
            'situacoes' => [RecursoItem::PAGO => 0, RecursoItem::PARCIAL => 0, RecursoItem::SEM_LIBERACAO => 0],
            'alertas' => array_fill_keys(array_keys(self::ALERTAS), 0), 'com_alerta' => 0, 'origens' => [],
        ];
        foreach ($analise as $a) {
            /** @var RecursoItem $i */
            $i = $a['item'];
            $r['apresentado'] += $i->vl_apresentado;
            $r['liberado'] += $i->vl_liberado;
            $r['recursado'] += $a['valor_recursado'];
            $r['situacoes'][$i->situacao] = ($r['situacoes'][$i->situacao] ?? 0) + 1;
            foreach ($a['alertas'] as $codigo) {
                $r['alertas'][$codigo]++;
            }
            if ($a['alertas'] !== []) {
                $r['com_alerta']++;
            }
            if ($a['glosa'] !== null) {
                $r['ligados']++;
                $r['glosa_ligada'] += $a['valor_glosa'];
                $r['liberado_ligado'] += $i->vl_liberado;
            }

            $competencia = $a['competencia_glosa'] ?? 'sem';
            $motivos = $a['motivos'] === [] ? '—' : implode(', ', $a['motivos']);
            $chave = $competencia.'|'.$motivos;
            $o = &$r['origens'][$chave];
            $o ??= ['competencia' => $a['competencia_glosa'], 'motivos' => $motivos, 'itens' => 0, 'glosa' => 0.0, 'liberado' => 0.0, 'sem_liberacao' => 0.0, 'atraso' => null];
            $o['itens']++;
            $o['glosa'] += (float) ($a['valor_glosa'] ?? 0);
            $o['liberado'] += $i->vl_liberado;
            $o['sem_liberacao'] += $i->situacao === RecursoItem::SEM_LIBERACAO ? $i->vl_apresentado : 0;
            $o['atraso'] = $a['competencia_glosa'] ? $this->mesesEntre($a['competencia_glosa'], $remessa->competencia) : null;
            unset($o);
        }
        foreach (['apresentado', 'liberado', 'recursado', 'glosa_ligada', 'liberado_ligado'] as $k) {
            $r[$k] = round($r[$k], 2);
        }
        uasort($r['origens'], fn (array $x, array $y) => ($y['glosa'] <=> $x['glosa']) ?: $y['itens'] <=> $x['itens']);
        $r['origens'] = array_values($r['origens']);

        return $r;
    }

    /** Diferença em meses entre duas competências «AAAA-MM» (b − a). */
    private function mesesEntre(string $a, string $b): int
    {
        [$ya, $ma] = array_map('intval', explode('-', $a));
        [$yb, $mb] = array_map('intval', explode('-', $b));

        return ($yb - $ya) * 12 + ($mb - $ma);
    }

    /**
     * @param  list<DemonstrativoItem>  $candidatas
     * @return array{0: string, 1: ?DemonstrativoItem}
     */
    private function escolher(RecursoItem $item, array $candidatas): array
    {
        if ($candidatas === []) {
            return [self::SEM_GLOSA, null];
        }
        if (count($candidatas) === 1) {
            return [self::UNICA, $candidatas[0]];
        }
        if ($item->conta !== null) {
            $porConta = array_values(array_filter($candidatas, fn (DemonstrativoItem $c) => $c->conta === $item->conta));
            if (count($porConta) === 1) {
                return [self::UNICA, $porConta[0]];
            }
            if ($porConta !== []) {
                $candidatas = $porConta;
            }
        }
        $porValor = array_values(array_filter($candidatas, fn (DemonstrativoItem $c) => abs($c->vl_glosa - $item->valorRecursado()) < 0.005));
        if (count($porValor) === 1) {
            return [self::UNICA, $porValor[0]];
        }

        return [self::AMBIGUA, null];
    }

    /**
     * Glosas (valor glosado > 0) das guias, nas remessas VIGENTES da unidade, da competência mais antiga para a mais nova.
     *
     * @param  list<string>  $guias
     * @return array<string, list<DemonstrativoItem>>
     */
    private function glosasDasGuias(int $unidadeId, array $guias): array
    {
        $por = [];
        foreach (array_chunk($guias, 500) as $bloco) {
            $linhas = DemonstrativoItem::query()
                ->join('demonstrativo_remessas as r', 'r.id', '=', 'demonstrativo_itens.remessa_id')
                ->where('r.unidade_id', $unidadeId)->where('r.vigente', true)
                ->whereIn('demonstrativo_itens.guia', $bloco)->where('demonstrativo_itens.vl_glosa', '>', 0)
                ->select('demonstrativo_itens.*', 'r.competencia as competencia_glosa')
                ->with('motivos')->orderBy('r.competencia')->orderBy('demonstrativo_itens.id')->get();
            foreach ($linhas as $l) {
                $por[(string) $l->guia][] = $l;
            }
        }

        return $por;
    }

    /**
     * Guias que também aparecem em recursos de outras competências (versões vigentes) da mesma unidade.
     *
     * @param  list<string>  $guias
     * @return array<string, list<string>> guia => competências
     */
    private function guiasEmOutrasRemessas(RecursoRemessa $remessa, array $guias): array
    {
        $por = [];
        foreach (array_chunk($guias, 500) as $bloco) {
            $linhas = RecursoItem::query()
                ->join('recurso_remessas as r', 'r.id', '=', 'recurso_itens.remessa_id')
                ->where('r.unidade_id', $remessa->unidade_id)->where('r.vigente', true)->where('r.id', '!=', $remessa->id)
                ->whereIn('recurso_itens.guia', $bloco)
                ->get(['recurso_itens.guia', 'r.competencia']);
            foreach ($linhas as $l) {
                $por[(string) $l->guia][] = $l->competencia;
            }
        }

        return array_map(fn (array $c) => array_values(array_unique($c)), $por);
    }
}

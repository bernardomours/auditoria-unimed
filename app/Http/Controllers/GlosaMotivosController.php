<?php

namespace App\Http\Controllers;

use App\Models\GlosaMotivo;
use App\Services\Auditoria\CatalogoDeMotivos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Avaliação dos motivos de glosa. É da gerência decidir se um código cabe recurso; o sistema só guarda a decisão
 * (e quem a registrou) e a mostra na etapa 2. Admin e gerência acessam, como o resto do sistema.
 */
class GlosaMotivosController extends Controller
{
    public function index(CatalogoDeMotivos $catalogo): View
    {
        $catalogo->sincronizar();

        // Itens e valor de glosa de cada código nas remessas vigentes (um item com 2 motivos conta nos dois).
        $totais = DB::table('demonstrativo_motivos as m')
            ->join('demonstrativo_itens as d', 'd.id', '=', 'm.item_id')->join('demonstrativo_remessas as r', 'r.id', '=', 'd.remessa_id')
            ->where('r.vigente', true)->where('m.tipo', 'ocorrencia')->whereNotNull('m.codigo')
            ->groupBy('m.codigo')->selectRaw('m.codigo, count(*) as itens, sum(d.vl_glosa) as valor')->get()->keyBy(fn ($l) => (string) $l->codigo);

        $motivos = GlosaMotivo::query()->with('avaliador')->get()
            ->each(function (GlosaMotivo $m) use ($totais) {
                $t = $totais->get($m->codigo);
                $m->itens = (int) ($t->itens ?? 0);
                $m->valor = (float) ($t->valor ?? 0);
            })
            ->sort(fn (GlosaMotivo $a, GlosaMotivo $b) => [$b->valor, $b->itens, $a->codigo] <=> [$a->valor, $a->itens, $b->codigo])->values();

        return view('glosas.motivos', [
            'motivos' => $motivos,
            'avaliar' => $motivos->filter(fn (GlosaMotivo $m) => ! $m->avaliado()),
        ]);
    }

    public function update(Request $request, GlosaMotivo $motivo): RedirectResponse
    {
        $dados = $request->validate([
            'cabe_recurso' => ['nullable', 'string', Rule::in(array_keys(GlosaMotivo::CABE_RECURSO))],
            'causa' => ['nullable', 'string', Rule::in(array_keys(GlosaMotivo::CAUSAS))],
            'orientacao' => ['nullable', 'string', 'max:1000'],
        ], [
            'cabe_recurso.in' => 'Escolha uma das opções de «cabe recurso».',
            'causa.in' => 'Escolha uma das causas da lista.',
            'orientacao.max' => 'A orientação pode ter até 1000 caracteres.',
        ]);

        $motivo->forceFill([
            'cabe_recurso' => $dados['cabe_recurso'] ?? null,
            'causa' => $dados['causa'] ?? null,
            'orientacao' => isset($dados['orientacao']) ? trim($dados['orientacao']) : null,
            'avaliado_por' => $request->user()->id,
            'avaliado_em' => now(),
        ])->save();

        Log::info('Motivo de glosa avaliado', ['motivo' => $motivo->codigo, 'cabe_recurso' => $motivo->cabe_recurso, 'por' => $request->user()->id]);

        return redirect(route('glosas.motivos').'#m-'.$motivo->id)->with('ok', "Motivo {$motivo->codigo} salvo.");
    }
}

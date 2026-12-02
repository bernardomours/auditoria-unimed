<?php

namespace App\Http\Controllers;

use App\Enums\Classe;
use App\Models\JanelaFaturamento;
use App\Models\Operadora;
use App\Models\ProcedimentoMapa;
use App\Models\Unidade;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ConfiguracoesController extends Controller
{
    public function index(): View
    {
        return view('configuracoes.index', [
            'unidades' => Unidade::query()->orderBy('nome')->get(),
            'operadoras' => Operadora::query()->orderBy('nome')->get(),
            'mapa' => ProcedimentoMapa::query()->orderBy('classe')->orderBy('origem')->orderBy('chave')->get(),
            'janelas' => JanelaFaturamento::query()->with('operadora')->orderByDesc('competencia')->orderByDesc('fim')->limit(60)->get(),
            'classes' => Classe::cases(),
        ]);
    }

    public function salvarJanela(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'operadora_id' => ['required', 'exists:operadoras,id'],
            'competencia' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'nome' => ['required', 'string', 'max:120'],
            'inicio' => ['required', 'date'],
            'fim' => ['required', 'date', 'after_or_equal:inicio'],
            'pagamento_previsto' => ['nullable', 'date'],
        ], [
            'operadora_id.*' => 'Escolha a operadora.',
            'competencia.*' => 'Informe a competência.',
            'nome.*' => 'Dê um nome à janela (até 120 caracteres).',
            'inicio.*' => 'Informe o primeiro dia da janela.',
            'fim.required' => 'Informe o último dia da janela.',
            'fim.date' => 'Informe o último dia da janela.',
            'fim.after_or_equal' => 'O último dia não pode ser anterior ao primeiro.',
            'pagamento_previsto.date' => 'A data de pagamento previsto não é válida.',
        ]);

        JanelaFaturamento::create($dados);

        return redirect()->route('configuracoes')->with('ok', 'Janela cadastrada.');
    }

    public function removerJanela(JanelaFaturamento $janela): RedirectResponse
    {
        $janela->delete();

        return redirect()->route('configuracoes')->with('ok', 'Janela removida.');
    }
}

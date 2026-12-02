<?php

namespace App\Http\Controllers;

use App\Enums\Classe;
use App\Enums\StatusItem;
use App\Models\Conferencia;
use App\Models\DemonstrativoRemessa;
use App\Models\Importacao;
use App\Models\JanelaFaturamento;
use App\Models\Operadora;
use App\Models\Unidade;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ExecutorDeConferencia;
use App\Services\Auditoria\ImportadorDeArquivos;
use App\Services\Auditoria\LigacaoPorGuia;
use App\Services\Auditoria\PeriodoDaCompetencia;
use App\Support\Formato;
use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ConferenciaFaturamentoController extends Controller
{
    private const EXTENSOES = ['xls', 'xlsx', 'csv', 'tsv', 'txt', 'html', 'htm', 'pdf'];

    private const PRAZO_PADRAO = 3;

    public function index(Request $request): View
    {
        $unidades = Unidade::query()->orderBy('nome')->get();
        $operadoras = Operadora::query()->orderBy('nome')->get();
        $unidade = $unidades->firstWhere('id', (int) $request->query('unidade')) ?? $unidades->first();
        $operadora = $operadoras->firstWhere('id', (int) $request->query('operadora')) ?? $operadoras->first();
        abort_if(! $unidade || ! $operadora, 503, 'Dados de referência ausentes. Rode: php artisan db:seed --class=ReferenciaSeeder');

        $competencia = $this->competencia((string) $request->query('competencia'), $unidade);
        $periodo = PeriodoDaCompetencia::de($competencia);
        $compIni = $periodo['inicio'];
        $compFim = $periodo['fim'];
        // A Unimed registra com atraso: os arquivos diários dos 5 dias seguintes ao período também carregam atendimentos dele.
        $rastFim = (new DateTimeImmutable($compFim))->modify('+5 days')->format('Y-m-d');

        $janelas = JanelaFaturamento::query()->where('operadora_id', $operadora->id)->where('competencia', $competencia)->orderByDesc('fim')->get();
        $janelaId = (int) $request->query('janela');
        $janelaId = $janelas->contains('id', $janelaId) ? $janelaId : null;

        $base = array_filter([
            'unidade' => $unidade->id, 'operadora' => $operadora->id, 'competencia' => $competencia, 'janela' => $janelaId,
        ], fn ($v) => $v !== null);

        $versoesKlingo = Importacao::query()->with('importadoPor')->where('tipo', Importacao::KLINGO)->where('unidade_id', $unidade->id)
            ->where('periodo_fim', '>=', $compIni)->where('periodo_inicio', '<=', $compFim)->orderByDesc('id')->get();
        $versoesRast = Importacao::query()->with('importadoPor')->where('tipo', Importacao::RASTREABILIDADE)->where('unidade_id', $unidade->id)
            ->whereBetween('data_referencia', [$compIni, $rastFim])->orderByDesc('data_referencia')->orderByDesc('id')->get();

        $conferencias = Conferencia::query()->with('executor')->where('unidade_id', $unidade->id)->where('operadora_id', $operadora->id)
            ->where('competencia', $competencia)->orderByDesc('versao')->get();
        $conferencia = $conferencias->firstWhere('id', (int) $request->query('c')) ?? $conferencias->first();

        $dados = [
            'unidades' => $unidades, 'operadoras' => $operadoras, 'unidade' => $unidade, 'operadora' => $operadora,
            'competencia' => $competencia, 'periodo' => $periodo, 'janelas' => $janelas, 'janelaId' => $janelaId, 'base' => $base,
            'versoesKlingo' => $versoesKlingo, 'versoesRast' => $versoesRast, 'conferencias' => $conferencias,
            'conferencia' => $conferencia, 'prazoPadrao' => $conferencia?->prazo_dias ?? self::PRAZO_PADRAO,
            'statusOrdenados' => StatusItem::ordenados(),
        ];

        if ($conferencia) {
            $filtro = $this->filtro($request);
            $resumo = $conferencia->resumo;
            $itens = $this->consulta($conferencia, $filtro)
                ->orderByRaw($this->ordemPorGravidade())->orderBy('data')->orderBy('paciente')->orderBy('id')
                ->paginate(50)->withQueryString()->fragment('resultado');

            $dados += [
                'filtro' => $filtro, 'resumo' => $resumo, 'itens' => $itens,
                'kpis' => $this->kpis($resumo),
                'fita' => $this->fita($resumo, $filtro['dia'], fn (array $extra) => $this->url($base, $conferencia, $filtro, $extra)),
                'url' => fn (array $extra) => $this->url($base, $conferencia, $filtro, $extra),
                'versoesUsadasK' => Importacao::query()->whereIn('id', $conferencia->klingo_importacoes)->get(),
                'versoesUsadasR' => count($conferencia->rastreabilidade_importacoes),
            ];
        }

        return view('conferencia.index', $dados);
    }

    public function importar(Request $request, ImportadorDeArquivos $importador): RedirectResponse
    {
        @set_time_limit(300);
        $enviados = ['klingo' => Arr::wrap($request->file('klingo')), 'rastreabilidade' => Arr::wrap($request->file('rastreabilidade'))];
        validator($enviados, [
            'klingo' => ['array', 'max:20'],
            'klingo.*' => ['file', 'max:12288'],
            'rastreabilidade' => ['array', 'max:45'],
            'rastreabilidade.*' => ['file', 'max:12288'],
        ], [
            'klingo.max' => 'Envie até 20 arquivos do Klingo de uma vez.',
            'klingo.*.max' => 'Um dos arquivos do Klingo passa de 12 MB.',
            'klingo.*.file' => 'Não foi possível receber um dos arquivos do Klingo.',
            'rastreabilidade.max' => 'Envie até 45 arquivos de rastreabilidade de uma vez.',
            'rastreabilidade.*.max' => 'Um dos arquivos da rastreabilidade passa de 12 MB.',
            'rastreabilidade.*.file' => 'Não foi possível receber um dos arquivos da rastreabilidade.',
        ])->validate();

        $arquivos = [];
        foreach ($enviados['klingo'] as $arquivo) {
            $arquivos[] = [Importacao::KLINGO, $arquivo];
        }
        foreach ($enviados['rastreabilidade'] as $arquivo) {
            $arquivos[] = [Importacao::RASTREABILIDADE, $arquivo];
        }
        if ($arquivos === []) {
            return back()->withInput()->with('mensagens', [['nivel' => 'erro', 'texto' => 'Escolha ao menos um arquivo para importar.']]);
        }

        $mensagens = [];
        $primeira = null;
        foreach ($arquivos as [$tipo, $arquivo]) {
            $nome = $arquivo->getClientOriginalName();
            if (! in_array(strtolower($arquivo->getClientOriginalExtension()), self::EXTENSOES, true)) {
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: formato não aceito. Use CSV, TSV, XLS (tabela HTML do Klingo) ou TXT."];

                continue;
            }
            try {
                $r = $importador->importar($arquivo->getRealPath(), $nome, $tipo, $request->user()->id);
            } catch (ArquivoInvalido $e) {
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: ".$e->getMessage()];

                continue;
            } catch (Throwable $e) {
                report($e);
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: erro inesperado ao importar. O arquivo não foi gravado."];

                continue;
            }
            /** @var Importacao $imp */
            $imp = $r['importacao'];
            $rotulo = $tipo === Importacao::KLINGO ? 'Klingo' : 'Rastreabilidade';
            $mensagens[] = $r['novo']
                ? ['nivel' => 'ok', 'texto' => "«{$nome}» importado ({$rotulo}, {$imp->unidade->nome}, {$imp->linhas} linhas, {$imp->cobertura()})."]
                : ['nivel' => 'aviso', 'texto' => "«{$nome}» já tinha sido importado (mesmo conteúdo): reaproveitei a importação existente."];
            foreach ($imp->avisos ?? [] as $aviso) {
                $mensagens[] = ['nivel' => 'aviso', 'texto' => "«{$nome}»: {$aviso}"];
            }
            $primeira ??= $imp;
        }

        // Leva a tela para onde o arquivo importado está (unidade e mês vêm do arquivo, não de uma escolha).
        $destino = $request->only(['unidade', 'operadora', 'competencia', 'janela']);
        if ($primeira) {
            $mes = PeriodoDaCompetencia::competenciaDe($primeira->tipo === Importacao::KLINGO
                ? $primeira->periodo_fim->toDateString()
                : ($primeira->data_referencia ?? $primeira->periodo_fim)->toDateString());
            if ((int) ($destino['unidade'] ?? 0) !== $primeira->unidade_id || ($destino['competencia'] ?? '') !== $mes) {
                $destino['unidade'] = $primeira->unidade_id;
                $destino['competencia'] = $mes;
                unset($destino['janela']);
                $mensagens[] = ['nivel' => 'aviso', 'texto' => "Ajustei o contexto para {$primeira->unidade->nome} · ".Formato::competencia($mes).', onde o arquivo se encaixa.'];
            }
        }

        return redirect(route('conferencia', array_filter($destino)).'#importacao')->with('mensagens', $mensagens);
    }

    public function executar(Request $request, ExecutorDeConferencia $executor): RedirectResponse
    {
        $d = $request->validate([
            'unidade' => ['required', 'exists:unidades,id'],
            'operadora' => ['required', 'exists:operadoras,id'],
            'competencia' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'janela' => ['nullable', 'exists:janelas_faturamento,id'],
            'klingo' => ['required', 'array', 'min:1'],
            'klingo.*' => ['integer'],
            'rastreabilidade' => ['required', 'array', 'min:1'],
            'rastreabilidade.*' => ['integer'],
            'prazo' => ['required', 'integer', 'between:0,15'],
        ], [
            'klingo.required' => 'Escolha ao menos uma versão do Klingo.',
            'klingo.min' => 'Escolha ao menos uma versão do Klingo.',
            'rastreabilidade.required' => 'Escolha ao menos um arquivo da rastreabilidade.',
            'rastreabilidade.min' => 'Escolha ao menos um arquivo da rastreabilidade.',
            'prazo.*' => 'O prazo de espera deve ser de 0 a 15 dias.',
            'competencia.*' => 'Competência inválida.',
        ]);

        @set_time_limit(300);
        try {
            $conferencia = $executor->executar(
                Unidade::findOrFail($d['unidade']), Operadora::findOrFail($d['operadora']), $d['competencia'],
                ! empty($d['janela']) ? JanelaFaturamento::find($d['janela']) : null,
                $d['klingo'], $d['rastreabilidade'], (int) $d['prazo'], $request->user()->id,
            );
        } catch (ArquivoInvalido $e) {
            return back()->withInput()->with('mensagens', [['nivel' => 'erro', 'texto' => $e->getMessage()]]);
        }

        // A etapa 2 liga o demonstrativo à conferência mais recente da competência: refaz a ligação na hora, senão a tela
        // continuaria mostrando a ligação da execução anterior até alguém lembrar de clicar em «Religar».
        $religados = 0;
        foreach (DemonstrativoRemessa::query()->where('unidade_id', $d['unidade'])->where('competencia', $d['competencia'])->get() as $remessa) {
            try {
                app(LigacaoPorGuia::class)->religar($remessa);
                $religados++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $base = array_filter([
            'unidade' => $d['unidade'], 'operadora' => $d['operadora'], 'competencia' => $d['competencia'], 'janela' => $d['janela'] ?? null,
            'c' => $conferencia->id,
        ]);

        $resposta = redirect(route('conferencia', $base).'#resultado');

        return $religados > 0 ? $resposta->with('mensagens', [['nivel' => 'ok', 'texto' => 'A etapa 2 foi religada a esta conferência.']]) : $resposta;
    }

    public function exportar(Request $request, Conferencia $conferencia): StreamedResponse
    {
        $filtro = $this->filtro($request);
        $consulta = $this->consulta($conferencia, $filtro)->orderByRaw($this->ordemPorGravidade())->orderBy('data')->orderBy('paciente')->orderBy('id');
        $nome = sprintf('conferencia-%s-%s-v%d.csv', $conferencia->unidade->slug, $conferencia->competencia, $conferencia->versao);

        return response()->streamDownload(function () use ($consulta) {
            $saida = fopen('php://output', 'w');
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, ['Data', 'Situação', 'Paciente (Klingo)', 'Beneficiário (Unimed)', 'Procedimento (Klingo)', 'Procedimento (Unimed)',
                'Profissional', 'Sessões Klingo', 'Sessões Unimed', 'Valor Klingo', 'Diferença', 'Guias', 'ID atendimento', 'Sessão muito curta ou sem check-out', 'Observação'], ';', '"', '');
            $consulta->chunk(500, function ($itens) use ($saida) {
                foreach ($itens as $i) {
                    fputcsv($saida, [
                        $i->data->format('d/m/Y'), $i->status->rotulo(), Formato::textoCsv($i->paciente), Formato::textoCsv($i->beneficiario),
                        $i->classe ? Classe::rotuloDe($i->classe) : '', $i->classe_unimed ? Classe::rotuloDe($i->classe_unimed) : '',
                        Formato::textoCsv($i->profissional), $i->qtd_klingo, $i->qtd_unimed,
                        $i->valor_klingo === null ? '' : number_format($i->valor_klingo, 2, ',', ''),
                        $i->valor_diferenca === null ? '' : number_format($i->valor_diferenca, 2, ',', ''),
                        implode(', ', $i->guias ?? []), $i->id_atend, $i->alerta_tempo ? 'sim' : '', Formato::textoCsv($i->motivo),
                    ], ';', '"', '');
                }
            });
            fclose($saida);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Mês do contexto: o pedido, senão o do último arquivo do Klingo da unidade, senão o mês atual. */
    private function competencia(string $pedida, Unidade $unidade): string
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $pedida)) {
            return $pedida;
        }
        $ultimo = Importacao::query()->where('tipo', Importacao::KLINGO)->where('unidade_id', $unidade->id)->orderByDesc('periodo_fim')->first();

        return PeriodoDaCompetencia::competenciaDe(($ultimo?->periodo_fim ?? now())->toDateString());
    }

    /** @return array{status: ?string, dia: ?string, q: ?string, tempo: bool} */
    private function filtro(Request $request): array
    {
        $status = StatusItem::tryFrom((string) $request->query('status'));
        $dia = (string) $request->query('dia');
        $busca = trim(mb_substr((string) $request->query('q'), 0, 80));

        return [
            'status' => $status?->value,
            'dia' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia) ? $dia : null,
            'q' => $busca !== '' ? $busca : null,
            'tempo' => $request->boolean('tempo'),
        ];
    }

    private function consulta(Conferencia $conferencia, array $filtro): HasMany
    {
        return $conferencia->itens()
            ->when($filtro['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($filtro['dia'], fn ($q, $d) => $q->where('data', $d))
            ->when($filtro['tempo'], fn ($q) => $q->where('alerta_tempo', true))
            ->when($filtro['q'], function ($q, $texto) {
                $like = '%'.addcslashes($texto, '%_\\').'%';
                $q->where(fn ($w) => $w->where('paciente', 'like', $like)->orWhere('beneficiario', 'like', $like)
                    ->orWhere('profissional', 'like', $like)->orWhere('guias', 'like', $like)->orWhere('id_atend', 'like', $like));
            });
    }

    /** Do mais grave para o resolvido. Só entram constantes do enum, nunca texto vindo da requisição. */
    private function ordemPorGravidade(): string
    {
        $casos = collect(StatusItem::ordenados())->map(fn (StatusItem $s, int $i) => "WHEN '{$s->value}' THEN {$i}")->implode(' ');

        return "CASE status {$casos} ELSE 99 END";
    }

    private function url(array $base, Conferencia $conferencia, array $filtro, array $extra): string
    {
        $params = array_merge($base, ['c' => $conferencia->id], array_filter($filtro, fn ($v) => $v !== null && $v !== false), $extra);
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '' && $v !== false);

        return route('conferencia', $params).'#resultado';
    }

    private function kpis(array $resumo): array
    {
        $p = $resumo['por_status'];
        $divergencias = array_map(fn (StatusItem $s) => $p[$s->value], StatusItem::divergencias());

        return [
            'faturado_valor' => $resumo['klingo']['valor'],
            'faturado_sessoes' => $resumo['klingo']['sessoes'],
            'faturado_linhas' => $resumo['klingo']['linhas'],
            'taxa' => $resumo['taxa_confirmacao'],
            'confirmado_valor' => $p['confirmado']['valor_klingo'],
            'confirmado_sessoes' => $p['confirmado']['sessoes_klingo'],
            'sem_guia_valor' => $p['nao_registrado']['valor_diferenca'],
            'sem_guia_sessoes' => $p['nao_registrado']['sessoes_klingo'],
            'pendente_valor' => $p['pendente']['valor_diferenca'],
            'pendente_sessoes' => $p['pendente']['sessoes_klingo'],
            'sem_arquivo_valor' => $p['sem_arquivo']['valor_diferenca'],
            'sem_arquivo_sessoes' => $p['sem_arquivo']['sessoes_klingo'],
            'so_unimed_guias' => $p['sem_klingo']['itens'],
            'so_unimed_sessoes' => $p['sem_klingo']['sessoes_unimed'],
            'so_unimed_valor' => abs($p['sem_klingo']['valor_diferenca']),
            'diverg_itens' => array_sum(array_column($divergencias, 'itens')),
            'diverg_valor' => round(array_sum(array_column($divergencias, 'valor_diferenca')), 2),
            'indeterminados' => $p['indeterminado']['itens'],
            'alerta_tempo' => $resumo['alerta_tempo'],
        ];
    }

    /** Um traço por dia do período, com a cor e a altura já resolvidas para a view. */
    private function fita(array $resumo, ?string $diaSelecionado, callable $url): array
    {
        [$ini, $fim] = $resumo['periodo'];
        $porDia = collect($resumo['dias'])->keyBy('data');
        $maximo = max(1, (int) $porDia->max('klingo_sessoes'));
        $dias = new DatePeriod(new DateTimeImmutable($ini), new DateInterval('P1D'), (new DateTimeImmutable($fim))->modify('+1 day'));

        $fita = [];
        foreach ($dias as $dia) {
            $iso = $dia->format('Y-m-d');
            $d = $porDia->get($iso, ['tem_arquivo' => false, 'klingo_sessoes' => 0, 'unimed_sessoes' => 0, 'problemas' => 0]);
            $numero = (int) $dia->format('j');
            $classe = match (true) {
                $d['klingo_sessoes'] === 0 && ! $d['tem_arquivo'] => 'is-vazio',
                ! $d['tem_arquivo'] => 'is-sem-arquivo',
                $d['problemas'] > 0 => 'is-ocorrencia',
                $d['klingo_sessoes'] === 0 && $d['unimed_sessoes'] === 0 => 'is-vazio',
                default => '',
            };
            $titulo = Formato::data($iso, 'd/m').' ('.Formato::diaSemana($iso).') · Klingo: '.$d['klingo_sessoes'].' sessões'
                .($d['tem_arquivo'] ? ' · Unimed: '.$d['unimed_sessoes'].' · '.($d['problemas'] === 0 ? 'sem ocorrências' : $d['problemas'].' ocorrência(s)') : ' · sem rastreabilidade importada');
            $fita[] = [
                'data' => $iso, 'numero' => $numero, 'semana' => Formato::diaSemana($iso), 'classe' => $classe,
                'altura' => $d['klingo_sessoes'] > 0 ? max(4, (int) round($d['klingo_sessoes'] / $maximo * 100)) : 2,
                'titulo' => $titulo, 'selecionado' => $iso === $diaSelecionado,
                'mostra' => $numero === 1 || $numero % 5 === 0 || $iso === $fim,
                'url' => $url(['dia' => $iso === $diaSelecionado ? null : $iso, 'page' => null]),
            ];
        }

        return $fita;
    }
}

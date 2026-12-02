<?php

namespace App\Http\Controllers;

use App\Models\DemonstrativoItem;
use App\Models\DemonstrativoRemessa;
use App\Models\GlosaMotivo;
use App\Models\Unidade;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Services\Auditoria\ImportadorDeRecursos;
use App\Services\Auditoria\LigacaoPorGuia;
use App\Services\Auditoria\MotivosDeGlosa;
use App\Services\Auditoria\SemRecursos;
use App\Support\Formato;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Etapa 2: demonstrativo da Unimed (apresentado, glosado, liberado) ligado à etapa 1 pela guia. */
class GlosasController extends Controller
{
    private const EXTENSOES = ['xls', 'csv', 'tsv', 'txt', 'pdf'];

    public function index(Request $request): View
    {
        $unidades = Unidade::query()->orderBy('nome')->get();
        $unidade = $unidades->firstWhere('id', (int) $this->texto($request, 'unidade')) ?? $unidades->first();
        abort_if(! $unidade, 503, 'Dados de referência ausentes. Rode: php artisan db:seed --class=ReferenciaSeeder');

        $competencias = DemonstrativoRemessa::query()->where('unidade_id', $unidade->id)->where('vigente', true)->orderByDesc('competencia')->get();
        $competencia = $this->texto($request, 'competencia');
        $competencia = $competencias->contains('competencia', $competencia) ? $competencia : $competencias->first()?->competencia;

        $versoes = $competencia
            ? DemonstrativoRemessa::query()->with('importadoPor')->where('unidade_id', $unidade->id)->where('competencia', $competencia)->orderByDesc('versao')->get()
            : collect();
        $remessa = $versoes->firstWhere('versao', (int) $this->texto($request, 'v')) ?? $versoes->firstWhere('vigente', true) ?? $versoes->first();

        $base = array_filter(['unidade' => $unidade->id, 'competencia' => $competencia, 'v' => $remessa && ! $remessa->vigente ? $remessa->versao : null], fn ($v) => $v !== null);
        $dados = ['unidades' => $unidades, 'unidade' => $unidade, 'competencias' => $competencias, 'competencia' => $competencia, 'versoes' => $versoes, 'remessa' => $remessa, 'base' => $base];

        if ($remessa) {
            $filtro = $this->filtro($request);
            $itens = $this->consulta($remessa, $filtro)->orderByDesc('demonstrativo_itens.vl_glosa')->orderBy('demonstrativo_itens.dt_item')->orderBy('demonstrativo_itens.id')
                ->with('motivos')->paginate(50)->withQueryString()->fragment('itens');
            $dados += [
                'filtro' => $filtro, 'itens' => $itens,
                'url' => fn (array $extra) => $this->url($base, $filtro, $extra),
                'situacoes' => $this->situacoes($remessa),
                'motivos' => $this->motivos($remessa),
                'procedimentos' => $this->procedimentos($remessa),
                'profissionais' => $this->profissionais($remessa),
                'ligacao' => app(LigacaoPorGuia::class)->contar($remessa->id),
                'semProfissional' => ! DemonstrativoItem::query()->where('remessa_id', $remessa->id)->whereNotNull('medico')->exists(),
                'alerta' => $this->alertaDeTempo($remessa),
                'valor' => $this->valorKlingo($remessa),
                'pessoasDiferentes' => DemonstrativoItem::query()->where('remessa_id', $remessa->id)->where('pessoa_diferente', true)->count(),
                'guiasRepetidas' => DemonstrativoItem::query()->where('remessa_id', $remessa->id)->where('guia_repetida', true)->count(),
            ];
        }

        return view('glosas.index', $dados);
    }

    public function importar(Request $request, ImportadorDeDemonstrativo $importador): RedirectResponse
    {
        $arquivos = Arr::wrap($request->file('demonstrativo'));
        validator(['demonstrativo' => $arquivos, 'competencia_filtro' => $request->input('competencia_filtro')], [
            'demonstrativo' => ['required', 'array', 'max:20'],
            'demonstrativo.*' => ['file', 'max:81920'],
            'competencia_filtro' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ], [
            'demonstrativo.required' => 'Escolha o arquivo do demonstrativo.',
            'demonstrativo.max' => 'Envie até 20 demonstrativos de uma vez.',
            'demonstrativo.*.max' => 'Um dos arquivos passa de 80 MB.',
            'demonstrativo.*.file' => 'Não foi possível receber um dos arquivos. Se for grande, confira o limite de upload do servidor.',
            'competencia_filtro.regex' => 'Competência inválida.',
        ])->validate();

        $mensagens = [];
        $destino = null;
        foreach ($arquivos as $arquivo) {
            $nome = $arquivo->getClientOriginalName();
            if (! in_array(strtolower($arquivo->getClientOriginalExtension()), self::EXTENSOES, true)) {
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: formato não aceito. Use o PDF, o .xls em texto da Unimed, CSV ou TSV."];

                continue;
            }
            try {
                $r = $importador->importar($arquivo->getRealPath(), $nome, $request->user()->id, $request->input('competencia_filtro') ?: null);
            } catch (ArquivoInvalido $e) {
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: ".$e->getMessage()];

                continue;
            } catch (Throwable $e) {
                report($e);
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: erro inesperado ao importar. Nada deste arquivo foi gravado."];

                continue;
            }
            foreach ($r['remessas'] as $x) {
                $rotulo = Formato::competencia($x['competencia']).' · '.($x['unidade'] ?? 'prestador '.$x['prestador']);
                $mensagens[] = match ($x['situacao']) {
                    'nova' => ['nivel' => 'ok', 'texto' => "{$rotulo}: importada ({$this->itens($x['itens'])}, glosa de ".Formato::moeda($x['vl_glosa']).').'],
                    'reemissao' => ['nivel' => 'aviso', 'texto' => "{$rotulo}: a Unimed reemitiu; gravei a versão {$x['versao']} e mantive a anterior."],
                    'ja_importada' => ['nivel' => 'aviso', 'texto' => "{$rotulo}: já estava importada (mesmo conteúdo, versão {$x['versao']})."],
                    'completada' => ['nivel' => 'ok', 'texto' => "{$rotulo}: completada com o profissional do .xls (versão {$x['versao']}, mesmos valores)."],
                    default => ['nivel' => 'erro', 'texto' => "{$rotulo}: o código do prestador não corresponde a nenhuma unidade cadastrada; não importei."],
                };
                if ($x['remessa_id'] && ($destino === null || $x['competencia'] > $destino['competencia'])) {
                    $destino = $x;
                }
            }
            foreach ($r['avisos'] as $aviso) {
                $mensagens[] = ['nivel' => 'aviso', 'texto' => "«{$nome}»: {$aviso}"];
            }
            // O PDF é o único que traz os recursos pagos: entram junto, para ninguém precisar enviar o mesmo arquivo duas vezes.
            if (strtolower($arquivo->getClientOriginalExtension()) === 'pdf') {
                $mensagens = array_merge($mensagens, $this->recursosDoPdf($arquivo->getRealPath(), $nome, $request->user()->id));
            }
        }

        $params = $destino ? array_filter(['unidade' => DemonstrativoRemessa::find($destino['remessa_id'])?->unidade_id, 'competencia' => $destino['competencia']]) : [];

        return redirect(route('etapa.glosas', $params).'#resultado')->with('mensagens', $mensagens);
    }

    /** @return list<array{nivel: string, texto: string}> */
    private function recursosDoPdf(string $caminho, string $nome, int $usuarioId): array
    {
        try {
            $r = app(ImportadorDeRecursos::class)->importar($caminho, $nome, $usuarioId);
        } catch (SemRecursos) {
            return [];
        } catch (ArquivoInvalido $e) {
            return [['nivel' => 'erro', 'texto' => "«{$nome}» (recursos): ".$e->getMessage()]];
        } catch (Throwable $e) {
            report($e);

            return [['nivel' => 'erro', 'texto' => "«{$nome}»: o demonstrativo entrou, mas os recursos não puderam ser importados."]];
        }

        return array_map(fn (array $x) => [
            'nivel' => in_array($x['situacao'], ['nova', 'reemissao'], true) ? 'ok' : 'aviso',
            'texto' => Formato::competencia($x['competencia']).' · '.($x['unidade'] ?? 'prestador '.$x['prestador']).': '
                .($x['situacao'] === 'ja_importada' ? 'os recursos pagos já estavam importados.' : 'recursos pagos também importados ('.$this->itens($x['itens']).', '.Formato::moeda($x['vl_liberado']).'), veja a etapa 3.'),
        ], $r['remessas']);
    }

    public function religar(Request $request, LigacaoPorGuia $ligacao): RedirectResponse
    {
        $remessa = DemonstrativoRemessa::findOrFail((int) $request->input('remessa'));
        $stats = $ligacao->religar($remessa);

        return redirect(route('etapa.glosas', array_filter(['unidade' => $remessa->unidade_id, 'competencia' => $remessa->competencia, 'v' => $remessa->vigente ? null : $remessa->versao])).'#resultado')
            ->with('mensagens', [['nivel' => 'ok', 'texto' => "Ligação refeita com a etapa 1: {$stats['completa']} com atendimento do Klingo, {$stats['so_rast']} só na rastreabilidade, {$stats['sem_rast']} sem rastreabilidade. Os valores do demonstrativo não mudaram."]]);
    }

    public function exportar(Request $request, DemonstrativoRemessa $remessa): StreamedResponse
    {
        $consulta = $this->consulta($remessa, $this->filtro($request))->orderByDesc('demonstrativo_itens.vl_glosa')->orderBy('demonstrativo_itens.dt_item')->orderBy('demonstrativo_itens.id');
        $nome = sprintf('demonstrativo-%s-%s-v%d.csv', $remessa->unidade->slug, $remessa->competencia, $remessa->versao);
        $situacao = ['liberado' => 'Liberado', 'parcial' => 'Glosa parcial', 'glosado' => 'Glosado'];
        $ligacao = ['completa' => 'Klingo e rastreabilidade', 'so_rast' => 'Só rastreabilidade', 'sem_rast' => 'Sem rastreabilidade'];

        return response()->streamDownload(function () use ($consulta, $situacao, $ligacao) {
            $saida = fopen('php://output', 'w');
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, ['Guia', 'Dia', 'Procedimento', 'Beneficiário (Unimed)', 'Paciente (Klingo)', 'Profissional (Unimed)', 'Apresentado', 'Liberado', 'Glosa', 'Situação', 'Motivos', 'Ligação com a etapa 1', 'Sessão muito curta ou sem check-out', 'Duração (min)', 'Esperado (min)'], ';', '"', '');
            $consulta->with('motivos')->chunk(500, function ($itens) use ($saida, $situacao, $ligacao) {
                foreach ($itens as $i) {
                    fputcsv($saida, [
                        $i->guia, $i->dt_item?->format('d/m/Y'), Formato::textoCsv($i->item_descricao), Formato::textoCsv($i->beneficiario), Formato::textoCsv($i->klingo_paciente),
                        Formato::textoCsv($i->medico), number_format($i->vl_apresentado, 2, ',', ''), number_format($i->vl_liberado, 2, ',', ''), number_format($i->vl_glosa, 2, ',', ''),
                        $situacao[$i->situacao] ?? $i->situacao, Formato::textoCsv($i->motivos->pluck('codigo')->filter()->implode(', ')), $ligacao[$i->ligacao] ?? $i->ligacao,
                        $i->alerta_tempo ? 'sim' : '', $i->duracao_min, $i->duracao_esperada_min,
                    ], ';', '"', '');
                }
            });
            fclose($saida);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Parâmetro da URL como texto; lista (`?x[]=a`) ou ausente vira vazio, nunca erro. */
    private function texto(Request $request, string $chave): string
    {
        $valor = $request->query($chave);

        return is_string($valor) ? $valor : '';
    }

    private function itens(int $n): string
    {
        return Formato::numero($n).($n === 1 ? ' item' : ' itens');
    }

    /** @return array{situacao: ?string, motivo: ?string, proc: ?string, q: ?string, ligacao: ?string, tempo: bool, pessoa: bool, repetida: bool} */    private function filtro(Request $request): array
    {
        $situacao = $this->texto($request, 'situacao');
        $ligacao = $this->texto($request, 'ligacao');
        $busca = trim(mb_substr($this->texto($request, 'q'), 0, 80));
        $motivo = $this->texto($request, 'motivo');
        $proc = $this->texto($request, 'proc');

        return [
            'situacao' => in_array($situacao, ['com_glosa', 'glosado', 'parcial', 'liberado'], true) ? $situacao : null,
            'motivo' => preg_match('/^[A-Za-z0-9]{1,20}$/', $motivo) ? $motivo : null,
            'proc' => preg_match('/^[A-Za-z0-9]{1,30}$/', $proc) ? $proc : null,
            'q' => $busca !== '' ? $busca : null,
            'ligacao' => in_array($ligacao, ['completa', 'so_rast', 'sem_rast'], true) ? $ligacao : null,
            'tempo' => $request->boolean('tempo'),
            'pessoa' => $request->boolean('pessoa'),
            'repetida' => $request->boolean('repetida'),
        ];
    }

    private function consulta(DemonstrativoRemessa $remessa, array $filtro): Builder
    {
        return DemonstrativoItem::query()
            ->leftJoin('conferencia_itens as c', 'c.id', '=', 'demonstrativo_itens.conferencia_item_id')
            ->select('demonstrativo_itens.*', 'c.paciente as klingo_paciente', 'c.id_atend as klingo_id_atend')
            ->where('demonstrativo_itens.remessa_id', $remessa->id)
            ->when($filtro['situacao'] === 'com_glosa', fn ($q) => $q->whereIn('demonstrativo_itens.situacao', ['glosado', 'parcial']))
            ->when(in_array($filtro['situacao'], ['glosado', 'parcial', 'liberado'], true), fn ($q) => $q->where('demonstrativo_itens.situacao', $filtro['situacao']))
            ->when($filtro['motivo'], fn ($q, $codigo) => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('demonstrativo_motivos as m')
                ->whereColumn('m.item_id', 'demonstrativo_itens.id')->where('m.codigo', $codigo)->where('m.tipo', 'ocorrencia')))
            ->when($filtro['proc'], fn ($q, $codigo) => $q->where('demonstrativo_itens.item_codigo', $codigo))
            ->when($filtro['ligacao'], fn ($q, $l) => $q->where('demonstrativo_itens.ligacao', $l))
            ->when($filtro['tempo'], fn ($q) => $q->where('demonstrativo_itens.alerta_tempo', true))
            ->when($filtro['pessoa'], fn ($q) => $q->where('demonstrativo_itens.pessoa_diferente', true))
            ->when($filtro['repetida'], fn ($q) => $q->where('demonstrativo_itens.guia_repetida', true))
            ->when($filtro['q'], function ($q, $texto) {
                $like = '%'.addcslashes($texto, '%_\\').'%';
                $q->where(fn ($w) => $w->where('demonstrativo_itens.guia', 'like', $like)->orWhere('demonstrativo_itens.beneficiario', 'like', $like)
                    ->orWhere('demonstrativo_itens.medico', 'like', $like)->orWhere('c.paciente', 'like', $like));
            });
    }

    private function url(array $base, array $filtro, array $extra): string
    {
        $params = array_merge($base, array_filter($filtro, fn ($v) => $v !== null && $v !== false), $extra);
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '' && $v !== false);

        return route('etapa.glosas', $params).'#itens';
    }

    /** @return array<string, array{itens: int, apresentado: float, glosa: float}> */
    private function situacoes(DemonstrativoRemessa $remessa): array
    {
        $linhas = DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->groupBy('situacao')
            ->selectRaw('situacao, count(*) as n, sum(vl_apresentado) as a, sum(vl_glosa) as g')->get()->keyBy('situacao');
        $saida = [];
        foreach (['liberado', 'parcial', 'glosado'] as $s) {
            $l = $linhas->get($s);
            $saida[$s] = ['itens' => (int) ($l->n ?? 0), 'apresentado' => round((float) ($l->a ?? 0), 2), 'glosa' => round((float) ($l->g ?? 0), 2)];
        }

        return $saida;
    }

    /** Motivos de glosa da remessa. Um item com mais de um motivo conta em cada um; o valor é o do item inteiro. */
    private function motivos(DemonstrativoRemessa $remessa): array
    {
        $linhas = DB::table('demonstrativo_motivos as m')->join('demonstrativo_itens as d', 'd.id', '=', 'm.item_id')
            ->where('d.remessa_id', $remessa->id)->where('m.tipo', 'ocorrencia')->whereNotNull('m.codigo')
            ->groupBy('m.codigo', 'm.descricao')->selectRaw('m.codigo, m.descricao, count(*) as n, sum(d.vl_glosa) as v')->get();

        $por = [];
        foreach ($linhas as $l) {
            $p = &$por[$l->codigo];
            $p ??= ['codigo' => $l->codigo, 'descricao' => (string) $l->descricao, 'itens' => 0, 'valor' => 0.0];
            $p['itens'] += (int) $l->n;
            $p['valor'] += (float) $l->v;
            // O pipeline às vezes perde os acentos ("Cobran?a"): vale a grafia com menos "?".
            if (MotivosDeGlosa::qualidade((string) $l->descricao) > MotivosDeGlosa::qualidade($p['descricao'])) {
                $p['descricao'] = (string) $l->descricao;
            }
            unset($p);
        }
        usort($por, fn (array $a, array $b) => $b['valor'] <=> $a['valor'] ?: $b['itens'] <=> $a['itens']);

        // Avaliação da gerência (cabe recurso? causa?). Sem registro ou sem decisão = «a avaliar».
        $avaliacoes = GlosaMotivo::query()->get()->keyBy(fn (GlosaMotivo $m) => (string) $m->codigo);
        foreach ($por as &$p) {
            $p['avaliacao'] = $avaliacoes->get((string) $p['codigo']);
        }
        unset($p);

        return $por;
    }

    private function procedimentos(DemonstrativoRemessa $remessa): array
    {
        return DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->groupBy('item_codigo', 'item_descricao')
            ->selectRaw('item_codigo, item_descricao, count(*) as itens, sum(vl_apresentado) as apresentado, sum(vl_glosa) as glosa')
            ->orderByRaw('sum(vl_glosa) desc')->orderByRaw('count(*) desc')->get()->all();
    }

    private function profissionais(DemonstrativoRemessa $remessa): array
    {
        return DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->whereNotNull('medico')->groupBy('medico')
            ->selectRaw('medico, count(*) as itens, sum(vl_apresentado) as apresentado, sum(vl_glosa) as glosa')
            ->havingRaw('sum(vl_glosa) > 0')->orderByRaw('sum(vl_glosa) desc')->limit(15)->get()->all();
    }

    /**
     * Os dois avisos de tempo da etapa 1 e a glosa que a Unimed de fato aplicou. Medido em dados reais (jan–ago/2026),
     * eles são sinais diferentes e por isso são mostrados separados:
     *   - «sessão muito curta» (check-out válido, menos da metade do tempo esperado) -> CM107, tempo de execução insuficiente;
     *   - «sem check-out válido» -> CM100, cobrança sem registro de biometria facial.
     * Só entra item com guia na rastreabilidade, porque é dela que vêm check-in e check-out.
     *
     * @return array{curta: array<string, mixed>, sem_checkout: array<string, mixed>, com_rast: int, sem_rast: int}
     */
    private function alertaDeTempo(DemonstrativoRemessa $remessa): array
    {
        $tem = fn (string $codigo) => "exists (select 1 from demonstrativo_motivos m where m.item_id = demonstrativo_itens.id and m.codigo = '{$codigo}')";
        // Os sinais são calculados por item numa subconsulta e só então agrupados: com o subselect direto no GROUP BY o
        // MySQL (modo ONLY_FULL_GROUP_BY, ligado pelo Laravel) recusa a consulta e a tela dá erro 500; o SQLite aceita.
        $porItem = DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->whereIn('ligacao', ['completa', 'so_rast'])
            ->selectRaw("alerta_tempo as alerta, (case when duracao_min is null then 1 else 0 end) as sem_saida, ({$tem('CM107')}) as cm107, ({$tem('CM100')}) as cm100, vl_glosa");
        $linhas = DB::query()->fromSub($porItem, 't')->groupBy('alerta', 'sem_saida', 'cm107', 'cm100')
            ->selectRaw('alerta, sem_saida, cm107, cm100, count(*) as n, sum(vl_glosa) as glosa')->get();

        $curta = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0, 'glosa_avisada' => 0.0, 'glosa_nao_avisada' => 0.0];
        $semCheckout = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0, 'glosa_avisada' => 0.0, 'glosa_nao_avisada' => 0.0];
        $comRast = 0;
        foreach ($linhas as $l) {
            $n = (int) $l->n;
            $glosa = (float) $l->glosa;
            $comRast += $n;
            // Sessão curta: só entre quem tem check-out válido (sem ele a duração não existe).
            if (! $l->sem_saida) {
                $k = $l->alerta ? ($l->cm107 ? 'tp' : 'fp') : ($l->cm107 ? 'fn' : 'tn');
                $curta[$k] += $n;
                if ($k === 'tp') {
                    $curta['glosa_avisada'] += $glosa;
                } elseif ($k === 'fn') {
                    $curta['glosa_nao_avisada'] += $glosa;
                }
            }
            $k = $l->sem_saida ? ($l->cm100 ? 'tp' : 'fp') : ($l->cm100 ? 'fn' : 'tn');
            $semCheckout[$k] += $n;
            if ($k === 'tp') {
                $semCheckout['glosa_avisada'] += $glosa;
            } elseif ($k === 'fn') {
                $semCheckout['glosa_nao_avisada'] += $glosa;
            }
        }
        $curta['glosa_avisada'] = round($curta['glosa_avisada'], 2);
        $curta['glosa_nao_avisada'] = round($curta['glosa_nao_avisada'], 2);
        $semCheckout['glosa_avisada'] = round($semCheckout['glosa_avisada'], 2);
        $semCheckout['glosa_nao_avisada'] = round($semCheckout['glosa_nao_avisada'], 2);

        return [
            'curta' => $curta, 'sem_checkout' => $semCheckout, 'com_rast' => $comRast,
            'sem_rast' => DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)->where('ligacao', 'sem_rast')->count(),
        ];
    }

    /**
     * Valor que o Klingo registrou x valor que a clínica apresentou à Unimed, por atendimento do Klingo ligado.
     * Um atendimento pode ter várias guias (e a mesma guia, várias linhas): soma-se tudo que foi apresentado a ele.
     *
     * @return array{igual: int, maior: int, menor: int, soma_maior: float, soma_menor: float, maiores: list<object>}
     */
    private function valorKlingo(DemonstrativoRemessa $remessa): array
    {
        $porAtendimento = DB::table('demonstrativo_itens as d')->join('conferencia_itens as c', 'c.id', '=', 'd.conferencia_item_id')
            ->where('d.remessa_id', $remessa->id)->where('d.ligacao', 'completa')
            ->groupBy('d.conferencia_item_id', 'c.valor_klingo', 'c.paciente', 'c.classe', 'c.data', 'c.qtd_klingo', 'c.id_atend')
            ->selectRaw('d.conferencia_item_id as id, c.paciente, c.classe, c.data, c.qtd_klingo as sessoes, c.id_atend, c.valor_klingo as klingo, sum(d.vl_apresentado) as apresentado, count(*) as linhas, max(d.guia_repetida) as repetida')
            ->get();

        $r = ['igual' => 0, 'maior' => 0, 'menor' => 0, 'soma_maior' => 0.0, 'soma_menor' => 0.0];
        $diferentes = [];
        foreach ($porAtendimento as $a) {
            $dif = round((float) $a->klingo - (float) $a->apresentado, 2);
            if (abs($dif) < 0.01) {
                $r['igual']++;

                continue;
            }
            $a->diferenca = $dif;
            $diferentes[] = $a;
            if ($dif > 0) {
                $r['maior']++;
                $r['soma_maior'] += $dif;
            } else {
                $r['menor']++;
                $r['soma_menor'] += $dif;
            }
        }
        usort($diferentes, fn ($x, $y) => abs($y->diferenca) <=> abs($x->diferenca));
        $r['soma_maior'] = round($r['soma_maior'], 2);
        $r['soma_menor'] = round($r['soma_menor'], 2);
        $r['maiores'] = array_slice($diferentes, 0, 12);

        return $r;
    }
}

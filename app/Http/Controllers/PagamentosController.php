<?php

namespace App\Http\Controllers;

use App\Enums\StatusItem;
use App\Models\Conferencia;
use App\Models\DemonstrativoRemessa;
use App\Models\Importacao;
use App\Models\RecursoItem;
use App\Models\RecursoRemessa;
use App\Models\Unidade;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ConferenciaDeRecursos;
use App\Services\Auditoria\ImportadorDeRecursos;
use App\Services\Auditoria\PeriodoDaCompetencia;
use App\Services\Auditoria\SemRecursos;
use App\Support\Formato;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Etapa 3, Conferência de Pagamentos: a conferência diária (Klingo x rastreabilidade), o que a Unimed liberou no ciclo
 * (etapa 2) e os recursos de glosa que ela pagou agora, cada um ligado pela guia à glosa original. Os recursos só
 * existem no PDF do demonstrativo.
 */
class PagamentosController extends Controller
{
    private const EXTENSOES = ['pdf', 'csv', 'txt'];

    private const POR_PAGINA = 50;

    /** Grupos da conferência diária: rótulo e situações da etapa 1 que entram em cada um. */
    private const GRUPOS = [
        'todas' => ['Todas as pendências', ['nao_registrado', 'pendente', 'sem_arquivo', 'sem_klingo', 'qtd_diverge', 'profissional_diferente', 'procedimento_diferente', 'indeterminado']],
        'so_klingo' => ['Só no Klingo', ['nao_registrado', 'pendente', 'sem_arquivo']],
        'so_rast' => ['Só na rastreabilidade', ['sem_klingo']],
        'qtd' => ['Quantidade diferente', ['qtd_diverge']],
        'revisao' => ['Revisão necessária', ['profissional_diferente', 'procedimento_diferente', 'indeterminado']],
    ];

    public function index(Request $request, ConferenciaDeRecursos $conferencia): View
    {
        $unidades = Unidade::query()->orderBy('nome')->get();
        $unidade = $unidades->firstWhere('id', (int) $this->texto($request, 'unidade')) ?? $unidades->first();
        abort_if(! $unidade, 503, 'Dados de referência ausentes. Rode: php artisan db:seed --class=ReferenciaSeeder');

        $comRecurso = RecursoRemessa::query()->where('unidade_id', $unidade->id)->where('vigente', true)->pluck('competencia')->all();
        $comDemonstrativo = DemonstrativoRemessa::query()->where('unidade_id', $unidade->id)->where('vigente', true)->pluck('competencia')->all();
        $comConferencia = Conferencia::query()->where('unidade_id', $unidade->id)->distinct()->pluck('competencia')->all();
        $competencias = collect(array_merge($comRecurso, $comDemonstrativo, $comConferencia))->unique()->sortDesc()->values();
        $competencia = $this->texto($request, 'competencia');
        // Abre na competência mais recente que tem recurso; sem nenhuma, na mais recente do demonstrativo.
        $competencia = $competencias->contains($competencia) ? $competencia : ($comRecurso !== [] ? max($comRecurso) : $competencias->first());

        $versoes = $competencia
            ? RecursoRemessa::query()->with('importadoPor')->where('unidade_id', $unidade->id)->where('competencia', $competencia)->orderByDesc('versao')->get()
            : collect();
        $remessa = $versoes->firstWhere('versao', (int) $this->texto($request, 'v')) ?? $versoes->firstWhere('vigente', true) ?? $versoes->first();
        $demonstrativo = $competencia
            ? DemonstrativoRemessa::query()->where('unidade_id', $unidade->id)->where('competencia', $competencia)->where('vigente', true)->first()
            : null;

        // A mesma competência vale para a conferência diária (Klingo x rastreabilidade, etapa 1) e para o demonstrativo:
        // pelo calendário da Unimed, setembro/2026 = atendimentos de 21/07 a 20/08, paga em 02/11.
        $base = array_filter(['unidade' => $unidade->id, 'competencia' => $competencia, 'v' => $remessa && ! $remessa->vigente ? $remessa->versao : null], fn ($v) => $v !== null);
        $dados = [
            'mes' => $competencia, 'periodo' => $competencia ? PeriodoDaCompetencia::de($competencia) : null,
            'diaria' => $competencia && $comConferencia !== [] ? $this->diaria($request, $unidade, $competencia, $base) : null,
            'unidades' => $unidades, 'unidade' => $unidade, 'competencias' => $competencias, 'competencia' => $competencia,
            'versoes' => $versoes, 'remessa' => $remessa, 'demonstrativo' => $demonstrativo, 'base' => $base,
            'comRecurso' => $comRecurso,
        ];

        if ($remessa) {
            $filtro = $this->filtro($request);
            $analise = $conferencia->analisar($remessa);
            $resumo = $conferencia->resumir($remessa, $analise);
            $linhas = $this->filtrar($analise, $filtro);
            $pagina = max(1, (int) $this->texto($request, 'page'));
            $itens = (new LengthAwarePaginator(array_slice($linhas, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA), count($linhas), self::POR_PAGINA, $pagina, ['path' => route('etapa.pagamentos')]))
                ->withQueryString()->fragment('itens');
            $dados += [
                'filtro' => $filtro, 'itens' => $itens, 'resumo' => $resumo, 'alertas' => ConferenciaDeRecursos::ALERTAS,
                'url' => fn (array $extra) => $this->url($base, $filtro, $extra),
            ];
        }

        return view('pagamentos.index', $dados);
    }

    /**
     * Conferência diária: a conferência da etapa 1 mais recente do mês, vista como pendências por atendimento.
     * Nada é recalculado aqui; as situações são as da etapa 1 reagrupadas (só no Klingo, só na rastreabilidade...).
     *
     * @return array<string, mixed>
     */
    private function diaria(Request $request, Unidade $unidade, string $mes, array $base): array
    {
        $conferencia = Conferencia::query()->where('unidade_id', $unidade->id)->where('competencia', $mes)->orderByDesc('versao')->first();
        $grupo = $this->texto($request, 'grupo');
        $grupo = isset(self::GRUPOS[$grupo]) ? $grupo : 'todas';
        $dia = $this->texto($request, 'dia');
        $dia = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia) ? $dia : null;
        $busca = trim(mb_substr($this->texto($request, 'q'), 0, 80));
        $nomes = $this->texto($request, 'nomes') !== '0';
        $filtro = ['grupo' => $grupo, 'dia' => $dia, 'q' => $busca !== '' ? $busca : null, 'nomes' => $nomes];

        $url = function (array $extra) use ($base, $filtro) {
            $params = array_merge($base, ['grupo' => $filtro['grupo'] === 'todas' ? null : $filtro['grupo'], 'dia' => $filtro['dia'], 'q' => $filtro['q'], 'nomes' => $filtro['nomes'] ? null : '0'], $extra);

            return route('etapa.pagamentos', array_filter($params, fn ($v) => $v !== null && $v !== '' && $v !== false)).'#diaria';
        };
        if (! $conferencia) {
            return ['conferencia' => null, 'mes' => $mes, 'filtro' => $filtro, 'url' => $url];
        }

        $resumo = $conferencia->resumo;
        $porStatus = $resumo['por_status'];
        $contagem = [];
        foreach (self::GRUPOS as $chave => [$rotulo, $situacoes]) {
            $contagem[$chave] = array_sum(array_map(fn (string $s) => (int) ($porStatus[$s]['itens'] ?? 0), $situacoes));
        }
        $ordem = collect(StatusItem::ordenados())->map(fn (StatusItem $s, int $i) => "WHEN '{$s->value}' THEN {$i}")->implode(' ');
        $itens = $conferencia->itens()->whereIn('status', self::GRUPOS[$grupo][1])
            ->when($dia, fn ($q, $d) => $q->where('data', $d))
            ->when($filtro['q'], function ($q, $texto) {
                $like = '%'.addcslashes($texto, '%_\\').'%';
                $q->where(fn ($w) => $w->where('paciente', 'like', $like)->orWhere('beneficiario', 'like', $like)
                    ->orWhere('profissional', 'like', $like)->orWhere('guias', 'like', $like)->orWhere('id_atend', 'like', $like));
            })
            ->orderByRaw("CASE status {$ordem} ELSE 99 END")->orderBy('data')->orderBy('paciente')->orderBy('id')
            ->paginate(self::POR_PAGINA, ['*'], 'dp')->withQueryString()->fragment('diaria');

        $sessoesK = (int) $resumo['klingo']['sessoes'];
        $sessoesU = (int) ($resumo['unimed']['sessoes'] ?? 0);

        return [
            'conferencia' => $conferencia, 'mes' => $mes, 'resumo' => $resumo, 'filtro' => $filtro, 'url' => $url,
            'grupos' => self::GRUPOS, 'contagem' => $contagem, 'itens' => $itens,
            'iguais' => (int) ($porStatus['confirmado']['itens'] ?? 0),
            'sessoesKlingo' => $sessoesK, 'sessoesRast' => $sessoesU, 'saldoSessoes' => $sessoesK - $sessoesU,
            'registrosKlingo' => (int) $resumo['klingo']['linhas'], 'registrosRast' => (int) ($resumo['unimed']['guias'] ?? 0),
            'importsKlingo' => Importacao::query()->whereIn('id', $conferencia->klingo_importacoes)->orderBy('id')->get(),
            'arquivosRast' => count($conferencia->rastreabilidade_importacoes),
            'dias' => $resumo['dias'],
        ];
    }

    /** «PESSOA MODELO A TESTE» vira «PESSOA M. A. T.»: o primeiro nome e as iniciais, para a tela sem nomes completos. */
    public static function abreviar(?string $nome): string
    {
        $partes = preg_split('/\s+/', trim((string) $nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($partes) <= 1) {
            return (string) ($partes[0] ?? '—');
        }

        return $partes[0].' '.implode(' ', array_map(fn (string $p) => mb_substr($p, 0, 1).'.', array_slice($partes, 1)));
    }

    public function importar(Request $request, ImportadorDeRecursos $importador): RedirectResponse
    {
        $arquivos = Arr::wrap($request->file('recursos'));
        validator(['recursos' => $arquivos], [
            'recursos' => ['required', 'array', 'max:20'],
            'recursos.*' => ['file', 'max:10240'],
        ], [
            'recursos.required' => 'Escolha o PDF do demonstrativo.',
            'recursos.max' => 'Envie até 20 arquivos de uma vez.',
            'recursos.*.max' => 'Um dos arquivos passa de 10 MB: não parece o demonstrativo.',
            'recursos.*.file' => 'Não foi possível receber um dos arquivos.',
        ])->validate();

        $mensagens = [];
        $destino = null;
        foreach ($arquivos as $arquivo) {
            $nome = $arquivo->getClientOriginalName();
            if (! in_array(strtolower($arquivo->getClientOriginalExtension()), self::EXTENSOES, true)) {
                $mensagens[] = ['nivel' => 'erro', 'texto' => "«{$nome}»: formato não aceito. Envie o PDF do demonstrativo (ou o CSV de recursos)."];

                continue;
            }
            try {
                $r = $importador->importar($arquivo->getRealPath(), $nome, $request->user()->id);
            } catch (SemRecursos $e) {
                $mensagens[] = ['nivel' => 'aviso', 'texto' => "«{$nome}»: ".$e->getMessage()];

                continue;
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
                $itens = Formato::numero($x['itens']).($x['itens'] === 1 ? ' item' : ' itens');
                $mensagens[] = match ($x['situacao']) {
                    'nova' => ['nivel' => 'ok', 'texto' => "{$rotulo}: recursos importados ({$itens}, liberado ".Formato::moeda($x['vl_liberado']).').'],
                    'reemissao' => ['nivel' => 'aviso', 'texto' => "{$rotulo}: a Unimed reemitiu; gravei a versão {$x['versao']} e mantive a anterior."],
                    'ja_importada' => ['nivel' => 'aviso', 'texto' => "{$rotulo}: já estava importado (mesmo conteúdo, versão {$x['versao']})."],
                    default => ['nivel' => 'erro', 'texto' => "{$rotulo}: o código do prestador não corresponde a nenhuma unidade cadastrada; não importei."],
                };
                if ($x['remessa_id'] && ($destino === null || $x['competencia'] > $destino['competencia'])) {
                    $destino = $x;
                }
            }
            foreach ($r['avisos'] as $aviso) {
                $mensagens[] = ['nivel' => 'aviso', 'texto' => "«{$nome}»: {$aviso}"];
            }
        }
        $params = $destino ? array_filter(['unidade' => RecursoRemessa::find($destino['remessa_id'])?->unidade_id, 'competencia' => $destino['competencia']]) : [];

        return redirect(route('etapa.pagamentos', $params).'#resultado')->with('mensagens', $mensagens);
    }

    public function exportar(Request $request, RecursoRemessa $remessa, ConferenciaDeRecursos $conferencia): StreamedResponse
    {
        $linhas = $this->filtrar($conferencia->analisar($remessa), $this->filtro($request));
        $nome = sprintf('recursos-%s-%s-v%d.csv', $remessa->unidade->slug, $remessa->competencia, $remessa->versao);
        $situacao = [RecursoItem::PAGO => 'Pago', RecursoItem::PARCIAL => 'Pago em parte', RecursoItem::SEM_LIBERACAO => 'Sem liberação'];
        $ligacao = [ConferenciaDeRecursos::UNICA => 'Ligada à glosa original', ConferenciaDeRecursos::AMBIGUA => 'Glosa ambígua', ConferenciaDeRecursos::SEM_GLOSA => 'Sem glosa original'];

        return response()->streamDownload(function () use ($linhas, $situacao, $ligacao) {
            $saida = fopen('php://output', 'w');
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, ['Guia', 'Beneficiário', 'Procedimento', 'Data do recurso', 'Conta', 'Situação', 'Apresentado', 'Liberado', 'Ligação', 'Competência da glosa', 'Atendimento', 'Motivos', 'Glosa original', 'Alertas'], ';', '"', '');
            foreach ($linhas as $a) {
                /** @var RecursoItem $i */
                $i = $a['item'];
                fputcsv($saida, [
                    $i->guia, Formato::textoCsv($i->beneficiario), Formato::textoCsv($i->item_descricao), $i->dt_item?->format('d/m/Y'), $i->conta,
                    $situacao[$i->situacao] ?? $i->situacao, number_format($i->vl_apresentado, 2, ',', ''), number_format($i->vl_liberado, 2, ',', ''),
                    $ligacao[$a['ligacao']] ?? $a['ligacao'], $a['competencia_glosa'] ? Formato::competencia($a['competencia_glosa']) : '', $a['glosa']?->dt_item?->format('d/m/Y'),
                    implode(', ', $a['motivos']), $a['valor_glosa'] !== null ? number_format($a['valor_glosa'], 2, ',', '') : '',
                    implode('; ', array_map(fn (string $c) => ConferenciaDeRecursos::ALERTAS[$c][1], $a['alertas'])),
                ], ';', '"', '');
            }
            fclose($saida);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Parâmetro da URL como texto; lista (`?x[]=a`) ou ausente vira vazio, nunca erro. */
    private function texto(Request $request, string $chave): string
    {
        $valor = $request->query($chave);

        return is_string($valor) ? $valor : '';
    }

    /** @return array{situacao: ?string, alerta: bool, q: ?string} */
    private function filtro(Request $request): array
    {
        $situacao = $this->texto($request, 'situacao');
        $busca = trim(mb_substr($this->texto($request, 'q'), 0, 80));

        return [
            'situacao' => in_array($situacao, [RecursoItem::PAGO, RecursoItem::PARCIAL, RecursoItem::SEM_LIBERACAO], true) ? $situacao : null,
            'alerta' => $request->boolean('alerta'),
            'q' => $busca !== '' ? $busca : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $analise
     * @param  array{situacao: ?string, alerta: bool, q: ?string}  $filtro
     * @return list<array<string, mixed>>
     */
    private function filtrar(array $analise, array $filtro): array
    {
        $busca = $filtro['q'] !== null ? mb_strtoupper($filtro['q']) : null;

        return array_values(array_filter($analise, function (array $a) use ($filtro, $busca) {
            /** @var RecursoItem $i */
            $i = $a['item'];
            if ($filtro['situacao'] !== null && $i->situacao !== $filtro['situacao']) {
                return false;
            }
            if ($filtro['alerta'] && $a['alertas'] === []) {
                return false;
            }
            if ($busca !== null && ! str_contains(mb_strtoupper($i->guia.' '.$i->beneficiario.' '.($a['glosa']?->beneficiario ?? '')), $busca)) {
                return false;
            }

            return true;
        }));
    }

    private function url(array $base, array $filtro, array $extra): string
    {
        $params = array_merge($base, array_filter($filtro, fn ($v) => $v !== null && $v !== false), $extra);
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '' && $v !== false);

        return route('etapa.pagamentos', $params).'#itens';
    }
}

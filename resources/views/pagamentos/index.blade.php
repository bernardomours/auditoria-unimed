@extends('layouts.app')

@section('titulo', 'Conferência de Pagamentos')

@section('conteudo')
    @use('App\Support\Formato')
    @php
        $mensagens = session('mensagens', []);
        foreach ($errors->all() as $erro) {
            $mensagens[] = ['nivel' => 'erro', 'texto' => $erro];
        }
        $icones = ['ok' => 'check', 'aviso' => 'alert', 'erro' => 'alert'];
        $rotuloSituacao = ['pago' => 'Pago', 'parcial' => 'Pago em parte', 'sem_liberacao' => 'Sem liberação'];
        $tomSituacao = ['pago' => 'ok', 'parcial' => 'aviso', 'sem_liberacao' => 'erro'];
    @endphp

    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Conferência de Pagamentos <span class="titulo__ponto" aria-hidden="true"></span></h1>
    <p class="subtitulo">Etapa 3 · o que a Unimed liberou no ciclo e os recursos de glosa que ela pagou, cada recurso ligado pela guia à glosa original.</p>

    @include('partials.etapas', ['ativa' => 3])

    @if ($mensagens)
        <ul class="mensagens" style="margin-bottom: 22px" role="status">
            @foreach ($mensagens as $m)
                <li class="mensagem mensagem--{{ $m['nivel'] }}"><x-icone :nome="$icones[$m['nivel']] ?? 'info'" :tam="18" /><span>{{ $m['texto'] }}</span></li>
            @endforeach
        </ul>
    @endif

    {{-- Contexto --}}
    <section class="cartao" aria-labelledby="t-contexto">
        <h2 class="cartao__titulo" id="t-contexto">Contexto</h2>
        <p class="cartao__texto">A competência segue o calendário de produção da Unimed e vale para a conferência diária (Klingo × rastreabilidade) e para o demonstrativo.
            @if ($periodo)<strong>{{ Formato::competencia($competencia) }}: atendimentos de {{ Formato::data($periodo['inicio']) }} a {{ Formato::data($periodo['fim']) }}</strong>@if ($periodo['pagamento']), pagamento previsto em {{ Formato::data($periodo['pagamento']) }} (o calendário prevê a data; não comprova o recebimento)@endif.@endif</p>

        <form method="get" action="{{ route('etapa.pagamentos') }}" class="campos">
            <div class="campo">
                <label for="unidade">Unidade</label>
                <select class="selecao" id="unidade" name="unidade" data-auto-envia>
                    @foreach ($unidades as $u)
                        <option value="{{ $u->id }}" @selected($u->id === $unidade->id)>{{ $u->nome }}</option>
                    @endforeach
                </select>
            </div>
            @if ($competencias->isNotEmpty())
                <div class="campo">
                    <label for="competencia">Competência</label>
                    <select class="selecao" id="competencia" name="competencia" data-auto-envia>
                        @foreach ($competencias as $c)
                            <option value="{{ $c }}" @selected($c === $competencia)>{{ Formato::competencia($c) }}@if (in_array($c, $comRecurso, true)) · com recursos @endif</option>
                        @endforeach
                    </select>
                </div>
            @endif
            @if ($versoes->count() > 1)
                <div class="campo">
                    <label for="v">Versão dos recursos</label>
                    <select class="selecao" id="v" name="v" data-auto-envia>
                        @foreach ($versoes as $v)
                            <option value="{{ $v->versao }}" @selected($remessa && $v->id === $remessa->id)>v{{ $v->versao }}@if ($v->vigente) · vigente @endif · importada {{ $v->created_at->format('d/m/Y') }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <noscript><button class="botao" type="submit">Aplicar</button></noscript>
        </form>
        @if ($competencias->isEmpty())
            <p class="vazio" style="margin-top: 18px">Nada importado para {{ $unidade->nome }} ainda: nem demonstrativo (etapa 2) nem recursos. Importe o CSV de recursos abaixo.</p>
        @endif
    </section>

    {{-- Fontes --}}
    @php
        $conf = $diaria['conferencia'] ?? null;
        $sinal = fn (int $n) => ($n > 0 ? '+' : ($n < 0 ? '−' : '')).Formato::numero(abs($n));
    @endphp
    <div class="kpis" aria-label="Fontes da conferência">
        <div class="kpi">
            <span class="kpi__rotulo"><span class="kpi__ponto"></span> Faturamento Klingo</span>
            @if ($conf)
                <span class="kpi__valor">{{ Formato::numero($diaria['registrosKlingo']) }} registros</span>
                <span class="kpi__sub">{{ $diaria['importsKlingo']->count() === 1 ? $diaria['importsKlingo']->first()->nome_original : $diaria['importsKlingo']->count().' arquivos' }} · importado em {{ $diaria['importsKlingo']->max('created_at')?->format('d/m/Y H:i') }}</span>
            @else
                <span class="kpi__valor">Aguardando fonte</span>
                <span class="kpi__sub">Importe e execute a <a href="{{ route('conferencia', array_filter(['unidade' => $unidade->id, 'competencia' => $mes])) }}" style="text-decoration: underline">etapa 1</a></span>
            @endif
        </div>
        <div class="kpi">
            <span class="kpi__rotulo"><span class="kpi__ponto"></span> Relatório de Rastreabilidade</span>
            @if ($conf)
                <span class="kpi__valor">{{ Formato::numero($diaria['registrosRast']) }} registros</span>
                <span class="kpi__sub">{{ Formato::numero($diaria['arquivosRast']) }} {{ $diaria['arquivosRast'] === 1 ? 'arquivo diário' : 'arquivos diários' }} · {{ Formato::competencia($mes) }}</span>
            @else
                <span class="kpi__valor">Aguardando fonte</span>
                <span class="kpi__sub">Importe na etapa 1</span>
            @endif
        </div>
        <div class="kpi">
            <span class="kpi__rotulo"><span class="kpi__ponto"></span> Demonstrativo de Produção Geral</span>
            @if ($demonstrativo)
                <span class="kpi__valor">{{ Formato::numero($demonstrativo->itens) }} registros</span>
                <span class="kpi__sub">{{ Formato::competencia($demonstrativo->competencia) }} · atend. {{ $demonstrativo->dt_inicio?->format('d/m') }} a {{ $demonstrativo->dt_fim?->format('d/m') }} · {{ $demonstrativo->arquivo_nome }}</span>
            @else
                <span class="kpi__valor">Aguardando fonte</span>
                <span class="kpi__sub">Importe na <a href="{{ route('etapa.glosas', ['unidade' => $unidade->id]) }}#importacao" style="text-decoration: underline">etapa 2</a></span>
            @endif
        </div>
        <div class="kpi">
            <span class="kpi__rotulo"><span class="kpi__ponto"></span> Recursos de glosa</span>
            @if ($remessa)
                <span class="kpi__valor">{{ Formato::numero($remessa->itens) }} registros</span>
                <span class="kpi__sub">{{ Formato::competencia($remessa->competencia) }} · {{ $remessa->arquivo_nome }}</span>
            @else
                <span class="kpi__valor">Aguardando fonte</span>
                <span class="kpi__sub">Importe o CSV de recursos abaixo</span>
            @endif
        </div>
    </div>

    {{-- Conferência diária: Klingo x rastreabilidade --}}
    @if ($diaria)
        <section class="cartao" id="diaria" aria-labelledby="t-diaria">
            <h2 class="cartao__titulo" id="t-diaria">Conferência diária · Klingo × rastreabilidade</h2>
            @if (! $conf)
                <p class="vazio">Nenhuma conferência executada para {{ $unidade->nome }} em {{ Formato::competencia($mes) }}. <a href="{{ route('conferencia', ['unidade' => $unidade->id, 'competencia' => $mes]) }}" style="text-decoration: underline">Executar na etapa 1</a>.</p>
            @else
                @php $f = $diaria['filtro']; @endphp
                <p class="cartao__texto">{{ $unidade->nome }} · {{ Formato::competencia($mes) }} · comparação dos dois arquivos, atendimento por atendimento. Vem da conferência da etapa 1 (versão {{ $conf->versao }}, de {{ $conf->created_at->format('d/m/Y H:i') }}); para refazê-la, use a <a href="{{ route('conferencia', ['unidade' => $unidade->id, 'competencia' => $mes]) }}" style="text-decoration: underline">etapa 1</a>.</p>

                <h3 class="mini-titulo">Diferenças entre as sessões</h3>
                <div class="kpis">
                    <div class="kpi">
                        <span class="kpi__rotulo"><span class="kpi__ponto"></span> Faturamento Klingo</span>
                        <span class="kpi__valor">{{ Formato::numero($diaria['sessoesKlingo']) }} sessões</span>
                        <span class="kpi__sub">{{ Formato::numero($diaria['registrosKlingo']) }} registros</span>
                    </div>
                    <div class="kpi">
                        <span class="kpi__rotulo"><span class="kpi__ponto"></span> Relatório de Rastreabilidade</span>
                        <span class="kpi__valor">{{ Formato::numero($diaria['sessoesRast']) }} sessões</span>
                        <span class="kpi__sub">{{ Formato::numero($diaria['registrosRast']) }} registros</span>
                    </div>
                    <div class="kpi {{ $diaria['saldoSessoes'] !== 0 ? 'kpi--aviso' : 'kpi--ok' }}">
                        <span class="kpi__rotulo"><span class="kpi__ponto"></span> Saldo entre as fontes¹</span>
                        <span class="kpi__valor">{{ $sinal($diaria['saldoSessoes']) }} sessões</span>
                        <span class="kpi__sub">{{ $sinal($diaria['registrosKlingo'] - $diaria['registrosRast']) }} registros</span>
                    </div>
                </div>
                <p class="contas__nota">¹ Saldo = Klingo menos rastreabilidade. Cada linha pode representar várias sessões. «—» indica que aquela fonte não tem a linha.</p>

                <p class="cartao__texto" style="margin-top: 14px"><strong>{{ Formato::numero($diaria['iguais']) }}</strong> atendimentos com quantidade igual nas duas fontes · <strong>{{ Formato::numero($diaria['contagem']['todas']) }}</strong> ocorrências para conferir.</p>

                <div class="chips">
                    @foreach ($diaria['grupos'] as $chave => [$rotulo])
                        <a class="chip {{ $f['grupo'] === $chave ? 'is-ativo' : '' }}" href="{{ $diaria['url'](['grupo' => $chave === 'todas' ? null : $chave, 'dp' => null]) }}">{{ $rotulo }} <b>{{ Formato::numero($diaria['contagem'][$chave]) }}</b></a>
                    @endforeach
                </div>

                <form method="get" action="{{ route('etapa.pagamentos') }}#diaria" class="filtros">
                    @foreach ($base as $nome => $valor)
                        <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
                    @endforeach
                    @if ($f['grupo'] !== 'todas') <input type="hidden" name="grupo" value="{{ $f['grupo'] }}"> @endif
                    <input class="entrada" type="search" name="q" value="{{ $f['q'] }}" placeholder="Paciente, profissional, guia, ID ou procedimento" aria-label="Buscar atendimento">
                    <input class="entrada" type="date" name="dia" value="{{ $f['dia'] }}" aria-label="Data do atendimento" data-auto-envia style="width: auto">
                    <input type="hidden" name="nomes" value="0">
                    <label><input type="checkbox" name="nomes" value="1" @checked($f['nomes']) data-auto-envia> Exibir nomes completos</label>
                    <button class="botao botao--claro botao--pequeno" type="submit"><x-icone nome="search" :tam="16" /> Buscar</button>
                    @if ($f['q'] || $f['dia'])
                        <a href="{{ $diaria['url'](['q' => null, 'dia' => null, 'dp' => null]) }}" style="text-decoration: underline; font-size: 14px">Limpar recorte</a>
                    @endif
                </form>
                <p class="contas__nota">Abra o paciente para consultar o ID, a guia e o motivo de cada ocorrência.</p>

                <h3 class="mini-titulo" style="margin-top: 14px">Ocorrências por atendimento</h3>
                <p class="contas__nota">{{ Formato::numero($diaria['itens']->total()) }} {{ $diaria['itens']->total() === 1 ? 'registro' : 'registros' }} no recorte</p>
                <div class="tabela-rolagem">
                    <table class="tabela">
                        <thead>
                            <tr>
                                <th>Paciente e evidências</th><th>Data do atendimento</th><th>Profissional</th><th>Procedimento</th><th>Situação</th>
                                <th class="direita">Qtd. Klingo</th><th class="direita">Qtd. rastreabilidade</th><th class="direita">Saldo¹</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($diaria['itens'] as $it)
                                @php
                                    $nomeCompleto = $it->paciente ?: $it->beneficiario;
                                    $mostrado = $f['nomes'] ? $nomeCompleto : App\Http\Controllers\PagamentosController::abreviar($nomeCompleto);
                                    $qk = $it->qtd_klingo === null || ((int) $it->qtd_klingo === 0 && (int) $it->qtd_unimed > 0) ? null : (int) $it->qtd_klingo;
                                    $qu = $it->qtd_unimed === null || ((int) $it->qtd_unimed === 0 && (int) $it->qtd_klingo > 0) ? null : (int) $it->qtd_unimed;
                                    $saldo = (int) $qk - (int) $qu;
                                @endphp
                                <tr>
                                    <td>
                                        <details>
                                            <summary style="cursor: pointer; font-weight: 600">{{ $mostrado }}</summary>
                                            <small>
                                                @if ($it->id_atend) ID Klingo {{ $it->id_atend }} · @endif
                                                @if ($it->guias) guia {{ implode(', ', $it->guias) }} · @endif
                                                @if ($it->valor_klingo !== null) {{ Formato::moeda($it->valor_klingo) }} no Klingo @endif
                                            </small>
                                            @if ($f['nomes'] && $it->beneficiario && $it->paciente && $it->beneficiario !== $it->paciente)<small>Unimed: {{ $it->beneficiario }}@if ($it->nome_aproximado) (nome aproximado) @endif</small>@endif
                                            @if ($it->motivo)<small>{{ $it->motivo }}</small>@endif
                                        </details>
                                    </td>
                                    <td class="num">{{ $it->data->format('d/m/Y') }}<small>{{ Formato::diaSemana($it->data->toDateString()) }}</small></td>
                                    <td>{{ $it->profissional ?: '—' }}</td>
                                    <td>{{ App\Enums\Classe::rotuloDe($it->classe ?: $it->classe_unimed) }}</td>
                                    <td><span class="selo selo--{{ $it->status->tom() }}" title="{{ $it->status->descricao() }}">{{ $it->status->rotulo() }}</span>@if ($it->alerta_tempo) <span class="etiqueta" title="Sessão muito curta ou sem check-out">tempo</span>@endif</td>
                                    <td class="direita num">{{ $qk ?? '—' }}</td>
                                    <td class="direita num">{{ $qu ?? '—' }}</td>
                                    <td class="direita num {{ $saldo !== 0 ? 'negativo' : '' }}">{{ $sinal($saldo) ?: '0' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="8" style="padding: 22px; color: var(--ink-2)">Nenhuma ocorrência neste recorte.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $diaria['itens']->links('partials.paginacao') }}

                <details class="contas" style="margin-top: 16px">
                    <summary>Dia a dia: sessões do Klingo e da rastreabilidade em cada dia</summary>
                    <div class="tabela-rolagem">
                        <table class="tabela" style="min-width: 0">
                            <thead><tr><th>Dia</th><th class="direita">Klingo</th><th class="direita">Rastreabilidade</th><th class="direita">Saldo¹</th><th class="direita">Ocorrências</th><th></th></tr></thead>
                            <tbody>
                                @foreach (collect($diaria['dias'])->sortBy('data') as $dia)
                                    @php $saldoDia = (int) $dia['klingo_sessoes'] - (int) $dia['unimed_sessoes']; @endphp
                                    <tr>
                                        <td class="num">{{ Formato::data($dia['data'], 'd/m') }}<small>{{ Formato::diaSemana($dia['data']) }}</small></td>
                                        <td class="direita num">{{ Formato::numero($dia['klingo_sessoes']) }}</td>
                                        <td class="direita num">{{ $dia['tem_arquivo'] ? Formato::numero($dia['unimed_sessoes']) : 'sem arquivo' }}</td>
                                        <td class="direita num {{ $dia['tem_arquivo'] && $saldoDia !== 0 ? 'negativo' : '' }}">{{ $dia['tem_arquivo'] ? ($sinal($saldoDia) ?: '0') : '—' }}</td>
                                        <td class="direita num">{{ $dia['problemas'] > 0 ? Formato::numero($dia['problemas']) : '—' }}</td>
                                        <td class="direita">@if ($dia['problemas'] > 0)<a class="botao botao--claro botao--pequeno" href="{{ $diaria['url'](['dia' => $dia['data'], 'dp' => null]) }}">Ver</a>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </section>
    @endif

    {{-- Importação --}}
    <section class="cartao" id="importacao" aria-labelledby="t-importacao">
        <h2 class="cartao__titulo" id="t-importacao">Importar os recursos pagos</h2>
        <p class="cartao__texto">Os recursos pagos só aparecem no <strong>PDF</strong> do demonstrativo, na seção «PG RECURSO DE GLOSAS». O .xls e o CSV do pipeline não os trazem. Para gerar o CSV, rode o extrator no PDF (ele só grava se o que leu bater, ao centavo, com os totais do próprio PDF) e importe o arquivo aqui: <code>python tools/recursos/extrair_recursos.py ARQUIVO.pdf</code>. Se o PDF do mês não tem essa seção, não há o que importar.</p>

        <form method="post" action="{{ route('pagamentos.importar') }}" enctype="multipart/form-data" data-ocupado="Importando…">
            @csrf
            <div class="campos">
                <div class="campo">
                    <label for="recursos">CSV de recursos</label>
                    <input class="entrada" type="file" id="recursos" name="recursos" accept=".csv,.txt" required>
                    <span class="campo__dica">O arquivo <code>*_RECURSOS_AAAAMM.csv</code> gerado pelo extrator. A unidade vem do código do prestador dentro do arquivo.</span>
                </div>
            </div>
            <div class="acoes">
                <button class="botao" type="submit"><x-icone nome="upload" :tam="18" /> Importar recursos</button>
            </div>
        </form>
    </section>

    {{-- Pagamento do ciclo: o que a Unimed liberou nos atendimentos + os recursos pagos --}}
    @if ($competencia)
        @php
            $liberadoCiclo = $demonstrativo?->vl_liberado;
            $recursoPago = $remessa?->vl_liberado ?? 0.0;
        @endphp
        <section class="cartao" aria-labelledby="t-ciclo">
            <h2 class="cartao__titulo cartao__titulo--menor" id="t-ciclo">O que a Unimed liberou em {{ Formato::competencia($competencia) }} · {{ $unidade->nome }}</h2>
            @if (! $demonstrativo)
                <p class="vazio">O demonstrativo de produção desta competência ainda não foi importado (etapa 2), então o total do ciclo não aparece. @if ($remessa) Os recursos pagos estão abaixo. @endif <a href="{{ route('etapa.glosas', ['unidade' => $unidade->id]) }}#importacao" style="text-decoration: underline">Importar o demonstrativo</a>.</p>
            @else
                <div class="tabela-rolagem">
                    <table class="tabela" style="min-width: 0">
                        <tbody>
                            <tr>
                                <td>Liberado nos atendimentos do ciclo<small>demonstrativo de produção, atendimentos de {{ $demonstrativo->dt_inicio?->format('d/m/Y') }} a {{ $demonstrativo->dt_fim?->format('d/m/Y') }} (<a href="{{ route('etapa.glosas', ['unidade' => $unidade->id, 'competencia' => $competencia]) }}#resultado" style="text-decoration: underline">etapa 2</a>)</small></td>
                                <td class="direita num">{{ Formato::moeda($liberadoCiclo) }}</td>
                            </tr>
                            <tr>
                                <td>Recursos de glosa pagos<small>@if ($remessa) seção «PG RECURSO DE GLOSAS» do PDF, abaixo @else nenhum recurso importado para esta competência @endif</small></td>
                                <td class="direita num">{{ Formato::moeda($recursoPago) }}</td>
                            </tr>
                            <tr>
                                <td><strong>Total liberado no demonstrativo</strong></td>
                                <td class="direita num"><strong>{{ Formato::moeda($liberadoCiclo + $recursoPago) }}</strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="contas__nota" style="margin-top: 10px">O «Total» do RESUMO no fim do PDF deve dar este mesmo número. @if (! $remessa) Se o PDF desta competência tem a seção de recursos, ela ainda não foi importada e o total vai ficar abaixo do que o PDF mostra.@endif Sobre o dia em que o dinheiro entra na conta: o demonstrativo diz o que foi liberado, não quando o pagamento cai; essa data não existe em nenhum arquivo que o sistema recebe.</p>
            @endif
        </section>
    @endif

    @if ($remessa)
        @php
            $contas = $remessa->resumo['contas'] ?? [];
            $s = $resumo['situacoes'];
            $nSemLiberacao = $s['sem_liberacao'] + $s['parcial']; // linhas com valor apresentado e sem liberação
        @endphp
        <section id="resultado" aria-labelledby="t-resultado">
            <div class="resultado__cabeca">
                <div>
                    <h2 id="t-resultado">Recursos pagos em {{ Formato::competencia($remessa->competencia) }} · {{ $remessa->unidade->nome }}</h2>
                    <p class="resultado__meta">
                        Versão {{ $remessa->versao }}@if (! $remessa->vigente) (anterior, já substituída)@endif
                        · recursos de {{ $remessa->dt_inicio?->format('d/m/Y') }}@if ($remessa->dt_fim && $remessa->dt_fim->toDateString() !== $remessa->dt_inicio?->toDateString()) a {{ $remessa->dt_fim->format('d/m/Y') }}@endif
                        · {{ Formato::numero($remessa->itens) }} itens · {{ Formato::numero($remessa->guias) }} guias
                        · importado em {{ $remessa->created_at->format('d/m/Y H:i') }}@if ($remessa->importadoPor) por {{ $remessa->importadoPor->name }}@endif
                        · arquivo «{{ $remessa->arquivo_nome }}»
                    </p>
                </div>
                <div class="acoes" style="margin: 0">
                    <a class="botao botao--claro" href="{{ route('pagamentos.exportar', array_filter(['remessa' => $remessa->id, 'situacao' => $filtro['situacao'], 'alerta' => $filtro['alerta'] ? 1 : null, 'q' => $filtro['q']])) }}">
                        <x-icone nome="download" :tam="18" /> Exportar CSV{{ array_filter($filtro) ? ' (com os filtros)' : '' }}
                    </a>
                </div>
            </div>

            @if (! empty($remessa->resumo['avisos']))
                <ul class="mensagens" style="margin: 0 0 18px">
                    @foreach ($remessa->resumo['avisos'] as $aviso)
                        <li class="mensagem mensagem--aviso"><x-icone nome="alert" :tam="18" /><span>{{ $aviso }}</span></li>
                    @endforeach
                </ul>
            @endif

            @if ($contas)
                <details class="contas contas--ok">
                    <summary>
                        <x-icone nome="check" :tam="18" />
                        Conferência das contas: as {{ count($contas) }} verificações batem. O que foi gravado é exatamente o que o arquivo trouxe.
                    </summary>
                    <div class="tabela-rolagem">
                        <table class="tabela" style="min-width: 0">
                            <thead><tr><th>Verificação</th><th class="direita">Arquivo</th><th class="direita">Gravado</th><th>Situação</th></tr></thead>
                            <tbody>
                                @foreach ($contas as $c)
                                    <tr>
                                        <td>{{ $c['nome'] }}@if ($c['detalhe'])<small>{{ $c['detalhe'] }}</small>@endif</td>
                                        <td class="direita num">{{ $c['esperado'] }}</td>
                                        <td class="direita num">{{ $c['obtido'] }}</td>
                                        <td><span class="selo selo--{{ $c['ok'] ? 'ok' : 'erro' }}">{{ $c['ok'] ? 'Bate' : 'Não bate' }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="contas__nota">Isto prova que a importação não perdeu nem duplicou nada. Que o CSV bate com o PDF é conferido pelo extrator, antes de gravar o arquivo.</p>
                </details>
            @endif

            <div class="kpis">
                <div class="kpi">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Recorrido</span>
                    <span class="kpi__valor">{{ Formato::moeda($resumo['recursado']) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($resumo['itens']) }} itens · {{ Formato::numero($resumo['guias']) }} guias · pago + sem liberação</span>
                </div>
                <div class="kpi kpi--ok">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Pago pela Unimed</span>
                    <span class="kpi__valor">{{ Formato::moeda($resumo['liberado']) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($s['pago'] + $s['parcial']) }} itens com valor liberado · {{ Formato::percentual($resumo['recursado'] > 0 ? $resumo['liberado'] / $resumo['recursado'] : null, 1) }} do recorrido</span>
                </div>
                <div class="kpi {{ $nSemLiberacao > 0 ? 'kpi--erro' : '' }}">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Sem liberação</span>
                    <span class="kpi__valor">{{ Formato::moeda($resumo['apresentado']) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($nSemLiberacao) }} {{ $nSemLiberacao === 1 ? 'item' : 'itens' }} com valor apresentado e sem liberação: o arquivo não diz se foi negado ou está em análise</span>
                </div>
                <div class="kpi kpi--roxo">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Glosa original recuperada</span>
                    <span class="kpi__valor">{{ Formato::percentual($resumo['glosa_ligada'] > 0 ? $resumo['liberado_ligado'] / $resumo['glosa_ligada'] : null, 1) }}</span>
                    <span class="kpi__sub">{{ Formato::moeda($resumo['liberado_ligado']) }} pagos de {{ Formato::moeda($resumo['glosa_ligada']) }} glosados, em {{ Formato::numero($resumo['ligados']) }} de {{ Formato::numero($resumo['itens']) }} itens ligados à glosa</span>
                </div>
            </div>

            @if ($resumo['com_alerta'] > 0)
                <ul class="mensagens" style="margin: 0 0 18px">
                    @foreach ($alertas as $codigo => [$tom, $rotulo, $dica])
                        @if ($resumo['alertas'][$codigo] > 0)
                            <li class="mensagem mensagem--{{ $tom }}"><x-icone nome="alert" :tam="18" /><span><strong>{{ Formato::numero($resumo['alertas'][$codigo]) }} {{ $resumo['alertas'][$codigo] === 1 ? 'item' : 'itens' }} com «{{ $rotulo }}»</strong>: {{ $dica }}</span></li>
                        @endif
                    @endforeach
                    <li class="mensagem mensagem--aviso"><x-icone nome="info" :tam="18" /><span><a href="{{ $url(['alerta' => 1, 'page' => null]) }}" style="text-decoration: underline">Ver só os itens com alerta</a>.</span></li>
                </ul>
            @endif

            {{-- De onde vêm --}}
            <section class="cartao" aria-labelledby="t-origem">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-origem">De onde vêm estes recursos</h3>
                <p class="cartao__texto">Cada linha agrupa os recursos pela competência da glosa original e pelo motivo dela. «Glosa original» é o que a Unimed glosou naquele demonstrativo; «Pago» e «Sem liberação» é o que veio agora.</p>
                <div class="tabela-rolagem">
                    <table class="tabela" style="min-width: 720px">
                        <thead><tr><th>Glosa de</th><th>Motivo</th><th class="direita">Itens</th><th class="direita">Glosa original</th><th class="direita">Pago</th><th class="direita">Sem liberação</th><th class="direita">Demora</th></tr></thead>
                        <tbody>
                            @foreach ($resumo['origens'] as $o)
                                <tr>
                                    <td>@if ($o['competencia']){{ Formato::competencia($o['competencia']) }}@else <span class="etiqueta etiqueta--erro">sem glosa original</span>@endif</td>
                                    <td>{{ $o['motivos'] }}</td>
                                    <td class="direita num">{{ Formato::numero($o['itens']) }}</td>
                                    <td class="direita num">{{ $o['competencia'] ? Formato::moeda($o['glosa']) : '—' }}</td>
                                    <td class="direita num">{{ Formato::moeda($o['liberado']) }}</td>
                                    <td class="direita num {{ $o['sem_liberacao'] > 0 ? 'negativo' : '' }}">{{ $o['sem_liberacao'] > 0 ? Formato::moeda($o['sem_liberacao']) : '—' }}</td>
                                    <td class="direita num">{{ $o['atraso'] !== null ? $o['atraso'].' '.($o['atraso'] === 1 ? 'mês' : 'meses') : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="contas__nota" style="margin-top: 10px">«Demora» é a distância entre a competência da glosa e a deste demonstrativo.</p>
            </section>

            {{-- Itens --}}
            <section class="cartao" id="itens" aria-labelledby="t-itens">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-itens">Recursos do demonstrativo</h3>
                <div class="chips">
                    <a class="chip {{ $filtro['situacao'] || $filtro['alerta'] ? '' : 'is-ativo' }}" href="{{ $url(['situacao' => null, 'alerta' => null, 'page' => null]) }}">Todos <b>{{ Formato::numero($resumo['itens']) }}</b></a>
                    @foreach (['pago' => 'dot-ok', 'parcial' => 'dot-aviso', 'sem_liberacao' => 'dot-erro'] as $sit => $dot)
                        @if ($s[$sit])
                            <a class="chip {{ $filtro['situacao'] === $sit ? 'is-ativo' : '' }}" href="{{ $url(['situacao' => $filtro['situacao'] === $sit ? null : $sit, 'page' => null]) }}">
                                <span class="chip__ponto {{ $dot }}"></span>{{ $rotuloSituacao[$sit] }} <b>{{ Formato::numero($s[$sit]) }}</b>
                            </a>
                        @endif
                    @endforeach
                    @if ($resumo['com_alerta'] > 0)
                        <a class="chip {{ $filtro['alerta'] ? 'is-ativo' : '' }}" href="{{ $url(['alerta' => $filtro['alerta'] ? null : 1, 'page' => null]) }}">Com alerta <b>{{ Formato::numero($resumo['com_alerta']) }}</b></a>
                    @endif
                </div>

                <form method="get" action="{{ route('etapa.pagamentos') }}#itens" class="filtros">
                    @foreach ($base as $nome => $valor)
                        <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
                    @endforeach
                    @if ($filtro['situacao']) <input type="hidden" name="situacao" value="{{ $filtro['situacao'] }}"> @endif
                    @if ($filtro['alerta']) <input type="hidden" name="alerta" value="1"> @endif
                    <input class="entrada" type="search" name="q" value="{{ $filtro['q'] }}" placeholder="Buscar guia ou beneficiário" aria-label="Buscar guia ou beneficiário">
                    <button class="botao botao--claro botao--pequeno" type="submit"><x-icone nome="search" :tam="16" /> Buscar</button>
                    @if (array_filter($filtro))
                        <a href="{{ $url(['situacao' => null, 'alerta' => null, 'q' => null, 'page' => null]) }}" style="text-decoration: underline; font-size: 14px">Limpar filtros</a>
                    @endif
                </form>

                <div class="tabela-rolagem">
                    <table class="tabela">
                        <thead>
                            <tr>
                                <th>Recurso</th><th>Guia</th><th>Beneficiário</th><th>Glosa original</th>
                                <th class="direita">Apresentado</th><th class="direita">Liberado</th><th>Situação</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($itens as $a)
                                @php
                                    $i = $a['item'];
                                    $g = $a['glosa'];
                                @endphp
                                <tr>
                                    <td class="num">{{ $i->dt_item?->format('d/m') ?? '—' }}@if ($i->dt_item)<small>{{ Formato::diaSemana($i->dt_item->toDateString()) }}</small>@endif</td>
                                    <td class="guias">{{ $i->guia }}@if ($i->conta)<small>conta {{ $i->conta }}</small>@endif</td>
                                    <td>{{ $i->beneficiario ?? '—' }}@if ($i->item_descricao)<small>{{ $i->item_descricao }}</small>@endif</td>
                                    <td>
                                        @if ($g)
                                            {{ Formato::competencia($a['competencia_glosa']) }}@if ($g->dt_item) <small>atendimento de {{ $g->dt_item->format('d/m/Y') }}</small>@endif
                                            <small>{{ $a['motivos'] === [] ? 'sem motivo no relatório' : implode(', ', $a['motivos']) }} · glosado {{ Formato::moeda($g->vl_glosa) }}</small>
                                        @elseif ($a['ligacao'] === 'ambigua')
                                            <span class="etiqueta etiqueta--erro">{{ $a['candidatas'] }} glosas possíveis</span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="direita num">{{ Formato::moeda($i->vl_apresentado) }}</td>
                                    <td class="direita num">{{ Formato::moeda($i->vl_liberado) }}</td>
                                    <td>
                                        <span class="selo selo--{{ $tomSituacao[$i->situacao] ?? 'neutro' }}">{{ $rotuloSituacao[$i->situacao] ?? $i->situacao }}</span>
                                        @foreach ($a['alertas'] as $codigo)
                                            <span class="etiqueta {{ $alertas[$codigo][0] === 'erro' ? 'etiqueta--erro' : '' }}" title="{{ $alertas[$codigo][2] }}@if ($codigo === 'repetida' && $a['repetida_em']) Também em: {{ implode(', ', array_map(fn ($c) => Formato::competencia($c), $a['repetida_em'])) }}.@endif">{{ $alertas[$codigo][1] }}</span>
                                        @endforeach
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" style="padding: 22px; color: var(--ink-2)">Nenhum recurso com esses filtros.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $itens->links('partials.paginacao') }}
            </section>

            {{-- Versões --}}
            @if ($versoes->count() > 1)
                <section class="cartao" aria-labelledby="t-versoes">
                    <h3 class="cartao__titulo cartao__titulo--menor" id="t-versoes">Versões desta competência</h3>
                    <p class="cartao__texto">A Unimed reemitiu este demonstrativo. Só a versão vigente conta; as anteriores ficam guardadas para comparação.</p>
                    <div class="tabela-rolagem">
                        <table class="tabela" style="min-width: 640px">
                            <thead><tr><th>Versão</th><th>Importada em</th><th class="direita">Itens</th><th class="direita">Apresentado</th><th class="direita">Liberado</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($versoes as $v)
                                    <tr>
                                        <td class="num">v{{ $v->versao }} @if ($v->vigente)<span class="selo selo--ok">vigente</span>@endif</td>
                                        <td class="num">{{ $v->created_at->format('d/m/Y H:i') }}</td>
                                        <td class="direita num">{{ Formato::numero($v->itens) }}</td>
                                        <td class="direita num">{{ Formato::moeda($v->vl_apresentado) }}</td>
                                        <td class="direita num">{{ Formato::moeda($v->vl_liberado) }}</td>
                                        <td class="direita">
                                            @if ($v->id === $remessa->id)
                                                <span class="selo selo--info">Aberta</span>
                                            @else
                                                <a class="botao botao--claro botao--pequeno" href="{{ route('etapa.pagamentos', ['unidade' => $unidade->id, 'competencia' => $v->competencia, 'v' => $v->versao]) }}#resultado">Abrir</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif
        </section>
    @elseif ($competencia)
        <section class="cartao" id="resultado">
            <p class="vazio">Nenhum recurso importado para {{ $unidade->nome }} em {{ Formato::competencia($competencia) }}. Se o PDF desta competência tem a seção «PG RECURSO DE GLOSAS», gere o CSV com o extrator e importe acima; se não tem, não há recurso a conferir neste ciclo.</p>
        </section>
    @endif
@endsection

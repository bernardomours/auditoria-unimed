@extends('layouts.app')

@section('titulo', 'Conferência de Faturamento')

@section('conteudo')
    @use('App\Enums\Classe')
    @use('App\Support\Formato')
    @php
        $mensagens = session('mensagens', []);
        foreach ($errors->all() as $erro) {
            $mensagens[] = ['nivel' => 'erro', 'texto' => $erro];
        }
        $icones = ['ok' => 'check', 'aviso' => 'alert', 'erro' => 'alert'];
    @endphp

    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Conferência de Faturamento <span class="titulo__ponto" aria-hidden="true"></span></h1>
    <p class="subtitulo">Etapa 1 · Klingo × rastreabilidade: confira o faturamento e acompanhe as ocorrências diárias.</p>

    @include('partials.etapas', ['ativa' => 1])

    @if ($mensagens)
        <ul class="mensagens" style="margin-bottom: 22px" role="status">
            @foreach ($mensagens as $m)
                <li class="mensagem mensagem--{{ $m['nivel'] }}"><x-icone :nome="$icones[$m['nivel']] ?? 'info'" :tam="18" /><span>{{ $m['texto'] }}</span></li>
            @endforeach
        </ul>
    @endif

    {{-- Contexto --}}
    <section class="cartao" aria-labelledby="t-contexto">
        <h2 class="cartao__titulo" id="t-contexto">Contexto financeiro</h2>
        <p class="cartao__texto">A unidade e a competência selecionadas são usadas nas quatro etapas.</p>

        <form method="get" action="{{ route('conferencia') }}" class="campos">
            <div class="campo">
                <label for="unidade">Unidade</label>
                <select class="selecao" id="unidade" name="unidade" data-auto-envia>
                    @foreach ($unidades as $u)
                        <option value="{{ $u->id }}" @selected($u->id === $unidade->id)>{{ $u->nome }}</option>
                    @endforeach
                </select>
            </div>
            <div class="campo">
                <label for="operadora">Operadora</label>
                <select class="selecao" id="operadora" name="operadora" data-auto-envia>
                    @foreach ($operadoras as $o)
                        <option value="{{ $o->id }}" @selected($o->id === $operadora->id)>{{ $o->nome }}</option>
                    @endforeach
                </select>
            </div>
            <div class="campo">
                <label for="competencia">Competência</label>
                <input class="entrada" type="month" id="competencia" name="competencia" value="{{ $competencia }}" data-auto-envia>
            </div>
            <div class="campo">
                <label for="janela">Janela oficial de faturamento</label>
                <select class="selecao" id="janela" name="janela" data-auto-envia>
                    <option value="">Todas as janelas da competência</option>
                    @foreach ($janelas as $j)
                        <option value="{{ $j->id }}" @selected($j->id === $janelaId)>{{ $j->nome }}</option>
                    @endforeach
                </select>
            </div>
            <noscript><button class="botao" type="submit">Aplicar</button></noscript>
        </form>

        <div class="janelas">
            <p>
                <x-icone nome="calendar" :tam="18" />
                <span><strong>Período dos atendimentos da competência {{ Formato::competencia($competencia) }}: {{ Formato::data($periodo['inicio']) }} a {{ Formato::data($periodo['fim']) }}</strong>@if ($periodo['pagamento']) · pagamento previsto {{ Formato::data($periodo['pagamento']) }}@endif @if (! $periodo['calendario']) · calendário desta competência ainda não cadastrado: datas calculadas pela regra, confira com a Unimed @endif</span>
            </p>
            @php
                $mostradas = $janelaId ? $janelas->where('id', $janelaId) : $janelas;
            @endphp
            @forelse ($mostradas as $j)
                <p>
                    <x-icone nome="calendar" :tam="18" />
                    <span>{{ $j->nome }} · {{ $j->inicio->format('d/m/Y') }} a {{ $j->fim->format('d/m/Y') }}@if ($j->pagamento_previsto) · pagamento previsto {{ $j->pagamento_previsto->format('d/m/Y') }}@endif</span>
                </p>
            @empty
                <p>
                    <x-icone nome="calendar" :tam="18" />
                    <span>Nenhuma janela cadastrada para {{ Formato::competencia($competencia) }}. <a href="{{ route('configuracoes') }}" style="text-decoration: underline">Cadastrar em Configurações</a>.</span>
                </p>
            @endforelse
            <small>As janelas se referem ao envio. O demonstrativo apresenta valores da competência inteira. A escolha da janela fica apenas registrada na conferência: ela não filtra o cruzamento nem muda os pagamentos. O período dos atendimentos vem das janelas do portal e XML/TISS.</small>
        </div>
    </section>

    {{-- Importação --}}
    <section class="cartao" id="importacao" aria-labelledby="t-importacao">
        <h2 class="cartao__titulo" id="t-importacao">Importação para conferência</h2>
        <p class="cartao__texto">Compare o Klingo com o relatório de rastreabilidade diário. Importe os arquivos, escolha as versões e execute a conferência; os originais e as execuções anteriores ficam preservados.</p>

        <form method="post" action="{{ route('importacoes.store') }}" enctype="multipart/form-data" data-ocupado="Importando…">
            @csrf
            @foreach ($base as $nome => $valor)
                <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
            @endforeach
            <div class="upload">
                <div class="upload__zona">
                    <h3><x-icone nome="upload" /> Arquivo A — Faturamento Klingo</h3>
                    <p>Tabela do Klingo (.xls), CSV ou TSV, até 12 MB cada. Dá para escolher vários de uma vez (por exemplo, as duas unidades).</p>
                    <input class="entrada" type="file" name="klingo[]" multiple accept=".xls,.csv,.tsv,.txt,.html,.htm" aria-label="Arquivo A, faturamento do Klingo">
                </div>
                <div class="upload__zona">
                    <h3><x-icone nome="upload" /> Arquivo B — Relatório de Rastreabilidade</h3>
                    <p>CSV ou TSV diário da Unimed, até 12 MB cada. Dá para escolher vários dias de uma vez.</p>
                    <input class="entrada" type="file" name="rastreabilidade[]" multiple accept=".csv,.tsv,.txt,.xls" aria-label="Arquivo B, relatórios de rastreabilidade">
                </div>
            </div>
            <div class="acoes">
                <button class="botao" type="submit"><x-icone nome="upload" :tam="18" /> Importar arquivos</button>
                <span class="campo__dica">A unidade é lida de dentro de cada arquivo. PDF e XLSX ainda não são lidos: use o CSV do pipeline.</span>
            </div>
        </form>
    </section>

    {{-- Versões e execução --}}
    <section class="cartao" id="execucao" aria-labelledby="t-execucao">
        <h2 class="cartao__titulo" id="t-execucao">Escolher versões e executar</h2>
        <p class="cartao__texto">Cada arquivo importado é uma versão. Marque as que entram na conferência de {{ $unidade->nome }} em {{ Formato::competencia($competencia) }}. Se importou de novo um período corrigido, desmarque a versão antiga do Klingo.</p>

        <form method="post" action="{{ route('conferencias.store') }}" data-ocupado="Conferindo…">
            @csrf
            @foreach ($base as $nome => $valor)
                <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
            @endforeach

            <div class="versoes">
                <div>
                    <h3>Klingo</h3>
                    @if ($versoesKlingo->isEmpty())
                        <p class="vazio" style="margin-top: 12px">Nenhum arquivo do Klingo cobre esta competência. Importe o Arquivo A acima.</p>
                    @else
                        <ul class="versoes__lista">
                            @foreach ($versoesKlingo as $v)
                                <li>
                                    <label class="versao">
                                        <input type="checkbox" name="klingo[]" value="{{ $v->id }}" checked>
                                        <span class="versao__texto">
                                            <strong title="{{ $v->nome_original }}">{{ $v->nome_original }}</strong>
                                            <small>{{ $v->cobertura() }} · {{ Formato::numero($v->linhas) }} linhas · importado {{ $v->created_at->format('d/m H:i') }}</small>
                                        </span>
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                <div>
                    <h3>Rastreabilidade <small style="font-weight: 400; color: var(--muted)">· {{ $versoesRast->count() }} dia(s)</small></h3>
                    @if ($versoesRast->isEmpty())
                        <p class="vazio" style="margin-top: 12px">Nenhuma rastreabilidade desta competência. Importe o Arquivo B acima.</p>
                    @else
                        <ul class="versoes__lista">
                            @foreach ($versoesRast as $v)
                                <li>
                                    <label class="versao">
                                        <input type="checkbox" name="rastreabilidade[]" value="{{ $v->id }}" checked>
                                        <span class="versao__texto">
                                            <strong title="{{ $v->nome_original }}">{{ $v->cobertura() }} · {{ $v->nome_original }}</strong>
                                            <small>{{ Formato::numero($v->linhas) }} guias · importado {{ $v->created_at->format('d/m H:i') }}</small>
                                        </span>
                                    </label>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            <div class="execucao">
                <div class="campo">
                    <label for="prazo">Prazo de espera (dias)</label>
                    <input class="entrada num" type="number" id="prazo" name="prazo" min="0" max="15" value="{{ old('prazo', $prazoPadrao) }}">
                    <span class="campo__dica">Quantos dias esperar a Unimed registrar antes de chamar de “não registrado”.</span>
                </div>
                <button class="botao" type="submit"><x-icone nome="play" :tam="18" /> Executar conferência</button>
            </div>
        </form>
    </section>

    {{-- Resultado --}}
    @if ($conferencia)
        <section id="resultado" aria-labelledby="t-resultado">
            <div class="resultado__cabeca">
                <div>
                    <h2 id="t-resultado">Resultado da conferência</h2>
                    <p class="resultado__meta">
                        Versão {{ $conferencia->versao }} · {{ Formato::data($resumo['periodo'][0], 'd/m') }} a {{ Formato::data($resumo['periodo'][1]) }}
                        · executada em {{ $conferencia->created_at->format('d/m/Y H:i') }}@if ($conferencia->executor) por {{ $conferencia->executor->name }}@endif
                        · {{ $versoesUsadasK->count() }} arquivo(s) do Klingo e {{ $versoesUsadasR }} dia(s) de rastreabilidade
                        · espera de {{ $conferencia->prazo_dias }} dia(s)
                        @if ($conferencias->count() > 1) · <a href="#execucoes" style="text-decoration: underline">{{ $conferencias->count() }} versões desta conferência</a>@endif
                    </p>
                </div>
                <a class="botao botao--claro" href="{{ route('conferencias.exportar', array_filter(['conferencia' => $conferencia->id, 'status' => $filtro['status'], 'dia' => $filtro['dia'], 'q' => $filtro['q'], 'tempo' => $filtro['tempo'] ? 1 : null])) }}">
                    <x-icone nome="download" :tam="18" /> Exportar CSV{{ array_filter($filtro) ? ' (com os filtros)' : '' }}
                </a>
            </div>

            @if ($resumo['avisos'])
                <ul class="mensagens" style="margin: 0 0 18px">
                    @foreach ($resumo['avisos'] as $aviso)
                        <li class="mensagem mensagem--aviso"><x-icone nome="alert" :tam="18" /><span>{{ $aviso }}</span></li>
                    @endforeach
                </ul>
            @endif

            @php
                $contas = $resumo['contas'] ?? [];
                $contasOk = $resumo['contas_ok'] ?? null;
            @endphp
            @if ($contas)
                <details class="contas {{ $contasOk ? 'contas--ok' : 'contas--erro' }}" @if (! $contasOk) open @endif>
                    <summary>
                        <x-icone :nome="$contasOk ? 'check' : 'alert'" :tam="18" />
                        @if ($contasOk)
                            Conferência das contas: as {{ count($contas) }} verificações batem. Nenhum atendimento ou guia sumiu nem foi contado duas vezes.
                        @else
                            Conferência das contas: há divergência. Não use este resultado antes de revisar.
                        @endif
                    </summary>
                    <div class="tabela-rolagem">
                        <table class="tabela" style="min-width: 0">
                            <thead><tr><th>Verificação</th><th class="direita">Esperado</th><th class="direita">Obtido</th><th>Situação</th></tr></thead>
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
                    <p class="contas__nota">Isto prova que nada se perdeu no cruzamento. Se cada pareamento está certo é outra pergunta, medida contra o nome completo que a Unimed registra em cada guia.</p>
                </details>
            @endif

            <div class="kpis">
                <div class="kpi">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Faturado no Klingo</span>
                    <span class="kpi__valor">{{ Formato::moeda($kpis['faturado_valor']) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($kpis['faturado_sessoes']) }} sessões · {{ Formato::numero($kpis['faturado_linhas']) }} atendimentos</span>
                </div>
                <div class="kpi kpi--ok">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Confirmado na Unimed</span>
                    <span class="kpi__valor">{{ Formato::percentual($kpis['taxa']) }}</span>
                    <span class="kpi__sub">{{ Formato::moeda($kpis['confirmado_valor']) }} · {{ Formato::numero($kpis['confirmado_sessoes']) }} sessões com guia</span>
                </div>
                <div class="kpi kpi--erro">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Sem guia na Unimed</span>
                    <span class="kpi__valor">{{ Formato::moeda($kpis['sem_guia_valor']) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($kpis['sem_guia_sessoes']) }} sessões depois do prazo de espera</span>
                    @if ($kpis['pendente_sessoes'])
                        <span class="kpi__sub">+ {{ Formato::moeda($kpis['pendente_valor']) }} ainda dentro do prazo ({{ Formato::numero($kpis['pendente_sessoes']) }} sessões)</span>
                    @endif
                    @if ($kpis['sem_arquivo_sessoes'])
                        <span class="kpi__sub">+ {{ Formato::moeda($kpis['sem_arquivo_valor']) }} em dias sem rastreabilidade importada</span>
                    @endif
                </div>
                <div class="kpi kpi--roxo">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Só na Unimed</span>
                    <span class="kpi__valor">{{ Formato::numero($kpis['so_unimed_guias']) }} {{ $kpis['so_unimed_guias'] === 1 ? 'guia' : 'guias' }}</span>
                    <span class="kpi__sub">{{ Formato::numero($kpis['so_unimed_sessoes']) }} sessões sem atendimento no Klingo @if ($kpis['so_unimed_valor'] > 0)· cerca de {{ Formato::moeda($kpis['so_unimed_valor']) }}@endif</span>
                </div>
                <div class="kpi kpi--aviso">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Divergências</span>
                    <span class="kpi__valor">{{ Formato::numero($kpis['diverg_itens']) }}</span>
                    <span class="kpi__sub">Quantidade, profissional ou procedimento · diferença de {{ Formato::moeda($kpis['diverg_valor']) }}</span>
                </div>
                <a class="kpi kpi--aviso" href="{{ $url(['tempo' => 1, 'status' => null]) }}" style="text-decoration: none">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Sessões muito curtas</span>
                    <span class="kpi__valor">{{ Formato::numero($kpis['alerta_tempo']) }}</span>
                    <span class="kpi__sub">Guias com menos da metade do tempo esperado ou sem check-out válido. É onde caem as glosas por tempo (CM107). Ver as linhas.</span>
                </a>
            </div>

            <section class="cartao fita-bloco" aria-labelledby="t-fita">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-fita">Dia a dia</h3>
                <p class="cartao__texto cartao__texto--curto">Cada traço é um dia; a altura é o número de sessões no Klingo. Clique num dia para ver só as linhas dele.</p>
                <div class="fita" role="list">
                    @foreach ($fita as $d)
                        <a role="listitem" href="{{ $d['url'] }}" class="fita__dia {{ $d['classe'] }} {{ $d['selecionado'] ? 'is-selecionado' : '' }}" title="{{ $d['titulo'] }}" aria-label="{{ $d['titulo'] }}">
                            <span class="fita__area"><span class="fita__barra" style="height: {{ $d['altura'] }}%"></span></span>
                            <span class="fita__num {{ $d['mostra'] ? 'mostra' : '' }}">{{ $d['numero'] }}<small>{{ $d['semana'] }}</small></span>
                        </a>
                    @endforeach
                </div>
                <div class="legenda">
                    <span><i></i> Sem ocorrências</span>
                    <span><i class="aviso"></i> Com ocorrências</span>
                    <span><i class="sem-arquivo"></i> Sem rastreabilidade importada: não dá para concluir</span>
                </div>

                <details class="por-dia">
                    <summary>Ver os dias em tabela</summary>
                    <div class="tabela-rolagem">
                        <table class="tabela">
                            <thead><tr><th>Dia</th><th class="direita">Sessões Klingo</th><th class="direita">Sessões Unimed</th><th class="direita">Diferença</th><th class="direita">Ocorrências</th><th>Rastreabilidade</th></tr></thead>
                            <tbody>
                                @foreach ($resumo['dias'] as $d)
                                    <tr>
                                        <td class="num">{{ Formato::data($d['data'], 'd/m') }} · {{ Formato::diaSemana($d['data']) }}</td>
                                        <td class="direita num">{{ $d['klingo_sessoes'] }}</td>
                                        <td class="direita num">{{ $d['tem_arquivo'] ? $d['unimed_sessoes'] : '—' }}</td>
                                        <td class="direita num">{{ $d['tem_arquivo'] ? $d['klingo_sessoes'] - $d['unimed_sessoes'] : '—' }}</td>
                                        <td class="direita num">{{ $d['problemas'] }}</td>
                                        <td>{{ $d['tem_arquivo'] ? 'Importada' : 'Não importada' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            </section>

            <section class="cartao" aria-labelledby="t-linhas">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-linhas">Linhas da conferência</h3>
                @php
                    $totalItens = array_sum(array_column($resumo['por_status'], 'itens'));
                @endphp
                <div class="distribuicao" role="img" aria-label="Distribuição das {{ $totalItens }} linhas por situação">
                    @foreach ($statusOrdenados as $s)
                        @php
                            $n = $resumo['por_status'][$s->value]['itens'];
                        @endphp
                        @if ($n)
                            <span class="dot-{{ $s->tom() }}" style="flex: {{ $n }} 1 0" title="{{ $s->rotulo() }}: {{ $n }}"></span>
                        @endif
                    @endforeach
                </div>
                <div class="chips">
                    <a class="chip {{ $filtro['status'] ? '' : 'is-ativo' }}" href="{{ $url(['status' => null]) }}">Todas <b>{{ Formato::numero($totalItens) }}</b></a>
                    @foreach ($statusOrdenados as $s)
                        @php
                            $n = $resumo['por_status'][$s->value]['itens'];
                        @endphp
                        @if ($n)
                            <a class="chip {{ $filtro['status'] === $s->value ? 'is-ativo' : '' }}" href="{{ $url(['status' => $filtro['status'] === $s->value ? null : $s->value]) }}" title="{{ $s->descricao() }}">
                                <span class="chip__ponto dot-{{ $s->tom() }}"></span>{{ $s->rotulo() }} <b>{{ Formato::numero($n) }}</b>
                            </a>
                        @endif
                    @endforeach
                </div>

                <form method="get" action="{{ route('conferencia') }}#resultado" class="filtros">
                    @foreach ($base as $nome => $valor)
                        <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
                    @endforeach
                    <input type="hidden" name="c" value="{{ $conferencia->id }}">
                    @if ($filtro['status']) <input type="hidden" name="status" value="{{ $filtro['status'] }}"> @endif
                    @if ($filtro['dia']) <input type="hidden" name="dia" value="{{ $filtro['dia'] }}"> @endif
                    <input class="entrada" type="search" name="q" value="{{ $filtro['q'] }}" placeholder="Buscar paciente, profissional ou guia" aria-label="Buscar paciente, profissional ou guia">
                    <label><input type="checkbox" name="tempo" value="1" @checked($filtro['tempo']) data-auto-envia> Só sessões muito curtas ou sem check-out</label>
                    <button class="botao botao--claro botao--pequeno" type="submit"><x-icone nome="search" :tam="16" /> Buscar</button>
                    @if (array_filter($filtro))
                        <a href="{{ $url(['status' => null, 'dia' => null, 'q' => null, 'tempo' => null]) }}" style="text-decoration: underline; font-size: 14px">Limpar filtros @if ($filtro['dia'])(dia {{ Formato::data($filtro['dia'], 'd/m') }})@endif</a>
                    @endif
                </form>

                <div class="tabela-rolagem">
                    <table class="tabela tabela--linhas">
                        <thead>
                            <tr>
                                <th>Dia</th><th>Situação</th><th>Paciente</th><th>Procedimento</th><th>Profissional</th>
                                <th class="direita">Sessões<br>Klingo · Unimed</th><th class="direita">Valor Klingo</th><th class="direita">Diferença</th><th>Guia(s)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($itens as $i)
                                <tr>
                                    <td class="num">{{ $i->data->format('d/m') }}<small>{{ Formato::diaSemana($i->data->toDateString()) }}</small></td>
                                    <td>
                                        <span class="selo selo--{{ $i->status->tom() }}">{{ $i->status->rotulo() }}</span>
                                        @if ($i->motivo)<small class="motivo">{{ $i->motivo }}</small>@endif
                                        @if ($i->nome_aproximado)<span class="etiqueta">nome aproximado</span>@endif
                                        @if ($i->alerta_tempo)
                                            <span class="etiqueta" title="{{ $i->duracao_min === null ? 'Sem check-out válido' : $i->duracao_min.' min registrados de '.$i->duracao_esperada_min.' esperados' }}">{{ $i->duracao_min === null ? 'sem check-out' : 'sessão muito curta' }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $i->paciente ?? $i->beneficiario }}
                                        @if (! $i->paciente)<small>nome truncado pela Unimed</small>@endif
                                    </td>
                                    <td>
                                        {{ Classe::rotuloDe($i->classe) }}
                                        @if ($i->classe_unimed && $i->classe_unimed !== $i->classe)<small>Unimed: {{ Classe::rotuloDe($i->classe_unimed) }}</small>@endif
                                    </td>
                                    <td>{{ $i->profissional }}</td>
                                    <td class="direita num">{{ $i->qtd_klingo }} · {{ $i->qtd_unimed }}</td>
                                    <td class="direita num">{{ $i->valor_klingo === null ? '—' : Formato::moeda($i->valor_klingo) }}</td>
                                    <td class="direita num {{ ($i->valor_diferenca ?? 0) > 0 ? 'negativo' : '' }}">{{ $i->valor_diferenca === null || abs($i->valor_diferenca) < 0.005 ? '—' : Formato::moeda($i->valor_diferenca) }}</td>
                                    <td class="guias">
                                        {{ $i->guias ? implode(', ', $i->guias) : '—' }}
                                        @if ($i->id_atend)<small>Klingo {{ $i->id_atend }}</small>@endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" style="padding: 22px; color: var(--ink-2)">Nenhuma linha com esses filtros.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $itens->links('partials.paginacao') }}
            </section>
        </section>
    @endif

    {{-- Execuções anteriores --}}
    <section class="cartao" id="execucoes" aria-labelledby="t-execucoes">
        <h2 class="cartao__titulo" id="t-execucoes">Execuções desta conferência</h2>
        @if ($conferencias->isEmpty())
            <p class="vazio">Nenhuma conferência executada para {{ $unidade->nome }} em {{ Formato::competencia($competencia) }}. Importe os arquivos e use “Executar conferência”.</p>
        @else
            <p class="cartao__texto">Cada execução fica guardada com os arquivos que usou. Abrir uma versão antiga não altera nada.</p>
            <div class="tabela-rolagem">
                <table class="tabela" style="min-width: 760px">
                    <thead><tr><th>Versão</th><th>Executada em</th><th>Por</th><th class="direita">Confirmado</th><th class="direita">Sem guia (R$)</th><th class="direita">Pendente (R$)</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($conferencias as $c)
                            <tr>
                                <td class="num">v{{ $c->versao }}</td>
                                <td class="num">{{ $c->created_at->format('d/m/Y H:i') }}</td>
                                <td>{{ $c->executor?->name ?? '—' }}</td>
                                <td class="direita num">{{ Formato::percentual($c->resumo['taxa_confirmacao']) }}</td>
                                <td class="direita num">{{ Formato::moeda($c->resumo['por_status']['nao_registrado']['valor_diferenca']) }}</td>
                                <td class="direita num">{{ Formato::moeda($c->resumo['por_status']['pendente']['valor_diferenca']) }}</td>
                                <td class="direita">
                                    @if ($conferencia && $c->id === $conferencia->id)
                                        <span class="selo selo--info">Aberta</span>
                                    @else
                                        <a class="botao botao--claro botao--pequeno" href="{{ route('conferencia', $base + ['c' => $c->id]) }}#resultado">Abrir</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection

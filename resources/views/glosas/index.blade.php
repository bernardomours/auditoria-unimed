@extends('layouts.app')

@section('titulo', 'Auditoria de Glosas e Recursos')

@section('conteudo')
    @use('App\Support\Formato')
    @php
        $mensagens = session('mensagens', []);
        foreach ($errors->all() as $erro) {
            $mensagens[] = ['nivel' => 'erro', 'texto' => $erro];
        }
        $icones = ['ok' => 'check', 'aviso' => 'alert', 'erro' => 'alert'];
        $rotuloSituacao = ['liberado' => 'Liberado', 'parcial' => 'Glosa parcial', 'glosado' => 'Glosado'];
        $tomSituacao = ['liberado' => 'ok', 'parcial' => 'aviso', 'glosado' => 'erro'];
    @endphp

    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Auditoria de Glosas e Recursos <span class="titulo__ponto" aria-hidden="true"></span></h1>
    <p class="subtitulo">Etapa 2 · demonstrativo da Unimed: o que foi apresentado, glosado e liberado, ligado ao Klingo pela guia.</p>

    @include('partials.etapas', ['ativa' => 2])

    @if ($mensagens)
        <ul class="mensagens" style="margin-bottom: 22px" role="status">
            @foreach ($mensagens as $m)
                <li class="mensagem mensagem--{{ $m['nivel'] }}"><x-icone :nome="$icones[$m['nivel']] ?? 'info'" :tam="18" /><span>{{ $m['texto'] }}</span></li>
            @endforeach
        </ul>
    @endif

    {{-- Contexto --}}
    <section class="cartao" aria-labelledby="t-contexto">
        <h2 class="cartao__titulo" id="t-contexto">Demonstrativo</h2>
        <p class="cartao__texto">A competência do demonstrativo reúne atendimentos de um ciclo (em geral do dia 21 ao dia 20), por isso ela não coincide com o mês do calendário da etapa 1.</p>

        @if ($competencias->isEmpty())
            <form method="get" action="{{ route('etapa.glosas') }}" class="campos">
                <div class="campo">
                    <label for="unidade">Unidade</label>
                    <select class="selecao" id="unidade" name="unidade" data-auto-envia>
                        @foreach ($unidades as $u)
                            <option value="{{ $u->id }}" @selected($u->id === $unidade->id)>{{ $u->nome }}</option>
                        @endforeach
                    </select>
                </div>
            </form>
            <p class="vazio" style="margin-top: 18px">Nenhum demonstrativo importado para {{ $unidade->nome }}. Importe o arquivo abaixo.</p>
        @else
            <form method="get" action="{{ route('etapa.glosas') }}" class="campos">
                <div class="campo">
                    <label for="unidade">Unidade</label>
                    <select class="selecao" id="unidade" name="unidade" data-auto-envia>
                        @foreach ($unidades as $u)
                            <option value="{{ $u->id }}" @selected($u->id === $unidade->id)>{{ $u->nome }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="campo">
                    <label for="competencia">Competência do demonstrativo</label>
                    <select class="selecao" id="competencia" name="competencia" data-auto-envia>
                        @foreach ($competencias as $c)
                            <option value="{{ $c->competencia }}" @selected($c->competencia === $competencia)>{{ Formato::competencia($c->competencia) }} · atend. {{ $c->dt_inicio?->format('d/m') }} a {{ $c->dt_fim?->format('d/m') }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($versoes->count() > 1)
                    <div class="campo">
                        <label for="v">Versão</label>
                        <select class="selecao" id="v" name="v" data-auto-envia>
                            @foreach ($versoes as $v)
                                <option value="{{ $v->versao }}" @selected($remessa && $v->id === $remessa->id)>v{{ $v->versao }}@if ($v->vigente) · vigente @endif · importada {{ $v->created_at->format('d/m/Y') }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <noscript><button class="botao" type="submit">Aplicar</button></noscript>
            </form>
        @endif
    </section>

    {{-- Importação --}}
    <section class="cartao" id="importacao" aria-labelledby="t-importacao">
        <h2 class="cartao__titulo" id="t-importacao">Importar o demonstrativo</h2>
        <p class="cartao__texto">Use o demonstrativo de produção da Unimed: o PDF, o .xls em texto de um prestador e um mês, ou o CSV consolidado do pipeline (vários prestadores e meses; só entra o que for novo). O PDF traz também os recursos pagos, que entram na etapa 3, mas não traz o nome do profissional: para o ranking por profissional, importe o .xls. A unidade vem do código do prestador dentro do arquivo. Se a Unimed reemitir uma competência, a nova versão passa a valer e a anterior fica guardada.</p>

        <form method="post" action="{{ route('glosas.importar') }}" enctype="multipart/form-data" data-ocupado="Importando…">
            @csrf
            <div class="campos">
                <div class="campo">
                    <label for="demonstrativo">Arquivos do demonstrativo</label>
                    <input class="entrada" type="file" id="demonstrativo" name="demonstrativo[]" multiple accept=".pdf,.xls,.csv,.tsv,.txt" required>
                    <span class="campo__dica">PDF, .xls em texto, CSV ou TSV, até 80 MB cada. Dá para escolher vários de uma vez (Natal e Mossoró, vários meses).</span>
                </div>
                <div class="campo">
                    <label for="competencia_filtro">Só esta competência (opcional)</label>
                    <input class="entrada" type="month" id="competencia_filtro" name="competencia_filtro" value="{{ old('competencia_filtro') }}">
                    <span class="campo__dica">Deixe em branco para importar tudo o que for novo no arquivo. Para o consolidado inteiro de uma vez, prefira o comando <code>demonstrativo:importar</code>.</span>
                </div>
            </div>
            <div class="acoes">
                <button class="botao" type="submit"><x-icone nome="upload" :tam="18" /> Importar demonstrativo</button>
            </div>
        </form>
    </section>

    @if ($remessa)
        @php
            $resumo = $remessa->resumo ?? [];
            $contas = $resumo['contas'] ?? [];
            $totalItens = $remessa->itens;
            $glosados = $situacoes['glosado']['itens'] + $situacoes['parcial']['itens'];
            $nLigados = $ligacao['completa'];
        @endphp
        <section id="resultado" aria-labelledby="t-resultado">
            <div class="resultado__cabeca">
                <div>
                    <h2 id="t-resultado">{{ Formato::competencia($remessa->competencia) }} · {{ $remessa->unidade->nome }}</h2>
                    <p class="resultado__meta">
                        Versão {{ $remessa->versao }}@if (! $remessa->vigente) (anterior, já substituída)@endif
                        · atendimentos de {{ $remessa->dt_inicio?->format('d/m/Y') }} a {{ $remessa->dt_fim?->format('d/m/Y') }}
                        · {{ Formato::numero($remessa->itens) }} itens · {{ Formato::numero($remessa->guias) }} guias
                        · importado em {{ $remessa->created_at->format('d/m/Y H:i') }}@if ($remessa->importadoPor) por {{ $remessa->importadoPor->name }}@endif
                        · arquivo «{{ $remessa->arquivo_nome }}»
                    </p>
                </div>
                <div class="acoes" style="margin: 0">
                    <form method="post" action="{{ route('glosas.religar') }}" data-ocupado="Religando…">
                        @csrf
                        <input type="hidden" name="remessa" value="{{ $remessa->id }}">
                        <button class="botao botao--claro" type="submit" title="Refaz a ligação das guias com a etapa 1 (use depois de importar novos arquivos ou de executar uma conferência)">Religar com a etapa 1</button>
                    </form>
                    <a class="botao botao--claro" href="{{ route('glosas.exportar', array_filter(['remessa' => $remessa->id, 'situacao' => $filtro['situacao'], 'motivo' => $filtro['motivo'], 'proc' => $filtro['proc'], 'q' => $filtro['q'], 'ligacao' => $filtro['ligacao'], 'tempo' => $filtro['tempo'] ? 1 : null, 'pessoa' => $filtro['pessoa'] ? 1 : null, 'repetida' => $filtro['repetida'] ? 1 : null])) }}">
                        <x-icone nome="download" :tam="18" /> Exportar CSV{{ array_filter($filtro) ? ' (com os filtros)' : '' }}
                    </a>
                </div>
            </div>

            @if (! empty($resumo['avisos']))
                <ul class="mensagens" style="margin: 0 0 18px">
                    @foreach ($resumo['avisos'] as $aviso)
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
                    <p class="contas__nota">Isto prova que a importação não perdeu nem duplicou nada. Os valores em si são os que a Unimed informou, inclusive os poucos que ela própria errou (veja os avisos).</p>
                </details>
            @endif

            <div class="kpis">
                <div class="kpi">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Apresentado à Unimed</span>
                    <span class="kpi__valor">{{ Formato::moeda($remessa->vl_apresentado) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($remessa->itens) }} itens · {{ Formato::numero($remessa->guias) }} guias</span>
                </div>
                <div class="kpi kpi--erro">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Glosado</span>
                    <span class="kpi__valor">{{ Formato::moeda($remessa->vl_glosa) }}</span>
                    <span class="kpi__sub">{{ Formato::percentual($remessa->taxaGlosa(), 2) }} do apresentado · {{ Formato::numero($glosados) }} itens ({{ Formato::numero($situacoes['glosado']['itens']) }} inteiros, {{ Formato::numero($situacoes['parcial']['itens']) }} em parte)</span>
                </div>
                <div class="kpi kpi--ok">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Liberado</span>
                    <span class="kpi__valor">{{ Formato::moeda($remessa->vl_liberado) }}</span>
                    <span class="kpi__sub">{{ Formato::percentual($remessa->vl_apresentado > 0 ? $remessa->vl_liberado / $remessa->vl_apresentado : null, 2) }} do apresentado</span>
                </div>
                <div class="kpi kpi--roxo">
                    <span class="kpi__rotulo"><span class="kpi__ponto"></span> Ligado à etapa 1</span>
                    <span class="kpi__valor">{{ Formato::percentual($ligacao['itens'] > 0 ? $nLigados / $ligacao['itens'] : null) }}</span>
                    <span class="kpi__sub">{{ Formato::numero($nLigados) }} itens com o atendimento do Klingo · {{ Formato::numero($ligacao['so_rast']) }} só na rastreabilidade · {{ Formato::numero($ligacao['sem_rast']) }} sem rastreabilidade</span>
                </div>
            </div>

            @if ($ligacao['itens'] > 0 && $nLigados < $ligacao['itens'] * 0.5)
                <ul class="mensagens" style="margin: 0 0 18px">
                    <li class="mensagem mensagem--aviso"><x-icone nome="alert" :tam="18" /><span>Menos da metade dos itens está ligada ao Klingo. Isso acontece quando a conferência da etapa 1 ainda não foi executada para os meses deste ciclo ou faltam arquivos de rastreabilidade. Importe o que falta, execute a etapa 1 e use «Religar com a etapa 1».</span></li>
                </ul>
            @endif

            @if ($pessoasDiferentes > 0 || $guiasRepetidas > 0)
                <ul class="mensagens" style="margin: 0 0 18px">
                    @if ($pessoasDiferentes > 0)
                        <li class="mensagem mensagem--erro"><x-icone nome="alert" :tam="18" /><span><strong>{{ Formato::numero($pessoasDiferentes) }} {{ $pessoasDiferentes === 1 ? 'item' : 'itens' }}</strong> em que o nome completo do demonstrativo não é o do paciente do Klingo ligado pela etapa 1: a guia pode ter sido pareada à pessoa errada. <a href="{{ $url(['pessoa' => 1, 'page' => null]) }}" style="text-decoration: underline">Ver os itens</a>.</span></li>
                    @endif
                    @if ($guiasRepetidas > 0)
                        <li class="mensagem mensagem--aviso"><x-icone nome="alert" :tam="18" /><span><strong>{{ Formato::numero($guiasRepetidas) }} linhas</strong> de guias que aparecem mais de uma vez neste demonstrativo: confira se não foram apresentadas em duplicidade. <a href="{{ $url(['repetida' => 1, 'page' => null]) }}" style="text-decoration: underline">Ver as linhas</a>.</span></li>
                    @endif
                </ul>
            @endif

            {{-- Motivos --}}
            <section class="cartao" aria-labelledby="t-motivos">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-motivos">Por que a Unimed glosou</h3>
                <p class="cartao__texto">Clique num motivo para ver só os itens dele. Um item com mais de um motivo aparece em cada um, com o valor do item inteiro: não some estas linhas. «Cabe recurso?» é a avaliação da gerência para o código; o caso concreto ainda pode pedir outra decisão. <a href="{{ route('glosas.motivos') }}" style="text-decoration: underline">Avaliar os motivos</a>.</p>
                @if ($motivos === [])
                    <p class="vazio">Nenhum item glosado com motivo neste demonstrativo.</p>
                @else
                    <div class="tabela-rolagem">
                        <table class="tabela" style="min-width: 720px">
                            <thead><tr><th>Código</th><th>Motivo</th><th class="direita">Itens</th><th class="direita">Valor dos itens</th><th>Cabe recurso?</th></tr></thead>
                            <tbody>
                                @foreach ($motivos as $m)
                                    @php $ativo = $filtro['motivo'] === $m['codigo']; $av = $m['avaliacao']; @endphp
                                    <tr>
                                        <td><a href="{{ $url(['motivo' => $ativo ? null : $m['codigo'], 'situacao' => 'com_glosa', 'page' => null]) }}" style="text-decoration: underline">{{ $m['codigo'] }}</a> @if ($ativo)<span class="selo selo--info">filtrando</span>@endif</td>
                                        <td>{{ $m['descricao'] }}@if ($av?->causa)<small>Causa mais comum: {{ App\Models\GlosaMotivo::CAUSAS[$av->causa] ?? $av->causa }}</small>@endif @if ($av?->orientacao)<small>{{ $av->orientacao }}</small>@endif</td>
                                        <td class="direita num">{{ Formato::numero($m['itens']) }}</td>
                                        <td class="direita num">{{ Formato::moeda($m['valor']) }}</td>
                                        <td><span class="selo selo--{{ $av ? $av->tomCabeRecurso() : 'neutro' }}">{{ $av ? $av->rotuloCabeRecurso() : 'A avaliar' }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            <div class="grade-config">
                <section class="cartao">
                    <h3 class="cartao__titulo cartao__titulo--menor">Por procedimento</h3>
                    <div class="tabela-rolagem">
                        <table class="tabela" style="min-width: 0">
                            <thead><tr><th>Procedimento</th><th class="direita">Itens</th><th class="direita">Glosa</th></tr></thead>
                            <tbody>
                                @foreach ($procedimentos as $p)
                                    @php $ativo = $filtro['proc'] === $p->item_codigo; @endphp
                                    <tr>
                                        <td>
                                            @if ($p->item_codigo)
                                                <a href="{{ $url(['proc' => $ativo ? null : $p->item_codigo, 'page' => null]) }}" style="text-decoration: underline">{{ $p->item_descricao ?? $p->item_codigo }}</a>
                                            @else
                                                {{ $p->item_descricao ?? '—' }}
                                            @endif
                                            <small>{{ Formato::moeda((float) $p->apresentado) }} apresentados · {{ Formato::percentual($p->apresentado > 0 ? $p->glosa / $p->apresentado : null) }} glosado</small>
                                        </td>
                                        <td class="direita num">{{ Formato::numero($p->itens) }}</td>
                                        <td class="direita num">{{ Formato::moeda((float) $p->glosa) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="cartao">
                    <h3 class="cartao__titulo cartao__titulo--menor">Por profissional <small style="font-weight: 400; color: var(--muted)">· os 15 com mais glosa</small></h3>
                    @if ($semProfissional)
                        <p class="vazio">Este demonstrativo veio do PDF, que não traz o profissional. Importe o .xls desta competência para ver o ranking.</p>
                    @elseif ($profissionais === [])
                        <p class="vazio">Nenhum profissional com glosa neste demonstrativo.</p>
                    @else
                        <div class="tabela-rolagem">
                            <table class="tabela" style="min-width: 0">
                                <thead><tr><th>Profissional (nome da Unimed)</th><th class="direita">Itens</th><th class="direita">Glosa</th></tr></thead>
                                <tbody>
                                    @foreach ($profissionais as $p)
                                        <tr>
                                            <td><a href="{{ $url(['q' => $p->medico, 'situacao' => 'com_glosa', 'page' => null]) }}" style="text-decoration: underline">{{ $p->medico }}</a><small>{{ Formato::percentual($p->apresentado > 0 ? $p->glosa / $p->apresentado : null) }} do apresentado dele</small></td>
                                            <td class="direita num">{{ Formato::numero($p->itens) }}</td>
                                            <td class="direita num">{{ Formato::moeda((float) $p->glosa) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            </div>

            {{-- O aviso do dia teria pegado a glosa? --}}
            <section class="cartao" aria-labelledby="t-alerta">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-alerta">O aviso do dia teria pegado a glosa?</h3>
                @if ($alerta['com_rast'] === 0)
                    <p class="vazio">Nenhuma guia deste demonstrativo tem rastreabilidade importada, então não dá para medir. Importe a rastreabilidade dos dias do ciclo e use «Religar com a etapa 1».</p>
                @else
                    <p class="cartao__texto">A etapa 1 avisa, no dia do atendimento, dois problemas diferentes, e a Unimed glosa cada um por um motivo próprio. Entre as {{ Formato::numero($alerta['com_rast']) }} guias com rastreabilidade ({{ Formato::numero($alerta['sem_rast']) }} itens ficaram de fora por não terem), é isto que se vê:</p>
                    <div class="grade-config">
                        @php $c = $alerta['curta']; @endphp
                        <div>
                            <h4 class="mini-titulo">Sessão muito curta × glosa por tempo (CM107)</h4>
                            <div class="tabela-rolagem">
                                <table class="tabela" style="min-width: 0">
                                    <thead><tr><th></th><th class="direita">Glosada por tempo</th><th class="direita">Não glosada</th></tr></thead>
                                    <tbody>
                                        <tr><td>Etapa 1 <strong>avisou</strong></td><td class="direita num">{{ Formato::numero($c['tp']) }}</td><td class="direita num">{{ Formato::numero($c['fp']) }}</td></tr>
                                        <tr><td>Etapa 1 <strong>não avisou</strong></td><td class="direita num">{{ Formato::numero($c['fn']) }}</td><td class="direita num">{{ Formato::numero($c['tn']) }}</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="contas__nota" style="margin-top: 10px">
                                @if ($c['tp'] + $c['fn'] > 0)
                                    {{ Formato::numero($c['tp']) }} de {{ Formato::numero($c['tp'] + $c['fn']) }} glosas por tempo já estavam avisadas ({{ Formato::moeda($c['glosa_avisada']) }}): daria para avisar o profissional ou preparar o recurso no dia.
                                @else
                                    Nenhuma glosa por tempo entre as guias com rastreabilidade.
                                @endif
                                @if ($c['tp'] + $c['fp'] > 0) Dos avisos, {{ Formato::percentual($c['tp'] / ($c['tp'] + $c['fp']), 0) }} viraram glosa por tempo.@endif
                            </p>
                        </div>
                        @php $s = $alerta['sem_checkout']; @endphp
                        <div>
                            <h4 class="mini-titulo">Sem check-out × glosa por biometria (CM100)</h4>
                            <div class="tabela-rolagem">
                                <table class="tabela" style="min-width: 0">
                                    <thead><tr><th></th><th class="direita">Glosada por biometria</th><th class="direita">Não glosada</th></tr></thead>
                                    <tbody>
                                        <tr><td>Etapa 1 <strong>avisou</strong></td><td class="direita num">{{ Formato::numero($s['tp']) }}</td><td class="direita num">{{ Formato::numero($s['fp']) }}</td></tr>
                                        <tr><td>Etapa 1 <strong>não avisou</strong></td><td class="direita num">{{ Formato::numero($s['fn']) }}</td><td class="direita num">{{ Formato::numero($s['tn']) }}</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="contas__nota" style="margin-top: 10px">
                                @if ($s['tp'] + $s['fn'] > 0)
                                    {{ Formato::numero($s['tp']) }} de {{ Formato::numero($s['tp'] + $s['fn']) }} glosas por biometria já estavam avisadas ({{ Formato::moeda($s['glosa_avisada']) }}).
                                @else
                                    Nenhuma glosa por biometria entre as guias com rastreabilidade.
                                @endif
                                @if ($s['tp'] + $s['fp'] > 0) Das guias sem check-out, {{ Formato::percentual($s['tp'] / ($s['tp'] + $s['fp']), 0) }} foram glosadas por biometria; o resto a Unimed liberou mesmo assim.@endif
                            </p>
                        </div>
                    </div>
                @endif
            </section>

            {{-- Valor do Klingo x apresentado --}}
            <section class="cartao" aria-labelledby="t-valor">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-valor">Valor no Klingo × valor apresentado à Unimed</h3>
                @if ($valor['igual'] + $valor['maior'] + $valor['menor'] === 0)
                    <p class="vazio">Nenhum atendimento do Klingo está ligado a este demonstrativo ainda, então não há o que comparar. Execute a etapa 1 para o período e use «Religar com a etapa 1».</p>
                @else
                    <p class="cartao__texto">
                        Por atendimento do Klingo ligado pela guia: o valor que o Klingo registrou contra a soma do que foi apresentado a ele.
                        Valor igual: <strong>{{ Formato::numero($valor['igual']) }}</strong>.
                        Apresentado a mais que o Klingo: <strong>{{ Formato::numero($valor['menor']) }}</strong> ({{ Formato::moeda(abs($valor['soma_menor'])) }} a mais).
                        Apresentado a menos: <strong>{{ Formato::numero($valor['maior']) }}</strong> ({{ Formato::moeda($valor['soma_maior']) }} a menos).
                        @if ($guiasRepetidas > 0) Boa parte vem de guia que aparece em duas linhas do demonstrativo.@endif
                    </p>
                    @if ($valor['maiores'])
                        <div class="tabela-rolagem">
                            <table class="tabela" style="min-width: 640px">
                                <thead><tr><th>Dia</th><th>Paciente (Klingo)</th><th>Procedimento</th><th class="direita">Sessões</th><th class="direita">Valor no Klingo</th><th class="direita">Apresentado</th><th class="direita">Diferença</th></tr></thead>
                                <tbody>
                                    @foreach ($valor['maiores'] as $v)
                                        <tr>
                                            <td class="num">{{ Formato::data($v->data, 'd/m') }}</td>
                                            <td>{{ $v->paciente }}@if ($v->id_atend)<small>Klingo {{ $v->id_atend }}</small>@endif</td>
                                            <td>{{ App\Enums\Classe::rotuloDe($v->classe) }}@if ($v->linhas > 1)<small>{{ $v->linhas }} linhas no demonstrativo</small>@endif</td>
                                            <td class="direita num">{{ $v->sessoes }}</td>
                                            <td class="direita num">{{ Formato::moeda((float) $v->klingo) }}</td>
                                            <td class="direita num">{{ Formato::moeda((float) $v->apresentado) }}</td>
                                            <td class="direita num negativo">{{ Formato::moeda($v->diferenca) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <p class="contas__nota" style="margin-top: 10px">Mostrando as {{ count($valor['maiores']) }} maiores diferenças. Diferença = valor no Klingo − apresentado: fica negativa quando foi apresentado mais do que o Klingo registrou.</p>
                    @endif
                @endif
            </section>

            {{-- Itens --}}
            <section class="cartao" id="itens" aria-labelledby="t-itens">
                <h3 class="cartao__titulo cartao__titulo--menor" id="t-itens">Itens do demonstrativo</h3>
                <div class="distribuicao" role="img" aria-label="Distribuição dos {{ $totalItens }} itens por situação">
                    @foreach (['glosado' => 'dot-erro', 'parcial' => 'dot-aviso', 'liberado' => 'dot-ok'] as $s => $dot)
                        @if ($situacoes[$s]['itens'])
                            <span class="{{ $dot }}" style="flex: {{ $situacoes[$s]['itens'] }} 1 0" title="{{ $rotuloSituacao[$s] }}: {{ $situacoes[$s]['itens'] }}"></span>
                        @endif
                    @endforeach
                </div>
                <div class="chips">
                    <a class="chip {{ $filtro['situacao'] ? '' : 'is-ativo' }}" href="{{ $url(['situacao' => null, 'page' => null]) }}">Todos <b>{{ Formato::numero($totalItens) }}</b></a>
                    <a class="chip {{ $filtro['situacao'] === 'com_glosa' ? 'is-ativo' : '' }}" href="{{ $url(['situacao' => $filtro['situacao'] === 'com_glosa' ? null : 'com_glosa', 'page' => null]) }}">Com glosa <b>{{ Formato::numero($glosados) }}</b></a>
                    @foreach (['glosado' => 'dot-erro', 'parcial' => 'dot-aviso', 'liberado' => 'dot-ok'] as $s => $dot)
                        @if ($situacoes[$s]['itens'])
                            <a class="chip {{ $filtro['situacao'] === $s ? 'is-ativo' : '' }}" href="{{ $url(['situacao' => $filtro['situacao'] === $s ? null : $s, 'page' => null]) }}">
                                <span class="chip__ponto {{ $dot }}"></span>{{ $rotuloSituacao[$s] }} <b>{{ Formato::numero($situacoes[$s]['itens']) }}</b>
                            </a>
                        @endif
                    @endforeach
                </div>

                <form method="get" action="{{ route('etapa.glosas') }}#itens" class="filtros">
                    @foreach ($base as $nome => $valor)
                        <input type="hidden" name="{{ $nome }}" value="{{ $valor }}">
                    @endforeach
                    @foreach (['situacao', 'motivo', 'proc'] as $campo)
                        @if ($filtro[$campo]) <input type="hidden" name="{{ $campo }}" value="{{ $filtro[$campo] }}"> @endif
                    @endforeach
                    <input class="entrada" type="search" name="q" value="{{ $filtro['q'] }}" placeholder="Buscar guia, beneficiário ou profissional" aria-label="Buscar guia, beneficiário ou profissional">
                    <select class="selecao" name="ligacao" aria-label="Ligação com a etapa 1" data-auto-envia style="width: auto">
                        <option value="">Toda ligação com a etapa 1</option>
                        <option value="completa" @selected($filtro['ligacao'] === 'completa')>Com atendimento do Klingo</option>
                        <option value="so_rast" @selected($filtro['ligacao'] === 'so_rast')>Só na rastreabilidade</option>
                        <option value="sem_rast" @selected($filtro['ligacao'] === 'sem_rast')>Sem rastreabilidade</option>
                    </select>
                    <label><input type="checkbox" name="tempo" value="1" @checked($filtro['tempo']) data-auto-envia> Só sessões muito curtas ou sem check-out</label>
                    <label><input type="checkbox" name="pessoa" value="1" @checked($filtro['pessoa']) data-auto-envia> Só pessoa diferente do Klingo</label>
                    <label><input type="checkbox" name="repetida" value="1" @checked($filtro['repetida']) data-auto-envia> Só guia repetida</label>
                    <button class="botao botao--claro botao--pequeno" type="submit"><x-icone nome="search" :tam="16" /> Buscar</button>
                    @if (array_filter($filtro))
                        <a href="{{ $url(['situacao' => null, 'motivo' => null, 'proc' => null, 'q' => null, 'ligacao' => null, 'tempo' => null, 'pessoa' => null, 'repetida' => null, 'page' => null]) }}" style="text-decoration: underline; font-size: 14px">Limpar filtros @if ($filtro['motivo'])(motivo {{ $filtro['motivo'] }})@endif</a>
                    @endif
                </form>

                <div class="tabela-rolagem">
                    <table class="tabela">
                        <thead>
                            <tr>
                                <th>Dia</th><th>Guia</th><th>Procedimento</th><th>Beneficiário</th><th>Profissional</th>
                                <th class="direita">Apresentado</th><th class="direita">Liberado</th><th class="direita">Glosa</th><th>Situação</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($itens as $i)
                                <tr>
                                    <td class="num">{{ $i->dt_item?->format('d/m') ?? '—' }}@if ($i->dt_item)<small>{{ Formato::diaSemana($i->dt_item->toDateString()) }}</small>@endif</td>
                                    <td class="guias">{{ $i->guia ?? '—' }}@if ($i->klingo_id_atend)<small>Klingo {{ $i->klingo_id_atend }}</small>@endif</td>
                                    <td>{{ $i->item_descricao ?? '—' }}</td>
                                    <td>{{ $i->beneficiario ?? '—' }}@if ($i->klingo_paciente && $i->klingo_paciente !== $i->beneficiario)<small>Klingo: {{ $i->klingo_paciente }}</small>@endif</td>
                                    <td>{{ $i->medico ?? '—' }}</td>
                                    <td class="direita num">{{ Formato::moeda($i->vl_apresentado) }}</td>
                                    <td class="direita num">{{ Formato::moeda($i->vl_liberado) }}</td>
                                    <td class="direita num {{ $i->vl_glosa > 0 ? 'negativo' : '' }}">{{ $i->vl_glosa > 0 ? Formato::moeda($i->vl_glosa) : '—' }}</td>
                                    <td>
                                        <span class="selo selo--{{ $tomSituacao[$i->situacao] ?? 'neutro' }}">{{ $rotuloSituacao[$i->situacao] ?? $i->situacao }}</span>
                                        @foreach ($i->motivos->where('tipo', 'ocorrencia') as $mo)
                                            <span class="etiqueta" title="{{ $mo->descricao }}">{{ $mo->codigo ?? 'motivo' }}</span>
                                        @endforeach
                                        @if ($i->ligacao === 'so_rast')<span class="etiqueta" title="A Unimed registrou a guia, mas a etapa 1 não a ligou a um atendimento do Klingo">sem atendimento no Klingo</span>@endif
                                        @if ($i->ligacao === 'sem_rast')<span class="etiqueta" title="A guia não está em nenhuma rastreabilidade importada">sem rastreabilidade</span>@endif
                                        @if ($i->alerta_tempo)
                                            <span class="etiqueta" title="{{ $i->duracao_min === null ? 'Sem check-out válido' : $i->duracao_min.' min registrados de '.$i->duracao_esperada_min.' esperados' }}">{{ $i->duracao_min === null ? 'sem check-out' : 'sessão muito curta' }}</span>
                                        @endif
                                        @if ($i->pessoa_diferente)<span class="etiqueta etiqueta--erro" title="O nome completo do demonstrativo não é o do paciente do Klingo que a etapa 1 pareou a esta guia">pessoa diferente</span>@endif
                                        @if ($i->guia_repetida)<span class="etiqueta" title="A mesma guia aparece em mais de uma linha deste demonstrativo">guia repetida</span>@endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" style="padding: 22px; color: var(--ink-2)">Nenhum item com esses filtros.</td></tr>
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
                            <thead><tr><th>Versão</th><th>Importada em</th><th class="direita">Itens</th><th class="direita">Apresentado</th><th class="direita">Glosa</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($versoes as $v)
                                    <tr>
                                        <td class="num">v{{ $v->versao }} @if ($v->vigente)<span class="selo selo--ok">vigente</span>@endif</td>
                                        <td class="num">{{ $v->created_at->format('d/m/Y H:i') }}</td>
                                        <td class="direita num">{{ Formato::numero($v->itens) }}</td>
                                        <td class="direita num">{{ Formato::moeda($v->vl_apresentado) }}</td>
                                        <td class="direita num">{{ Formato::moeda($v->vl_glosa) }}</td>
                                        <td class="direita">
                                            @if ($v->id === $remessa->id)
                                                <span class="selo selo--info">Aberta</span>
                                            @else
                                                <a class="botao botao--claro botao--pequeno" href="{{ route('etapa.glosas', ['unidade' => $unidade->id, 'competencia' => $v->competencia, 'v' => $v->versao]) }}#resultado">Abrir</a>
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
    @endif
@endsection

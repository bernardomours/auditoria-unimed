@extends('layouts.app')

@section('titulo', 'Configurações')

@section('conteudo')
    @use('App\Enums\Classe')
    @use('App\Support\Formato')

    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Configurações</h1>
    <p class="subtitulo">Tabelas que o cruzamento usa. Mudar o mapa de procedimentos altera como as próximas conferências pareiam linhas; as anteriores não mudam.</p>

    @include('partials.config-abas', ['ativa' => 'geral'])

    @if (session('ok'))
        <ul class="mensagens" style="margin-bottom: 22px" role="status">
            <li class="mensagem mensagem--ok"><x-icone nome="check" :tam="18" /><span>{{ session('ok') }}</span></li>
        </ul>
    @endif

    <div class="grade-config">
        <section class="cartao">
            <h2 class="cartao__titulo">Unidades</h2>
            <p class="cartao__texto">O Klingo identifica a unidade pelo nome; a Unimed, pelo código do prestador.</p>
            <div class="tabela-rolagem">
                <table class="tabela" style="min-width: 0">
                    <thead><tr><th>Unidade</th><th>Código Unimed</th><th>Prestador</th><th>Aparece no Klingo como</th></tr></thead>
                    <tbody>
                        @foreach ($unidades as $u)
                            <tr><td>{{ $u->nome }}</td><td class="num">{{ $u->unimed_codigo }}</td><td>{{ $u->prestador_nome }}</td><td>contém “{{ $u->klingo_chave }}”</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="cartao">
            <h2 class="cartao__titulo">Operadoras</h2>
            <p class="cartao__texto">Só os atendimentos do Klingo com um destes nomes de operadora entram na conferência. O Klingo de Mossoró grava “Unimed” e o de Natal “UNIMED NATAL”.</p>
            <div class="tabela-rolagem">
                <table class="tabela" style="min-width: 0">
                    <thead><tr><th>Operadora</th><th>Nomes no Klingo</th></tr></thead>
                    <tbody>
                        @foreach ($operadoras as $o)
                            <tr><td>{{ $o->nome }}</td><td>{{ implode(' · ', explode(';', $o->klingo_nome)) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="cartao">
        <h2 class="cartao__titulo">Mapa de procedimentos</h2>
        <p class="cartao__texto">O Klingo descreve o procedimento por texto (o código Tuss vem vazio) e a Unimed por código. Os dois viram a mesma classe aqui. Procedimento fora desta lista não é pareado e a conferência avisa. Para a Unimed vale o código, nunca a etiqueta de texto, que o pipeline às vezes perde.</p>
        <div class="tabela-rolagem">
            <table class="tabela" style="min-width: 0">
                <thead><tr><th>Classe</th><th>Origem</th><th>Chave</th></tr></thead>
                <tbody>
                    @foreach ($mapa as $m)
                        <tr>
                            <td>{{ Classe::rotuloDe($m->classe) }}</td>
                            <td>{{ $m->origem === 'klingo' ? 'Klingo (texto)' : 'Unimed (código)' }}</td>
                            <td class="num">{{ $m->chave }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="cartao">
        <h2 class="cartao__titulo">Janelas de faturamento</h2>
        <p class="cartao__texto">Períodos de envio da Unimed e a data de pagamento previsto de cada um. Aparecem no contexto financeiro e servem à conferência de pagamentos (etapa 3).</p>

        <form method="post" action="{{ route('configuracoes.janelas.store') }}" class="linha-form" style="margin-bottom: 22px">
            @csrf
            <div class="campo">
                <label for="nome">Nome</label>
                <input class="entrada" id="nome" name="nome" value="{{ old('nome') }}" maxlength="120" required>
                @error('nome')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <div class="campo">
                <label for="operadora_id">Operadora</label>
                <select class="selecao" id="operadora_id" name="operadora_id">
                    @foreach ($operadoras as $o)
                        <option value="{{ $o->id }}" @selected((int) old('operadora_id') === $o->id)>{{ $o->nome }}</option>
                    @endforeach
                </select>
            </div>
            <div class="campo">
                <label for="competencia">Competência</label>
                <input class="entrada" type="month" id="competencia" name="competencia" value="{{ old('competencia') }}" required>
                @error('competencia')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <div class="campo">
                <label for="inicio">Início do envio</label>
                <input class="entrada" type="date" id="inicio" name="inicio" value="{{ old('inicio') }}" required>
                @error('inicio')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <div class="campo">
                <label for="fim">Fim do envio</label>
                <input class="entrada" type="date" id="fim" name="fim" value="{{ old('fim') }}" required>
                @error('fim')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <div class="campo">
                <label for="pagamento_previsto">Pagamento previsto</label>
                <input class="entrada" type="date" id="pagamento_previsto" name="pagamento_previsto" value="{{ old('pagamento_previsto') }}">
                @error('pagamento_previsto')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <button class="botao" type="submit">Cadastrar janela</button>
        </form>

        @if ($janelas->isEmpty())
            <p class="vazio">Nenhuma janela cadastrada. Preencha o formulário acima.</p>
        @else
            <div class="tabela-rolagem">
                <table class="tabela" style="min-width: 640px">
                    <thead><tr><th>Competência</th><th>Operadora</th><th>Janela</th><th>Envio</th><th>Pagamento previsto</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($janelas as $j)
                            <tr>
                                <td>{{ Formato::competencia($j->competencia) }}</td>
                                <td>{{ $j->operadora->nome }}</td>
                                <td>{{ $j->nome }}</td>
                                <td class="num">{{ $j->inicio->format('d/m/Y') }} a {{ $j->fim->format('d/m/Y') }}</td>
                                <td class="num">{{ $j->pagamento_previsto?->format('d/m/Y') ?? '—' }}</td>
                                <td class="direita">
                                    <form method="post" action="{{ route('configuracoes.janelas.destroy', $j) }}" data-confirmar="Remover a janela «{{ $j->nome }}»?">
                                        @csrf
                                        @method('delete')
                                        <button class="botao botao--claro botao--pequeno" type="submit">Remover</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection

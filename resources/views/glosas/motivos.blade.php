@extends('layouts.app')

@section('titulo', 'Motivos de glosa')

@section('conteudo')
    @use('App\Models\GlosaMotivo')
    @use('App\Support\Formato')

    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Motivos de glosa <span class="titulo__ponto" aria-hidden="true"></span></h1>
    <p class="subtitulo">Etapa 2 · a gerência avalia cada código que a Unimed usa para glosar: cabe recurso, de quem costuma ser a causa e como evitar.</p>

    @include('partials.etapas', ['ativa' => 2])

    @if (session('ok'))
        <ul class="mensagens" style="margin-bottom: 22px" role="status">
            <li class="mensagem mensagem--ok"><x-icone nome="check" :tam="18" /><span>{{ session('ok') }}</span></li>
        </ul>
    @endif
    @if ($errors->any())
        <ul class="mensagens" style="margin-bottom: 22px" role="alert">
            @foreach ($errors->all() as $erro)
                <li class="mensagem mensagem--erro"><x-icone nome="alert" :tam="18" /><span>{{ $erro }}</span></li>
            @endforeach
        </ul>
    @endif

    <section class="cartao">
        <h2 class="cartao__titulo">Como isto é usado</h2>
        <p class="cartao__texto">O sistema <strong>não decide</strong> o que cabe recurso: tudo começa como «a avaliar» e só muda quando a gerência salva. O código e a descrição vêm do demonstrativo da Unimed; cada código novo que aparecer num demonstrativo importado entra aqui sozinho. Os motivos mais caros vêm primeiro. A avaliação aparece na etapa 2, ao lado de cada motivo, e é a regra padrão do código: o caso concreto ainda pode pedir outra decisão.</p>
        <p class="cartao__texto cartao__texto--curto">
            <a class="botao botao--claro botao--pequeno" href="{{ route('etapa.glosas') }}">Voltar para a etapa 2</a>
            @if ($avaliar->isNotEmpty())
                <span class="selo selo--aviso" style="margin-left: 10px">{{ $avaliar->count() }} {{ $avaliar->count() === 1 ? 'código' : 'códigos' }} a avaliar · {{ Formato::moeda($avaliar->sum('valor')) }} em glosa</span>
            @else
                <span class="selo selo--ok" style="margin-left: 10px">Todos os códigos avaliados</span>
            @endif
        </p>
    </section>

    @forelse ($motivos as $m)
        <section class="cartao" id="m-{{ $m->id }}">
            <form method="post" action="{{ route('glosas.motivos.update', $m) }}" class="motivo">
                @csrf
                @method('put')
                <div class="motivo__titulo">
                    <h3><span class="motivo__codigo">{{ $m->codigo }}</span> {{ $m->descricao ?? 'Sem descrição no demonstrativo' }}</h3>
                    <p>{{ Formato::numero($m->itens) }} {{ $m->itens === 1 ? 'item' : 'itens' }} · {{ Formato::moeda($m->valor) }} em glosa nos demonstrativos vigentes
                        <span class="selo selo--{{ $m->tomCabeRecurso() }}" style="margin-left: 8px">{{ $m->rotuloCabeRecurso() }}</span></p>
                </div>
                <div class="campo">
                    <label for="cr-{{ $m->id }}">Cabe recurso?</label>
                    <select class="selecao" id="cr-{{ $m->id }}" name="cabe_recurso">
                        <option value="">A avaliar</option>
                        @foreach (GlosaMotivo::CABE_RECURSO as $valor => $rotulo)
                            <option value="{{ $valor }}" @selected($m->cabe_recurso === $valor)>{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="campo">
                    <label for="ca-{{ $m->id }}">Causa mais comum</label>
                    <select class="selecao" id="ca-{{ $m->id }}" name="causa">
                        <option value="">A avaliar</option>
                        @foreach (GlosaMotivo::CAUSAS as $valor => $rotulo)
                            <option value="{{ $valor }}" @selected($m->causa === $valor)>{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="campo motivo__orientacao">
                    <label for="or-{{ $m->id }}">Orientação (como evitar, o que anexar no recurso)</label>
                    <textarea class="entrada" id="or-{{ $m->id }}" name="orientacao" rows="2" maxlength="1000">{{ $m->orientacao }}</textarea>
                </div>
                <div class="motivo__acoes">
                    <button class="botao botao--pequeno" type="submit">Salvar</button>
                    @if ($m->avaliado_em)
                        <small>Salvo por {{ $m->avaliador?->name ?? 'usuário removido' }} em {{ $m->avaliado_em->format('d/m/Y H:i') }}</small>
                    @endif
                </div>
            </form>
        </section>
    @empty
        <section class="cartao">
            <p class="vazio">Nenhum motivo de glosa ainda. Importe um demonstrativo na etapa 2.</p>
        </section>
    @endforelse
@endsection

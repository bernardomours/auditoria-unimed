@extends('layouts.app')

@section('titulo', $titulo)

@section('conteudo')
    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">{{ $titulo }} <span class="titulo__ponto" aria-hidden="true"></span></h1>
    <p class="subtitulo">{{ $resumo }}</p>

    @include('partials.etapas', ['ativa' => $ativa])

    <section class="cartao">
        <span class="em-construcao"><x-icone nome="clock" :tam="16" /> Ainda não construída</span>
        <h2 class="cartao__titulo">O que esta etapa vai fazer</h2>
        <ul class="lista-simples">
            @foreach ($faz as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
    </section>

    <section class="cartao">
        <h2 class="cartao__titulo">Do que ela depende</h2>
        <ul class="lista-simples">
            @foreach ($depende as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
        <div class="acoes">
            <a class="botao botao--claro" href="{{ route('conferencia') }}">Voltar para a Conferência de Faturamento</a>
        </div>
    </section>
@endsection

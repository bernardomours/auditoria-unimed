<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="limites-de-envio" data-arquivos="{{ \App\Support\LimiteDeEnvio::arquivos() }}" data-bytes="{{ \App\Support\LimiteDeEnvio::bytesDoPedido() }}" data-bytes-por-arquivo="{{ \App\Support\LimiteDeEnvio::bytesPorArquivo() }}">
    <title>@yield('titulo', 'Conferência de Faturamento') · Auditoria Unimed</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
@php
    $temLogo = file_exists(public_path('images/logo.png'));
    $nav = [
        ['rota' => 'consolidado', 'rotulo' => 'Consolidado Geral', 'icone' => 'grid'],
    ];
    $etapas = [
        ['rota' => 'conferencia', 'rotulo' => '1. Conferência de Faturamento', 'icone' => 'check'],
        ['rota' => 'etapa.glosas', 'rotulo' => '2. Auditoria de Glosas e Recursos', 'icone' => 'file'],
        ['rota' => 'etapa.pagamentos', 'rotulo' => '3. Conferência de Pagamentos', 'icone' => 'wallet'],
    ];
@endphp
<div class="app">
    <aside class="lateral" id="lateral" aria-label="Menu principal">
        <a class="marca" href="{{ route('conferencia') }}" aria-label="Núcleo Desenvolve, Auditoria Unimed">
            @if ($temLogo)
                <img src="{{ asset('images/logo.png') }}" alt="Núcleo Desenvolve" class="marca__logo">
            @else
                <span class="marca__nome"><span class="marca__nucleo">NÚCLEO</span><span class="marca__desenvolve">DESENVOLVE</span></span>
            @endif
            <span class="marca__rotulo">Auditoria Unimed</span>
        </a>

        <div class="lateral__contexto">
            <span class="lateral__contexto-icone"><x-icone nome="building" :tam="22" /></span>
            <span class="lateral__contexto-texto"><strong>Núcleo Desenvolve</strong><small>Gestão do faturamento</small></span>
            <x-icone nome="lock" :tam="16" class="lateral__contexto-cadeado" />
        </div>

        <nav class="menu">
            @foreach ($nav as $i)
                <a href="{{ route($i['rota']) }}" class="menu__item {{ request()->routeIs($i['rota']) ? 'is-ativo' : '' }}" @if (request()->routeIs($i['rota'])) aria-current="page" @endif>
                    <x-icone :nome="$i['icone']" /> <span>{{ $i['rotulo'] }}</span>
                </a>
            @endforeach

            <p class="menu__grupo">Conferência financeira</p>
            @foreach ($etapas as $i)
                <a href="{{ route($i['rota']) }}" class="menu__item menu__item--etapa {{ request()->routeIs($i['rota']) ? 'is-ativo' : '' }}" @if (request()->routeIs($i['rota'])) aria-current="page" @endif>
                    <x-icone :nome="$i['icone']" /> <span>{{ $i['rotulo'] }}</span>
                </a>
            @endforeach
        </nav>

        <div class="lateral__rodape">
            <div class="ambiente">
                <x-icone nome="shield" :tam="20" />
                <span><strong>Ambiente privado</strong><small>Evidências e dados protegidos</small></span>
            </div>
            <a href="{{ route('configuracoes') }}" class="menu__item {{ request()->routeIs('configuracoes*') ? 'is-ativo' : '' }}">
                <x-icone nome="settings" /> <span>Configurações</span>
            </a>
            <div class="usuario">
                <span class="usuario__iniciais" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 2)) }}</span>
                <span class="usuario__texto"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->email }}</small></span>
                <form method="post" action="{{ route('sair') }}">
                    @csrf
                    <button class="usuario__sair" title="Sair" aria-label="Sair"><x-icone nome="logout" :tam="18" /></button>
                </form>
            </div>
        </div>
    </aside>

    <div class="principal">
        <header class="topo">
            <button type="button" class="topo__menu" data-abrir-menu aria-label="Abrir menu" aria-controls="lateral"><x-icone nome="menu" :tam="22" /></button>
            <nav class="topo__caminho" aria-label="Você está em">
                <span>Inteligência do faturamento</span>
                <span aria-hidden="true">›</span>
                <strong>@yield('titulo', 'Conferência de Faturamento')</strong>
            </nav>
            <span class="topo__privado"><x-icone nome="lock" :tam="15" /> Acesso privado</span>
            @if ($temLogo)
                <img src="{{ asset('images/logo.png') }}" alt="" class="topo__logo">
            @else
                <span class="marca__nome marca__nome--topo" aria-hidden="true"><span class="marca__nucleo">NÚCLEO</span><span class="marca__desenvolve">DESENVOLVE</span></span>
            @endif
        </header>

        <main class="conteudo">
            @yield('conteudo')
        </main>
    </div>
</div>
<div class="veu" data-fechar-menu></div>
</body>
</html>

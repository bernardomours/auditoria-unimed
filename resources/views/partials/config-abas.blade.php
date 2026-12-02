{{-- Só admin tem mais de uma aba; para gerência a tela de Configurações segue sem abas. --}}
@if (auth()->user()->ehAdmin())
    <nav class="abas" aria-label="Seções de Configurações">
        <a href="{{ route('configuracoes') }}" class="aba {{ $ativa === 'geral' ? 'is-ativa' : '' }}" @if ($ativa === 'geral') aria-current="page" @endif>Tabelas do cruzamento</a>
        <a href="{{ route('configuracoes.usuarios') }}" class="aba {{ $ativa === 'usuarios' ? 'is-ativa' : '' }}" @if ($ativa === 'usuarios') aria-current="page" @endif>Usuários</a>
    </nav>
@endif

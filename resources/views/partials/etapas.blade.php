@php
    $passos = [
        1 => ['rota' => 'conferencia', 'rotulo' => 'Conferência de Faturamento'],
        2 => ['rota' => 'etapa.glosas', 'rotulo' => 'Auditoria de Glosas e Recursos'],
        3 => ['rota' => 'etapa.pagamentos', 'rotulo' => 'Conferência de Pagamentos'],
        4 => ['rota' => 'consolidado', 'rotulo' => 'Consolidado Geral | Auditoria Unimed'],
    ];
@endphp
<nav class="etapas" aria-label="Etapas da conferência financeira">
    @foreach ($passos as $n => $p)
        <a href="{{ route($p['rota']) }}" class="etapa {{ $n === $ativa ? 'is-ativa' : '' }}" @if ($n === $ativa) aria-current="step" @endif>
            <span class="etapa__n">{{ $n }}</span>
            <span class="etapa__rotulo">{{ $p['rotulo'] }}</span>
        </a>
    @endforeach
</nav>

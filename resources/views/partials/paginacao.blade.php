@if ($paginator->hasPages())
    <nav class="paginacao" aria-label="Paginação">
        @if ($paginator->onFirstPage())
            <span class="paginacao__link is-desativado">← Anterior</span>
        @else
            <a class="paginacao__link" href="{{ $paginator->previousPageUrl() }}" rel="prev">← Anterior</a>
        @endif
        <span class="paginacao__estado">Página {{ $paginator->currentPage() }} de {{ $paginator->lastPage() }} · {{ \App\Support\Formato::numero($paginator->total()) }} linhas</span>
        @if ($paginator->hasMorePages())
            <a class="paginacao__link" href="{{ $paginator->nextPageUrl() }}" rel="next">Próxima →</a>
        @else
            <span class="paginacao__link is-desativado">Próxima →</span>
        @endif
    </nav>
@endif

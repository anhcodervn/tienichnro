@if ($paginator->hasPages())
    <nav aria-label="Phân trang bảng dữ liệu" class="min-w-0">
        <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-2 sm:flex sm:flex-wrap sm:justify-end">
            @if ($paginator->onFirstPage())
                <span aria-disabled="true" class="client-button-secondary min-w-0 cursor-not-allowed !px-3 !text-xs opacity-50">Trước</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="client-button-secondary min-w-0 !px-3 !text-xs">Trước</a>
            @endif

            <span aria-current="page" class="whitespace-nowrap text-center text-xs font-medium text-slate-600 sm:hidden">{{ $paginator->currentPage() }} / {{ $paginator->lastPage() }}</span>

            <div class="hidden flex-wrap items-center gap-2 sm:flex">
                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span aria-hidden="true" class="px-1 text-sm text-slate-400">{{ $element }}</span>
                    @else
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span aria-current="page" class="client-button-secondary min-w-11 !border-emerald-600 !bg-emerald-600 !px-3 !text-xs !text-white">{{ $page }}</span>
                            @else
                                <a href="{{ $url }}" aria-label="Trang {{ $page }}" class="client-button-secondary min-w-11 !px-3 !text-xs">{{ $page }}</a>
                            @endif
                        @endforeach
                    @endif
                @endforeach
            </div>

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="client-button-secondary min-w-0 !px-3 !text-xs">Sau</a>
            @else
                <span aria-disabled="true" class="client-button-secondary min-w-0 cursor-not-allowed !px-3 !text-xs opacity-50">Sau</span>
            @endif
        </div>
    </nav>
@endif

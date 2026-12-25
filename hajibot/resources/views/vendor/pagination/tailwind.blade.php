@if ($paginator->hasPages())
    <nav role="navigation" aria-label="صفحه‌بندی" class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pt-2">
        <div class="flex items-center justify-between sm:hidden gap-2">
            @if ($paginator->onFirstPage())
                <span class="px-4 py-2 text-xs font-medium rounded-xl border border-slate-200 dark:border-white/[0.08] bg-slate-100 dark:bg-white/[0.03] text-slate-400 dark:text-slate-500 cursor-not-allowed">
                    قبلی
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="hb-btn-ghost px-4 py-2 text-xs">
                    قبلی
                </a>
            @endif

            <span class="text-xs text-slate-500 dark:text-slate-400">
                صفحه {{ $paginator->currentPage() }} از {{ $paginator->lastPage() }}
            </span>

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="hb-btn-ghost px-4 py-2 text-xs">
                    بعدی
                </a>
            @else
                <span class="px-4 py-2 text-xs font-medium rounded-xl border border-slate-200 dark:border-white/[0.08] bg-slate-100 dark:bg-white/[0.03] text-slate-400 dark:text-slate-500 cursor-not-allowed">
                    بعدی
                </span>
            @endif
        </div>

        <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between gap-4">
            <p class="text-xs text-slate-500 dark:text-slate-400">
                نمایش
                @if ($paginator->firstItem())
                    <span class="font-bold text-slate-800 dark:text-slate-200">{{ number_format($paginator->firstItem()) }}</span>
                    تا
                    <span class="font-bold text-slate-800 dark:text-slate-200">{{ number_format($paginator->lastItem()) }}</span>
                @else
                    <span class="font-bold text-slate-800 dark:text-slate-200">{{ number_format($paginator->count()) }}</span>
                @endif
                از
                <span class="font-bold text-slate-800 dark:text-slate-200">{{ number_format($paginator->total()) }}</span>
                مورد
            </p>

            <div class="inline-flex items-center gap-1" dir="rtl">
                @if ($paginator->onFirstPage())
                    <span aria-disabled="true" aria-label="صفحه قبلی"
                          class="inline-flex items-center justify-center w-9 h-9 rounded-xl border border-slate-200 dark:border-white/[0.08] bg-slate-100/80 dark:bg-white/[0.03] text-slate-400 dark:text-slate-600 cursor-not-allowed">
                        <x-hb-icon name="chevron-right" class="w-4 h-4" />
                    </span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="صفحه قبلی"
                       class="inline-flex items-center justify-center w-9 h-9 rounded-xl border border-slate-200 dark:border-white/10 bg-white dark:bg-[#0F172A] text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-white/[0.08] transition">
                        <x-hb-icon name="chevron-right" class="w-4 h-4" />
                    </a>
                @endif

                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span aria-disabled="true" class="inline-flex items-center justify-center min-w-[2.25rem] h-9 px-2 text-xs text-slate-400 dark:text-slate-500">
                            {{ $element }}
                        </span>
                    @endif

                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span aria-current="page"
                                      class="inline-flex items-center justify-center min-w-[2.25rem] h-9 px-2.5 rounded-xl bg-indigo-600 text-white text-xs font-bold shadow-md shadow-indigo-600/25">
                                    {{ $page }}
                                </span>
                            @else
                                <a href="{{ $url }}"
                                   aria-label="صفحه {{ $page }}"
                                   class="inline-flex items-center justify-center min-w-[2.25rem] h-9 px-2.5 rounded-xl border border-slate-200 dark:border-white/10 bg-white dark:bg-[#0F172A] text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-white/[0.08] text-xs font-medium transition">
                                    {{ $page }}
                                </a>
                            @endif
                        @endforeach
                    @endif
                @endforeach

                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="صفحه بعدی"
                       class="inline-flex items-center justify-center w-9 h-9 rounded-xl border border-slate-200 dark:border-white/10 bg-white dark:bg-[#0F172A] text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-white/[0.08] transition">
                        <x-hb-icon name="chevron-left" class="w-4 h-4" />
                    </a>
                @else
                    <span aria-disabled="true" aria-label="صفحه بعدی"
                          class="inline-flex items-center justify-center w-9 h-9 rounded-xl border border-slate-200 dark:border-white/[0.08] bg-slate-100/80 dark:bg-white/[0.03] text-slate-400 dark:text-slate-600 cursor-not-allowed">
                        <x-hb-icon name="chevron-left" class="w-4 h-4" />
                    </span>
                @endif
            </div>
        </div>
    </nav>
@endif

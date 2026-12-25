<a href="{{ route('files.show', $bundle->code) }}"
   class="group block hb-surface p-5 hover:border-indigo-400/60 dark:hover:border-emerald-400/40 transition">
    <div class="flex items-start justify-between gap-2 mb-3">
        <span dir="ltr" class="inline-flex items-center gap-1.5 text-xs font-mono px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-white/[0.06] text-slate-700 dark:text-slate-300">
            #{{ $bundle->code }}
        </span>
        <div class="flex items-center gap-1.5">
            @if($bundle->hasPassword())
                <span class="text-xs px-2 py-0.5 rounded-md bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">رمزدار</span>
            @endif
            @if($bundle->category)
                <span class="text-xs px-2 py-0.5 rounded-md bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300">{{ $bundle->category->name }}</span>
            @endif
        </div>
    </div>

    <h3 class="font-bold text-slate-900 dark:text-white group-hover:text-indigo-600 dark:group-hover:text-emerald-300 line-clamp-1 mb-1.5 transition">
        {{ $bundle->displayTitle() }}
    </h3>

    @if($bundle->caption)
        <p class="text-xs text-slate-500 dark:text-slate-400 line-clamp-2 mb-4">{{ strip_tags($bundle->caption) }}</p>
    @else
        <p class="text-xs text-slate-400 dark:text-slate-500 mb-4">شامل {{ $bundle->items_count ?? $bundle->items->count() }} فایل آماده دریافت</p>
    @endif

    <div class="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400 pt-3 border-t border-slate-100 dark:border-white/[0.06]">
        <div class="flex items-center gap-3">
            <span>{{ $bundle->items_count ?? $bundle->items->count() }} فایل</span>
            <span>{{ number_format($bundle->downloads_count) }} دانلود</span>
            <span>{{ number_format($bundle->likes_count) }} پسند</span>
        </div>
        <span class="text-indigo-600 dark:text-emerald-400 font-semibold">مشاهده ←</span>
    </div>
</a>

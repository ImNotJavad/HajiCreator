@php
    $children = $allNodes->where('parent_id', $node->id)->values();
@endphp

<div class="rounded-xl border border-slate-200 dark:border-white/[0.08] p-3 hb-subsurface space-y-2 {{ $depth > 0 ? 'mr-5 border-r-2 border-r-indigo-500/50 dark:border-r-emerald-500/50' : '' }} {{ ! $node->is_active ? 'opacity-60' : '' }}">
    <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="font-bold text-slate-900 dark:text-white">{{ $node->title }}</span>
            <span class="px-2 py-0.5 rounded-md bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-medium">{{ $node->typeLabel() }}</span>
            <span dir="ltr" class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-white/[0.06] font-mono text-[11px]">{{ $node->display_mode }}</span>
            @if(! $node->is_active)
                <span class="px-1.5 py-0.5 rounded bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">متوقف</span>
            @endif
        </div>
        <span dir="ltr" class="text-[11px] font-mono text-slate-400">row:{{ $node->row_order }} col:{{ $node->col_order }}</span>
    </div>

    @if($children->isNotEmpty() && $depth < 6)
        <div class="space-y-2 pt-1">
            @foreach($children as $childNode)
                @include('web.studio.partials.node-tree-branch', ['node' => $childNode, 'allNodes' => $allNodes, 'depth' => $depth + 1])
            @endforeach
        </div>
    @endif
</div>

@extends('layouts.app')

@section('title', 'آرشیو فایل‌ها — ' . config('hajibot.site.name'))

@section('content')
    <div class="mb-8">
        <h1 class="text-2xl font-extrabold flex items-center gap-2.5 mb-2">
            <span class="inline-flex items-center justify-center w-9 h-9 rounded-xl bg-sky-500/15 text-sky-500 dark:text-sky-400 border border-sky-500/20">
                <x-hb-icon name="files" class="w-5 h-5" />
            </span>
            <span>آرشیو فایل‌ها</span>
        </h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">جستجو و فیلتر در میان بسته‌های عمومی ربات و سایت</p>
    </div>

    <form action="{{ route('files.index') }}" method="GET" class="mb-8 hb-surface p-4 grid sm:grid-cols-2 lg:grid-cols-5 gap-3 text-sm">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="کد، عنوان یا توضیح..." class="hb-input lg:col-span-2 py-2.5">

        <select name="category" class="hb-input py-2.5">
            <option value="">همه دسته‌بندی‌ها</option>
            @foreach($categories as $cat)
                <option value="{{ $cat->slug }}" @selected(request('category') === $cat->slug)>{{ $cat->name }}</option>
            @endforeach
        </select>

        <select name="sort" class="hb-input py-2.5">
            <option value="latest" @selected(request('sort', 'latest') === 'latest')>جدیدترین</option>
            <option value="popular" @selected(request('sort') === 'popular')>پربازدید / پردانلود</option>
            <option value="liked" @selected(request('sort') === 'liked')>محبوب‌ترین</option>
        </select>

        <button type="submit" class="hb-btn-primary py-2.5 cursor-pointer">اعمال فیلتر</button>
    </form>

    @if($catalogDisabled)
        <div class="hb-surface p-10 text-center text-slate-500 dark:text-slate-400">
            نمایش کاتالوگ عمومی غیرفعال است.
        </div>
    @elseif($bundles->isEmpty())
        <div class="hb-surface p-10 text-center text-slate-500 dark:text-slate-400">
            هیچ فایلی مطابق فیلتر شما پیدا نشد.
        </div>
    @else
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
            @foreach($bundles as $bundle)
                @include('web.partials.bundle-card', ['bundle' => $bundle])
            @endforeach
        </div>
        <div class="mt-8">
            {{ $bundles->links() }}
        </div>
    @endif
@endsection

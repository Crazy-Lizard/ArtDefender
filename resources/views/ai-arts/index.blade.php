@extends('layouts.main-layout')

@section('title', 'ArtDefender : AI Галерея')

@section('content')
    <div class="header">
        <a href="/map" class="header-btn left-btn">
            <img src="{{ asset('icons/white/back-white.png') }}">
        </a>
        <h1>AI Галерея</h1>
        <a class="header-btn right-btn" style="cursor:default"></a>
    </div>

    <div class="content">
        <div style="display: flex; flex-wrap: wrap; gap: 15px; justify-content: center; max-width: 800px;">
            @forelse ($aiArts as $a)
                <a href="{{ route('ai-arts.show', $a) }}" style="text-decoration: none;">
                    <div style="width: 170px; height: 170px; border-radius: 12px; overflow: hidden;
                        display: flex; align-items: center; justify-content: center;
                        background: #502683;">
                        <img src="{{ $a->image_url }}?v={{ $a->updated_at?->timestamp }}"
                            style="max-width: 100%; max-height: 100%; object-fit: contain;" alt="{{ $a->prompt }}">
                    </div>
                </a>
            @empty
                <p>Пока ничего не опубликовано</p>
            @endforelse
        </div>

        {{-- [7] Laravel по умолчанию рендерит пагинацию с Tailwind-классами, а в проекте
             Tailwind не подключён. Ссылки работают, но выглядят «голыми». Лучше либо
             опубликовать свой шаблон (php artisan vendor:publish --tag=laravel-pagination),
             либо использовать простой кастомный partial. --}}
        {{ $aiArts->links() }}
    </div>
@endsection

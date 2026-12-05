@extends('layouts.main-layout')

@section('title', 'ArtDefender : Moderate AI art №' . $aiArt->id)

@section('content')
    <div class="header">
        <a href='{{ route('moderation') }}' class="header-btn left-btn">
            <img src="{{ asset('icons/white/back-white.png') }}">
        </a>
        <h1>
            AI Art #{{ $aiArt->id }} by
            {{-- [16] В инструкции стоит $aiArt->user->name без проверки на null.
                 Если пользователь удалён (или связь не загрузилась), страница
                 упадёт с «Attempt to read property on null». Страховка ниже
                 скрывает проблему, но правильнее — внешний ключ с nullOnDelete
                 и явное отображение «удалённый пользователь». --}}
            <a href="/profile/{{ $aiArt->user_id }}" style="color: whitesmoke">{{ $aiArt->user?->name ?? 'удалённый пользователь' }}</a>
        </h1>
        <a class="header-btn right-btn" style="cursor:default"></a>
    </div>

    <style>
        .card {
            display: flex; justify-self: center; justify-content: center; align-items: center;
            width: 372px; height: auto; border-radius: 20px; overflow: hidden;
            background: #2b2b2b;
            background-image:
                linear-gradient(45deg, #3a3a3a 25%, transparent 25%),
                linear-gradient(-45deg, #3a3a3a 25%, transparent 25%),
                linear-gradient(45deg, transparent 75%, #3a3a3a 75%),
                linear-gradient(-45deg, transparent 75%, #3a3a3a 75%);
            background-size: 20px 20px;
            background-position: 0 0, 0 10px, 10px -10px, -10px 0;
        }
        .image { max-width: 372px; }
        .osm-link { display: flex; justify-content: center; margin: 15px 0 0; }
    </style>

    <div class="container" style="display: flex; justify-content: center;">
        <div>
            <div class="card">
                <img src="{{ $aiArt->image_url }}?v={{ $aiArt->updated_at?->timestamp }}"
                     class="image" alt="AI graffiti">
            </div>

            <div class="card-body" style="text-align: left; width: 372px;">
                <p><b>Промпт:</b> {{ $aiArt->prompt }}</p>
                <p><b>Стиль:</b> {{ $aiArt->style }}</p>
                <p><b>Координаты:</b> {{ $aiArt->lat }}, {{ $aiArt->lng }}
                    @if($aiArt->heading) · азимут {{ $aiArt->heading }}° @endif
                    · ширина {{ $aiArt->width_m }} м</p>
            </div>

            <div class="osm-link">
                <a class="moder-btn reject-btn" style="text-decoration: none; height: 45px; width: auto; padding: 0 20px; display: flex; align-items: center; font-size: 18px;"
                   href="https://www.openstreetmap.org/?mlat={{ $aiArt->lat }}&mlon={{ $aiArt->lng }}#map=18/{{ $aiArt->lat }}/{{ $aiArt->lng }}"
                   target="_blank">
                    Проверить место на карте
                </a>
            </div>
        </div>
    </div>

    <div class="moder-btns">
        <form method="POST" action="{{ route('ai-arts.approve', $aiArt->id) }}">
            @csrf
            @method('PUT')
            <button type="submit" class="moder-btn approve-btn">
                Одобрить
                <img src="{{ asset('icons/white/done-white.png') }}">
            </button>
        </form>
        <form method="POST" action="{{ route('ai-arts.reject', $aiArt->id) }}">
            @csrf
            @method('PUT')
            <button type="submit" class="moder-btn reject-btn">
                Отклонить
                <img src="{{ asset('icons/white/cross-white.png') }}">
            </button>
        </form>
    </div>
@endsection

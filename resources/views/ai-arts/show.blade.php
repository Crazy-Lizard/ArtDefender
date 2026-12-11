@extends('layouts.main-layout')

@section('title', 'ArtDefender : AI Art №' . $aiArt->id)

@section('content')
    <div class="header">
        @auth
            <a href="/map" class="header-btn left-btn">
                <img src="{{ asset('icons/white/back-white.png') }}">
            </a>
        @endauth
        <h1>AI Art #{{ $aiArt->id }}</h1>
        @auth
            @if (auth()->id() === $aiArt->user_id || auth()->user()->isModerator())
                <a href="#" class="header-btn right-btn"
                    onclick="event.preventDefault();
                            if (confirm('Удалить эту работу?')) {
                                document.getElementById('delete-ai-form').submit();
                            }">
                    <img src="{{ asset('icons/red/trash-red.png') }}">
                </a>
                <form id="delete-ai-form" action="{{ route('ai-arts.destroy', $aiArt) }}" method="POST" style="display:none;">
                    @csrf
                    @method('DELETE')
                </form>
            @else
                <a class="header-btn right-btn" style="cursor:default"></a>
            @endif
        @endauth
    </div>

    @if (session('success'))
        <p style="color: #43e6b1; font-weight: bold;">{{ session('success') }}</p>
    @endif

    <div class="container" style="display: flex; justify-content: center;">
        <div>
            <div class="card" style="width: 372px; border-radius: 20px; overflow: hidden; display:flex; justify-content:center; background:#2b2b2b;
                background-image: linear-gradient(45deg,#3a3a3a 25%,transparent 25%),linear-gradient(-45deg,#3a3a3a 25%,transparent 25%),linear-gradient(45deg,transparent 75%,#3a3a3a 75%),linear-gradient(-45deg,transparent 75%,#3a3a3a 75%);
                background-size: 20px 20px; background-position: 0 0,0 10px,10px -10px,-10px 0;">
                @if ($aiArt->image_url)
                    <img src="{{ $aiArt->image_url }}?v={{ $aiArt->updated_at?->timestamp }}"
                        style="max-width: 100%;" alt="AI graffiti">
                @endif
            </div>

            <div class="card-body" style="text-align: left; width: 372px;">
                <p><b>Промпт:</b> {{ $aiArt->prompt }}</p>
                <p><b>Стиль:</b> {{ $aiArt->style }}</p>
                <p><b>Генерация:</b> {{ $aiArt->generation_backend_label }}@if ($aiArt->model) ({{ $aiArt->model }})@endif</p>
                <p><b>Автор:</b>
                    <a href="/profile/{{ $aiArt->user_id }}" style="color: whitesmoke;">{{ $aiArt->user->name }}</a>
                </p>
                <p>
                    @if (!$aiArt->is_published)
                        Черновик (виден только вам)
                    @elseif ($aiArt->is_placed)
                        На карте:
                        @if ($aiArt->request_status === \App\Models\AIArt::REQUEST_APPROVED) одобрено модератором
                        @elseif ($aiArt->request_status === \App\Models\AIArt::REQUEST_PENDING) на модерации
                        @else отклонено модератором
                        @endif
                    @else
                        Опубликовано в галерее
                    @endif
                </p>
            </div>

            <div style="display: flex; flex-direction: column; gap: 10px; align-items: center; margin-top: 10px;">
                @if ($aiArt->status === \App\Models\AIArt::STATUS_READY)
                    <a href="{{ route('ai-arts.ar', $aiArt) }}" class="form-btn main-btn"
                        style="text-decoration:none; display:flex; align-items:center; justify-content:center;">
                        Смотреть в AR
                    </a>
                @endif

                @if (auth()->check() && auth()->id() === $aiArt->user_id && $aiArt->status === \App\Models\AIArt::STATUS_READY && !$aiArt->is_published)
                    <form method="POST" action="{{ route('ai-arts.publish', $aiArt) }}">
                        @csrf
                        <input type="hidden" name="with_coords" value="0">
                        <button type="submit" class="form-btn main-btn">Опубликовать в галерею</button>
                    </form>
                    <form method="POST" action="{{ route('ai-arts.publish', $aiArt) }}">
                        @csrf
                        <input type="hidden" name="with_coords" value="1">
                        <button type="submit" class="form-btn main-btn">Опубликовать на карте</button>
                    </form>
                @endif

                {{-- [5] В оригинальной инструкции после публикации «в галерею» у автора
                     больше не было кнопки, чтобы разместить работу на карте: блок выше
                     показывается только при !$aiArt->is_published, а place требует
                     is_published. Здесь добавлен вход в размещение для уже опубликованной,
                     но ещё не привязанной (или отклонённой) работы. --}}
                @if (auth()->check() && auth()->id() === $aiArt->user_id && $aiArt->status === \App\Models\AIArt::STATUS_READY && $aiArt->is_published
                    && (!$aiArt->is_placed || $aiArt->request_status === \App\Models\AIArt::REQUEST_REJECTED))
                    <a href="{{ route('ai-arts.place', $aiArt) }}" class="form-btn main-btn"
                        style="text-decoration:none; display:flex; align-items:center; justify-content:center;">
                        {{ $aiArt->request_status === \App\Models\AIArt::REQUEST_REJECTED ? 'Разместить заново' : 'Разместить на карте' }}
                    </a>
                @endif
            </div>
        </div>
    </div>
@endsection

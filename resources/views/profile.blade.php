@extends('layouts.main-layout')

@section('title', 'ArtDefender : ' . ($user->name))

@section('content')

    <div class="header">
        <a href="{{ route('map') }}" class="header-btn left-btn">
            <img src="{{ asset('icons/white/back-white.png') }}">
        </a>

        <script>
            document.addEventListener('DOMContentLoaded', function() {
                let backButton = document.querySelector('.header-btn.left-btn');
                if (backButton) {
                    backButton.addEventListener('click', function(event) {
                        event.preventDefault();
                        
                        // Проверяем специальный флаг для переходов со страницы арта
                        const fromArt = "{{ session('from_art', false) }}";
                        if (fromArt === '1') {
                            // Возвращаемся по истории браузера
                            window.history.back();
                        } else {
                            // Используем сохраненный реферер
                            let backUrl = "{{ session('profile_referrer', route('map')) }}";
                            window.location.href = backUrl;
                        }
                    });
                }
            });
        </script>

        <h1> 
            {{ $user->name }}
        </h1>
        
        @auth
            @if(auth()->user()->id == $user->id)
                <form id="logout-form" action="{{ route('logout') }}" method="POST" style="display: none;">
                    @csrf
                </form>
                <a class="header-btn right-btn" onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
                    <img src="{{ asset('icons/red/logout-red.png') }}">
                </a>
            @else
            <a class="header-btn right-btn" style="cursor:default"></a>
            @endif
        @endauth
        @guest
            <a class="header-btn right-btn" style="cursor:default"></a>
        @endguest
    </div>
    
    <style>
        /* .card {
            display: flex;
            justify-content: center;
            align-items: center;
            width: 124px;
            height: 124px;
            border-radius: 20px;
            overflow: hidden;
            cursor: pointer;
        }
        .image {
            max-height: 128px;
            object-fit: cover;
        } */
        /* Удалите старые стили .card и .image */
        .arts-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr); /* 3 колонки */
            /*gap: 2px;*/ /* Расстояние между элементами */
            width: 100%;
            background-color: #502683; 
            border-radius: 20px;
            box-shadow: inset 0px 0px 10px black;
        }

        .card {
            width: 124px;
            height: 124px;
            border-radius: 20px;
            overflow: hidden;
            cursor: pointer;
            position: relative;
            margin: 2px;
        }

        .image-wrapper {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            min-width: 124px;
            min-height: 124px;
        }

        /* Для вертикальных изображений (высота > ширины) */
        .image-portrait {
            width: 125px;
            height: auto;
            min-height: 128px;
        }

        /* Для горизонтальных изображений (ширина > высоты) */
        .image-landscape {
            height: 128px;
            width: auto;
            min-width: 125px;
        }

        .profile-tabs { display: flex; gap: 10px; justify-content: center; margin: 15px 0 5px; }
        .profile-tab {
            height: 50px; min-width: 160px; border: 0; border-radius: 25px;
            font-size: 20px; font-weight: bold; color: whitesmoke; cursor: pointer;
            background: #502683; box-shadow: inset 0 0 10px black; padding: 0 24px;
        }
        .profile-tab.active {
            background: linear-gradient(150deg, #dbb961 16.65%, #f2603e 50.78%, #b92136 84.58%);
        }
        .image-ai { max-width: 124px; max-height: 124px; }
    </style>

    {{--<div class="toggle">
        <label>
            <div class="toggle-states">
                <input type="checkbox" class="double-toggle-checkbox">
                <span class="point-state">Points</span>
                <span class="comment-state">Comments</span>
                <div class="double-toggle-key"></div>
            </div>
        </label>
    </div>--}}

    <div class="profile-tabs">
        <button type="button" class="profile-tab active" data-tab="arts-blocks">Арты</button>
        <button type="button" class="profile-tab" data-tab="ai-blocks">AI-арты</button>
    </div>

    <div class="art-status-blocks slide-space" id="arts-blocks">
        <!-- Approved Arts -->
        <div class="status-block approved">
            <h3>Опубликованные арты: ({{ $approvedArts->count() }})</h3>
            @if($approvedArts->isNotEmpty())
                <div class="arts-grid">
                    @foreach($approvedArts as $art)
                        <div class="card">
                            <a href="{{ route('art.show', $art->id) }}">
                                <div class="image-wrapper">
                                    @php
                                        // Определяем ориентацию изображения
                                        list($width, $height) = getimagesize(public_path(parse_url($art->image_url, PHP_URL_PATH)));
                                        $orientation = ($width > $height) ? 'landscape' : 'portrait';
                                    @endphp
                                    <img 
                                        src="{{ $art->image_url }}" 
                                        class="image-{{ $orientation }}" 
                                        alt="Art image"
                                        onerror="this.onerror=null; this.classList.add('image-error')"
                                    >
                                </div>
                                {{-- <img src="{{ $art->image_url }}" class="image card-img-top" alt="Art image"> --}}
                            </a>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="no-arts">Нет опубликованных артов</p>
            @endif
        </div>

        @auth
            {{-- @if ($art->user_id == auth()->user()->id) --}}
            @if (auth()->user()->id == $user->id)
                <!-- Waiting Arts -->
                <div class="status-block waiting">
                    <h3>Модерирующиеся арты: ({{ $pendingArts->count() }})</h3>
                    @if($pendingArts->isNotEmpty())
                        <div class="arts-grid">
                            @foreach($pendingArts as $art)
                                <div class="card">
                                    <a href="{{ route('art.show', $art->id) }}">
                                        <div class="image-wrapper">
                                            @php
                                                // Определяем ориентацию изображения
                                                list($width, $height) = getimagesize(public_path(parse_url($art->image_url, PHP_URL_PATH)));
                                                $orientation = ($width > $height) ? 'landscape' : 'portrait';
                                            @endphp
                                            <img 
                                                src="{{ $art->image_url }}" 
                                                class="image-{{ $orientation }}" 
                                                alt="Art image"
                                                onerror="this.onerror=null; this.classList.add('image-error')"
                                            >
                                        </div>
                                        {{-- <img src="{{ $art->image_url }}" class="image card-img-top" alt="Art image"> --}}
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="no-arts">Нет модерирующихся артов</p>
                    @endif
                </div>

                <!-- Rejected Arts -->
                <div class="status-block rejected">
                    <h3>Отклонённые арты: ({{ $rejectedArts->count() }})</h3>
                    @if($rejectedArts->isNotEmpty())
                        <div class="arts-grid">
                            @foreach($rejectedArts as $art)
                                <div class="card">
                                    <a href="{{ route('art.show', $art->id) }}">
                                        <div class="image-wrapper">
                                            @php
                                                // Определяем ориентацию изображения
                                                list($width, $height) = getimagesize(public_path(parse_url($art->image_url, PHP_URL_PATH)));
                                                $orientation = ($width > $height) ? 'landscape' : 'portrait';
                                            @endphp
                                            <img 
                                                src="{{ $art->image_url }}" 
                                                class="image-{{ $orientation }}" 
                                                alt="Art image"
                                                onerror="this.onerror=null; this.classList.add('image-error')"
                                            >
                                        </div>
                                        {{-- <img src="{{ $art->image_url }}" class="image card-img-top" alt="Art image"> --}}
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="no-arts">Нет отклонённых артов</p>
                    @endif
                </div>
            @endif
        @endauth
    </div>

    {{-- [19] Блок AI-артов почти полностью дублирует разметку обычных артов
         (карточка, image-wrapper, ссылка). При следующем изменении придётся
         править в двух местах. Лучше вынести карточку в
         resources/views/components/art-card.blade.php и переиспользовать. --}}
    <div class="art-status-blocks slide-space" id="ai-blocks" style="display: none;">
        <div class="status-block approved">
            <h3>Опубликованные AI-арты: ({{ $approvedAiArts->count() }})</h3>
            @if($approvedAiArts->isNotEmpty())
                <div class="arts-grid">
                    @foreach($approvedAiArts as $a)
                        <div class="card">
                            <a href="{{ route('ai-arts.show', $a->id) }}">
                                <div class="image-wrapper">
                                    <img src="{{ $a->image_url }}?v={{ $a->updated_at?->timestamp }}"
                                         class="image-ai" alt="{{ $a->prompt }}">
                                </div>
                            </a>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="no-arts">Нет опубликованных AI-артов</p>
            @endif
        </div>

        @auth
            @if (auth()->user()->id == $user->id)
                <div class="status-block waiting">
                    <h3>Модерирующиеся AI-арты: ({{ $pendingAiArts->count() }})</h3>
                    @if($pendingAiArts->isNotEmpty())
                        <div class="arts-grid">
                            @foreach($pendingAiArts as $a)
                                <div class="card">
                                    <a href="{{ route('ai-arts.show', $a->id) }}">
                                        <div class="image-wrapper">
                                            <img src="{{ $a->image_url }}?v={{ $a->updated_at?->timestamp }}"
                                                 class="image-ai" alt="{{ $a->prompt }}">
                                        </div>
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="no-arts">Нет модерирующихся AI-артов</p>
                    @endif
                </div>

                <div class="status-block rejected">
                    <h3>Отклонённые AI-арты: ({{ $rejectedAiArts->count() }})</h3>
                    @if($rejectedAiArts->isNotEmpty())
                        <div class="arts-grid">
                            @foreach($rejectedAiArts as $a)
                                <div class="card">
                                    <a href="{{ route('ai-arts.show', $a->id) }}">
                                        <div class="image-wrapper">
                                            <img src="{{ $a->image_url }}?v={{ $a->updated_at?->timestamp }}"
                                                 class="image-ai" alt="{{ $a->prompt }}">
                                        </div>
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="no-arts">Нет отклонённых AI-артов</p>
                    @endif
                </div>
            @endif
        @endauth
    </div>

    <script>
        // [20] Вкладка не запоминается между перезагрузками и не отражена в URL,
        // поэтому после F5 пользователь снова видит «Арты». Если это важно —
        // храните выбор в location.hash/localStorage или сделайте серверные
        // вкладки (?tab=ai), как в панели модерации. Плюс кнопкам не хватает
        // aria-selected/role="tab" для доступности.
        document.querySelectorAll('.profile-tab').forEach(btn => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('.profile-tab').forEach(b => b.classList.remove('active'));
                btn.classList.add('active');
                document.getElementById('arts-blocks').style.display = 'none';
                document.getElementById('ai-blocks').style.display = 'none';
                document.getElementById(btn.dataset.tab).style.display = 'block';
            });
        });
    </script>

    @auth
        @if(auth()->user()->isModerator())
            <div class="buttons">
                <button class="moderator-btn main-btn" onclick="window.location.href='{{ route('moderation') }}'">Панель модерации</button>
            </div>
        @endif
    @endauth

@endsection
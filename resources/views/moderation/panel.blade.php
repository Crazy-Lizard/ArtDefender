@extends('layouts.main-layout')

@section('title', 'ArtDefender : Moderator Panel')

@section('content')
    <div class="moder-header">
        <a href="/profile/{{ auth()->user()->id }}" class="header-btn left-btn">
            <img src="{{ asset('icons/white/back-white.png') }}">
        </a>

        {{-- <h1>MODERATION PANEL</h1> --}}
        <h1>МОДЕРАТОРНАЯ</h1>

        <a class="header-btn right-btn" style="cursor:default"></a>
    </div>

    <div class="content" style="min-height: 0vh">

        {{-- [21] Инструкция делает redirect()->with('success'/'error'), но панель
             эти сообщения не выводила — модератор не видел результата. Здесь
             добавлен вывод. Лучше вынести flash-блок в общий partial/layout,
             чтобы он работал на всех страницах одинаково. --}}
        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        <div class="moderation-tabs" style="display: flex; gap: 50px; margin-bottom: 20px">
            <a href="?tab=requests" class="{{ $activeTab === 'requests' ? 'active' : '' }}" style="color: whitesmoke">Арт заявки</a>
            <a href="?tab=ai" class="{{ $activeTab === 'ai' ? 'active' : '' }}" style="color: whitesmoke">AI-арты ({{ $aiArts->count() }})</a>
            <a href="?tab=reports" class="{{ $activeTab === 'reports' ? 'active' : '' }}" style="color: whitesmoke">Арт жалобы</a>
        </div>

        <style>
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
                min-height: 125px;
            }

            /* Для горизонтальных изображений (ширина > высоты) */
            .image-landscape {
                height: 125px;
                width: auto;
                min-width: 125px;
            }
        </style>

        @if($activeTab === 'requests')
            <div class="submissions-list">
                <div>
                    @if ($arts->isEmpty())
                        <div class="alert alert-info">Нет артов, ожидающих модерации.</div>
                    @else
                        <div class="arts-grid">
                            @foreach ($arts as $art)
                                {{-- <div class="card">
                                    @if ($art->image_url)
                                        <a href="{{ route('arts.moderate', $art->id) }}">
                                            <img src="{{ $art->image_url }}" class="image card-img-top" alt="Art image">
                                        </a>
                                    @endif
                                </div> --}}
                                <div class="mod-card">
                                    <div class="card">
                                        @if ($art->image_url)
                                            <a href="{{ route('arts.moderate', $art->id) }}">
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
                                            </a>
                                        @endif
                                    </div>
                                    <div class="moder-btns-mini">
                                        <form method="POST" action="{{ route('arts.approve', $art->id) }}">
                                            @csrf
                                            @method('PUT')
                                            <button type="submit" class="moder-btn-mini approve-btn">
                                                <img src="{{ asset('icons/white/done-white.png') }}">
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('arts.reject', $art->id) }}">
                                            @csrf
                                            @method('PUT')
                                            <button type="submit" class="moder-btn-mini reject-btn">
                                                <img src="{{ asset('icons/white/cross-white.png') }}">
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        @elseif($activeTab === 'ai')
            {{-- [17] Список AI-артов, как и соседние списки, не пагинируется:
                 при росте очереди страница будет рендерить всё сразу. Лучше
                 ->paginate(24) в контроллере и {{ $aiArts->links() }} здесь,
                 причём с сохранением ?tab=ai в ссылках пагинатора. --}}
            <div class="submissions-list">
                <div>
                    @if ($aiArts->isEmpty())
                        <div class="alert alert-info">Нет AI-артов, ожидающих модерации.</div>
                    @else
                        <div class="arts-grid">
                            @foreach ($aiArts as $a)
                                <div class="mod-card">
                                    <div class="card">
                                        <a href="{{ route('ai-arts.moderate', $a->id) }}">
                                            <div class="image-wrapper" style="min-width:124px;min-height:124px;background:#2b2b2b;
                                                background-image:linear-gradient(45deg,#3a3a3a 25%,transparent 25%),linear-gradient(-45deg,#3a3a3a 25%,transparent 25%),linear-gradient(45deg,transparent 75%,#3a3a3a 75%),linear-gradient(-45deg,transparent 75%,#3a3a3a 75%);
                                                background-size:10px 10px;background-position:0 0,0 5px,5px -5px,-5px 0;">
                                                <img src="{{ $a->image_url }}?v={{ $a->updated_at?->timestamp }}"
                                                     style="max-width:124px;max-height:124px;"
                                                     alt="{{ $a->prompt }}">
                                            </div>
                                        </a>
                                    </div>
                                    <div class="moder-btns-mini">
                                        <form method="POST" action="{{ route('ai-arts.approve', $a->id) }}">
                                            @csrf
                                            @method('PUT')
                                            <button type="submit" class="moder-btn-mini approve-btn">
                                                <img src="{{ asset('icons/white/done-white.png') }}">
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('ai-arts.reject', $a->id) }}">
                                            @csrf
                                            @method('PUT')
                                            <button type="submit" class="moder-btn-mini reject-btn">
                                                <img src="{{ asset('icons/white/cross-white.png') }}">
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        @else
            <div class="container">
                <h2>Список жалоб</h2>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Дата</th>
                                <th>Пользователь</th>
                                <th>Арт</th>
                                <th>Причина</th>
                                <th>Статус</th>
                                <th>Действия</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($reports as $report)
                                <tr>
                                    <td>{{ $report->created_at->format('d.m.Y H:i') }}</td>
                                    <td>{{ $report->user->name }}</td>
                                    <td>
                                        <div class="card">
                                            <a href="{{ route('art.show', $report->art) }}">
                                                <img src="{{ $report->art->image_url }}" class="image card-img-top" alt="Art image">
                                                {{-- {{ $report->art->id }} --}}
                                            </a>
                                        </div>
                                    </td>
                                    <td>{{ str()->limit($report->reason, 50) }}</td>
                                    <td>
                                        <span class="badge bg-{{ [
                                            'pending' => 'warning',
                                            'approved' => 'success',
                                            'rejected' => 'danger'
                                        ][$report->status] }}">
                                            {{ $report->status }}
                                        </span>
                                    </td>
                                    <td>
                                        {{-- <form action="{{ route('reports.update', $report) }}" method="POST">
                                            @csrf
                                            @method('PATCH')
                                            <select name="status" class="form-select" onchange="this.form.submit()">
                                                <option value="approved" {{ $report->status == 'approved' ? 'selected' : '' }}>Approved</option>
                                                <option value="rejected" {{ $report->status == 'rejected' ? 'selected' : '' }}>Rejected</option>
                                            </select>
                                        </form> --}}

                                        <div class="moder-btns-mini">
                                            <form method="POST" action="{{ route('reports.resolve.delete-art', $report) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="moder-btn-mini approve-btn" onclick="return confirm('Принять жалобу и удалить арт?')">
                                                    <img src="{{ asset('icons/white/done-white.png') }}">
                                                </button>
                                            </form>
                                            <form method="POST" action="{{ route('reports.resolve.reject', $report) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="moder-btn-mini reject-btn" onclick="return confirm('Отклонить жалобу?')">
                                                    <img src="{{ asset('icons/white/cross-white.png') }}">
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    {{-- {{ $reports->links() }} --}}
                </div>
            </div>
        @endif
    </div>
@endsection
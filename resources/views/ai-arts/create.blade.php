@extends('layouts.main-layout')

@section('title', 'ArtDefender : AI Граффити')

@section('content')
    <style>
        .result-card {
            width: 372px;
            margin: 10px auto;
            border-radius: 12px;
            overflow: hidden;
            display: flex;
            justify-content: center;
            background-color: #2b2b2b;
            /* шахматка — видно прозрачность фона */
            background-image:
                linear-gradient(45deg, #3a3a3a 25%, transparent 25%),
                linear-gradient(-45deg, #3a3a3a 25%, transparent 25%),
                linear-gradient(45deg, transparent 75%, #3a3a3a 75%),
                linear-gradient(-45deg, transparent 75%, #3a3a3a 75%);
            background-size: 20px 20px;
            background-position: 0 0, 0 10px, 10px -10px, -10px 0;
        }
        .result-card img { max-width: 100%; max-height: 372px; }
        .result-status {
            font-size: 18px;
            opacity: 0.8;
            animation: pulse 1.2s infinite;
        }
        @keyframes pulse { 50% { opacity: 0.4; } }
        .result-actions {
            display: none;
            flex-direction: column;
            gap: 10px;
            align-items: center;
        }
        .result-actions .form-btn { text-decoration: none; display: flex; align-items: center; justify-content: center; }
    </style>

    <div class="header">
        <a href="/map" class="header-btn left-btn">
            <img src="{{ asset('icons/white/back-white.png') }}">
        </a>
        <a class="header-btn right-btn" style="cursor:default"></a>
    </div>

    <div class="content" style="position: relative; bottom: 20px;">
        <h1>AI Граффити</h1>

        <div class="inputs-block">
            <div class="input-block">
                <textarea id="prompt" class="form-control form-text" rows="3" maxlength="300"
                    style="width: 296px; height: 70px; padding-top: 15px;"
                    placeholder="Опишите граффити (например: космонавт с баллончиком)"></textarea>
            </div>

            <div class="input-block">
                <select id="style" class="form-control">
                    <option value="stencil" class="form-option">Stencil (трафарет)</option>
                    <option value="wildstyle" class="form-option">Wildstyle</option>
                    <option value="throw-up" class="form-option">Throw-up</option>
                    <option value="piece" class="form-option">Piece</option>
                </select>
            </div>

            <p class="error-text" id="gen-error" style="display:none"></p>

            <div class="button">
                <button type="button" id="generate-btn" class="form-btn main-btn">Сгенерировать</button>
            </div>

            <div class="input-block" id="result-block" style="display:none">
                <p id="result-status" class="result-status" style="display:none"></p>
                <div class="result-card"><img id="result-img" style="display:none" alt="Результат генерации"></div>

                <div id="result-actions" class="result-actions">
                    <a id="ar-link" class="form-btn main-btn">Посмотреть в AR</a>
                    <button type="button" class="form-btn main-btn" onclick="publish(false)">Опубликовать в галерею</button>
                    <button type="button" class="form-btn main-btn" onclick="publish(true)">Опубликовать на карте</button>
                    <p style="font-size: 14px; opacity: 0.7; width: 300px;">
                        Публикация на карте отправит работу на модерацию
                    </p>
                </div>
            </div>
        </div>
    </div>

    <script>
        const CSRF = '{{ csrf_token() }}';
        let aiArtId = null;
        let pollTimer = null;

        const promptInput = document.getElementById('prompt');
        const styleSelect = document.getElementById('style');
        const genBtn      = document.getElementById('generate-btn');
        const resultBlock = document.getElementById('result-block');
        const resultStatus= document.getElementById('result-status');
        const resultImg   = document.getElementById('result-img');
        const actions     = document.getElementById('result-actions');
        const errorBlock  = document.getElementById('gen-error');

        const STATUS_TEXT = {
            queued: 'В очереди...',
            generating: 'Нейросеть рисует...',
            cutting: 'Вырезаем фон...'
        };

        function setBusy(busy) {
            genBtn.disabled = busy;
            genBtn.textContent = busy ? 'Рисуем...' : (aiArtId ? 'Перегенерировать' : 'Сгенерировать');
        }
        function showError(msg) { errorBlock.textContent = msg; errorBlock.style.display = 'block'; }
        function hideError() { errorBlock.style.display = 'none'; }

        async function generate() {
            hideError();
            const prompt = promptInput.value.trim();
            if (prompt.length < 3) return showError('Опишите граффити — минимум 3 символа');

            setBusy(true);
            resultBlock.style.display = 'block';
            actions.style.display = 'none';
            resultImg.style.display = 'none';
            resultStatus.style.display = 'block';
            resultStatus.textContent = 'Отправляем запрос...';

            try {
                const url = aiArtId ? `/ai-arts/${aiArtId}/regenerate` : '/ai-arts';
                const resp = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': CSRF
                    },
                    body: JSON.stringify({ prompt: prompt, style: styleSelect.value })
                });
                const data = await resp.json();
                if (!resp.ok) {
                    const msg = data.errors
                        ? Object.values(data.errors).flat().join(' ')
                        : (data.message || 'Ошибка сервера');
                    throw new Error(msg);
                }
                aiArtId = data.id;
                startPolling();
            } catch (e) {
                showError(e.message);
                setBusy(false);
                resultStatus.style.display = 'none';
            }
        }

        // [6] Поллинг раз в 3 секунды — самый простой вариант, но он создаёт
        // постоянную нагрузку на PHP и БД на каждого пользователя. Лучше:
        // SSE/Laravel Echo + broadcast события из GenerateAiArt/CutAiArtBackground
        // (статус придёт push-ом, без 20-30 лишних запросов на одну генерацию).
        function startPolling() {
            clearInterval(pollTimer);
            pollTimer = setInterval(poll, 3000);
        }

        async function poll() {
            try {
                const resp = await fetch(`/ai-arts/${aiArtId}/status`, {
                    headers: { 'Accept': 'application/json' }
                });
                if (!resp.ok) throw new Error();
                const data = await resp.json();

                if (data.status === 'ready') {
                    clearInterval(pollTimer);
                    resultStatus.style.display = 'none';
                    resultImg.src = data.image_url;
                    resultImg.style.display = 'block';
                    document.getElementById('ar-link').href = `/ai-arts/${aiArtId}/ar`;
                    actions.style.display = 'flex';
                    setBusy(false);
                } else if (data.status === 'failed') {
                    clearInterval(pollTimer);
                    resultStatus.style.display = 'none';
                    setBusy(false);
                    showError('Генерация не удалась: ' + (data.error || 'неизвестная ошибка') + '. Попробуйте ещё раз.');
                } else {
                    resultStatus.textContent = STATUS_TEXT[data.status] || 'Обрабатываем...';
                }
            } catch (e) {
                clearInterval(pollTimer);
                setBusy(false);
                showError('Потеряна связь с сервером');
            }
        }

        async function publish(withCoords) {
            if (!aiArtId) return;
            try {
                const resp = await fetch(`/ai-arts/${aiArtId}/publish`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': CSRF
                    },
                    body: JSON.stringify({ with_coords: withCoords })
                });
                const data = await resp.json();
                if (!resp.ok) {
                    throw new Error(data.message || 'Не удалось опубликовать');
                }
                if (data.redirect) window.location.href = data.redirect;
            } catch (e) {
                showError(e.message);
            }
        }

        genBtn.addEventListener('click', generate);
    </script>
@endsection

@extends('layouts.core-layout')

@section('title', 'ArtDefender : Размещение граффити')

@section('content')
    <style>
        #place-panel {
            position: absolute;
            z-index: 1000;
            left: 50%;
            bottom: 20px;
            transform: translateX(-50%);
            background: #502683;
            border-radius: 20px;
            box-shadow: inset 0 0 10px black;
            padding: 12px 16px;
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            justify-content: center;
            max-width: 95vw;
        }
        #place-panel img {
            width: 64px; height: 64px; object-fit: contain;
            border-radius: 8px;
            background-color: #2b2b2b;
            background-image:
                linear-gradient(45deg, #3a3a3a 25%, transparent 25%),
                linear-gradient(-45deg, #3a3a3a 25%, transparent 25%),
                linear-gradient(45deg, transparent 75%, #3a3a3a 75%),
                linear-gradient(-45deg, transparent 75%, #3a3a3a 75%);
            background-size: 10px 10px;
            background-position: 0 0, 0 5px, 5px -5px, -5px 0;
        }
        #place-panel input {
            width: 130px; height: 40px; border-radius: 20px; border: none;
            padding: 0 12px; font-weight: bold; font-size: 14px; color: rgb(70,70,70);
        }
        #place-panel button {
            height: 55px; min-width: 200px; border: 0; border-radius: 30px;
            font-size: 18px; font-weight: bold; color: whitesmoke; cursor: pointer;
            background: linear-gradient(150deg, #dbb961 16.65%, #f2603e 50.78%, #b92136 84.58%);
        }
        #place-hint {
            position: absolute; z-index: 1000; top: 20px; left: 50%;
            transform: translateX(-50%);
            background: rgba(34, 11, 62, 0.85); border-radius: 20px;
            padding: 10px 18px; font-size: 15px;
        }
        #place-back {
            position: absolute; z-index: 1000; top: 20px; left: 20px;
            height: 50px; width: 50px; cursor: pointer;
        }
        #place-error {
            position: absolute; z-index: 1000; bottom: 110px; left: 50%;
            transform: translateX(-50%);
            background: rgba(180, 20, 20, 0.9); border-radius: 20px;
            padding: 10px 18px; font-size: 15px; display: none;
        }
    </style>

    <div id="place-hint">Кликните по карте и перетащите маркер точно на стену</div>
    <a id="place-back" href="{{ route('ai-arts.show', $aiArt) }}">
        <img src="{{ asset('icons/white/back-white.png') }}" style="height:50px;width:50px;">
    </a>

    <div id="map"></div>

    <div id="place-error"></div>

    <div id="place-panel">
        <img src="{{ $aiArt->image_url }}?v={{ $aiArt->updated_at?->timestamp }}" alt="">
        <input type="number" id="heading" min="0" max="359" placeholder="Азимут стены (0-359)">
        <input type="number" id="width" min="0.5" max="20" step="0.5" value="{{ $aiArt->width_m }}" placeholder="Ширина, м">
        <button id="place-confirm">Разместить здесь</button>
    </div>

    <script>
        const map = L.map('map').setView([{{ $aiArt->lat ?? 44.6167 }}, {{ $aiArt->lng ?? 33.5254 }}], 16);
        map.zoomControl.setPosition('bottomleft');

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
        }).addTo(map);

        // Пытаемся центрироваться на пользователе
        if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(p => {
                map.setView([p.coords.latitude, p.coords.longitude], 17);
            });
        }

        let marker = null;
        map.on('click', e => {
            if (marker) {
                marker.setLatLng(e.latlng);
            } else {
                marker = L.marker(e.latlng, { draggable: true }).addTo(map);
            }
        });

        const errorEl = document.getElementById('place-error');
        function showPlaceError(msg) {
            errorEl.textContent = msg;
            errorEl.style.display = 'block';
        }

        document.getElementById('place-confirm').addEventListener('click', async () => {
            errorEl.style.display = 'none';
            if (!marker) { showPlaceError('Сначала кликните по карте'); return; }
            const ll = marker.getLatLng();
            try {
                const resp = await fetch('{{ route('ai-arts.place-store', $aiArt) }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({
                        lat: ll.lat.toFixed(7),
                        lng: ll.lng.toFixed(7),
                        heading: document.getElementById('heading').value || null,
                        width_m: document.getElementById('width').value || null
                    })
                });
                const data = await resp.json();
                if (!resp.ok) {
                    const msg = data.errors
                        ? Object.values(data.errors).flat().join(' ')
                        : (data.message || 'Ошибка сохранения');
                    throw new Error(msg);
                }
                if (data.redirect) {
                    window.location.href = data.redirect;
                }
            } catch (e) {
                showPlaceError(e.message || 'Ошибка связи с сервером');
            }
        });
    </script>
@endsection

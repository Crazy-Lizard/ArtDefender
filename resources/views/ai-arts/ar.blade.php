@extends('layouts.main-layout')

@section('title', 'ArtDefender : AR')

@section('content')
    <style>
        body { overflow: hidden; }
        #ar-stage { position: fixed; inset: 0; background: #000; z-index: 10; }
        #ar-stage canvas { position: absolute; inset: 0; }
        #manual-video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        #manual-img {
            position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%);
            touch-action: none; user-select: none; cursor: move;
            filter: drop-shadow(0 4px 12px rgba(0,0,0,.7)); z-index: 5;
        }
        .ar-top { position: absolute; top: 15px; left: 15px; right: 15px; z-index: 20;
            display: flex; align-items: center; gap: 12px; }
        .ar-badge { background: rgba(34,11,62,.8); border-radius: 20px; padding: 8px 16px; font-size: 14px; }
        #start-ui {
            position: absolute; inset: 0; z-index: 15;
            display: flex; flex-direction: column; gap: 14px;
            align-items: center; justify-content: center;
            background: rgba(34,11,62,.92);
        }
        #start-ui .form-btn { text-decoration: none; display: flex; align-items: center; justify-content: center; }
        .ar-controls { position: absolute; bottom: 25px; left: 50%; transform: translateX(-50%);
            z-index: 20; background: rgba(34,11,62,.85); border-radius: 25px;
            padding: 12px 20px; display: none; align-items: center; gap: 12px; }
        .ar-hint { position: absolute; bottom: 85px; left: 50%; transform: translateX(-50%);
            z-index: 20; font-size: 14px; opacity: .85; width: 100%; text-align: center; display: none; }
        #btn-exit { position: absolute; top: 15px; right: 15px; z-index: 25; display: none; }

        /* [22] DOM Overlay использует document.body как корень, поэтому на
           время AR убираем фон body и чёрный фон сцены: иначе они закроют
           камеру. Лучше было бы вынести оверлей в отдельный прозрачный div,
           но body-корень соответствует инструкции и работает в Chrome. */
        body.xr-active { background: transparent !important; }
        body.xr-active #ar-stage { background: transparent; }
    </style>

    <div id="ar-stage">
        {{-- уровень 3: ручной предпросмотр (виден только при выборе) --}}
        <video id="manual-video" autoplay playsinline muted style="display:none"></video>
        <img id="manual-img" style="display:none"
             src="{{ $aiArt->image_url }}?v={{ $aiArt->updated_at?->timestamp }}" alt="">

        <div class="ar-top">
            <a href="javascript:history.back()" class="header-btn">
                <img src="{{ asset('icons/white/back-white.png') }}" alt="Назад">
            </a>
            <span class="ar-badge" id="mode-badge">AR</span>
        </div>

        <button id="btn-exit" class="moder-btn-mini reject-btn">Выйти из AR</button>
        <p class="ar-hint" id="ar-hint"></p>

        <div class="ar-controls" id="controls">
            <span>Размер</span>
            <input type="range" id="ctrl-size" min="0.2" max="3" step="0.1" value="1">
            <span>Поворот</span>
            <input type="range" id="ctrl-rot" min="-180" max="180" step="5" value="0">
        </div>

        {{-- стартовый экран: кнопки появляются по результату детекции --}}
        <div id="start-ui">
            <h1>Смотреть в AR</h1>
            <button type="button" id="btn-xr" class="form-btn main-btn" style="display:none">
                AR: нанести граффити на поверхность
            </button>
            {{-- [23] Quick Look требует <img> внутри <a rel="ar">, поэтому
                 внутри ссылки лежит превью работы, а не только текст. --}}
            <a id="btn-ios" rel="ar" href="{{ route('ai-arts.model', $aiArt) }}"
               class="form-btn main-btn"
               style="display:none; text-decoration:none; flex-direction:column; gap:8px;">
                <img src="{{ $aiArt->image_url }}?v={{ $aiArt->updated_at?->timestamp }}"
                     alt="" style="max-width:220px; max-height:140px; object-fit:contain; border-radius:12px;">
                <span>Открыть в AR (Quick Look)</span>
            </a>
            <button type="button" id="btn-manual" class="form-btn main-btn"
                    style="background:#502683; box-shadow: inset 0 0 10px black;">
                Предпросмотр без AR (камера)
            </button>
            <p id="detect-status" style="font-size:14px; opacity:.7; width: 320px;"></p>
        </div>
    </div>

    <script type="module">
        import * as THREE from 'https://unpkg.com/three@0.160.0/build/three.module.js';

        const IMG_URL = @json($aiArt->image_url . '?v=' . $aiArt->updated_at?->timestamp);
        const WIDTH_M = @json(max(0.5, min(20, (float) ($aiArt->width_m ?: 3))));
        const isIOS = ['iPad', 'iPhone', 'iPod'].includes(navigator.platform)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

        const $ = id => document.getElementById(id);
        const startUI = $('start-ui'), badge = $('mode-badge'), hint = $('ar-hint');
        const controls = $('controls'), btnExit = $('btn-exit');

        // Тап по ползункам/кнопке выхода не должен ставить граффити:
        // select в WebXR срабатывает и на DOM-overlay.
        let lastOverlayInteraction = 0;
        document.querySelectorAll('#controls, #btn-exit, .ar-top').forEach(el => {
            el.addEventListener('pointerdown', () => {
                lastOverlayInteraction = performance.now();
            }, { passive: true });
        });

        // ---------- 1. Детекция возможностей ----------
        (async () => {
            const status = $('detect-status');
            let xrOK = false;
            if ('xr' in navigator) {
                xrOK = await navigator.xr.isSessionSupported('immersive-ar').catch(() => false);
            }
            if (xrOK) {
                $('btn-xr').style.display = 'block';
                status.textContent = 'Браузер поддерживает WebXR — граффити можно поставить на стену или пол.';
            } else if (isIOS) {
                $('btn-ios').style.display = 'flex';
                status.textContent = 'На iPhone AR откроется в нативном просмотрщике Apple — наведите камеру на поверхность.';
            } else {
                status.textContent = 'Этот браузер не поддерживает AR с распознаванием поверхностей — доступен только предпросмотр поверх камеры.';
            }
        })();

        // ---------- 2. Уровень 1: WebXR + hit-test ----------
        let renderer, scene, camera, reticle, graffiti, hitTestSource = null, xrSession = null;
        let baseQuat = null;

        // [44] Hit-test отдаёт и стены, и пол. Пол оставляем рабочим, но
        // ориентацию строим от нормали конкретной поверхности: на стене
        // рисунок должен стоять вертикально, на полу — лежать плоско.
        const HORIZONTAL_LIMIT = 0.9; // |normal.y| > 0.9 — почти горизонтальная поверхность
        let lastHitPos = new THREE.Vector3();
        let lastHitNormal = new THREE.Vector3();
        let lastHitQuat = new THREE.Quaternion();
        let hitPoseValid = false;
        let surfaceFound = false;
        const _poseMatrix = new THREE.Matrix4();
        const _poseNormal = new THREE.Vector3();
        const _viewPos = new THREE.Vector3();
        const _toView = new THREE.Vector3();
        const _surfaceToView = new THREE.Vector3();
        const _up = new THREE.Vector3();
        const _right = new THREE.Vector3();
        const _basis = new THREE.Matrix4();

        function readPoseNormal(pose) {
            _poseMatrix.fromArray(pose.transform.matrix);
            return _poseNormal.setFromMatrixColumn(_poseMatrix, 1).normalize();
        }

        function surfaceQuaternion(normal, hitPos, viewerPos, out) {
            // [44] Для стены верх — мировая вертикаль, спроецированная на
            // плоскость. Для пола эта проекция вырождается, поэтому верх
            // берём от направления на камеру: рисунок читается с той
            // стороны, откуда пользователь смотрит, и лежит ровно.
            _up.set(0, 1, 0).addScaledVector(normal, -normal.y);
            if (Math.abs(normal.y) > HORIZONTAL_LIMIT) {
                _surfaceToView.copy(viewerPos).sub(hitPos);
                _up.copy(_surfaceToView).addScaledVector(normal, -_surfaceToView.dot(normal));
                if (_up.lengthSq() < 1e-6) {
                    // Камера строго над точкой: верх выбираем по мировому -Z.
                    _up.set(0, 0, -1).addScaledVector(normal, normal.z);
                }
                _up.normalize().negate();
            } else {
                _up.normalize();
            }
            _right.crossVectors(_up, normal).normalize();
            _basis.makeBasis(_right, _up, normal);
            return out.setFromRotationMatrix(_basis);
        }

        function setSurfaceState(found) {
            if (surfaceFound === found) return;
            surfaceFound = found;
            if (found) {
                badge.textContent = 'AR: поверхность найдена';
                hint.textContent = 'Поверхность найдена. Наведите круг на нужное место и тапните.';
            } else {
                badge.textContent = 'AR: наведите на поверхность';
                hint.textContent = 'Ищу поверхность… Наведите камеру на стену или пол.';
            }
        }

        function buildScene() {
            renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
            renderer.setPixelRatio(window.devicePixelRatio);
            renderer.setSize(innerWidth, innerHeight);
            renderer.xr.enabled = true;
            $('ar-stage').appendChild(renderer.domElement);

            scene = new THREE.Scene();
            camera = new THREE.PerspectiveCamera(70, innerWidth / innerHeight, 0.01, 40);

            new THREE.TextureLoader().load(IMG_URL, (tex) => {
                tex.colorSpace = THREE.SRGBColorSpace;
                const aspect = tex.image.height / tex.image.width;
                const mat = new THREE.MeshBasicMaterial({
                    map: tex, transparent: true, alphaTest: 0.05, side: THREE.DoubleSide
                });
                // [44] PlaneGeometry лежит в XY с нормалью +Z. Ориентацию
                // задаём кватернионом поверхности: нормаль смотрит на камеру,
                // локальный +Y — вверх по стене или от камеры на полу.
                // Поэтому не поворачиваем геометрию в XZ и не наследуем
                // произвольный крен hit-позы.
                const geometry = new THREE.PlaneGeometry(WIDTH_M, WIDTH_M * aspect);
                graffiti = new THREE.Mesh(geometry, mat);
                graffiti.visible = false;
                scene.add(graffiti);
            }, undefined, () => {
                hint.textContent = 'Не удалось загрузить изображение для AR';
            });

            reticle = new THREE.Mesh(
                new THREE.RingGeometry(0.07, 0.09, 32),
                new THREE.MeshBasicMaterial({ color: 0x43e6b1 })
            );
            reticle.visible = false;
            scene.add(reticle);

            $('ctrl-size').addEventListener('input', e => {
                if (graffiti) graffiti.scale.setScalar(parseFloat(e.target.value));
            });
            $('ctrl-rot').addEventListener('input', e => {
                if (!graffiti || !baseQuat) return;
                // [44] Локальная +Z — нормаль поверхности, поэтому поворот
                // выполняется вокруг нормали и не отрывает рисунок от неё.
                const q = new THREE.Quaternion().setFromAxisAngle(
                    new THREE.Vector3(0, 0, 1), THREE.MathUtils.degToRad(parseFloat(e.target.value)));
                graffiti.quaternion.copy(baseQuat).multiply(q);
            });
        }

        async function startXR() {
            if (!('xr' in navigator)) {
                alert('WebXR не поддерживается этим браузером');
                return;
            }

            try {
                xrSession = await navigator.xr.requestSession('immersive-ar', {
                    requiredFeatures: ['hit-test'],
                    optionalFeatures: ['dom-overlay'],
                    domOverlay: { root: document.body }
                });
            } catch (e) {
                alert('Не удалось запустить AR: ' + e.message);
                return;
            }

            document.body.classList.add('xr-active');
            startUI.style.display = 'none';
            xrSession.addEventListener('end', cleanupXR);

            try {
                buildScene();
                renderer.xr.setReferenceSpaceType('local');
                await renderer.xr.setSession(xrSession);

                const viewerSpace = await xrSession.requestReferenceSpace('viewer');
                hitTestSource = await xrSession.requestHitTestSource({ space: viewerSpace });

                controls.style.display = 'flex';
                btnExit.style.display = 'block';
                badge.textContent = 'AR: наведите на поверхность';
                hint.style.display = 'block';
                hint.textContent = 'Наведите камеру на стену или пол. Зелёный круг появится на распознанной поверхности.';
                surfaceFound = false;
                hitPoseValid = false;

                xrSession.addEventListener('select', () => {
                    if (performance.now() - lastOverlayInteraction < 500) return;
                    if (!graffiti) {
                        hint.textContent = 'Изображение ещё загружается, подождите секунду и тапните снова.';
                        return;
                    }
                    if (!hitPoseValid) {
                        hint.textContent = 'Поверхность не найдена. Наведите камеру на стену или пол и тапните ещё раз.';
                        return;
                    }
                    graffiti.position.copy(lastHitPos).addScaledVector(lastHitNormal, 0.02);
                    baseQuat = lastHitQuat.clone();
                    graffiti.quaternion.copy(baseQuat);
                    graffiti.visible = true;
                    $('ctrl-rot').value = 0;
                    badge.textContent = 'AR: граффити установлено';
                    hint.textContent = 'Тапните по поверхности ещё раз, чтобы переставить. Размер и поворот — ползунки внизу.';
                });

                renderer.setAnimationLoop((time, frame) => {
                    if (frame && hitTestSource) {
                        const refSpace = renderer.xr.getReferenceSpace();
                        const hits = frame.getHitTestResults(hitTestSource);
                        let bestPose = null;

                        // hits отсортированы по расстоянию: берём ближайшую
                        // поверхность под лучом — стену или пол.
                        for (const hit of hits) {
                            const pose = hit.getPose(refSpace);
                            if (pose) {
                                bestPose = pose;
                                break;
                            }
                        }

                        if (bestPose) {
                            lastHitPos.setFromMatrixPosition(_poseMatrix.fromArray(bestPose.transform.matrix));
                            lastHitNormal.copy(readPoseNormal(bestPose));

                            // Нормаль должна смотреть в сторону камеры, иначе
                            // рисунок окажется за поверхностью и будет виден с изнанки.
                            const viewerPose = frame.getViewerPose(refSpace);
                            if (viewerPose) {
                                _viewPos.setFromMatrixPosition(_poseMatrix.fromArray(viewerPose.transform.matrix));
                            } else {
                                camera.getWorldPosition(_viewPos);
                            }
                            if (lastHitNormal.dot(_toView.copy(_viewPos).sub(lastHitPos)) < 0) {
                                lastHitNormal.negate();
                            }

                            surfaceQuaternion(lastHitNormal, lastHitPos, _viewPos, lastHitQuat);
                            hitPoseValid = true;
                            reticle.visible = true;
                            reticle.position.copy(lastHitPos).addScaledVector(lastHitNormal, 0.005);
                            reticle.quaternion.copy(lastHitQuat);
                            setSurfaceState(true);
                        } else {
                            hitPoseValid = false;
                            reticle.visible = false;
                            setSurfaceState(false);
                        }
                    }
                    renderer.render(scene, camera);
                });
            } catch (e) {
                console.error(e);
                alert('Не удалось запустить AR: ' + (e.message || e));
                if (xrSession) {
                    try { await xrSession.end(); } catch (_) {}
                }
                cleanupXR();
            }
        }

        function cleanupXR() {
            document.body.classList.remove('xr-active');

            if (renderer) {
                renderer.setAnimationLoop(null);
                if (renderer.domElement?.parentNode) renderer.domElement.remove();
                renderer.dispose();
            }
            if (graffiti) {
                graffiti.geometry?.dispose();
                graffiti.material?.map?.dispose();
                graffiti.material?.dispose();
            }
            if (reticle) {
                reticle.geometry?.dispose();
                reticle.material?.dispose();
            }

            renderer = null;
            scene = null;
            camera = null;
            reticle = null;
            graffiti = null;
            hitTestSource = null;
            xrSession = null;
            baseQuat = null;
            lastHitPos.set(0, 0, 0);
            lastHitNormal.set(0, 0, 0);
            lastHitQuat.identity();
            hitPoseValid = false;
            surfaceFound = false;

            controls.style.display = 'none';
            btnExit.style.display = 'none';
            hint.style.display = 'none';
            startUI.style.display = 'flex';
            badge.textContent = 'AR';
        }

        function exitAR() {
            if (xrSession) xrSession.end().catch(() => {});
        }

        // ---------- 3. Уровень 3: ручной предпросмотр (как раньше) ----------
        function startManual() {
            startUI.style.display = 'none';
            $('manual-video').style.display = 'block';
            $('manual-img').style.display = 'block';
            controls.style.display = 'flex';
            $('ctrl-size').value = 1;
            $('ctrl-rot').value = 0;
            badge.textContent = 'Предпросмотр (без AR)';
            hint.style.display = 'block';
            hint.textContent = 'Перетаскивайте граффити пальцем или мышью, масштаб — ползунком или щипком';

            const video = $('manual-video');
            if (navigator.mediaDevices?.getUserMedia) {
                navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
                    .then(s => video.srcObject = s)
                    .catch(() => hint.textContent = 'Камера недоступна — проверьте разрешение и HTTPS');
            }

            const img = $('manual-img');
            let size = 160;
            const render = () => { img.style.width = size + 'px'; };
            render();
            img.addEventListener('wheel', e => {
                size = Math.max(40, Math.min(500, size + (e.deltaY < 0 ? 15 : -15))); render();
            }, { passive: true });
            $('ctrl-size').addEventListener('input', e => {
                size = Math.max(40, Math.min(500, 160 * parseFloat(e.target.value)));
                render();
            });
            $('ctrl-rot').addEventListener('input', e =>
                img.style.transform = `translate(-50%, -50%) rotate(${e.target.value}deg)`);

            const pointers = new Map(); let pinch = null;
            const dist = () => { const v = [...pointers.values()]; return Math.hypot(v[0].x - v[1].x, v[0].y - v[1].y); };
            img.addEventListener('pointerdown', e => {
                e.preventDefault(); img.setPointerCapture(e.pointerId);
                pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
                if (pointers.size === 2) pinch = { d: dist(), s: size };
            });
            img.addEventListener('pointermove', e => {
                if (!pointers.has(e.pointerId)) return;
                const p = pointers.get(e.pointerId);
                if (pointers.size === 1) {
                    img.style.left = (parseFloat(img.style.left || 50) + (e.clientX - p.x) / innerWidth * 100) + '%';
                    img.style.top  = (parseFloat(img.style.top  || 50) + (e.clientY - p.y) / innerHeight * 100) + '%';
                }
                pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
                if (pointers.size === 2 && pinch) {
                    size = Math.max(40, Math.min(500, pinch.s * dist() / pinch.d));
                    render();
                }
            });
            ['pointerup', 'pointercancel'].forEach(ev => img.addEventListener(ev, e => {
                pointers.delete(e.pointerId); if (pointers.size < 2) pinch = null;
            }));
        }

        $('btn-xr').addEventListener('click', startXR);
        $('btn-manual').addEventListener('click', startManual);
        btnExit.addEventListener('click', exitAR);
    </script>
@endsection

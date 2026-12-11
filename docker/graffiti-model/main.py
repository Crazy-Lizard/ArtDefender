"""
Сервис дообученной модели генерации граффити.

База: SD 1.5 + LCM (по умолчанию Lykon/dreamshaper-8-lcm), сверху — LoRA,
обученная на граффити. Модель грузится лениво в фоновом потоке: первый
/generate вернёт 503 с Retry-After, пока веса качаются/поднимаются в память.
"""

import io
import os
import random
import threading
import time
import traceback
from pathlib import Path
from typing import Optional

import torch
from fastapi import FastAPI, Header, HTTPException, Response
from PIL import Image, ImageDraw, ImageFont
from pydantic import BaseModel, Field
from starlette.concurrency import run_in_threadpool

# [32] Демо-режим — осознанная заглушка для проверки всей цепочки без весов.
# Он никогда не выдаёт себя за настоящую модель: /health возвращает demo=true,
# в UI пишется «демо-заглушка», а в X-Model уходит graffiti-demo.
DEMO = os.getenv("GRAFFITI_MODEL_DEMO", "0").strip().lower() in {"1", "true", "yes", "on"}
BASE_MODEL = os.getenv("GRAFFITI_BASE_MODEL", "Lykon/dreamshaper-8-lcm").strip()
LORA_PATH = os.getenv("GRAFFITI_LORA_PATH", "/models/graffiti-lora").strip()
LORA_REPO = os.getenv("GRAFFITI_LORA_REPO", "").strip()
LORA_WEIGHT = os.getenv("GRAFFITI_LORA_WEIGHT", "").strip() or None
TRIGGER = os.getenv("GRAFFITI_TRIGGER", "graffiti_style").strip()
MODEL_NAME = os.getenv("GRAFFITI_MODEL_NAME", "graffiti-lora").strip()
API_TOKEN = os.getenv("GRAFFITI_MODEL_TOKEN", "").strip()

# [39] Планировщик инференса вынесен в env. DreamShaper-8-LCM хорош на 4 шагах
# LCM, но наша LoRA обучалась обычным DDPM-шумом и на полной силе ломает
# few-step LCM-траекторию (картинка превращается в размытое пятно).
# DPMSolver с 15 шагами даёт чёткие граффити за ~90 с на CPU.
SCHEDULER = os.getenv("GRAFFITI_SCHEDULER", "dpm").strip().lower() or "dpm"
LORA_SCALE = float(os.getenv("GRAFFITI_LORA_SCALE", "1.0"))

DEFAULT_STEPS = max(1, int(os.getenv("GRAFFITI_STEPS", "15")))
DEFAULT_GUIDANCE = float(os.getenv("GRAFFITI_GUIDANCE", "5.0"))
MAX_WIDTH = int(os.getenv("GRAFFITI_MAX_WIDTH", "768"))
MAX_HEIGHT = int(os.getenv("GRAFFITI_MAX_HEIGHT", "768"))

DEVICE = os.getenv("GRAFFITI_DEVICE", "").strip() or ("cuda" if torch.cuda.is_available() else "cpu")

STYLE_PRESETS = {
    "stencil": "stencil graffiti, crisp cut-out shapes, high contrast",
    "wildstyle": "wildstyle graffiti, complex interlocking letters, sharp arrows",
    "throw-up": "throw-up graffiti, bubble letters, quick spray outline",
    "piece": "graffiti piece, detailed colorful mural, clean outlines",
}

# [42] v2 обучена на фотографиях тегов и муралов, поэтому на полной силе
# охотно рисует стену, дверь и тротуар вокруг рисунка. Для AR нужен сам объект
# на однотонном фоне, поэтому negative prompt вынесен в env: можно усилить
# запрет на сцену, не переобучая LoRA.
DEFAULT_NEGATIVE_PROMPT = (
    "brick wall, concrete wall, wall texture, building, street, sidewalk, floor, "
    "ground, grass, sky, door, window, room, background scene, photo, photograph, "
    "shadow, drop shadow, gradient background, frame, border, people, person, "
    "signature, watermark, blurry, low quality, deformed, duplicate"
)
NEGATIVE_PROMPT = os.getenv("GRAFFITI_NEGATIVE_PROMPT", "").strip() or DEFAULT_NEGATIVE_PROMPT

app = FastAPI(title="Graffiti LoRA model", version="1.0.0")

# --- Состояние пайплайна -------------------------------------------------

_pipeline = None
_pipeline_error: Optional[str] = None
_loading = False
_state_lock = threading.Lock()
_generate_lock = threading.Lock()

_load_started_at: Optional[float] = None
_load_finished_at: Optional[float] = None


def _lora_available() -> bool:
    if LORA_REPO:
        return True
    # Пустой путь нельзя трактовать как Path("") == текущая папка: тогда
    # случайный .safetensors в /app выглядел бы как установленные веса.
    if not LORA_PATH:
        return False
    path = Path(LORA_PATH)
    if path.is_file():
        return path.stat().st_size > 0
    if path.is_dir():
        return any(p.suffix in {".safetensors", ".bin", ".pt"} and p.stat().st_size > 0 for p in path.rglob("*"))
    return False


def _lora_source_label() -> str:
    if LORA_REPO:
        return f"{LORA_REPO}/{LORA_WEIGHT}" if LORA_WEIGHT else LORA_REPO
    return LORA_PATH


def _model_name() -> str:
    return "graffiti-demo" if DEMO else MODEL_NAME


def _build_pipeline():
    # Импортируем тяжёлые библиотеки только когда действительно нужно грузить
    # модель: /health и demo-режим должны отвечать мгновенно.
    from diffusers import DPMSolverMultistepScheduler, LCMScheduler, StableDiffusionPipeline

    dtype = torch.float16 if DEVICE == "cuda" else torch.float32

    print(f"[graffiti] loading base model {BASE_MODEL} on {DEVICE} ({dtype})", flush=True)
    pipe = StableDiffusionPipeline.from_pretrained(
        BASE_MODEL,
        torch_dtype=dtype,
        safety_checker=None,
        requires_safety_checker=False,
    )

    if "lcm" in BASE_MODEL.lower() and SCHEDULER == "auto":
        pipe.scheduler = LCMScheduler.from_config(pipe.scheduler.config)
    elif SCHEDULER == "lcm":
        pipe.scheduler = LCMScheduler.from_config(pipe.scheduler.config)
    else:
        pipe.scheduler = DPMSolverMultistepScheduler.from_config(pipe.scheduler.config)

    if LORA_REPO:
        print(f"[graffiti] loading LoRA {LORA_REPO} ({LORA_WEIGHT})", flush=True)
        pipe.load_lora_weights(LORA_REPO, weight_name=LORA_WEIGHT)
    elif LORA_WEIGHT:
        # Локальный каталог тоже может содержать один файл с произвольным
        # именем — например, публичная LoRA graffiti_2024.safetensors.
        print(f"[graffiti] loading LoRA {LORA_PATH} ({LORA_WEIGHT})", flush=True)
        pipe.load_lora_weights(LORA_PATH, weight_name=LORA_WEIGHT)
    else:
        print(f"[graffiti] loading LoRA {LORA_PATH}", flush=True)
        pipe.load_lora_weights(LORA_PATH)

    if LORA_SCALE != 1.0:
        adapters = list(pipe.get_active_adapters())
        if adapters:
            pipe.set_adapters(adapters, adapter_weights=[LORA_SCALE] * len(adapters))
            print(f"[graffiti] LoRA scale {LORA_SCALE}", flush=True)

    pipe.to(DEVICE)
    pipe.enable_attention_slicing()
    if DEVICE == "cpu":
        pipe.enable_vae_slicing()
        try:
            torch.set_num_threads(max(1, int(os.getenv("GRAFFITI_CPU_THREADS", os.cpu_count() or 4))))
        except (TypeError, ValueError):
            pass

    pipe.set_progress_bar_config(disable=True)
    print("[graffiti] model loaded", flush=True)

    return pipe


def _load_worker():
    global _pipeline, _pipeline_error, _loading, _load_finished_at

    try:
        pipe = _build_pipeline()
        with _state_lock:
            _pipeline = pipe
            _pipeline_error = None
    except Exception as exc:  # noqa: BLE001 — хотим показать причину в /health
        traceback.print_exc()
        with _state_lock:
            _pipeline_error = f"{type(exc).__name__}: {exc}"
    finally:
        with _state_lock:
            _loading = False
            _load_finished_at = time.time()


def _start_loading():
    global _loading, _load_started_at

    with _state_lock:
        if _pipeline is not None or _loading:
            return
        _loading = True
        _load_started_at = time.time()

    threading.Thread(target=_load_worker, name="graffiti-model-loader", daemon=True).start()


def _require_token(token: Optional[str]):
    if API_TOKEN and token != API_TOKEN:
        raise HTTPException(status_code=401, detail="Invalid model token")


def _compose_prompt(user_prompt: str, style: str) -> str:
    style_text = STYLE_PRESETS.get(style, STYLE_PRESETS["piece"])
    parts = [
        TRIGGER,
        style_text,
        user_prompt.strip(),
        # [43] Раньше здесь было «spray paint on a plain white wall». Модель
        # послушно рисовала белую панель со стеной и тенью, а rembg иногда
        # сохранял эту панель целиком — в AR уезжал белый прямоугольник.
        # Для AR нужен изолированный рисунок, поэтому просим чистый фон без
        # стены. «die-cut sticker» убирает панель, но превращает арт в значок,
        # поэтому оставляем только isolated artwork.
        "isolated graffiti artwork on a plain white background",
        "front view",
        "high contrast",
    ]
    return ", ".join(part for part in parts if part)


def _clamp_size(value: int, maximum: int) -> int:
    # SD работает с размерами, кратными 8; 64 — безопасный шаг для latent space.
    value = max(256, min(maximum, int(value)))
    return max(256, (value // 64) * 64)


def _make_generator(seed: int):
    try:
        return torch.Generator(device=DEVICE).manual_seed(seed)
    except Exception:
        return torch.Generator().manual_seed(seed)


def _generate_image(prompt: str, style: str, seed: int, width: int, height: int, steps: int) -> bytes:
    global _pipeline

    with _state_lock:
        pipe = _pipeline

    if pipe is None:
        raise RuntimeError("Pipeline is not loaded")

    if not _generate_lock.acquire(blocking=False):
        raise HTTPException(
            status_code=429,
            detail="Модель занята другой генерацией.",
            headers={"Retry-After": "15"},
        )

    try:
        with torch.inference_mode():
            result = pipe(
                prompt=_compose_prompt(prompt, style),
                negative_prompt=NEGATIVE_PROMPT,
                num_inference_steps=steps,
                guidance_scale=DEFAULT_GUIDANCE,
                width=width,
                height=height,
                generator=_make_generator(seed),
            )

        image = result.images[0]
        buffer = io.BytesIO()
        image.save(buffer, format="PNG")
        return buffer.getvalue()
    finally:
        _generate_lock.release()


# --- Demo-заглушка -------------------------------------------------------

def _load_font(size: int):
    try:
        return ImageFont.load_default(size=size)
    except TypeError:
        return ImageFont.load_default()


def _wrap_text(draw: ImageDraw.ImageDraw, text: str, font, max_width: int) -> list[str]:
    words = text.split()
    lines: list[str] = []
    current = ""

    for word in words:
        candidate = (current + " " + word).strip()
        if draw.textlength(candidate, font=font) <= max_width:
            current = candidate
        else:
            if current:
                lines.append(current)
            current = word

    if current:
        lines.append(current)

    return lines[:5] or ["graffiti"]


def _render_demo(prompt: str, style: str, seed: int, width: int, height: int) -> bytes:
    rnd = random.Random(seed)
    image = Image.new("RGB", (width, height), "white")
    draw = ImageDraw.Draw(image)

    colors = ["#ff3b6b", "#ffb800", "#00d4ff", "#43e6b1", "#9b5cff", "#ff6b00", "#ff2d95"]
    margin = max(12, width // 20)

    # Цветные пятна и мазки — простая, но узнаваемая «граффити-подложка».
    # Рисуем по всей площади: после rembg белое вырежется, а цветное останется
    # и будет видно в AR как силуэт работы, а не как одинокая точка.
    for _ in range(30):
        x = rnd.randint(margin, width - margin)
        y = rnd.randint(margin, height - margin)
        rx = rnd.randint(width // 25, width // 8)
        ry = rnd.randint(height // 25, height // 8)
        color = rnd.choice(colors)
        draw.ellipse([x - rx, y - ry, x + rx, y + ry], fill=color)

    for _ in range(12):
        x0 = rnd.randint(margin, width - margin)
        y0 = rnd.randint(margin, height - margin)
        x1 = x0 + rnd.randint(-width // 3, width // 3)
        y1 = y0 + rnd.randint(-height // 4, height // 4)
        draw.line([x0, y0, x1, y1], fill=rnd.choice(colors), width=rnd.randint(4, 14))

    title_font = _load_font(max(30, width // 9))
    body_font = _load_font(max(16, width // 26))
    small_font = _load_font(max(11, width // 45))

    # Стандартный шрифт Pillow не содержит кириллицы, а тянуть DejaVu в образ
    # ради заглушки не хочется. Для нелатинских промптов показываем подпись.
    caption = prompt or "graffiti"

    try:
        caption.encode("latin-1")
    except UnicodeEncodeError:
        caption = "graffiti demo"

    title = style.upper().replace("-", " ")
    title_width = draw.textlength(title, font=title_font)
    title_y = height * 0.24

    # Белая обводка отделяет текст от цветных пятен; rembg вырежет и её,
    # поэтому итоговая картинка остаётся прозрачной.
    draw.text(
        ((width - title_width) / 2, title_y),
        title,
        font=title_font,
        fill="#111111",
        stroke_width=max(2, width // 180),
        stroke_fill="white",
    )

    lines = _wrap_text(draw, caption, body_font, width - margin * 2)
    body = "\n".join(lines)
    bbox = draw.multiline_textbbox((0, 0), body, font=body_font, spacing=6, align="center")
    body_width = bbox[2] - bbox[0]
    body_y = title_y + max(60, width // 8)

    draw.multiline_text(
        ((width - body_width) / 2, body_y),
        body,
        font=body_font,
        fill="#222222",
        spacing=6,
        align="center",
        stroke_width=max(1, width // 300),
        stroke_fill="white",
    )

    label = "DEMO · LoRA weights not installed"
    label_width = draw.textlength(label, font=small_font)
    draw.text(
        ((width - label_width) / 2, height - margin - 18),
        label,
        font=small_font,
        fill="#555555",
    )

    buffer = io.BytesIO()
    image.save(buffer, format="PNG")
    return buffer.getvalue()


# --- API -----------------------------------------------------------------

class GenerateRequest(BaseModel):
    prompt: str = Field(min_length=1, max_length=1000)
    style: str = "piece"
    seed: Optional[int] = None
    width: int = 512
    height: int = 512
    steps: Optional[int] = None


@app.get("/health")
def health():
    with _state_lock:
        loaded = _pipeline is not None
        loading = _loading
        error = _pipeline_error
        started = _load_started_at
        finished = _load_finished_at

    lora_available = _lora_available()
    ready = DEMO or (lora_available and error is None)

    if DEMO:
        detail = "Демо-режим: отдаётся заглушка без нейросети."
    elif error:
        detail = f"Ошибка загрузки модели: {error}"
    elif loaded:
        detail = "Модель загружена."
    elif loading:
        detail = "Модель загружается в фоне."
    elif lora_available:
        detail = "Модель загрузится при первом запросе."
    else:
        detail = (
            "Веса LoRA не найдены. Обучите модель (docker/graffiti-model/train_lora.py) "
            "или укажите GRAFFITI_LORA_PATH / GRAFFITI_LORA_REPO."
        )

    payload = {
        "status": "ok",
        "ready": ready,
        "demo": DEMO,
        "model": _model_name(),
        "base_model": BASE_MODEL,
        "device": DEVICE,
        "lora_available": lora_available,
        "lora_source": _lora_source_label(),
        "lora_scale": LORA_SCALE,
        "scheduler": SCHEDULER,
        "steps": DEFAULT_STEPS,
        "guidance": DEFAULT_GUIDANCE,
        "trigger": TRIGGER,
        "loaded": loaded,
        "loading": loading,
        "load_seconds": round(finished - started, 1) if started and finished else None,
        "detail": detail,
    }

    return payload


@app.post("/warmup")
def warmup(x_model_token: Optional[str] = Header(default=None)):
    _require_token(x_model_token)

    if DEMO:
        return health()

    if not _lora_available():
        raise HTTPException(status_code=422, detail="Веса LoRA не найдены.")

    _start_loading()

    return {"status": "loading", "message": "Загрузка запущена, опрашивайте /health."}


@app.post("/generate")
async def generate(request: GenerateRequest, x_model_token: Optional[str] = Header(default=None)):
    _require_token(x_model_token)

    if not DEMO and not _lora_available():
        raise HTTPException(
            status_code=422,
            detail=(
                "Веса LoRA не найдены. Обучите модель или смонтируйте веса в "
                "/models/graffiti-lora."
            ),
        )

    with _state_lock:
        loaded = _pipeline is not None
        error = _pipeline_error

    if not DEMO and error:
        raise HTTPException(status_code=500, detail=f"Модель не загрузилась: {error}")

    if not DEMO and not loaded:
        _start_loading()
        raise HTTPException(
            status_code=503,
            detail="Модель загружается. Повторите запрос через 20 секунд.",
            headers={"Retry-After": "20"},
        )

    seed = request.seed if request.seed is not None else random.randint(1, 999_999_999)
    width = _clamp_size(request.width, MAX_WIDTH)
    height = _clamp_size(request.height, MAX_HEIGHT)
    steps = max(1, min(50, request.steps or DEFAULT_STEPS))
    started = time.time()

    try:
        if DEMO:
            png = await run_in_threadpool(_render_demo, request.prompt, request.style, seed, width, height)
        else:
            png = await run_in_threadpool(
                _generate_image,
                request.prompt,
                request.style,
                seed,
                width,
                height,
                steps,
            )
    except HTTPException:
        raise
    except torch.cuda.OutOfMemoryError as exc:  # type: ignore[attr-defined]
        traceback.print_exc()
        raise HTTPException(status_code=500, detail=f"CUDA OOM: {exc}") from exc
    except Exception as exc:  # noqa: BLE001
        traceback.print_exc()
        raise HTTPException(status_code=500, detail=f"Generation error: {exc}") from exc

    elapsed = round(time.time() - started, 2)

    return Response(
        content=png,
        media_type="image/png",
        headers={
            "X-Model": _model_name(),
            "X-Seed": str(seed),
            "X-Demo": "1" if DEMO else "0",
            "X-Generation-Seconds": str(elapsed),
            "Cache-Control": "no-store",
        },
    )

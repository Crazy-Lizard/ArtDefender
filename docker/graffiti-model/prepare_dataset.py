#!/usr/bin/env python3
"""
Собирает небольшой датасет граффити для LoRA-обучения.

Источники:
  * TensorVizion/Graffiti_Urban — 20 готовых изображений с описаниями
    (лицензия creativeml-openrail-m);
  * bghira/free-to-use-graffiti — фотографии тегов с Reddit, лицензия
    Unlicense. Из них выбираются самые яркие/контрастные кадры;
  * makeabilitylab/urbanartwork — размеченные панорамы Google Street View
    (CC-BY-4.0). Из них вырезаются крупные муралы и теги; лицензия требует
    указания источника, это фиксируется в sources.json.

Скрипт скачивает исходники в кэш Hugging Face, приводит изображения
к квадрату нужного размера и пишет metadata.jsonl. Сами изображения
в git не попадают: см. .gitignore.

Запуск:
  python prepare_dataset.py --output dataset --tensorvizion 20 --bghira 450 \
      --candidates 694 --urbanartwork 100
"""

import argparse
import json
import random
import shutil
import sys
import tempfile
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import datetime, timezone
from pathlib import Path

import numpy as np
from huggingface_hub import HfApi, hf_hub_download, snapshot_download
from PIL import Image, ImageOps

IMAGE_EXTENSIONS = {".jpg", ".jpeg", ".png", ".webp"}

COLOR_NAMES = {
    "red": (220, 40, 40),
    "orange": (240, 130, 30),
    "yellow": (235, 210, 40),
    "green": (50, 180, 80),
    "cyan": (40, 190, 210),
    "blue": (50, 90, 220),
    "purple": (130, 60, 200),
    "pink": (230, 70, 160),
    "white": (245, 245, 245),
    "black": (20, 20, 20),
}


def parse_args():
    parser = argparse.ArgumentParser(description="Prepare graffiti LoRA dataset")
    parser.add_argument("--output", type=Path, default=Path("dataset"))
    parser.add_argument("--tensorvizion", type=int, default=20, help="сколько брать из TensorVizion")
    parser.add_argument("--bghira", type=int, default=60, help="сколько брать из free-to-use-graffiti")
    parser.add_argument("--urbanartwork", type=int, default=0, help="сколько крупных кропов брать из urbanartwork (CC-BY-4.0)")
    parser.add_argument("--size", type=int, default=512, help="сторона итогового квадрата")
    parser.add_argument("--seed", type=int, default=42)
    parser.add_argument("--candidates", type=int, default=180, help="сколько кандидатов скачать из bghira")
    parser.add_argument("--workers", type=int, default=8)
    parser.add_argument("--clean", action="store_true", help="удалить старые tv_*/bgh_*/ua_* файлы")
    return parser.parse_args()


def color_name(rgb: tuple[int, int, int]) -> str:
    r, g, b = rgb
    best = min(COLOR_NAMES, key=lambda name: (COLOR_NAMES[name][0] - r) ** 2 + (COLOR_NAMES[name][1] - g) ** 2 + (COLOR_NAMES[name][2] - b) ** 2)
    return best


def dominant_colors(image: Image.Image, limit: int = 3) -> list[str]:
    small = image.convert("RGB").resize((64, 64))
    quantized = small.quantize(colors=8, method=Image.Quantize.MEDIANCUT)
    palette = quantized.getpalette() or []
    counts = quantized.getcolors() or []
    colors = sorted(counts, reverse=True)
    result: list[str] = []

    for _, index in colors:
        offset = index * 3
        if offset + 2 >= len(palette):
            continue
        name = color_name(tuple(palette[offset:offset + 3]))
        if name not in result:
            result.append(name)
        if len(result) >= limit:
            break

    return result or ["colorful"]


def image_stats(image: Image.Image) -> tuple[float, float, float]:
    """Возвращает (яркость, цветность, контраст) — простые эвристики для отбора."""
    small = image.convert("RGB").resize((96, 96))
    arr = np.asarray(small, dtype=np.float32)
    brightness = float(arr.mean() / 255.0)

    rg = arr[..., 0] - arr[..., 1]
    yb = 0.5 * (arr[..., 0] + arr[..., 1]) - arr[..., 2]
    colorfulness = float(
        np.sqrt(rg.std() ** 2 + yb.std() ** 2) + 0.3 * np.sqrt(rg.mean() ** 2 + yb.mean() ** 2)
    )

    gray = np.asarray(small.convert("L"), dtype=np.float32)
    contrast = float(np.abs(np.diff(gray, axis=0)).mean() + np.abs(np.diff(gray, axis=1)).mean())

    return brightness, colorfulness, contrast


def load_rgb(path: Path) -> Image.Image:
    with Image.open(path) as image:
        image = ImageOps.exif_transpose(image).convert("RGB")
    return image


def save_square(image: Image.Image, output: Path, size: int) -> None:
    image = ImageOps.fit(image, (size, size), method=Image.Resampling.LANCZOS, centering=(0.5, 0.5))
    image.save(output, format="JPEG", quality=92, optimize=True)


def download_many(repo_id: str, files: list[str], workers: int) -> dict[str, Path]:
    result: dict[str, Path] = {}

    def fetch(name: str):
        return name, Path(hf_hub_download(repo_id=repo_id, filename=name, repo_type="dataset"))

    with ThreadPoolExecutor(max_workers=workers) as pool:
        futures = {pool.submit(fetch, name): name for name in files}
        for future in as_completed(futures):
            name = futures[future]
            try:
                _, path = future.result()
                result[name] = path
            except Exception as exc:  # noqa: BLE001 — один битый файл не должен ронять сборку
                print(f"[dataset] skip {name}: {exc}", file=sys.stderr, flush=True)

    return result


def prepare_tensorvizion(output: Path, limit: int, size: int) -> list[dict]:
    repo_id = "TensorVizion/Graffiti_Urban"
    if limit <= 0:
        return []

    print(f"[dataset] {repo_id}: скачиваем {limit} изображений с описаниями", flush=True)
    with tempfile.TemporaryDirectory(prefix="tv-graffiti-") as temporary:
        local_dir = Path(temporary)
        snapshot_download(
            repo_id=repo_id,
            repo_type="dataset",
            allow_patterns=["*.jpg", "*.jpeg", "*.png", "*.txt"],
            local_dir=local_dir,
        )

        images = sorted(p for p in local_dir.iterdir() if p.suffix.lower() in IMAGE_EXTENSIONS)
        rows: list[dict] = []

        # [38] Часть картинок TensorVizion — фото людей на фоне муралов.
        # Для стилевой LoRA они лишние: модель начнёт добавлять людей в генерацию.
        # Поэтому кадры с явными person-тегами в описании пропускаем.
        person_tags = ("1girl", "1boy", "male focus", "female", "person", "people")

        for index, image_path in enumerate(images, start=1):
            if len(rows) >= limit:
                break

            caption_path = image_path.with_suffix(".txt")
            if not caption_path.exists():
                continue

            caption = " ".join(caption_path.read_text(encoding="utf-8").split())
            if not caption:
                continue

            lowered = caption.lower()
            if any(tag in lowered for tag in person_tags):
                continue

            image = load_rgb(image_path)
            name = f"tv_{index:04d}.jpg"
            save_square(image, output / name, size)
            colors = dominant_colors(image, limit=2)
            rows.append(
                {
                    "file_name": name,
                    "text": f"graffiti_style, {caption}, {' and '.join(colors)} color palette",
                    "source": repo_id,
                    "license": "creativeml-openrail-m",
                }
            )

    print(f"[dataset] {repo_id}: добавлено {len(rows)}", flush=True)
    return rows


def prepare_bghira(output: Path, limit: int, size: int, candidates: int, workers: int, seed: int) -> list[dict]:
    repo_id = "bghira/free-to-use-graffiti"
    if limit <= 0:
        return []

    api = HfApi()
    tree = api.list_repo_tree(repo_id, repo_type="dataset", recursive=True)
    files = []
    for item in tree:
        path = getattr(item, "path", "")
        file_size = getattr(item, "size", None)
        if Path(path).suffix.lower() not in IMAGE_EXTENSIONS:
            continue
        if file_size is None or file_size < 120_000 or file_size > 6_000_000:
            continue
        files.append(path)

    if not files:
        print(f"[dataset] {repo_id}: файлы не найдены", file=sys.stderr, flush=True)
        return []

    random.Random(seed).shuffle(files)
    candidates = files[: max(candidates, limit)]
    print(f"[dataset] {repo_id}: скачиваем {len(candidates)} кандидатов", flush=True)
    downloaded = download_many(repo_id, candidates, workers)

    scored: list[tuple[float, str]] = []
    total = len(downloaded)
    for processed, (name, path) in enumerate(downloaded.items(), start=1):
        if processed % 100 == 0:
            print(f"[dataset] {repo_id}: обработано {processed}/{total}", flush=True)
        try:
            image = load_rgb(path)
        except Exception as exc:  # noqa: BLE001
            print(f"[dataset] skip {name}: {exc}", file=sys.stderr, flush=True)
            continue

        if min(image.size) < size:
            continue

        brightness, colorfulness, contrast = image_stats(image)
        # [41] Исходники bghira — фото по 12 Мп. Держать их все в памяти нельзя:
        # 661 кадр × ~36 МБ в RGB — это больше 20 ГБ и гарантированный OOM.
        # Поэтому сохраняем только скор и путь, а изображение освобождаем.
        del image

        # Отсекаем тёмные/серые кадры, но не требуем «идеальной» яркости:
        # у уличных фото часто тёмный фон и яркое граффити.
        if brightness < 0.10 or brightness > 0.92 or colorfulness < 12:
            continue

        score = colorfulness * 1.0 + contrast * 2.0
        scored.append((score, name))

    scored.sort(key=lambda item: item[0], reverse=True)
    selected = scored[:limit]
    rows: list[dict] = []

    for index, (_, source_name) in enumerate(selected, start=1):
        try:
            image = load_rgb(downloaded[source_name])
        except Exception as exc:  # noqa: BLE001
            print(f"[dataset] skip {source_name}: {exc}", file=sys.stderr, flush=True)
            continue
        name = f"bgh_{index:04d}.jpg"
        colors = dominant_colors(image, limit=3)
        save_square(image, output / name, size)
        del image
        rows.append(
            {
                "file_name": name,
                "text": (
                    "graffiti_style, spray-painted graffiti tag on a wall, "
                    f"bold lettering, {' and '.join(colors)} color palette"
                ),
                "source": f"{repo_id}/{source_name}",
                "license": "unlicense",
            }
        )

    print(
        f"[dataset] {repo_id}: скачано {len(downloaded)}, прошло фильтр {len(scored)}, добавлено {len(rows)}",
        flush=True,
    )
    return rows


def prepare_urbanartwork(output: Path, limit: int, size: int, workers: int) -> list[dict]:
    repo_id = "makeabilitylab/urbanartwork"
    if limit <= 0:
        return []

    print(f"[dataset] {repo_id}: выбираем крупные граффити и муралы", flush=True)

    candidates: list[tuple[float, str, str, int, tuple[float, float, float, float]]] = []
    for split in ("test", "validation"):
        meta_path = Path(
            hf_hub_download(repo_id=repo_id, filename=f"{split}/metadata.jsonl", repo_type="dataset")
        )
        for line in meta_path.read_text(encoding="utf-8").splitlines():
            if not line.strip():
                continue
            row = json.loads(line)
            objects = row.get("objects") or {}
            categories = objects.get("category") or []
            bboxes = objects.get("bbox") or []
            for category, bbox in zip(categories, bboxes):
                # 1 = graffiti (теги), 3 = mural (крупные росписи)
                if category not in (1, 3):
                    continue
                x, y, w, h = bbox
                if w < 256 or h < 220:
                    continue
                if w * h < (150_000 if category == 3 else 120_000):
                    continue
                candidates.append((w * h, split, row["file_name"], category, (x, y, w, h)))

    candidates.sort(key=lambda item: item[0], reverse=True)

    # [40] Панорамы Street View дают перекошенную перспективу по краям, поэтому
    # берём не больше двух объектов с одной панорамы и отдаём приоритет крупным
    # муралам. Теги в GSV часто мелкие и тёмные — ограничиваем их долю.
    max_tags = max(10, limit // 3)
    per_file: dict[tuple[str, str], int] = {}
    selected = []
    tags = 0

    for item in candidates:
        _, split, file_name, category, _ = item
        key = (split, file_name)
        if per_file.get(key, 0) >= 2:
            continue
        if category == 1:
            if tags >= max_tags:
                continue
            tags += 1
        selected.append(item)
        per_file[key] = per_file.get(key, 0) + 1
        if len(selected) >= limit * 3:
            break

    if not selected:
        print(f"[dataset] {repo_id}: подходящих кропов не найдено", file=sys.stderr, flush=True)
        return []

    files = sorted({f"{split}/{file_name}" for _, split, file_name, _, _ in selected})
    print(f"[dataset] {repo_id}: скачиваем {len(files)} панорам", flush=True)
    downloaded = download_many(repo_id, files, workers)

    rows: list[dict] = []
    skipped = 0
    for _, split, file_name, category, (x, y, w, h) in selected:
        if len(rows) >= limit:
            break
        path = downloaded.get(f"{split}/{file_name}")
        if path is None:
            skipped += 1
            continue
        try:
            image = load_rgb(path)
        except Exception as exc:  # noqa: BLE001
            print(f"[dataset] skip {file_name}: {exc}", file=sys.stderr, flush=True)
            skipped += 1
            continue

        pad = 0.06
        x0 = max(0, int(x - w * pad))
        y0 = max(0, int(y - h * pad))
        x1 = min(image.width, int(x + w * (1 + pad)))
        y1 = min(image.height, int(y + h * (1 + pad)))
        crop = image.crop((x0, y0, x1, y1))
        if min(crop.size) < 192:
            skipped += 1
            continue

        brightness, colorfulness, _ = image_stats(crop)
        if brightness < 0.08 or brightness > 0.95 or colorfulness < 8:
            skipped += 1
            continue

        index = len(rows) + 1
        name = f"ua_{index:04d}.jpg"
        save_square(crop, output / name, size)
        colors = dominant_colors(crop, limit=3)
        if category == 1:
            text = "graffiti_style, spray-painted graffiti tag on a wall, bold lettering"
        else:
            text = "graffiti_style, painted street mural, figurative urban artwork"
        rows.append(
            {
                "file_name": name,
                "text": f"{text}, {' and '.join(colors)} color palette",
                "source": f"{repo_id}/{split}/{file_name}",
                "license": "cc-by-4.0",
            }
        )

    print(
        f"[dataset] {repo_id}: панорам {len(downloaded)}, добавлено {len(rows)}, пропущено {skipped}",
        flush=True,
    )
    return rows


def main():
    args = parse_args()
    output: Path = args.output
    output.mkdir(parents=True, exist_ok=True)

    if args.clean:
        for pattern in ("tv_*.jpg", "bgh_*.jpg", "ua_*.jpg", "metadata.jsonl", "sources.json"):
            for path in output.glob(pattern):
                path.unlink()

    rows: list[dict] = []
    errors: list[str] = []

    for name, function in (
        ("TensorVizion/Graffiti_Urban", lambda: prepare_tensorvizion(output, args.tensorvizion, args.size)),
        ("bghira/free-to-use-graffiti", lambda: prepare_bghira(output, args.bghira, args.size, args.candidates, args.workers, args.seed)),
        ("makeabilitylab/urbanartwork", lambda: prepare_urbanartwork(output, args.urbanartwork, args.size, args.workers)),
    ):
        try:
            rows.extend(function())
        except Exception as exc:  # noqa: BLE001 — второй источник всё равно попробуем
            print(f"[dataset] {name} failed: {exc}", file=sys.stderr, flush=True)
            errors.append(f"{name}: {exc}")

    if len(rows) < 4:
        raise SystemExit(f"Собрано слишком мало изображений: {len(rows)}. Проверьте сеть и логи выше.")

    with (output / "metadata.jsonl").open("w", encoding="utf-8") as handle:
        for row in rows:
            handle.write(json.dumps(row, ensure_ascii=False) + "\n")

    sources = {}
    for row in rows:
        sources.setdefault(row["source"], {"license": row["license"], "count": 0})
        sources[row["source"]]["count"] += 1

    (output / "sources.json").write_text(
        json.dumps(
            {
                "created_at": datetime.now(timezone.utc).isoformat(),
                "trigger": "graffiti_style",
                "size": args.size,
                "total": len(rows),
                "sources": sources,
                "errors": errors,
                "attribution": (
                    {
                        "makeabilitylab/urbanartwork": (
                            "ArtScape Urban Art Detection Dataset, CC-BY-4.0, makeabilitylab"
                        )
                    }
                    if any(row["license"] == "cc-by-4.0" for row in rows)
                    else {}
                ),
            },
            ensure_ascii=False,
            indent=2,
        ),
        encoding="utf-8",
    )

    print(f"[dataset] готово: {len(rows)} изображений в {output}", flush=True)


if __name__ == "__main__":
    main()

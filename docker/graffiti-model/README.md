# Дообученная модель граффити (SD 1.5 + LoRA)

Отдельный Python-сервис, который генерирует граффити локально и отдаёт PNG.
Laravel вызывает его так же, как API-модель Pollinations, а дальше существующий
`CutAiArtBackground` вырезает фон через `rembg`.

```
Laravel job ──> graffiti-model /generate ──> PNG на белом фоне
      │                                           │
      └────────────> rembg /remove <──────────────┘
                          │
                    PNG с прозрачностью
```

## Быстрый старт

1. Соберите датасет и обучите LoRA (см. ниже) или положите готовые веса в
   `docker/graffiti-model/models/graffiti-lora-v2/`.
   Ожидается файл `pytorch_lora_weights.safetensors` (имя по умолчанию у
   `StableDiffusionPipeline.save_lora_weights`). Старые веса
   `models/graffiti-lora/` можно держать как запасные.
2. Включите сервис в `.env`:

```env
GRAFFITI_MODEL_ENABLED=true
GRAFFITI_MODEL_URL=http://graffiti-model:8000
GRAFFITI_MODEL_QUEUE=graffiti
GRAFFITI_MODEL_DEMO=0
```

3. Поднимите сервис и отдельный воркер очереди:

```bash
docker compose up -d --build graffiti-model queue-worker-graffiti
```

4. Один раз прогрейте модель (первая загрузка базовых весов ~4,3 ГБ в кэш и в RAM):

```bash
curl -X POST http://localhost:9600/warmup
curl http://localhost:9600/health
```

Пока `loaded` не станет `true`, `/generate` отвечает `503` с `Retry-After`,
а Laravel job сам повторяет запрос. Это нормальный сценарий первого запуска.

## Demo-режим без весов

Если нужно проверить всю цепочку Laravel → очередь → rembg → AR без обучения:

```env
GRAFFITI_MODEL_DEMO=1
```

Сервис будет рисовать детерминированную заглушку с текстом промпта и меткой
`DEMO`. В интерфейсе она подписана как «демо-заглушка», а не как настоящая
модель. **В production demo-режим нужно выключить.**

## Датасет

Для обучения в репозитории есть `prepare_dataset.py`. Скрипт собирает датасет
из трёх публичных источников:

| Источник | Лицензия | Сколько | Что это |
|---|---|---|---|
| `TensorVizion/Graffiti_Urban` | `creativeml-openrail-m` | ~19 | чистые муралы и абстрактные граффити без людей |
| `bghira/free-to-use-graffiti` | `Unlicense` | до 450 | реальные фото тегов, отобранные по яркости и цветности |
| `makeabilitylab/urbanartwork` | `CC-BY-4.0` | до 100 | крупные муралы из размеченных панорам Street View |

Итого — 561 изображение (11 + 450 + 100). `urbanartwork` требует указания источника:
скрипт пишет предупреждение об атрибуции в `sources.json`.

Проверенный запуск (текущий датасет):

```bash
python docker/graffiti-model/prepare_dataset.py \
  --output docker/graffiti-model/dataset \
  --tensorvizion 20 --bghira 450 --candidates 694 \
  --urbanartwork 100 --size 512 --clean --workers 8
```

Либо в контейнере, если не хочется ставить зависимости на хост:

```bash
docker compose run --rm -T \
  -v "$PWD/docker/graffiti-model/dataset:/app/dataset" \
  graffiti-model \
  python prepare_dataset.py --output /app/dataset \
    --tensorvizion 20 --bghira 450 --candidates 694 \
    --urbanartwork 100 --size 512 --clean --workers 8
```

Можно использовать и свой датасет — формат прежний:

```
dataset/
  0001.jpg
  0001.txt        # "яркий wildstyle на белой стене, синие и оранжевые буквы"
  0002.jpg
  0002.txt
  ...
```

Либо один `metadata.jsonl`:

```jsonl
{"file_name": "0001.jpg", "text": "яркий wildstyle на белой стене"}
{"file_name": "0002.jpg", "text": "трафаретное граффити с портретом"}
```

Требования:

- минимум 4 изображения (для нормального результата — сотни);
- изображения желательно 512×512 или больше;
- в описаниях — что нарисовано, без оценки качества;
- LoRA учится на стиль, поэтому не нужно описывать «фото стены» — лучше
  описывать сам рисунок.

## Обучение LoRA

Скрипт `train_lora.py` кэширует латенты VAE и текстовые эмбеддинги CLIP
(сноска [35]). На CPU это обязательно: без кэша VAE и CLIP пересчитываются
на каждом шаге, и обучение замедляется в разы.

Проверочный прогон на CPU (несколько минут):

```bash
docker compose run --rm -T \
  -v "$PWD/docker/graffiti-model/dataset:/app/dataset" \
  -v "$PWD/docker/graffiti-model/models:/app/models" \
  graffiti-model \
  python train_lora.py --dataset /app/dataset --output /app/models/graffiti-lora-v2 \
    --resolution 384 --train-steps 50 --gradient-accumulation 1 \
    --save-every 25 --max-train-seconds 900 --threads 10
```

Рабочий прогон на CPU (большой датасет, rank 16):

```bash
docker compose run --rm -T \
  -v "$PWD/docker/graffiti-model/dataset:/app/dataset" \
  -v "$PWD/docker/graffiti-model/models:/app/models" \
  graffiti-model \
  python train_lora.py --dataset /app/dataset --output /app/models/graffiti-lora-v2 \
    --resolution 512 --rank 16 --train-steps 1200 --gradient-accumulation 1 \
    --learning-rate 8e-5 --lr-warmup 50 --save-every 100 --keep-checkpoints \
    --log-every 20 --max-train-seconds 16200 --threads 10
```

Ориентиры на этой машине (10 потоков CPU, 8 ядер / 12 логических):

- сборка кэша для ~560 изображений — около 35–40 минут;
- шаг обучения 512×512 — около 12–13 секунд;
- 1200 шагов — около 4–4,5 часов, поэтому стоит `--max-train-seconds`;
- по истечении бюджета скрипт сохраняет текущие веса и завершается;
- `--save-every 100` оставляет промежуточные веса каждые ~20 минут, а
  `--keep-checkpoints` складывает их копии в `models/graffiti-lora-v2/checkpoints/`.
  Если контейнер прервётся (например, перезагрузка хоста), последний чекпоинт
  уже пригоден для генерации, а лучший можно выбрать вручную.

На GPU обучение в разы быстрее; для него имеет смысл поднять
`--gradient-accumulation 4`, `--mixed-precision fp16` и `--train-steps 2000+`.

После обучения в `models/graffiti-lora-v2/` появятся:

- `pytorch_lora_weights.safetensors` — веса LoRA;
- `training_args.json` — база, trigger, rank, число шагов и время;
- `checkpoints/step-XXXX.safetensors` — промежуточные веса (если включён
  `--keep-checkpoints`).

Предыдущий прогон (81 изображение, rank 8): 592 шага за 120 минут, финальный
loss ≈ 0.27, веса 6,4 МБ. Он показал, что LCM на 4 шагах с LoRA полной силы
даёт размытие, поэтому сервис по умолчанию использует `GRAFFITI_SCHEDULER=dpm`,
15 шагов и CFG 5.0. Сквозной тест v1 через Laravel прошёл:
`generation_backend=fine_tuned` → очередь `graffiti` → PNG → rembg →
`status=ready`, `model=graffiti-lora`, альфа-канал у итогового PNG есть.

Текущий прогон (v2): 561 изображение (теги + муралы), rank 16, 1200 шагов,
221,8 минуты чистого обучения, финальный loss ≈ 0.2, веса 12,2 МБ. На инференсе
он даёт заметно более насыщенные цвета и плотные заливки, чем v1, но всё ещё
охотно добавляет стену и тень вокруг рисунка — их обычно убирает `rembg` при
вырезке для AR, хотя на отдельных seed'ах тень может остаться. Рабочие
настройки: `GRAFFITI_LORA_SCALE=0.8`, `dpm`, 15 шагов, CFG 5.0;
сила 1.0 возвращает чёрно-белые «теги» и лишний фон.

Затем включите реальную модель (demo-режим выключен):

```env
GRAFFITI_MODEL_DEMO=0
GRAFFITI_LORA_PATH=/models/graffiti-lora-v2
GRAFFITI_MODEL_NAME=graffiti-lora-v2
GRAFFITI_LORA_SCALE=0.8
GRAFFITI_TRIGGER=graffiti_style
```

```bash
docker compose up -d graffiti-model queue-worker-graffiti
curl -X POST http://localhost:9600/warmup
curl http://localhost:9600/health
```

Первый `/generate` после загрузки может идти 1–5 минут на CPU. Пока модель
грузится, сервис отвечает `503` с `Retry-After`, а Laravel job повторяет запрос.

### Важно про качество

Это стилевая LoRA на 561 изображении, а не production-модель. v2 добавляет
насыщенные заливки и узнаваемый граффити-стиль, но не гарантирует идеальные
буквы, точный текст и композицию: SD 1.5 плохо рисует длинные надписи, а
обучение шло на фотографиях тегов и муралов. Для серьёзного результата нужен
датасет 1000+ лицензированных изображений, GPU и несколько тысяч шагов.
Текущий CPU-прогон нужен, чтобы проверить весь пайплайн и получить реальные
(не demo) изображения.

Практические наблюдения по v2:

- `GRAFFITI_LORA_SCALE=0.8` — баланс: цвета и стиль есть, стена вокруг рисунка
  убирается `rembg`;
- сила 1.0 усиливает стиль, но возвращает чёрно-белые теги и больше фона;
- 15 шагов DPMSolver достаточно; 20 шагов дают минимальный прирост за +25%
  времени;
- короткие промпты проще: «colorful bubble letters, pink and cyan» работает
  лучше, чем просьба написать длинное слово по буквам;
- промежуточный `checkpoints/step-0800.safetensors` проверялся отдельно:
  по качеству он сопоставим с финальным, поэтому в production оставлен
  step-1200. Чекпоинты лежат в `models/graffiti-lora-v2/checkpoints/`, их
  можно подставить вручную, скопировав файл как
  `pytorch_lora_weights.safetensors` в отдельную папку.

### Готовая публичная LoRA (опционально)

Можно не обучать свою, а смонтировать чужую SD 1.5 LoRA. Например,
`brushpenbob/graffiti-2024` (38 МБ, trigger `graffiti_sticker`) — но у неё
ограничительная лицензия, проверьте её перед использованием. Сервис также
умеет загружать LoRA напрямую с Hugging Face:

```env
GRAFFITI_LORA_REPO=brushpenbob/graffiti-2024
GRAFFITI_LORA_WEIGHT=graffiti_2024.safetensors
GRAFFITI_TRIGGER=graffiti_sticker
GRAFFITI_LORA_PATH=
```

Если задан `GRAFFITI_LORA_REPO`, локальный путь игнорируется. Ту же LoRA
можно положить локально одним файлом и указать его имя:

```env
GRAFFITI_LORA_PATH=/models/public-graffiti-2024
GRAFFITI_LORA_WEIGHT=graffiti_2024.safetensors
GRAFFITI_TRIGGER=graffiti_sticker
GRAFFITI_LORA_REPO=
```

## API сервиса

`GET /health` — состояние без загрузки весов:

```json
{
  "ready": true,
  "demo": false,
  "model": "graffiti-lora-v2",
  "base_model": "Lykon/dreamshaper-8-lcm",
  "device": "cpu",
  "lora_available": true,
  "loaded": false,
  "loading": false,
  "detail": "Модель загрузится при первом запросе."
}
```

`POST /warmup` — запустить фоновую загрузку. Требует `X-Model-Token`, если
задан `GRAFFITI_MODEL_TOKEN`.

`POST /generate`:

```json
{
  "prompt": "космонавт с баллончиком",
  "style": "wildstyle",
  "seed": 123456,
  "width": 512,
  "height": 512
}
```

Ответ — `image/png` с заголовками `X-Model`, `X-Seed`, `X-Demo`,
`X-Generation-Seconds`. Ошибки: `422` (нет весов), `503` (модель грузится,
есть `Retry-After`), `429` (занята), `500` (ошибка генерации).

## Переменные окружения

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `GRAFFITI_MODEL_DEMO` | `0` | Заглушка без нейросети |
| `GRAFFITI_BASE_MODEL` | `Lykon/dreamshaper-8-lcm` | Базовая SD 1.5 LCM |
| `GRAFFITI_LORA_PATH` | `/models/graffiti-lora-v2` | Локальные веса LoRA |
| `GRAFFITI_LORA_REPO` | — | HF-репозиторий LoRA (альтернатива пути) |
| `GRAFFITI_LORA_WEIGHT` | — | Имя файла внутри HF-репозитория |
| `GRAFFITI_TRIGGER` | `graffiti_style` | Trigger word обучения |
| `GRAFFITI_SCHEDULER` | `dpm` | `dpm` (15 шагов) или `lcm` (4–8 шагов) |
| `GRAFFITI_LORA_SCALE` | `0.8` | Сила LoRA; для LCM обычно 0.5 |
| `GRAFFITI_STEPS` | `15` | Число шагов по умолчанию |
| `GRAFFITI_GUIDANCE` | `5.0` | CFG (для LCM — 1.0–2.0) |
| `GRAFFITI_NEGATIVE_PROMPT` | встроенный список | Дополнительный запрет стен, фона и теней |
| `GRAFFITI_MODEL_TOKEN` | — | Необязательный токен для `/generate` |
| `GRAFFITI_CPU_THREADS` | все ядра | Потоки PyTorch на CPU |

## Ограничения

- CPU-инференс SD 1.5: на этой машине 15 шагов DPMSolver — 90–130 секунд
  на 512×512, 4 шага LCM — около 30 секунд. Поэтому в Laravel для этой модели
  отдельная очередь `graffiti` с таймаутом 900 секунд.
- LCM-режим с полной силой LoRA даёт размытие: LoRA обучалась обычным
  DDPM-шумом и ломает few-step-траекторию LCM. Рабочие варианты — `dpm`/15
  шагов с силой 0.8 (по умолчанию) или `lcm` с `GRAFFITI_LORA_SCALE=0.5`.
- SDXL/Flux на CPU практически нереальны; для них нужна GPU и замена базовой
  модели в `main.py`/`.env`, а также совместимая LoRA.
- Модель генерирует PNG на белом фоне. Для AR/карты прозрачность делает
  существующий `rembg`, отдельный пайплайн не нужен. Сервис сам добавляет
  к промпту `isolated graffiti artwork on a plain white background`: если
  просить «граффити на стене», LoRA рисует белую панель с тенью, и `rembg`
  иногда сохраняет её целиком — в AR уезжает прямоугольник. Вариант с
  `die-cut sticker` вырезку чистит, но превращает рисунок в значок, поэтому
  его убрали. На однотонном фоне вырезка стабильнее, хотя сложные
  градиентные муралы и тёмные тени всё ещё могут вырезаться с кромкой.
- Веса и датасет не коммитятся в git: см. `.gitignore`.
- Лицензии датасета: `TensorVizion/Graffiti_Urban` — `creativeml-openrail-m`,
  `bghira/free-to-use-graffiti` — `Unlicense`, `makeabilitylab/urbanartwork` —
  `CC-BY-4.0` (нужна атрибуция; см. `sources.json`). Перед коммерческим
  использованием проверьте условия самостоятельно; публичная LoRA
  `brushpenbob/graffiti-2024` распространяется по ограничительной лицензии.

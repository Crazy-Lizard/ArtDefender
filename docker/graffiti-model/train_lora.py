#!/usr/bin/env python3
"""
LoRA-дообучение SD 1.5 на датасете граффити.

Формат датасета (папка --dataset):
  * metadata.jsonl со строками {"file_name": "01.png", "text": "описание"}
  * либо пары image.jpg + image.txt (описание в соседнем .txt)

Запуск (GPU):
  python train_lora.py --dataset dataset --output models/graffiti-lora

Запуск на CPU:
  python train_lora.py --dataset dataset --output models/graffiti-lora \
      --resolution 512 --train-steps 400 --gradient-accumulation 2 \
      --max-train-seconds 10800

Скрипт умеет кэшировать латенты и текстовые эмбеддинги. На CPU это не
оптимизация «на будущее», а необходимое условие: иначе VAE и CLIP
пересчитываются на каждом шаге, и обучение замедляется в разы.
"""

import argparse
import gc
import json
import os
import random
import shutil
import sys
import time
from dataclasses import dataclass
from pathlib import Path

import torch
import torch.nn.functional as F
from accelerate import Accelerator
from accelerate.utils import set_seed
from diffusers import AutoencoderKL, DDPMScheduler, StableDiffusionPipeline, UNet2DConditionModel
from diffusers.optimization import get_scheduler
from diffusers.utils import convert_state_dict_to_diffusers
from peft import LoraConfig, get_peft_model_state_dict
from PIL import Image
from torch.utils.data import DataLoader, Dataset
from torchvision import transforms
from torchvision.transforms import InterpolationMode
from transformers import CLIPTextModel, CLIPTokenizer

IMAGE_EXTENSIONS = {".png", ".jpg", ".jpeg", ".webp", ".bmp"}
CACHE_VERSION = 3


def parse_args():
    parser = argparse.ArgumentParser(description="LoRA fine-tuning for graffiti SD 1.5")
    parser.add_argument("--dataset", type=Path, default=Path("dataset"))
    parser.add_argument("--output", type=Path, default=Path("models/graffiti-lora"))
    parser.add_argument("--cache-dir", type=Path, default=None)
    parser.add_argument("--base-model", default="Lykon/dreamshaper-8-lcm")
    parser.add_argument("--resolution", type=int, default=512)
    parser.add_argument("--train-steps", type=int, default=800)
    parser.add_argument("--batch-size", type=int, default=1)
    parser.add_argument("--gradient-accumulation", type=int, default=4)
    parser.add_argument("--learning-rate", type=float, default=1e-4)
    parser.add_argument("--lr-warmup", type=int, default=30)
    parser.add_argument("--rank", type=int, default=8)
    parser.add_argument("--seed", type=int, default=42)
    parser.add_argument("--trigger", default="graffiti_style")
    parser.add_argument("--caption-dropout", type=float, default=0.05)
    parser.add_argument("--max-grad-norm", type=float, default=1.0)
    parser.add_argument("--save-every", type=int, default=150)
    parser.add_argument("--keep-checkpoints", action="store_true", help="копировать веса каждого сохранения в output/checkpoints")
    parser.add_argument("--log-every", type=int, default=10)
    parser.add_argument("--num-workers", type=int, default=0)
    parser.add_argument("--cache-batch-size", type=int, default=4)
    parser.add_argument("--threads", type=int, default=0, help="0 — все доступные ядра")
    parser.add_argument("--max-train-seconds", type=int, default=0, help="0 — без ограничения")
    parser.add_argument("--rebuild-cache", action="store_true")
    parser.add_argument("--no-gradient-checkpointing", action="store_true")
    parser.add_argument("--no-attention-slicing", action="store_true")
    parser.add_argument("--mixed-precision", default=None, choices=["no", "fp16", "bf16"])
    args = parser.parse_args()

    # На CPU fp16/bf16 смешанная точность не поддерживается. Если флаг не задан,
    # выбираем безопасный режим автоматически, а не падаем с ошибкой accelerate.
    if args.mixed_precision is None:
        args.mixed_precision = "fp16" if torch.cuda.is_available() else "no"

    if args.cache_dir is None:
        args.cache_dir = args.output.parent / f"{args.output.name}-cache"

    return args


def configure_torch(threads: int) -> None:
    if threads and threads > 0:
        torch.set_num_threads(threads)
        try:
            torch.set_num_interop_threads(max(1, threads // 2))
        except RuntimeError:
            # interop-потоки можно задать только до первого параллельного вызова.
            pass
    print(f"[train] torch threads={torch.get_num_threads()}", flush=True)


def read_items(dataset_dir: Path) -> list[tuple[Path, str]]:
    if not dataset_dir.exists():
        raise FileNotFoundError(f"Датасет не найден: {dataset_dir}")

    items: list[tuple[Path, str]] = []
    metadata = dataset_dir / "metadata.jsonl"

    if metadata.exists():
        for line in metadata.read_text(encoding="utf-8").splitlines():
            line = line.strip()
            if not line:
                continue
            row = json.loads(line)
            image_path = dataset_dir / row["file_name"]
            caption = str(row.get("text") or row.get("caption") or "").strip()
            if image_path.exists() and caption:
                items.append((image_path, caption))
    else:
        for image_path in sorted(dataset_dir.iterdir()):
            if image_path.suffix.lower() not in IMAGE_EXTENSIONS:
                continue
            caption_path = image_path.with_suffix(".txt")
            if caption_path.exists():
                caption = caption_path.read_text(encoding="utf-8").strip()
                if caption:
                    items.append((image_path, caption))

    if len(items) < 4:
        raise ValueError(
            f"Нужно минимум 4 изображения с описаниями, найдено {len(items)}. "
            "Проверьте metadata.jsonl или пары image + .txt."
        )

    return items


def build_transform(resolution: int) -> transforms.Compose:
    return transforms.Compose(
        [
            transforms.Resize(resolution, interpolation=InterpolationMode.BILINEAR),
            transforms.CenterCrop(resolution),
            transforms.ToTensor(),
            transforms.Normalize([0.5], [0.5]),
        ]
    )


def cache_manifest(items: list[tuple[Path, str]], args) -> dict:
    rows = []
    for path, caption in items:
        stat = path.stat()
        rows.append(
            {
                "file_name": path.name,
                "caption": caption,
                "size": stat.st_size,
                "mtime_ns": stat.st_mtime_ns,
            }
        )

    return {
        "version": CACHE_VERSION,
        "base_model": args.base_model,
        "resolution": args.resolution,
        "trigger": args.trigger,
        "items": rows,
    }


def load_cache(cache_file: Path, expected: dict):
    if not cache_file.exists():
        return None
    try:
        payload = torch.load(cache_file, map_location="cpu", weights_only=False)
    except Exception as exc:  # noqa: BLE001
        print(f"[train] кэш не читается ({exc}), пересоберём", flush=True)
        return None

    if payload.get("manifest") != expected:
        print("[train] кэш устарел (изменился датасет или параметры), пересоберём", flush=True)
        return None

    return payload


def build_cache(items: list[tuple[Path, str]], args, cache_file: Path, manifest: dict) -> dict:
    # [35] VAE и CLIP заморожены, поэтому их выходы для одного и того же
    # изображения не меняются от шага к шагу. Считаем латенты и эмбеддинги
    # один раз и храним на диске. На CPU это сокращает шаг обучения в разы;
    # на GPU просто экономит память и время.
    from diffusers import AutoencoderKL
    from transformers import CLIPTextModel, CLIPTokenizer

    print("[train] строим кэш латентов и текстовых эмбеддингов", flush=True)
    tokenizer = CLIPTokenizer.from_pretrained(args.base_model, subfolder="tokenizer")
    text_encoder = CLIPTextModel.from_pretrained(args.base_model, subfolder="text_encoder")
    vae = AutoencoderKL.from_pretrained(args.base_model, subfolder="vae")

    text_encoder.eval()
    vae.eval()
    transform = build_transform(args.resolution)

    def encode_text(text: str) -> tuple[torch.Tensor, torch.Tensor]:
        tokens = tokenizer(
            text,
            padding="max_length",
            max_length=tokenizer.model_max_length,
            truncation=True,
            return_tensors="pt",
        )
        with torch.inference_mode():
            embeds = text_encoder(tokens.input_ids, attention_mask=tokens.attention_mask)[0]
        return embeds[0].float(), tokens.attention_mask[0].long()

    trigger_text = args.trigger.strip() or "graffiti"
    trigger_embeds, trigger_mask = encode_text(trigger_text)

    entries = []
    batch_size = max(1, args.cache_batch_size)
    started = time.time()

    for offset in range(0, len(items), batch_size):
        batch = items[offset:offset + batch_size]
        pixels = []
        captions = []

        for image_path, caption in batch:
            with Image.open(image_path) as image:
                pixels.append(transform(image.convert("RGB")))
            captions.append(caption)

        pixel_values = torch.stack(pixels).float()
        tokens = tokenizer(
            captions,
            padding="max_length",
            max_length=tokenizer.model_max_length,
            truncation=True,
            return_tensors="pt",
        )

        with torch.inference_mode():
            latents = vae.encode(pixel_values).latent_dist.sample() * vae.config.scaling_factor
            prompt_embeds = text_encoder(tokens.input_ids, attention_mask=tokens.attention_mask)[0]

        for index, (image_path, caption) in enumerate(batch):
            entries.append(
                {
                    "file_name": image_path.name,
                    "caption": caption,
                    "latents": latents[index].float().cpu(),
                    "prompt_embeds": prompt_embeds[index].float().cpu(),
                    "attention_mask": tokens.attention_mask[index].long().cpu(),
                }
            )

        done = min(offset + batch_size, len(items))
        if done % 10 == 0 or done == len(items):
            print(f"[train] cache {done}/{len(items)} ({time.time() - started:.1f}s)", flush=True)

    payload = {
        "manifest": manifest,
        "trigger_embeds": trigger_embeds.cpu(),
        "trigger_attention_mask": trigger_mask.cpu(),
        "entries": entries,
    }

    cache_file.parent.mkdir(parents=True, exist_ok=True)
    torch.save(payload, cache_file)

    del vae, text_encoder, tokenizer
    gc.collect()

    print(f"[train] кэш сохранён: {cache_file} ({cache_file.stat().st_size / 1024 / 1024:.1f} MB)", flush=True)
    return payload


@dataclass
class CacheEntry:
    file_name: str
    caption: str
    latents: torch.Tensor
    prompt_embeds: torch.Tensor
    attention_mask: torch.Tensor


class CachedGraffitiDataset(Dataset):
    def __init__(self, payload: dict, trigger: str, caption_dropout: float):
        self.entries = [
            CacheEntry(
                file_name=row["file_name"],
                caption=row["caption"],
                latents=row["latents"],
                prompt_embeds=row["prompt_embeds"],
                attention_mask=row["attention_mask"],
            )
            for row in payload["entries"]
        ]
        self.trigger_embeds = payload["trigger_embeds"]
        self.trigger_mask = payload["trigger_attention_mask"]
        self.caption_dropout = caption_dropout
        self.trigger = trigger

    def __len__(self):
        return len(self.entries)

    def __getitem__(self, index):
        entry = self.entries[index]

        if self.caption_dropout > 0 and random.random() < self.caption_dropout:
            return {
                "latents": entry.latents,
                "prompt_embeds": self.trigger_embeds,
                "attention_mask": self.trigger_mask,
            }

        return {
            "latents": entry.latents,
            "prompt_embeds": entry.prompt_embeds,
            "attention_mask": entry.attention_mask,
        }


def save_lora(accelerator: Accelerator, unet: UNet2DConditionModel, output_dir: Path):
    output_dir.mkdir(parents=True, exist_ok=True)

    unwrapped = accelerator.unwrap_model(unet)
    state_dict = get_peft_model_state_dict(unwrapped)
    state_dict = convert_state_dict_to_diffusers(state_dict)

    StableDiffusionPipeline.save_lora_weights(
        save_directory=str(output_dir),
        unet_lora_layers=state_dict,
        safe_serialization=True,
    )

    print(f"[train] LoRA saved to {output_dir}", flush=True)


def copy_checkpoint(output_dir: Path, step: int) -> None:
    source = output_dir / "pytorch_lora_weights.safetensors"
    if not source.exists():
        return
    target_dir = output_dir / "checkpoints"
    target_dir.mkdir(parents=True, exist_ok=True)
    shutil.copy2(source, target_dir / f"step-{step:04d}.safetensors")
    print(f"[train] checkpoint copied: step-{step:04d}", flush=True)


def main():
    args = parse_args()
    set_seed(args.seed)
    configure_torch(args.threads)

    accelerator = Accelerator(
        gradient_accumulation_steps=args.gradient_accumulation,
        mixed_precision=args.mixed_precision,
    )

    weight_dtype = torch.float32
    if accelerator.mixed_precision == "fp16":
        weight_dtype = torch.float16
    elif accelerator.mixed_precision == "bf16":
        weight_dtype = torch.bfloat16

    print(f"[train] device={accelerator.device} dtype={weight_dtype}", flush=True)

    items = read_items(args.dataset)
    print(f"[train] dataset images: {len(items)}", flush=True)

    manifest = cache_manifest(items, args)
    cache_file = args.cache_dir / f"latents-{args.resolution}.pt"
    payload = None if args.rebuild_cache else load_cache(cache_file, manifest)
    if payload is None:
        payload = build_cache(items, args, cache_file, manifest)
    else:
        print(f"[train] используем кэш {cache_file}", flush=True)

    dataset = CachedGraffitiDataset(
        payload,
        trigger=args.trigger,
        caption_dropout=args.caption_dropout,
    )

    # [36] База для обучения совпадает с базой инференса. LoRA, обученная
    # на обычном SD 1.5, тоже загрузилась бы в DreamShaper LCM, но стиль и
    # few-step-поведение совпадают хуже. Более удачная стратегия для GPU:
    # обучать на не-LCM SD 1.5, а на инференсе подключать LCM-LoRA отдельно.
    print(f"[train] loading UNet {args.base_model}", flush=True)
    unet = UNet2DConditionModel.from_pretrained(
        args.base_model,
        subfolder="unet",
        torch_dtype=torch.float32,
    )
    noise_scheduler = DDPMScheduler.from_pretrained(args.base_model, subfolder="scheduler")

    unet.requires_grad_(False)
    unet.add_adapter(
        LoraConfig(
            r=args.rank,
            lora_alpha=args.rank,
            init_lora_weights="gaussian",
            target_modules=["to_k", "to_q", "to_v", "to_out.0"],
        )
    )

    if not args.no_gradient_checkpointing:
        unet.enable_gradient_checkpointing()
    if not args.no_attention_slicing:
        unet.set_attention_slice("auto")

    unet.train()

    trainable_params = [p for p in unet.parameters() if p.requires_grad]
    if not trainable_params:
        raise RuntimeError("LoRA-параметры не создались. Проверьте target_modules.")

    trainable_count = sum(p.numel() for p in trainable_params)
    print(f"[train] trainable params: {trainable_count:,}", flush=True)
    print(
        f"[train] scheduler prediction_type={noise_scheduler.config.prediction_type}, "
        f"timesteps={noise_scheduler.config.num_train_timesteps}",
        flush=True,
    )

    optimizer = torch.optim.AdamW(
        trainable_params,
        lr=args.learning_rate,
        betas=(0.9, 0.999),
        weight_decay=1e-2,
        eps=1e-8,
    )

    dataloader = DataLoader(
        dataset,
        batch_size=args.batch_size,
        shuffle=True,
        num_workers=args.num_workers,
        pin_memory=accelerator.device.type == "cuda",
    )

    lr_scheduler = get_scheduler(
        "cosine",
        optimizer=optimizer,
        num_warmup_steps=args.lr_warmup,
        num_training_steps=max(1, args.train_steps),
    )

    unet, optimizer, dataloader, lr_scheduler = accelerator.prepare(
        unet, optimizer, dataloader, lr_scheduler
    )

    global_step = 0
    running_loss = 0.0
    running_count = 0
    started = time.time()
    stopped_by_budget = False

    # [37] На CPU нельзя ждать «пока дообучится» бесконечно. Поэтому есть
    # бюджет времени: по его истечении сохраняем текущие веса и выходим.
    # Это позволяет безопасно запускать обучение в фоне и не терять прогресс.
    while global_step < args.train_steps and not stopped_by_budget:
        for batch in dataloader:
            if global_step >= args.train_steps:
                break

            with accelerator.accumulate(unet):
                latents = batch["latents"].to(device=accelerator.device, dtype=weight_dtype)
                prompt_embeds = batch["prompt_embeds"].to(device=accelerator.device, dtype=weight_dtype)

                noise = torch.randn_like(latents)
                timesteps = torch.randint(
                    0,
                    noise_scheduler.config.num_train_timesteps,
                    (latents.shape[0],),
                    device=latents.device,
                    dtype=torch.long,
                )
                noisy_latents = noise_scheduler.add_noise(latents, noise, timesteps)

                model_pred = unet(
                    noisy_latents,
                    timesteps,
                    prompt_embeds,
                ).sample

                if noise_scheduler.config.prediction_type == "v_prediction":
                    target = noise_scheduler.get_velocity(latents, noise, timesteps)
                else:
                    target = noise

                loss = F.mse_loss(model_pred.float(), target.float(), reduction="mean")

                accelerator.backward(loss)

                if accelerator.sync_gradients:
                    accelerator.clip_grad_norm_(trainable_params, args.max_grad_norm)

                optimizer.step()
                lr_scheduler.step()
                optimizer.zero_grad(set_to_none=True)

            running_loss += loss.detach().item()
            running_count += 1

            if accelerator.sync_gradients:
                global_step += 1

                if args.log_every > 0 and global_step % args.log_every == 0:
                    elapsed = time.time() - started
                    avg_loss = running_loss / max(1, running_count)
                    seconds_per_step = elapsed / max(1, global_step)
                    eta = seconds_per_step * max(0, args.train_steps - global_step)
                    print(
                        f"[train] step {global_step}/{args.train_steps} "
                        f"loss={avg_loss:.4f} lr={lr_scheduler.get_last_lr()[0]:.2e} "
                        f"{seconds_per_step:.1f}s/step eta={eta / 60:.0f}m",
                        flush=True,
                    )
                    running_loss = 0.0
                    running_count = 0

                if args.save_every > 0 and global_step % args.save_every == 0:
                    save_lora(accelerator, unet, args.output)
                    if args.keep_checkpoints:
                        copy_checkpoint(args.output, global_step)

                if args.max_train_seconds and time.time() - started >= args.max_train_seconds:
                    print(
                        f"[train] достигнут лимит {args.max_train_seconds}s, "
                        f"сохраняем на шаге {global_step}",
                        flush=True,
                    )
                    stopped_by_budget = True
                    break

    accelerator.wait_for_everyone()
    save_lora(accelerator, unet, args.output)

    elapsed = time.time() - started
    args.output.mkdir(parents=True, exist_ok=True)
    (args.output / "training_args.json").write_text(
        json.dumps(
            {
                "base_model": args.base_model,
                "trigger": args.trigger,
                "rank": args.rank,
                "resolution": args.resolution,
                "train_steps_requested": args.train_steps,
                "train_steps_completed": global_step,
                "batch_size": args.batch_size,
                "gradient_accumulation": args.gradient_accumulation,
                "learning_rate": args.learning_rate,
                "dataset_images": len(items),
                "elapsed_seconds": round(elapsed, 1),
                "stopped_by_time_budget": stopped_by_budget,
                "cache_file": str(cache_file),
            },
            indent=2,
            ensure_ascii=False,
        ),
        encoding="utf-8",
    )

    print(
        f"[train] done: {global_step} steps, {elapsed / 60:.1f} min, "
        f"output={args.output}",
        flush=True,
    )


if __name__ == "__main__":
    main()

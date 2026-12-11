FROM python:3.11-slim

WORKDIR /app

ENV PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    HF_HOME=/cache/hf \
    TRANSFORMERS_CACHE=/cache/hf

RUN apt-get update && apt-get install -y --no-install-recommends \
    libgl1 \
    libglib2.0-0 \
    && rm -rf /var/lib/apt/lists/*

# CPU-сборка по умолчанию. Для GPU передайте
# --build-arg TORCH_INDEX_URL=https://download.pytorch.org/whl/cu121
# и добавьте в docker-compose.yml reservation для nvidia.
ARG TORCH_INDEX_URL=https://download.pytorch.org/whl/cpu

COPY requirements.txt .
RUN pip install --index-url ${TORCH_INDEX_URL} torch==2.5.1 torchvision==0.20.1 \
    && pip install -r requirements.txt

COPY main.py train_lora.py prepare_dataset.py ./

RUN mkdir -p /models/graffiti-lora

EXPOSE 8000

# Один воркер: модель и её состояние живут в памяти процесса.
CMD ["uvicorn", "main:app", "--host", "0.0.0.0", "--port", "8000", "--workers", "1"]

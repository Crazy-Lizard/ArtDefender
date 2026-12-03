from fastapi import FastAPI, UploadFile, Response, HTTPException
from rembg import remove, new_session
from starlette.concurrency import run_in_threadpool
import asyncio
import traceback

app = FastAPI()

# Загружаем модель ОДИН РАЗ при старте приложения, чтобы первый запрос не ждал скачивания/инициализации
session = new_session("u2net")

@app.post("/remove")
async def remove_bg(file: UploadFile):
    try:
        input_data = await file.read()
        if not input_data:
            raise HTTPException(status_code=400, detail="Empty file")

        # Выполняем синхронный remove в отдельном потоке с таймаутом
        try:
            out = await asyncio.wait_for(
                run_in_threadpool(remove, input_data, session=session),
                timeout=120.0,  # при необходимости увеличьте или уменьшите
            )
        except asyncio.TimeoutError:
            raise HTTPException(status_code=504, detail="Processing timed out")

        if not out:
            raise HTTPException(status_code=500, detail="rembg returned empty result")

        return Response(content=out, media_type="image/png")

    except HTTPException:
        raise
    except Exception as e:
        print(traceback.format_exc())
        raise HTTPException(status_code=500, detail=f"Processing error: {e}")
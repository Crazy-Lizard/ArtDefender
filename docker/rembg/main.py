import io
import struct
import traceback
import zipfile

from fastapi import FastAPI, UploadFile, Response, Form, HTTPException
from PIL import Image
from rembg import remove, new_session
from starlette.concurrency import run_in_threadpool
import asyncio

app = FastAPI()

# Модель грузим лениво: эндпоинту /usdz она не нужна, а скачивание u2net
# при старте блокирует весь сервис на минуты. Первый /remove загрузит её
# в фоне threadpool.
_session = None


def get_session():
    global _session
    if _session is None:
        _session = new_session("u2net")
    return _session


def _remove_background(input_data: bytes):
    return remove(input_data, session=get_session())


USDA_TEMPLATE = '''#usda 1.0
(
    defaultPrim = "Graffiti"
    metersPerUnit = 1
    upAxis = "Y"
)

def Xform "Graffiti"
{{
    def Mesh "Plane"
    {{
        int[] faceVertexCounts = [4]
        int[] faceVertexIndices = [0, 1, 3, 2]
        point3f[] points = [(-{w2}, -{h2}, 0), ({w2}, -{h2}, 0), (-{w2}, {h2}, 0), ({w2}, {h2}, 0)]
        float3[] extent = [(-{w2}, -{h2}, 0), ({w2}, {h2}, 0)]
        texCoord2f[] primvars:st = [(0, 0), (1, 0), (0, 1), (1, 1)] (
            interpolation = "vertex"
        )
        rel material:binding = </Graffiti/Materials/Mat>
    }}

    def Scope "Materials"
    {{
        def Material "Mat"
        {{
            token outputs:surface.connect = </Graffiti/Materials/Mat/Surface.outputs:surface>
            def Shader "Surface"
            {{
                uniform token info:id = "UsdPreviewSurface"
                color3f inputs:diffuseColor.connect = </Graffiti/Materials/Mat/Tex.outputs:rgb>
                float inputs:opacity.connect = </Graffiti/Materials/Mat/Tex.outputs:a>
                token outputs:surface
            }}
            def Shader "Tex"
            {{
                uniform token info:id = "UsdUVTexture"
                asset inputs:file = @graffiti.png@
                token outputs:rgb
                token outputs:a
            }}
        }}
    }}
}}
'''


def _write_aligned(zf: zipfile.ZipFile, name: str, data: bytes) -> None:
    """Записывает файл так, чтобы его данные начинались с 64-байтной границы.

    Спецификация USDZ требует выравнивания данных файлов по 64 байта.
    Обычный zipfile этого не гарантирует, поэтому добавляем padding в
    extra-поле локального заголовка.
    """
    info = zipfile.ZipInfo(name)
    info.compress_type = zipfile.ZIP_STORED

    header_offset = zf.fp.tell()
    # Локальный заголовок: 30 байт + имя + extra (4 байта служебных + padding).
    base = header_offset + 30 + len(name) + 4
    pad = (-base) % 64
    info.extra = struct.pack("<HH", 0x9999, pad) + (b"\0" * pad)
    zf.writestr(info, data)


@app.post("/remove")
async def remove_bg(file: UploadFile):
    try:
        input_data = await file.read()
        if not input_data:
            raise HTTPException(status_code=400, detail="Empty file")

        # Выполняем синхронный remove в отдельном потоке с таймаутом
        try:
            out = await asyncio.wait_for(
                run_in_threadpool(_remove_background, input_data),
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


@app.post("/usdz")
async def make_usdz(file: UploadFile, width: float = Form(3.0)):
    try:
        png = await file.read()
        if not png:
            raise HTTPException(status_code=400, detail="Empty file")

        try:
            im = Image.open(io.BytesIO(png))
            im.load()
        except Exception:
            raise HTTPException(status_code=400, detail="Invalid image")

        # Ограничиваем размер, чтобы модель не была гигантской или нулевой.
        width = max(0.5, min(20.0, float(width)))
        height = width * im.height / im.width
        usda = USDA_TEMPLATE.format(w2=width / 2, h2=height / 2)

        buf = io.BytesIO()
        with zipfile.ZipFile(buf, "w") as z:
            _write_aligned(z, "graffiti.usda", usda.encode("utf-8"))
            _write_aligned(z, "graffiti.png", png)

        return Response(content=buf.getvalue(), media_type="model/vnd.usdz+zip")

    except HTTPException:
        raise
    except Exception as e:
        print(traceback.format_exc())
        raise HTTPException(status_code=500, detail=f"USDZ error: {e}")

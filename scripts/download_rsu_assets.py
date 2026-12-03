#!/usr/bin/env python3
"""Download and optimize Wikimedia Commons vehicle photos and individual brand logos."""

from __future__ import annotations

import io
import json
import re
import sys
import time
from pathlib import Path
from urllib.parse import quote

import requests
from PIL import Image, ImageOps

ROOT = Path(__file__).resolve().parents[1]
MANIFEST_PATH = ROOT / "scripts" / "rsu-assets.json"
PUBLIC = ROOT / "public" / "images"
USER_AGENT = "RSUProject-AssetImporter/1.0 (vehicle catalog; Commons source attribution included)"
SESSION = requests.Session()
SESSION.headers.update({"User-Agent": USER_AGENT})

def fetch_commons_file(filename: str) -> bytes:
    """Download one Commons original while respecting its temporary rate limits."""
    url = "https://commons.wikimedia.org/wiki/Special:FilePath/" + quote(filename, safe="")
    last_error = None

    for attempt in range(7):
        try:
            response = SESSION.get(url, timeout=120, allow_redirects=True)

            if response.status_code in (429, 500, 502, 503, 504):
                retry_after = response.headers.get("Retry-After", "")
                try:
                    wait_seconds = max(30, int(retry_after))
                except (TypeError, ValueError):
                    wait_seconds = min(60 * (2 ** attempt), 300)

                print(
                    f"Commons respondió HTTP {response.status_code} para {filename}; "
                    f"nuevo intento en {wait_seconds}s ({attempt + 1}/7).",
                    flush=True,
                )
                response.close()
                time.sleep(wait_seconds)
                continue

            response.raise_for_status()
            data = response.content
            response.close()

            if not data or len(data) < 200:
                raise RuntimeError(f"Descarga vacía o incompleta: {filename}")

            # Evita ráfagas de peticiones al servidor de archivos de Commons.
            time.sleep(5)
            return data

        except requests.RequestException as exc:
            last_error = exc
            wait_seconds = min(30 * (2 ** attempt), 240)
            print(
                f"Error de red descargando {filename}: {exc}; "
                f"nuevo intento en {wait_seconds}s ({attempt + 1}/7).",
                flush=True,
            )
            time.sleep(wait_seconds)

    raise RuntimeError(f"No se pudo descargar {filename} después de 7 intentos: {last_error}")

def safe_webp(data: bytes, destination: Path) -> None:
    try:
        with Image.open(io.BytesIO(data)) as image:
            image = ImageOps.exif_transpose(image).convert("RGB")
            image.thumbnail((1600, 1200), Image.Resampling.LANCZOS)
            destination.parent.mkdir(parents=True, exist_ok=True)
            image.save(destination, "WEBP", quality=84, method=6)
    except Exception as exc:
        raise RuntimeError(f"No se pudo procesar la fotografía {destination.name}: {exc}") from exc

def safe_svg(data: bytes, destination: Path) -> None:
    text = data.decode("utf-8-sig", errors="strict")
    if "<svg" not in text.lower():
        raise RuntimeError(f"El recurso no parece un SVG válido: {destination.name}")
    destination.parent.mkdir(parents=True, exist_ok=True)
    destination.write_text(text, encoding="utf-8")

def main() -> int:
    manifest = json.loads(MANIFEST_PATH.read_text(encoding="utf-8"))
    credits = [
        "# Créditos y procedencia de imágenes",
        "",
        "Fotografías descargadas desde Wikimedia Commons y optimizadas como WebP para el catálogo local.",
        "Los logos son marcas de sus respectivos titulares y se usan para identificar fabricantes.",
        "",
        "## Fotografías de vehículos",
        "",
        "| Archivo local | Autor indicado en Commons | Licencia indicada | Ficha fuente |",
        "|---|---|---|---|"
    ]

    for vehicle_type, entries in manifest["photo_groups"].items():
        if len(entries) != 3:
            raise RuntimeError(f"{vehicle_type}: se esperaban exactamente 3 fotografías.")
        for index, entry in enumerate(entries, start=1):
            data = fetch_commons_file(entry["file"])
            destination = PUBLIC / "vehicles" / vehicle_type / f"{index:02d}.webp"
            safe_webp(data, destination)
            relative = destination.relative_to(ROOT / "public").as_posix()
            credits.append(
                f"| `{relative}` | {entry['author']} | {entry['license']} | "
                f"[Wikimedia Commons]({entry['page']}) |"
            )
            print(f"OK {relative} ({destination.stat().st_size} bytes)")

    credits += [
        "",
        "## Logos individuales de marcas",
        "",
        "| Archivo local | Fabricante | Ficha fuente |",
        "|---|---|---|"
    ]
    for slug, entry in manifest["brand_logos"].items():
        data = fetch_commons_file(entry["file"])
        destination = PUBLIC / "brands" / f"{slug}.svg"
        safe_svg(data, destination)
        relative = destination.relative_to(ROOT / "public").as_posix()
        credits.append(
            f"| `{relative}` | {slug.replace('-', ' ').title()} | "
            f"[Wikimedia Commons]({entry['page']}) |"
        )
        print(f"OK {relative} ({destination.stat().st_size} bytes)")

    default_svg = """<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 240 160">
<rect width="240" height="160" rx="16" fill="#f1f4f6"/>
<circle cx="120" cy="58" r="28" fill="#d9e1e6"/>
<path d="M65 128c4-25 24-39 55-39s51 14 55 39" fill="#d9e1e6"/>
<text x="120" y="148" font-family="Arial,sans-serif" font-size="10" text-anchor="middle" fill="#647782">SIN LOGO</text>
</svg>"""
    default_path = PUBLIC / "brands" / "default.svg"
    default_path.parent.mkdir(parents=True, exist_ok=True)
    default_path.write_text(default_svg, encoding="utf-8")
    credits.append("")
    credits.append("El logo genérico es un recurso local de reserva creado para marcas no incluidas en el catálogo.")
    (PUBLIC / "ASSET_CREDITS.md").write_text("\n".join(credits) + "\n", encoding="utf-8")
    print("Descarga de catálogo finalizada.")
    return 0

if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception as error:
        print(f"ERROR: {error}", file=sys.stderr)
        sys.exit(1)

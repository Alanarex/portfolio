#!/usr/bin/env python3
"""Génère l'image de partage Open Graph (1200 × 630, JPEG) à partir du portrait et de la police Orbitron.

Usage (depuis la racine du projet, après `npm install`) :  python3 scripts/make-og-image.py
Nécessite Pillow. Écrit public/assets/brand/og-image-1200x630.jpg.
"""

from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parent.parent
FONTS = ROOT / "node_modules/@fontsource/orbitron/files"
PORTRAIT = ROOT / "public/assets/brand/portrait-hero-640.webp"
OUTPUT = ROOT / "public/assets/brand/og-image-1200x630.jpg"

WIDTH, HEIGHT = 1200, 630
ONYX = (11, 9, 10)
SMOKE = (245, 243, 244)
MUTED = (170, 160, 163)
RED = (229, 56, 59)
NAME = "Alaa Khalil"
ROLE = "PHP / Laravel"
DOMAIN = "alaakhalil.dev"


def font(weight: int, size: int) -> ImageFont.FreeTypeFont:
    return ImageFont.truetype(str(FONTS / f"orbitron-latin-{weight}-normal.woff2"), size)


def main() -> None:
    image = Image.new("RGB", (WIDTH, HEIGHT), ONYX)

    # Portrait à droite, sur toute la hauteur, fondu vers le fond à gauche.
    portrait = Image.open(PORTRAIT).convert("RGB")
    portrait = portrait.resize((round(portrait.width * HEIGHT / portrait.height), HEIGHT), Image.LANCZOS)
    x = WIDTH - portrait.width
    image.paste(portrait, (x, 0))
    fade = Image.new("L", (portrait.width, HEIGHT))
    fade_draw = ImageDraw.Draw(fade)
    for column in range(portrait.width):
        share = max(0.0, 1 - column / (portrait.width * 0.55))
        fade_draw.line([(column, 0), (column, HEIGHT)], fill=round(255 * share))
    image.paste(Image.new("RGB", portrait.size, ONYX), (x, 0), fade)

    draw = ImageDraw.Draw(image)
    left = 80
    draw.rectangle([left, 200, left + 96, 208], fill=RED)
    draw.text((left, 240), NAME, font=font(700, 72), fill=SMOKE)
    draw.text((left, 340), ROLE, font=font(500, 44), fill=RED)
    draw.text((left, 500), DOMAIN, font=font(400, 28), fill=MUTED)

    image.save(OUTPUT, "JPEG", quality=86, optimize=True, progressive=True)
    print(f"{OUTPUT.relative_to(ROOT)} ({OUTPUT.stat().st_size // 1024} Ko)")


if __name__ == "__main__":
    main()

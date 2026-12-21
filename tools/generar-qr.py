"""
Genera un QR estático (siempre apunta a la misma dirección):
  web/assets/img/<nombre>.svg  y  .png
Uso:  python tools/generar-qr.py [URL] [nombre_base]
Por defecto: la dirección de la app y nombre_base «qr-pagospanateca»
  (el QR de la barra, el que usa cartel-qr.html).
Para el QR de recarga de Jefatura:
  python tools/generar-qr.py https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/recargar.html qr-recargar
Requiere:  python -m pip install segno
"""
import sys
from pathlib import Path
import segno

URL = sys.argv[1] if len(sys.argv) > 1 else "https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/"
NOMBRE = sys.argv[2] if len(sys.argv) > 2 else "qr-pagospanateca"
OUT = Path(__file__).resolve().parent.parent / "web" / "assets" / "img"

qr = segno.make(URL, error="h")  # corrección alta: aguanta manchas y arañazos
svg = OUT / f"{NOMBRE}.svg"
qr.save(svg, scale=10, border=4, dark="#33200F", light="#FFFFFF",
        title=f"QR de {NOMBRE}", desc=URL, svgclass=None, lineclass=None)
# Añade viewBox para que el SVG escale bien en cualquier tamaño.
t = svg.read_text(encoding="utf-8")
w = qr.symbol_size(scale=10, border=4)[0]
t = t.replace(f'width="{w}" height="{w}"', f'width="{w}" height="{w}" viewBox="0 0 {w} {w}"', 1)
svg.write_text(t, encoding="utf-8")
qr.save(OUT / f"{NOMBRE}.png", scale=24, border=4, dark="#33200F", light="#FFFFFF")
print("QR generado para", URL, "->", OUT / NOMBRE)

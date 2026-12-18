"""
Genera el QR estático de la cafetería (apunta siempre a la misma dirección):
  web/assets/img/qr-pagospanateca.svg  y  .png
Uso:  python tools/generar-qr.py [URL]
Por defecto: https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/
Requiere:  python -m pip install segno
"""
import sys
from pathlib import Path
import segno

URL = sys.argv[1] if len(sys.argv) > 1 else "https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/"
OUT = Path(__file__).resolve().parent.parent / "web" / "assets" / "img"

qr = segno.make(URL, error="h")  # corrección alta: aguanta manchas y arañazos
qr.save(OUT / "qr-pagospanateca.svg", scale=10, border=4, dark="#33200F", light="#FFFFFF",
        title="QR de Pagos Panateca", desc=URL, svgclass=None, lineclass=None)
# Añade viewBox para que el SVG escale bien en cualquier tamaño.
svg = OUT / "qr-pagospanateca.svg"
t = svg.read_text(encoding="utf-8")
w = qr.symbol_size(scale=10, border=4)[0]
t = t.replace(f'width="{w}" height="{w}"', f'width="{w}" height="{w}" viewBox="0 0 {w} {w}"', 1)
svg.write_text(t, encoding="utf-8")
qr.save(OUT / "qr-pagospanateca.png", scale=24, border=4, dark="#33200F", light="#FFFFFF")
print("QR generado para", URL, "->", OUT)

"""
Genera la moneda Gallardito en SVG (versión 2D):
  web/assets/img/gallardito-anverso.svg   mascota, «1 GALLARDITO», 0,50 €
  web/assets/img/gallardito-reverso.svg   La Isleta: faro, montaña, mar, velero
  web/assets/img/gallardito-icono.svg     versión simplificada para tamaños pequeños

La versión 3D (web/moneda.html + assets/js/moneda3d.js) usa estas dos caras.
Uso:  python tools/generar-moneda.py
"""
from math import cos, sin, radians, pi
from pathlib import Path

OUT = Path(__file__).resolve().parent.parent / "web" / "assets" / "img"
C = 200  # centro

FONT = "Georgia, 'Times New Roman', 'Noto Serif', serif"
INK = "#6a4d18"       # trazo grabado (latón oscuro)
INK_SOFT = "#8c6a2a"
RELIEF = "#e9c770"    # superficie en relieve


def pt(r, deg):
    a = radians(deg)
    return C + r * cos(a), C - r * sin(a)


def arc_path(r, a_from, a_to, clockwise=True):
    """Arco de a_from a a_to (grados matemáticos). clockwise = visualmente horario."""
    x1, y1 = pt(r, a_from)
    x2, y2 = pt(r, a_to)
    span = (a_from - a_to) % 360 if clockwise else (a_to - a_from) % 360
    large = 1 if span > 180 else 0
    sweep = 1 if clockwise else 0
    return f"M{x1:.2f},{y1:.2f} A{r},{r} 0 {large} {sweep} {x2:.2f},{y2:.2f}"


def star(cx, cy, r, rot=90):
    pts = []
    for i in range(10):
        rr = r if i % 2 == 0 else r * 0.45
        a = radians(rot + i * 36)
        pts.append(f"{cx + rr * cos(a):.2f},{cy - rr * sin(a):.2f}")
    return f'<polygon points="{" ".join(pts)}"/>'


def defs(uid):
    return f"""
  <defs>
    <radialGradient id="{uid}-cara" cx="38%" cy="32%" r="75%">
      <stop offset="0" stop-color="#f7e3a1"/>
      <stop offset=".35" stop-color="#e2be66"/>
      <stop offset=".75" stop-color="#bf9440"/>
      <stop offset="1" stop-color="#9a7430"/>
    </radialGradient>
    <radialGradient id="{uid}-campo" cx="40%" cy="35%" r="80%">
      <stop offset="0" stop-color="#eccd7c"/>
      <stop offset=".6" stop-color="#cfa651"/>
      <stop offset="1" stop-color="#a98235"/>
    </radialGradient>
    <linearGradient id="{uid}-canto" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="#fbeab0"/>
      <stop offset=".3" stop-color="#c79a45"/>
      <stop offset=".55" stop-color="#f1d58a"/>
      <stop offset=".8" stop-color="#94702b"/>
      <stop offset="1" stop-color="#6e5220"/>
    </linearGradient>
    <linearGradient id="{uid}-brillo" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="#fff" stop-opacity=".45"/>
      <stop offset=".35" stop-color="#fff" stop-opacity="0"/>
      <stop offset=".7" stop-color="#000" stop-opacity="0"/>
      <stop offset="1" stop-color="#000" stop-opacity=".18"/>
    </linearGradient>
    <filter id="{uid}-relieve" x="-15%" y="-15%" width="130%" height="130%">
      <feDropShadow dx="1.1" dy="1.3" stdDeviation=".55" flood-color="#3d2a08" flood-opacity=".7"/>
      <feDropShadow dx="-.7" dy="-.8" stdDeviation=".35" flood-color="#fff4c4" flood-opacity=".75"/>
    </filter>
    <filter id="{uid}-hundido" x="-15%" y="-15%" width="130%" height="130%">
      <feDropShadow dx="-.8" dy="-.9" stdDeviation=".4" flood-color="#3d2a08" flood-opacity=".55"/>
      <feDropShadow dx=".8" dy=".9" stdDeviation=".35" flood-color="#fff4c4" flood-opacity=".6"/>
    </filter>
    <clipPath id="{uid}-clip"><circle cx="{C}" cy="{C}" r="121"/></clipPath>
  </defs>"""


def base(uid):
    dots = "".join(
        f'<circle cx="{pt(179, i * 5)[0]:.2f}" cy="{pt(179, i * 5)[1]:.2f}" r="2.3"/>' for i in range(72)
    )
    inner_dots = "".join(
        f'<circle cx="{pt(127, i * 6)[0]:.2f}" cy="{pt(127, i * 6)[1]:.2f}" r="1.3"/>' for i in range(60)
    )
    return f"""
  <circle cx="{C}" cy="{C}" r="198" fill="url(#{uid}-canto)"/>
  <circle cx="{C}" cy="{C}" r="197" fill="none" stroke="#5c4417" stroke-width="1.5"/>
  <circle cx="{C}" cy="{C}" r="187" fill="url(#{uid}-cara)" stroke="#7b5c22" stroke-width="1.2" filter="url(#{uid}-hundido)"/>
  <g fill="{RELIEF}" filter="url(#{uid}-relieve)">{dots}</g>
  <circle cx="{C}" cy="{C}" r="124" fill="url(#{uid}-campo)" stroke="{INK_SOFT}" stroke-width="2.2" filter="url(#{uid}-hundido)"/>
  <g fill="{INK_SOFT}" opacity=".8">{inner_dots}</g>"""


def ring_text(uid, ident, text, r, a_from, a_to, clockwise, size, spacing=1.5):
    return f"""
  <path id="{uid}-{ident}" d="{arc_path(r, a_from, a_to, clockwise)}" fill="none"/>
  <text font-family="{FONT}" font-size="{size}" font-weight="700" letter-spacing="{spacing}" fill="{INK}" filter="url(#{uid}-relieve)">
    <textPath href="#{uid}-{ident}" startOffset="50%" text-anchor="middle">{text}</textPath>
  </text>"""


def shine(uid):
    return f'\n  <circle cx="{C}" cy="{C}" r="187" fill="url(#{uid}-brillo)" pointer-events="none"/>'


def svg(content, title, desc):
    return f"""<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 400" width="400" height="400" role="img" aria-labelledby="t d">
  <title id="t">{title}</title>
  <desc id="d">{desc}</desc>{content}
</svg>
"""


# ---------------------------------------------------------------- anverso
def mascota(uid):
    """Gallardito: cuerpo de gota moteado, camiseta con escudo, manos en la cintura,
    de pie sobre una roca entre olas."""
    motas = []
    import random
    rnd = random.Random(7)
    while len(motas) < 34:
        x, y = rnd.uniform(168, 232), rnd.uniform(88, 175)
        # dentro de la gota (aprox.), lejos de la cara
        if abs(x - C) < (y - 80) * 0.42 and not (178 < x < 222 and 125 < y < 168):
            motas.append(f'<circle cx="{x:.1f}" cy="{y:.1f}" r="{rnd.uniform(1.1, 1.9):.1f}"/>')
    return f"""
  <g clip-path="url(#{uid}-clip)">
    <!-- mar y roca -->
    <g fill="none" stroke="{INK}" stroke-width="2.2" stroke-linecap="round" filter="url(#{uid}-relieve)">
      <path d="M80,262 q12,-8 24,0 t24,0 t24,0"/>
      <path d="M248,262 q12,-8 24,0 t24,0 t24,0"/>
      <path d="M86,280 q12,-8 24,0 t24,0 t20,0"/>
      <path d="M252,280 q12,-8 24,0 t24,0 t24,0"/>
      <path d="M100,298 q12,-7 24,0 t24,0 t24,0 t24,0 t24,0 t24,0 t24,0"/>
    </g>
    <path d="M150,288 q4,-16 22,-18 l58,-2 q22,2 24,20 q-50,10 -104,0z" fill="{RELIEF}" stroke="{INK}" stroke-width="2" filter="url(#{uid}-relieve)"/>
    <path d="M168,284 l10,-6 m20,4 l12,-5 m14,6 l9,-4" stroke="{INK_SOFT}" stroke-width="1.6" fill="none"/>
  </g>
  <g stroke="{INK}" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" filter="url(#{uid}-relieve)">
    <!-- piernas y pies -->
    <path d="M184,246 v18 M216,246 v18" fill="none"/>
    <ellipse cx="178" cy="270" rx="15" ry="7" fill="{RELIEF}"/>
    <ellipse cx="222" cy="270" rx="15" ry="7" fill="{RELIEF}"/>
    <!-- pantalón corto -->
    <path d="M168,222 h64 l4,26 h-30 l-6,-12 l-6,12 h-30z" fill="{RELIEF}"/>
    <!-- brazos en jarra -->
    <path d="M166,180 q-22,14 -16,34 q4,10 18,6" fill="{RELIEF}"/>
    <path d="M234,180 q22,14 16,34 q-4,10 -18,6" fill="{RELIEF}"/>
    <!-- camiseta -->
    <path d="M172,170 q28,10 56,0 l16,12 l-8,14 l-8,-5 l2,33 h-60 l2,-33 l-8,5 l-8,-14z" fill="{RELIEF}"/>
    <circle cx="215" cy="194" r="8" fill="{RELIEF}"/>
    <path d="M211,194 h8 M215,190 v8" stroke-width="1.4"/>
    <!-- cabeza-gota -->
    <path d="M200,84 c-8,14 -40,46 -40,70 c0,14 16,24 40,24 c24,0 40,-10 40,-24 c0,-24 -32,-56 -40,-70z" fill="{RELIEF}"/>
  </g>
  <g fill="{INK_SOFT}" opacity=".85">{"".join(motas)}</g>
  <!-- cara -->
  <g stroke="{INK}" stroke-width="2" stroke-linecap="round">
    <ellipse cx="188" cy="136" rx="7" ry="9" fill="#fbf0cc"/>
    <ellipse cx="212" cy="136" rx="7" ry="9" fill="#fbf0cc"/>
    <circle cx="190" cy="138" r="3" fill="{INK}" stroke="none"/>
    <circle cx="210" cy="138" r="3" fill="{INK}" stroke="none"/>
    <path d="M182,124 q6,-4 11,-1 M207,123 q5,-3 11,1" fill="none"/>
    <path d="M182,150 q18,22 36,0 q-18,6 -36,0z" fill="#8a5a24"/>
    <path d="M193,159 q7,5 14,0" stroke="#e9a37a" stroke-width="3" fill="none"/>
    <circle cx="178" cy="150" r="3.5" fill="#e2a66a" stroke="none" opacity=".6"/>
    <circle cx="222" cy="150" r="3.5" fill="#e2a66a" stroke="none" opacity=".6"/>
  </g>"""


def anverso():
    uid = "av"
    stars = "".join(star(*pt(158, a), 6.5) for a in (171, 185, 199))
    stars += "".join(star(*pt(158, a), 6.5) for a in (9, -5, -19))
    body = (
        defs(uid) + base(uid) + mascota(uid)
        + ring_text(uid, "arriba", "1 GALLARDITO", 147, 163, 17, True, 31, 3)
        + ring_text(uid, "abajo", "CIFP TONY GALLARDO", 164, 207, 333, False, 23, 2)
        + f'\n  <g fill="{RELIEF}" stroke="{INK}" stroke-width="1" filter="url(#{uid}-relieve)">{stars}</g>'
        + f"""
  <g font-family="{FONT}" font-weight="700" fill="{INK}" filter="url(#{uid}-relieve)" text-anchor="middle">
    <text x="118" y="210" font-size="21">0,50</text>
    <text x="283" y="211" font-size="25">€</text>
  </g>"""
        + shine(uid)
    )
    return svg(body, "Gallardito · anverso", "Moneda de 1 Gallardito (0,50 €) del CIFP Tony Gallardo con la mascota Gallardito sobre una roca entre olas.")


# ---------------------------------------------------------------- reverso
def palmera(x, y, s=1.0):
    hojas = "".join(
        f'<path d="M{x},{y - 34 * s} q{dx * s},{dy * s} {ex * s},{ey * s}"/>'
        for dx, dy, ex, ey in ((-10, -10, -22, 2), (-8, -14, -18, -6), (10, -10, 22, 2), (8, -14, 18, -6), (2, -14, 4, -18), (-14, -2, -20, 10), (14, -2, 20, 10))
    )
    return f'<path d="M{x},{y} q{-3 * s},{-18 * s} 0,{-34 * s}" stroke-width="{3 * s:.1f}"/>{hojas}'


def reverso():
    uid = "rv"
    rays = "".join(
        f'<line x1="{262 + 21 * cos(radians(a)):.1f}" y1="{170 - 21 * sin(radians(a)):.1f}" x2="{262 + 34 * cos(radians(a)):.1f}" y2="{170 - 34 * sin(radians(a)):.1f}"/>'
        for a in range(10, 171, 20)
    )
    faro_rays = "".join(
        f'<line x1="{200 + 12 * cos(radians(a)):.1f}" y1="{94 - 12 * sin(radians(a)):.1f}" x2="{200 + 38 * cos(radians(a)):.1f}" y2="{94 - 38 * sin(radians(a)):.1f}"/>'
        for a in (-10, 5, 20, 160, 175, 190)
    )
    waves = "".join(
        f'<path d="M{x0},{y} ' + " ".join("q8,-5 16,0" if i % 2 == 0 else "q8,5 16,0" for i in range(n)) + '"/>'
        for x0, y, n in ((170, 196, 8), (150, 210, 11), (176, 224, 9), (132, 238, 13), (160, 252, 12), (120, 266, 16))
    )
    body = (
        defs(uid) + base(uid)
        + f"""
  <g clip-path="url(#{uid}-clip)" stroke="{INK}" stroke-linecap="round" stroke-linejoin="round">
    <!-- sol poniente -->
    <g stroke-width="1.8" fill="none" filter="url(#{uid}-relieve)">{rays}</g>
    <path d="M246,182 a16,16 0 0 1 32,0z" fill="{RELIEF}" stroke-width="2" filter="url(#{uid}-relieve)"/>
    <!-- montaña de La Isleta -->
    <path d="M74,190 L102,150 L118,160 L146,118 L166,140 L180,136 L190,134 L210,134 L220,146 L236,176 L240,190z" fill="{RELIEF}" stroke-width="2.2" filter="url(#{uid}-relieve)"/>
    <path d="M110,170 l14,-10 M150,140 l10,10 M176,152 l14,-8 M204,158 l12,8" stroke-width="1.4" fill="none"/>
    <!-- faro -->
    <g filter="url(#{uid}-relieve)" stroke-width="2">
      <path d="M194,134 L196,100 h8 L206,134z" fill="{RELIEF}"/>
      <path d="M195.5,112 h9 M195,122 h10" fill="none"/>
      <rect x="194" y="90" width="12" height="10" rx="1.5" fill="#fbf0cc"/>
      <path d="M192,90 h16 l-8,-8z" fill="{RELIEF}"/>
    </g>
    <g stroke-width="1.3" opacity=".9">{faro_rays}</g>
    <!-- acantilados y rocas -->
    <path d="M60,196 L94,190 L120,204 L132,228 L118,250 L96,262 L60,270z" fill="{RELIEF}" stroke-width="2.2" filter="url(#{uid}-relieve)"/>
    <path d="M86,206 l16,8 M98,226 l18,2 M84,246 l20,-6" stroke-width="1.5" fill="none"/>
    <path d="M150,238 q8,-10 18,-2 q6,6 -2,8z" fill="{RELIEF}" stroke-width="1.6"/>
    <!-- mar -->
    <g fill="none" stroke-width="1.9" filter="url(#{uid}-relieve)">{waves}</g>
    <path d="M118,284 q30,-18 60,-4 q30,12 64,-6 q24,-10 44,0" fill="none" stroke-width="2.4" filter="url(#{uid}-relieve)"/>
    <!-- velero -->
    <g filter="url(#{uid}-relieve)" stroke-width="2">
      <path d="M252,236 h40 l-6,9 h-28z" fill="{RELIEF}"/>
      <path d="M272,234 V194 L292,232z" fill="{RELIEF}"/>
      <path d="M268,234 V200 L252,232z" fill="{RELIEF}"/>
    </g>
    <!-- gaviotas -->
    <g fill="none" stroke-width="1.8">
      <path d="M236,112 q5,-5 9,0 q5,-5 9,0"/><path d="M260,124 q4,-4 7,0 q4,-4 7,0"/><path d="M222,128 q3,-3 6,0 q3,-3 6,0"/>
    </g>
    <!-- palmeras -->
    <g fill="none" stroke-width="2.2" filter="url(#{uid}-relieve)">
      {palmera(128, 298, 0.9)}{palmera(148, 304, 0.7)}{palmera(268, 298, 0.9)}{palmera(288, 304, 0.65)}
    </g>
  </g>
  <text x="200" y="318" font-family="{FONT}" font-size="12.5" font-weight="700" letter-spacing="1.5" fill="{INK}" text-anchor="middle" filter="url(#{uid}-relieve)">1 GALLARDITO</text>"""
        + ring_text(uid, "arriba", "LA ISLETA · LAS PALMAS DE GRAN CANARIA", 147, 193, -13, True, 19, 1.2)
        + ring_text(uid, "abajo", "CIFP TONY GALLARDO · 0,50 €", 164, 202, 338, False, 19.5, 1.5)
        + f'\n  <g fill="{RELIEF}" stroke="{INK}" stroke-width="1" filter="url(#{uid}-relieve)">{star(*pt(160, 197.5), 5)}{star(*pt(160, -17.5), 5)}</g>'
        + shine(uid)
    )
    return svg(body, "Gallardito · reverso", "Reverso de la moneda Gallardito: el faro y la montaña de La Isleta, el mar con un velero, el sol poniente y palmeras. Las Palmas de Gran Canaria.")


# ---------------------------------------------------------------- icono
def icono():
    uid = "ic"
    return svg(
        defs(uid)
        + f"""
  <circle cx="{C}" cy="{C}" r="198" fill="url(#{uid}-canto)"/>
  <circle cx="{C}" cy="{C}" r="172" fill="url(#{uid}-cara)" stroke="#7b5c22" stroke-width="6"/>
  <circle cx="{C}" cy="{C}" r="140" fill="none" stroke="{INK_SOFT}" stroke-width="6" stroke-dasharray="2 14" stroke-linecap="round"/>
  <text x="200" y="262" font-family="{FONT}" font-size="190" font-weight="700" fill="{INK}" text-anchor="middle" filter="url(#{uid}-relieve)">G</text>"""
        + shine(uid),
        "Gallardito",
        "Icono de la moneda Gallardito.",
    )


if __name__ == "__main__":
    OUT.mkdir(parents=True, exist_ok=True)
    for name, fn in (("anverso", anverso), ("reverso", reverso), ("icono", icono)):
        p = OUT / f"gallardito-{name}.svg"
        p.write_text(fn(), encoding="utf-8")
        print("Escrito", p, p.stat().st_size, "bytes")

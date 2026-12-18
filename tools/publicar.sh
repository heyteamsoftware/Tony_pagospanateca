#!/usr/bin/env bash
# Publica Pagos Panateca en TGSERVER: /var/www/html/pagospanateca  (datos en /var/lib/tony-pagospanateca)
#
# Uso (desde Git Bash o Linux, en la carpeta del proyecto):
#   bash tools/publicar.sh                 # servidor por defecto: saturno@cifptonygallardo (Tailscale)
#   bash tools/publicar.sh usuario@host
#
# Qué hace:
#   1. Empaqueta web/ y lo sube.
#   2. Si ya había una versión: guarda copia de la web en /home/saturno/migracion/ y una copia de la base.
#   3. Sustituye la carpeta de la web (la base de datos y config.ini NO se tocan: están fuera, en /var/lib).
#   4. Permisos www-data (carpetas 2775, ficheros 664) e «init» (crea la base la primera vez, migra después).
#   5. Comprueba la dirección pública.
# No toca Apache, cron, servicios ni paquetes.
set -euo pipefail

DESTINO="${1:-saturno@cifptonygallardo}"
RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
PAQUETE="$(mktemp -t pagospanateca.XXXXXX).tgz"
URL_PUBLICA="https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/"

echo "» Empaquetando web/ …"
tar -czf "$PAQUETE" -C "$RAIZ/web" .
scp -q "$PAQUETE" "$DESTINO:/tmp/pagospanateca.tgz"
rm -f "$PAQUETE"

echo "» Instalando en $DESTINO …"
ssh "$DESTINO" 'bash -s' <<'REMOTO'
set -euo pipefail
APP=/var/www/html/pagospanateca
DATOS=/var/lib/tony-pagospanateca
SELLO=$(date +%Y%m%d-%H%M%S)

if [ -d "$APP" ]; then
  mkdir -p /home/saturno/migracion
  sudo tar -czf "/home/saturno/migracion/pagospanateca-web-$SELLO.tgz" -C /var/www/html pagospanateca
  echo "  copia de la web anterior: /home/saturno/migracion/pagospanateca-web-$SELLO.tgz"
  if [ -f "$DATOS/pagos.sqlite" ]; then
    sudo -u www-data php "$APP/app/cli.php" copia "$DATOS/copias/antes-de-publicar-$SELLO.sqlite"
  fi
fi

NUEVA=$(mktemp -d)
tar -xzf /tmp/pagospanateca.tgz -C "$NUEVA"
rm -f /tmp/pagospanateca.tgz
sudo mkdir -p "$APP"
sudo rsync -a --delete "$NUEVA"/ "$APP"/
rm -rf "$NUEVA"
sudo chown -R www-data:www-data "$APP"
sudo find "$APP" -type d -exec chmod 2775 {} +
sudo find "$APP" -type f -exec chmod 664 {} +

sudo install -d -o www-data -g www-data -m 770 "$DATOS"
sudo -u www-data php "$APP/app/cli.php" init
sudo -u www-data php "$APP/app/cli.php" verificar || true
REMOTO

echo "» Comprobando $URL_PUBLICA …"
codigo() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
echo "  portada (302 a entrar):  $(codigo "$URL_PUBLICA")"
echo "  entrar.html (200):       $(codigo "${URL_PUBLICA}entrar.html")"
echo "  api/public/info (200):   $(codigo "${URL_PUBLICA}api/public/info")"
echo "  app/ protegido (404):    $(codigo "${URL_PUBLICA}app/schema.sql")"
echo "Hecho."

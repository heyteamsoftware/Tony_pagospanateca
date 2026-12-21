# Pagos Panateca · Gallarditos

Monedero cerrado para la cafetería Panateca del CIFP Tony Gallardo. Sustituye al efectivo: **1 Gallardito (G) = 0,50 €**.

- **Clientes** (alumnado y personal): escanean el QR de la barra, entran con usuario o correo y PIN de 4 cifras, ven su saldo y envían Gallarditos a la barra. También pueden pedir su propia recarga escaneando el QR de Jefatura, sin que nadie tenga que buscarlos.
- **Cafetería**: pantalla en tiempo real con los pagos que llegan (nombre, importe y código de 3 cifras) para confirmar o rechazar; resumen del día.
- **Administración (Jefatura)**: altas, datos, PIN, recargas tras cobrar el efectivo, límites diarios, devoluciones, movimientos, auditoría y comprobación de integridad.

Dirección: **https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/** (en la red del centro: https://172.30.61.200/pagospanateca/).

La arquitectura, el esquema de la base de datos, la API y las medidas de seguridad están en [docs/ARQUITECTURA.md](docs/ARQUITECTURA.md).

---

## Puesta en marcha en TG Server

Requisitos (ya presentes en TGSERVER): Apache 2.4 con `AllowOverride All`, `mod_rewrite` y `mod_headers`; PHP 8.2+ con `pdo_sqlite`, `sodium` y `mbstring`.

### 1. Publicar

Desde la carpeta del proyecto, en Git Bash:

```bash
bash tools/publicar.sh
```

Sube `web/` a `/var/www/html/pagospanateca/`, ajusta permisos a `www-data`, crea `/var/lib/tony-pagospanateca/` e inicializa la base (`cli.php init`). Si ya había una versión, antes guarda la web en `/home/saturno/migracion/` y una copia de la base en `/var/lib/tony-pagospanateca/copias/`. La base y `config.ini` nunca se sobrescriben.

<details><summary>A mano, sin el script</summary>

```bash
sudo rsync -a --delete web/ /var/www/html/pagospanateca/
sudo chown -R www-data:www-data /var/www/html/pagospanateca
sudo install -d -o www-data -g www-data -m 770 /var/lib/tony-pagospanateca
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php init
```
</details>

`init` crea `/var/lib/tony-pagospanateca/config.ini` con un `PIN_PEPPER` aleatorio. **Guarda una copia de ese fichero en lugar seguro**: sin él ningún PIN es válido. El resto de ajustes (valor del G, límites, caducidad, bloqueos) se cambian en ese mismo fichero; ver la tabla en la arquitectura.

### 2. Crear el primer administrador y la cuenta de la barra

En el servidor (la contraseña se teclea sin que se vea; mínimo 10 caracteres; si se deja vacía se genera una provisional):

```bash
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php crear-admin jefatura "Jefatura de Estudios" jefatura@correo.del.centro
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php crear-cafeteria barra "Barra Panateca"
```

Más cuentas de barra o de Jefatura pueden crearse después desde el panel de Administración (pestaña Usuarios).

### 3. QR y cartel

Hay dos QR distintos, ambos **estáticos** (apuntan siempre a la misma dirección) y descargables también desde el panel de Administración → QR:

- **QR de la barra** (`web/assets/img/qr-pagospanateca.svg`/`.png`): para la barra. Abre **`/pagospanateca/cartel-qr.html`** e imprime en A4.
- **QR de recarga** (`web/assets/img/qr-recargar.svg`/`.png`): para el mostrador de Jefatura. Lleva a `recargar.html`; el cliente lo escanea con su propio móvil y pide la recarga sin que nadie lo busque en Usuarios.
- Si cambia la dirección, hay que regenerar los dos y volver a publicar:
  ```bash
  python tools/generar-qr.py https://nueva.direccion/pagospanateca/
  python tools/generar-qr.py https://nueva.direccion/pagospanateca/recargar.html qr-recargar
  ```

### 4. Preparar la barra

En la tableta o el ordenador de la barra, abre la dirección, entra con la cuenta de cafetería y deja la pantalla abierta (la sesión dura 14 h). Activa el sonido con el botón 🔔 para oír los avisos.

### 5. Día a día

| Quién | Qué |
|---|---|
| Jefatura | Activa las cuentas que se registran desde el QR (quedan pendientes), cobra el efectivo y **recarga** desde la ficha del usuario. Reinicia PIN y desbloquea cuentas. |
| Cliente | Escanea el QR → elige importe → «Enviar a la barra» → enseña el código de 3 cifras. |
| Barra | Comprueba nombre y código → **Confirmar** (descuenta) o **Rechazar** (libera). Los pagos sin respuesta caducan a los 10 min sin cobrar. |
| Jefatura | Si hubo un cobro erróneo o duplicado: Movimientos → **Devolver** (total o parcial, con motivo). Todo queda en la auditoría. |
| Cliente | O bien: escanea el QR de recarga → elige cuánto compra con el efectivo que lleva → «Pedir recarga en Jefatura» → enseña el código de 3 cifras. |
| Jefatura | Lo ve al instante en Administración → pestaña **Recargas** (con aviso sonoro) → **Confirmar** (puede ajustar el importe si el cliente llevaba otra cantidad) o **Rechazar**. Las solicitudes sin respuesta caducan a los 20 min sin abonar nada. |

Comandos útiles en el servidor:

```bash
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php verificar          # cadena de auditoría y saldos
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php desbloquear <usuario>
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php reiniciar-clave <usuario>
sudo -u www-data php /var/www/html/pagospanateca/app/cli.php copia               # copia manual
```

Copias: la app hace una copia diaria automática en `/var/lib/tony-pagospanateca/copias/` (se guardan 30 días). La carpeta `/var/lib/tony-*` entra además en la copia semanal del servidor.

---

## Desarrollo local (Windows)

Con PHP 8.5 instalado (`winget install PHP.PHP.NTS.8.5`):

```powershell
php -c dev/php-local.ini web/app/cli.php init          # con $env:PG_DATA_DIR = "$PWD\dev-data"
powershell -File dev/servir.ps1                          # http://localhost:8765/
```

Pruebas de extremo a extremo (arrancan 4 servidores PHP sobre una base temporal y prueban roles, bloqueos, pagos simultáneos, reversiones e integridad):

```powershell
$env:PYTHONIOENCODING = 'utf-8'; python tests/test_api.py
```

La moneda (`web/assets/img/gallardito-*.svg`) se genera con `python tools/generar-moneda.py`; la versión 3D está en `/pagospanateca/moneda.html`.

## Pendiente de revisar por el centro

- Los textos de [privacidad](web/privacidad.html) y [términos](web/terminos.html) (responsable del tratamiento, contacto, devolución del saldo sobrante al final de curso).
- `robots.txt` solo tiene efecto en la raíz del dominio; la app ya envía `noindex` en todas sus respuestas.

# Pagos Panateca · Arquitectura

Sistema de pago cerrado para la cafetería Panateca del CIFP Tony Gallardo con la moneda interna **Gallardito** (1 G = 0,50 €).

## Decisiones

| Tema | Elección | Por qué |
|---|---|---|
| Servidor | Apache 2.4 + PHP 8.5 (mod_php) de TGSERVER | Ya está instalado; se despliega copiando una carpeta, sin servicios ni puertos nuevos. |
| Base de datos | SQLite en modo WAL, `synchronous=FULL` | ACID, sin usuario de MariaDB que crear; con `BEGIN IMMEDIATE` todas las escrituras se serializan, de sobra para una cafetería. Va en `/var/lib/tony-*`, que ya entra en la copia semanal del servidor. |
| Tiempo real | Sondeo cada 1,5 s con número de versión | WebSockets necesitaría un servicio Node y tocar Apache. El sondeo devuelve `changed:false` si no hay novedades (consulta barata). |
| Dinero | Enteros de Gallarditos | Nunca hay decimales ni redondeos: los euros solo se muestran. |
| Sesiones | Propias, en la base (token aleatorio; se guarda su SHA-256) | Las sesiones de PHP del servidor se comparten con otras apps y se borran a los 24 min. Así el QR deja entrar al cliente sin teclear durante 30 días y Jefatura puede cerrarlas. |
| Frontend | HTML + CSS + JavaScript sin librerías ni compilación | Rápido en móviles modestos, sin dependencias externas y compatible con una CSP estricta (`script-src 'self'`). |

## Carpetas

```
Tony_PagoGallardito/
├── web/                      ← lo que se publica en /var/www/html/pagospanateca/
│   ├── .htaccess             HTTPS, cabeceras de seguridad, CSP, reescrituras, bloqueos
│   ├── index.php             puerta del QR: sin sesión → entrar; con sesión → su panel
│   ├── entrar.html           inicio de sesión y registro
│   ├── app.html              monedero del cliente (móvil)
│   ├── recargar.html         pedir una recarga desde el QR de Jefatura (móvil)
│   ├── barra.html            pantalla de la cafetería en tiempo real
│   ├── admin.html            panel de Administración (incluye la cola de recargas)
│   ├── moneda.html           la moneda en 2D y 3D
│   ├── cartel-qr.html        cartel A4 con el QR para imprimir
│   ├── privacidad.html, terminos.html, 404.html, robots.txt, sitemap.xml, site.webmanifest
│   ├── api/index.php         controlador frontal de la API
│   ├── app/                  código interno (Apache lo deniega)
│   │   ├── bootstrap.php, routes.php, schema.sql, cli.php, config.ini.example
│   │   └── lib/  Core.php (config, BD, HTTP, validación) · Security.php (auditoría, PIN, sesiones)
│   │             Ledger.php (pagos, recargas, reversiones) · Users.php (usuarios, copias)
│   └── assets/  css, js, fuentes, iconos e imágenes (moneda SVG, QR, logo)
├── tools/   generar-moneda.py · generar-qr.py (QR de barra y de recarga) · publicar.sh
├── tests/   test_api.py (86 comprobaciones de extremo a extremo, con concurrencia)
├── dev/     servidor local (router.php, servir.ps1, php-local.ini) y plantillas de imágenes
└── docs/    este documento y la imagen de referencia de la moneda
```

Fuera de la web, en el servidor: `/var/lib/tony-pagospanateca/` con `config.ini` (incluye la «pimienta» de los PIN), `pagos.sqlite` y `copias/` (una copia diaria automática, 30 días).

## Variables de configuración

Se leen de `/var/lib/tony-pagospanateca/config.ini` (plantilla: `web/app/config.ini.example`). Cualquiera puede sobrescribirse con la variable de entorno `PG_<CLAVE>`. La carpeta de datos se cambia con `PG_DATA_DIR` (en `.htaccess` con `SetEnv`).

| Clave | Por defecto | Para qué |
|---|---|---|
| `PIN_PEPPER` | (la genera `cli.php init`) | Secreto que se mezcla con cada PIN. **No cambiarlo nunca** y guardarlo en las copias. |
| `EUR_PER_G` | 0.5 | Valor del Gallardito. |
| `PUBLIC_URL` | https://cifptonygallardo.sargo-kanyu.ts.net/pagospanateca/ | Dirección del QR. |
| `PAYMENT_EXPIRY_MIN` | 10 | Minutos que espera un pago en barra antes de caducar. |
| `RECHARGE_EXPIRY_MIN` | 20 | Minutos que espera una solicitud de recarga en Jefatura antes de caducar. |
| `MAX_PAYMENT_G` / `MAX_RECHARGE_G` | 40 / 400 | Topes por operación. |
| `DEFAULT_DAILY_LIMIT_G` | 20 | Límite diario de las cuentas nuevas (0 = sin límite). |
| `LOGIN_MAX_FAILS` / `LOGIN_WINDOW_MIN` / `LOCK_MIN` | 4 / 60 / 60 | Bloqueo tras 4 fallos en 1 hora, durante 1 hora. |
| `IP_MAX_FAILS` / `IP_WINDOW_MIN` | 25 / 15 | Freno por conexión (evita probar PIN contra muchas cuentas). |
| `SESSION_DAYS_USER` / `SESSION_HOURS_CAFE` / `SESSION_HOURS_ADMIN` / `ADMIN_IDLE_MIN` | 30 / 14 / 8 / 30 | Duración de las sesiones. |
| `ALLOW_SELF_REGISTER` / `REGISTER_MAX_PER_IP_H` | true / 5 | Registro desde el QR (queda pendiente de activar). |
| `COOKIE_SECURE` | true | Solo `false` en pruebas locales sin HTTPS. |
| `BACKUP_KEEP_DAYS` | 30 | Copias diarias que se guardan. |

## Esquema de la base de datos

Definido en [`web/app/schema.sql`](../web/app/schema.sql).

- **users**: rol (`admin` · `cafe` · `user`), estado (`pending` · `active` · `disabled`), usuario y correo únicos sin distinguir mayúsculas, nombre, grupo, `secret_hash` (Argon2id del HMAC del PIN/contraseña), `must_change_secret`, fallos y ventana de fallos, `locked_until`, `daily_limit`.
- **accounts**: `balance`, `held` (retenido por pagos pendientes), `spent_day`/`spent_date` (gastado hoy). Restricciones `CHECK`: el saldo nunca es negativo y lo retenido nunca supera al saldo.
- **payment_requests**: solicitudes desde el móvil, con estado (`pending` → `confirmed` | `rejected` | `cancelled` | `expired`; `reversed` si se devuelve entera), código de 3 cifras e `idempotency_key` única por usuario.
- **recharge_requests**: solicitudes de recarga pedidas por el propio cliente desde el QR de Jefatura, mismo ciclo de estados que `payment_requests` pero sin retener saldo (no bloquean nada hasta que Jefatura confirma).
- **transactions**: libro de movimientos **inmutable** (`recharge` +, `payment` −, `reversal` ±), con saldo resultante, quién lo hizo y a qué movimiento revierte.
- **audit_log**: registro **inmutable y encadenado** con SHA-256 (cada fila incluye el hash de la anterior): fecha, evento, quién, a quién, importe, referencia, IP y detalles.
- **sessions**, **login_attempts**, **visits**, **meta**.

Disparadores impiden `UPDATE` y `DELETE` en `transactions` y `audit_log`. Si alguien los quitara y tocara la base a mano, la comprobación de integridad del panel (o `cli.php verificar`) indica el registro alterado y si algún saldo no cuadra con sus movimientos.

## Flujo de pago (QR estático)

1. El QR lleva siempre a `…/pagospanateca/`. `index.php` mira la sesión: sin sesión → `entrar.html`; cliente → `app.html`; barra → `barra.html`; Jefatura → `admin.html`.
2. El cliente elige los Gallarditos y pulsa **Enviar a la barra**. El móvil genera una `idempotency_key` y la reutiliza en los reintentos.
3. El servidor, en una transacción: comprueba saldo disponible y límite diario, **retiene** el importe (`held`) con un `UPDATE` condicionado y crea la solicitud con un código de 3 cifras. Solo se admite un pago pendiente por cliente.
4. La barra lo ve en ≤ 1,5 s (nombre, grupo, G, €, código) con un aviso sonoro.
5. **Confirmar**: un solo `UPDATE` comprueba en ese momento que hay saldo y retención, descuenta, suma al gasto del día, y se anota el movimiento y la auditoría. Confirmar dos veces devuelve lo mismo sin cobrar otra vez.
6. **Rechazar / Cancelar / Caducar (10 min)**: se libera la retención; no se cobra nada.
7. El móvil del cliente pasa a «¡Pago confirmado!» con el saldo restante.

## Flujo de recarga (QR de Jefatura)

Pensado para no tener que buscar al cliente: él mismo pide la recarga con el efectivo que lleva.

1. En el mostrador de Jefatura hay un segundo QR, distinto del de la barra, que lleva a `recargar.html`.
2. El cliente lo escanea con su propio móvil. Si no tiene sesión abierta, entra primero (`entrar.html?next=recargar.html`, con lista blanca para evitar *open redirect*) y vuelve automáticamente a `recargar.html`.
3. Elige cuántos Gallarditos compra (con su equivalencia en €) y pulsa **Pedir recarga en Jefatura**. Se crea un `recharge_requests` pendiente con código de 3 cifras; a diferencia de un pago, **no retiene saldo** (no hay nada que retener todavía).
4. Jefatura lo ve al instante en la pestaña «Recargas» de `admin.html` (sondeo cada 1,5 s, con aviso sonoro y contador en la pestaña), con el nombre ya puesto.
5. **Confirmar** (con opción de ajustar el importe si el cliente llevaba otra cantidad): reutiliza `Ledger::recharge()` con una clave de idempotencia determinista (`solrec-<id>`), así que confirmar dos veces (doble toque) nunca abona dos veces.
6. **Rechazar / Cancelar (el propio cliente) / Caducar (20 min)**: no se abona nada.
7. El móvil del cliente, que sigue sondeando su solicitud, pasa solo a «¡Recarga hecha!» con el saldo nuevo, con una animación de moneda.

## API

Todas las rutas cuelgan de `api/`. Las escrituras exigen la cabecera `X-CSRF-Token` (se recibe al entrar o en `auth/me`) y un `Origin` del propio sitio.

| Método y ruta | Rol | Qué hace |
|---|---|---|
| `GET public/info` | — | Datos públicos (valor del G, registro abierto, visitas). |
| `POST auth/login` · `POST auth/logout` · `GET auth/me` | — | Sesión. |
| `POST auth/register` | — | Autoregistro (pendiente de activar). Antispam: campo trampa, tiempo mínimo, 5/h por IP. |
| `POST auth/change-secret` | cualquiera | Cambiar el propio PIN/contraseña. |
| `GET me/wallet` | user | Saldo, retenido, límite y pago pendiente. |
| `GET me/history` | user | Movimientos y pagos no completados. |
| `POST me/payments` | user | Enviar pago `{amount, idempotency_key}`. |
| `GET me/payments/{id}` · `POST me/payments/{id}/cancel` | user | Estado / cancelar. |
| `GET cafe/queue?v=` | cafe, admin | Cola en tiempo real. |
| `POST cafe/payments/{id}/confirm` · `…/reject` | cafe, admin | Confirmar / rechazar (idempotentes). |
| `GET cafe/summary?day=` | cafe, admin | Resumen de caja del día. |
| `GET me/recharges/pending` | user | Su solicitud de recarga pendiente, si tiene una (para retomarla al recargar la página). |
| `POST me/recharges` | user | Pedir recarga `{amount, idempotency_key}`. |
| `GET me/recharges/{id}` · `POST me/recharges/{id}/cancel` | user | Estado / cancelar. |
| `GET admin/recharge-queue?v=` | admin | Cola de recargas en tiempo real. |
| `POST admin/recharge-requests/{id}/confirm` · `…/reject` | admin | Confirmar (con importe opcional distinto) / rechazar (idempotentes). |
| `GET admin/stats` | admin | Cifras generales. |
| `GET/POST admin/users` · `GET/PATCH admin/users/{id}` | admin | Buscar, crear, ver y editar (datos, estado, límite diario). |
| `POST admin/users/{id}/reset-secret` · `…/unlock` · `…/recharge` | admin | Reiniciar PIN, desbloquear, recargar `{amount, idempotency_key, note}`. |
| `GET admin/transactions` · `GET admin/transactions.csv` | admin | Movimientos con filtros y exportación. |
| `POST admin/transactions/{id}/reverse` | admin | Devolución/anulación total o parcial `{amount?, reason, idempotency_key}`. |
| `GET admin/payment-requests?day=` · `GET admin/audit` · `GET admin/integrity` | admin | Pagos del día, auditoría y comprobación de integridad. |

## Seguridad

- PIN de 4 cifras con Argon2id sobre HMAC-SHA256 con pimienta fuera de la base; PIN triviales (1111, 1234…) rechazados; tiempo constante con usuarios inexistentes.
- Bloqueo tras 4 fallos en 1 hora (no cierra las sesiones ya abiertas del dueño, para que nadie pueda «echarle» a propósito). Freno adicional por IP. Desbloqueo por Jefatura.
- Personal (barra y Jefatura) con contraseña de 10+ caracteres; Jefatura se cierra tras 30 min sin uso.
- Cookie `HttpOnly`, `Secure`, `SameSite=Lax`, limitada a `/pagospanateca/`; token CSRF; comprobación de `Origin`.
- CSP estricta sin scripts ni estilos en línea, `X-Frame-Options: DENY`, `nosniff`, `noindex`. HTTPS forzado (y HSTS del servidor).
- `app/`, `.sqlite`, `.ini`, `.sql` y ficheros ocultos no se sirven; los datos están fuera de `/var/www`.
- Atomicidad: cada operación de dinero es una transacción `BEGIN IMMEDIATE` con `UPDATE` condicionados; idempotencia en pagos, confirmaciones, recargas y reversiones. Probado con peticiones simultáneas contra 4 procesos PHP.

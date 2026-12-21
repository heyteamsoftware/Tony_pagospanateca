"""
Pruebas de extremo a extremo de la API de Pagos Panateca.

Arranca 4 servidores PHP sobre la MISMA base SQLite (en una carpeta temporal)
para comprobar la concurrencia de verdad: dobles toques, reintentos y carreras
entre la barra y el cliente.

Uso (desde la carpeta del proyecto):
    python tests/test_api.py
Variables: PHP=ruta a php.exe (por defecto, el de winget o el del PATH)
"""
import concurrent.futures as cf
import http.cookiejar
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid
from pathlib import Path

RAIZ = Path(__file__).resolve().parent.parent
PHP = os.environ.get("PHP") or shutil.which("php") or str(
    Path(os.environ.get("LOCALAPPDATA", "")) / "Microsoft/WinGet/Packages/PHP.PHP.NTS.8.5_Microsoft.Winget.Source_8wekyb3d8bbwe/php.exe")
INI = str(RAIZ / "dev" / "php-local.ini")
PUERTOS = [8801, 8802, 8803, 8804]

ok_count = 0
fallos = []


def check(cond, msg):
    global ok_count
    if cond:
        ok_count += 1
        print("  ok  ", msg)
    else:
        fallos.append(msg)
        print("  FALLO", msg)


class Cliente:
    def __init__(self, puerto=PUERTOS[0]):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
        self.csrf = None
        self.puerto = puerto

    def req(self, metodo, ruta, cuerpo=None, puerto=None, csrf=True, crudo=False):
        url = f"http://127.0.0.1:{puerto or self.puerto}/api/{ruta}"
        data = None if cuerpo is None else json.dumps(cuerpo).encode()
        r = urllib.request.Request(url, data=data, method=metodo)
        if cuerpo is not None:
            r.add_header("Content-Type", "application/json")
        if csrf and self.csrf and metodo != "GET":
            r.add_header("X-CSRF-Token", self.csrf)
        try:
            with self.op.open(r, timeout=30) as resp:
                raw = resp.read()
                if crudo:
                    return resp.status, raw, dict(resp.headers)
                j = json.loads(raw or b"null")
                if isinstance(j, dict) and j.get("csrf"):
                    self.csrf = j["csrf"]
                return resp.status, j
        except urllib.error.HTTPError as e:
            raw = e.read()
            if crudo:
                return e.code, raw, dict(e.headers)
            try:
                return e.code, json.loads(raw)
            except Exception:
                return e.code, {"raw": raw[:200]}

    def login(self, login, secret):
        return self.req("POST", "auth/login", {"login": login, "secret": secret})


def arrancar(datos):
    env = dict(os.environ, PG_DATA_DIR=str(datos), PG_COOKIE_SECURE="false", PG_PAYMENT_EXPIRY_MIN="10")
    subprocess.run([PHP, "-c", INI, str(RAIZ / "web/app/cli.php"), "init"], env=env, check=True, capture_output=True)
    for usuario, nombre, rol, clave in (("jefa", "Jefatura Pruebas", "crear-admin", "ClaveAdmin-123"), ("barra", "Barra Pruebas", "crear-cafeteria", "ClaveBarra-123")):
        subprocess.run([PHP, "-c", INI, str(RAIZ / "web/app/cli.php"), rol, usuario, nombre],
                       env=dict(env, PG_NEW_SECRET=clave), check=True, capture_output=True)
    procs = []
    for p in PUERTOS:
        procs.append(subprocess.Popen([PHP, "-c", INI, "-S", f"127.0.0.1:{p}", "-t", str(RAIZ / "web"), str(RAIZ / "dev/router.php")],
                                      env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL))
    for p in PUERTOS:
        for _ in range(50):
            try:
                urllib.request.urlopen(f"http://127.0.0.1:{p}/api/public/info", timeout=1)
                break
            except Exception:
                time.sleep(0.1)
    return procs, env


def main():
    tmp = Path(tempfile.mkdtemp(prefix="pg-pruebas-"))
    procs, env = arrancar(tmp)
    db = tmp / "pagos.sqlite"
    try:
        pruebas(db, env)
    finally:
        for pr in procs:
            pr.terminate()
        for pr in procs:
            pr.wait()
        shutil.rmtree(tmp, ignore_errors=True)
    print(f"\n{ok_count} comprobaciones correctas, {len(fallos)} fallos")
    for f in fallos:
        print("  -", f)
    sys.exit(1 if fallos else 0)


def pruebas(db, env):
    print("\n== Acceso y roles")
    admin = Cliente()
    s, r = admin.login("jefa", "ClaveAdmin-123")
    check(s == 200 and r["user"]["role"] == "admin", "admin entra con contraseña")
    barra = Cliente()
    s, r = barra.login("BARRA", "ClaveBarra-123")
    check(s == 200 and r["user"]["role"] == "cafe", "la barra entra (usuario sin distinguir mayúsculas)")
    anon = Cliente()
    s, _ = anon.req("GET", "admin/stats")
    check(s == 401, "sin sesión no se ve la administración (401)")
    s, _ = barra.req("GET", "admin/stats")
    check(s == 403, "la barra no puede usar la administración (403)")

    print("\n== Alta por Administración y PIN provisional")
    s, r = admin.req("POST", "admin/users", {"role": "user", "full_name": "Ana Pérez Rodríguez", "username": "ana.perez", "email": "ana@ejemplo.test", "group_name": "1.º Cocina", "daily_limit": 10})
    check(s == 200 and r["secret"] and len(r["secret"]) == 4, "se crea cliente con PIN provisional de 4 cifras")
    ana_id, pin_prov = r["user"]["id"], r["secret"]
    s, r = admin.req("POST", "admin/users", {"role": "user", "full_name": "Otro", "username": "ANA.PEREZ"})
    check(s == 409, "no se puede repetir el usuario (409)")
    s, r = admin.req("POST", "admin/users", {"role": "user", "full_name": "X", "username": "x"})
    check(s == 422, "validación: nombre y usuario demasiado cortos (422)")

    ana = Cliente()
    s, r = ana.login("ana@ejemplo.test", pin_prov)
    check(s == 200 and r["user"]["must_change_secret"], "Ana entra por correo y debe cambiar el PIN")
    s, r = ana.req("GET", "me/wallet")
    check(s == 403 and r["error"] == "must_change_secret", "no puede usar el monedero hasta cambiar el PIN")
    s, r = ana.req("POST", "auth/change-secret", {"current": pin_prov, "new": "1234"})
    check(s == 422, "PIN débil (1234) rechazado")
    s, r = ana.req("POST", "auth/change-secret", {"current": pin_prov, "new": "4826"}, csrf=False)
    check(s == 403 and r["error"] == "csrf", "sin token CSRF no se aceptan cambios")
    s, r = ana.req("POST", "auth/change-secret", {"current": pin_prov, "new": "4826"})
    check(s == 200, "Ana cambia su PIN")
    s, r = ana.req("GET", "me/wallet")
    check(s == 200 and r["account"]["balance"] == 0, "monedero accesible, saldo 0")

    print("\n== Bloqueo: 4 fallos en 1 hora")
    s, r = admin.req("POST", "admin/users", {"role": "user", "full_name": "Beto Suárez", "username": "beto", "daily_limit": None})
    beto_id, beto_pin = r["user"]["id"], r["secret"]
    beto = Cliente()
    beto.login("beto", beto_pin)
    beto.req("POST", "auth/change-secret", {"current": beto_pin, "new": "7391"})
    intruso = Cliente()
    codigos = [intruso.login("beto", "0000")[0] for _ in range(4)]
    check(codigos[:3] == [401, 401, 401] and codigos[3] == 423, f"3 fallos → 401, el 4.º bloquea (423): {codigos}")
    s, r = intruso.login("beto", "7391")
    check(s == 423, "bloqueada: ni con el PIN correcto entra")
    s, r = beto.req("GET", "me/wallet")
    check(s == 200, "la sesión ya abierta del dueño sigue funcionando (no se le puede echar)")
    s, r = admin.req("POST", f"admin/users/{beto_id}/unlock", {})
    check(s == 200 and not r["user"]["locked"], "Administración desbloquea")
    s, r = Cliente().login("beto", "7391")
    check(s == 200, "tras desbloquear entra con su PIN")

    print("\n== Registro desde el QR")
    nuevo = Cliente()
    datos = {"full_name": "Carla Díaz Santana", "username": "carla.diaz", "email": "carla@ejemplo.test", "pin": "5938", "accept": True, "elapsed_ms": 5000}
    s, r = nuevo.req("POST", "auth/register", dict(datos, website="spam.com"))
    check(s == 422, "campo trampa relleno → rechazado (antispam)")
    s, r = nuevo.req("POST", "auth/register", dict(datos, elapsed_ms=300))
    check(s == 422, "formulario enviado demasiado rápido → rechazado (antispam)")
    s, r = nuevo.req("POST", "auth/register", datos)
    check(s == 200 and r["status"] == "pending", "registro correcto queda pendiente")
    carla_id = r["id"]
    s, r = nuevo.login("carla.diaz", "5938")
    check(s == 403 and r["error"] == "pending", "pendiente: no puede entrar hasta que Jefatura active")
    s, r = admin.req("PATCH", f"admin/users/{carla_id}", {"status": "active"})
    check(s == 200 and r["user"]["status"] == "active", "Jefatura activa la cuenta")
    s, r = nuevo.login("carla.diaz", "5938")
    check(s == 200, "Carla ya puede entrar")

    print("\n== Recargas (idempotentes)")
    clave = str(uuid.uuid4())
    s1, r1 = admin.req("POST", f"admin/users/{ana_id}/recharge", {"amount": 20, "idempotency_key": clave, "note": "10 € efectivo"})
    s2, r2 = admin.req("POST", f"admin/users/{ana_id}/recharge", {"amount": 20, "idempotency_key": clave, "note": "10 € efectivo"})
    check(s1 == 200 and s2 == 200 and r2["replayed"] and r2["account"]["balance"] == 20, "doble envío de la misma recarga → solo se suma una vez (20 G)")
    s, r = ana.req("POST", f"admin/users/{ana_id}/recharge", {"amount": 50, "idempotency_key": str(uuid.uuid4())})
    check(s == 403, "un cliente no puede recargarse (403)")
    s, r = admin.req("POST", f"admin/users/{ana_id}/recharge", {"amount": 0.5, "idempotency_key": str(uuid.uuid4())})
    check(s == 422, "cantidades no enteras rechazadas")

    print("\n== Pago completo: enviar → barra → confirmar")
    s, r = ana.req("POST", "me/payments", {"amount": 30, "idempotency_key": str(uuid.uuid4())})
    check(s == 422 and r["error"] == "insufficient_funds", "no puede pagar más de su saldo")
    s, r = ana.req("POST", "me/payments", {"amount": 12, "idempotency_key": str(uuid.uuid4())})
    check(s == 422 and r["error"] == "daily_limit", "no puede superar su límite diario (10 G)")
    k = str(uuid.uuid4())
    s, r = ana.req("POST", "me/payments", {"amount": 4, "idempotency_key": k})
    check(s == 200 and r["request"]["status"] == "pending" and len(r["request"]["code"]) == 3, "solicitud de 4 G enviada con código de 3 cifras")
    pago_id = r["request"]["id"]
    s, r = ana.req("POST", "me/payments", {"amount": 4, "idempotency_key": k})
    check(s == 200 and r["replayed"] and r["request"]["id"] == pago_id, "reintento con la misma clave → misma solicitud (sin duplicar)")
    s, r = ana.req("POST", "me/payments", {"amount": 2, "idempotency_key": str(uuid.uuid4())})
    check(s == 409 and r["error"] == "already_pending", "solo un pago pendiente a la vez")
    s, r = ana.req("GET", "me/wallet")
    check(r["account"]["held"] == 4 and r["account"]["available"] == 16 and r["account"]["balance"] == 20, "el importe queda retenido (disponible 16, saldo 20)")
    s, r = barra.req("GET", "cafe/queue?v=-1")
    check(s == 200 and any(p["id"] == pago_id and p["full_name"] == "Ana Pérez Rodríguez" and p["amount"] == 4 for p in r["pending"]), "la barra ve el nombre y los Gallarditos")
    v = r["version"]
    s, r = barra.req("GET", f"cafe/queue?v={v}")
    check(s == 200 and r["changed"] is False, "sondeo sin cambios devuelve changed=false (barato)")
    s, r = ana.req("POST", f"cafe/payments/{pago_id}/confirm", {})
    check(s == 403, "el cliente no puede confirmarse su propio pago")

    # Confirmación concurrente desde 8 sitios a la vez (doble toque, reintentos...)
    def confirmar(i):
        return barra.req("POST", f"cafe/payments/{pago_id}/confirm", {}, puerto=PUERTOS[i % len(PUERTOS)])
    with cf.ThreadPoolExecutor(8) as ex:
        res = list(ex.map(confirmar, range(8)))
    estados = [s for s, _ in res]
    nuevos = [r for s, r in res if s == 200 and not r.get("replayed")]
    check(all(s == 200 for s in estados) and len(nuevos) == 1, f"8 confirmaciones simultáneas → 1 cobro real y 7 repeticiones ({estados})")
    s, r = ana.req("GET", "me/wallet")
    check(r["account"]["balance"] == 16 and r["account"]["held"] == 0 and r["account"]["spent_today"] == 4, "saldo 16, nada retenido, gastado hoy 4")
    n_tx = sqlite3.connect(db).execute("SELECT COUNT(*) FROM transactions WHERE payment_request_id = ?", (pago_id,)).fetchone()[0]
    check(n_tx == 1, "en el libro hay exactamente 1 movimiento de ese pago")
    s, r = barra.req("POST", f"cafe/payments/{pago_id}/reject", {})
    check(s == 409, "no se puede rechazar un pago ya confirmado")

    print("\n== Rechazo, cancelación y caducidad")
    s, r = ana.req("POST", "me/payments", {"amount": 3, "idempotency_key": str(uuid.uuid4())})
    s, r = barra.req("POST", f"cafe/payments/{r['request']['id']}/reject", {"reason": "No es la persona"})
    check(s == 200 and r["request"]["status"] == "rejected", "la barra rechaza")
    s, r = ana.req("GET", "me/wallet")
    check(r["account"]["available"] == 16 and r["account"]["held"] == 0, "al rechazar se libera lo retenido")
    s, r = ana.req("POST", "me/payments", {"amount": 3, "idempotency_key": str(uuid.uuid4())})
    cid = r["request"]["id"]
    s, r = ana.req("POST", f"me/payments/{cid}/cancel", {})
    check(s == 200 and r["request"]["status"] == "cancelled", "el cliente cancela su pago pendiente")
    s, r = barra.req("POST", f"cafe/payments/{cid}/confirm", {})
    check(s == 409, "no se puede confirmar un pago cancelado")
    s, r = ana.req("POST", "me/payments", {"amount": 2, "idempotency_key": str(uuid.uuid4())})
    eid = r["request"]["id"]
    con = sqlite3.connect(db)
    con.execute("UPDATE payment_requests SET created_at = datetime('now', '-11 minutes') WHERE id = ?", (eid,))
    con.commit(); con.close()
    s, r = ana.req("GET", f"me/payments/{eid}")
    check(r["request"]["status"] == "expired" and r["account"]["held"] == 0, "tras 10 min sin confirmar caduca y se libera")

    print("\n== Carrera: varios pagos a la vez desde el mismo móvil")
    def pagar(i):
        return beto.req("POST", "me/payments", {"amount": 1, "idempotency_key": str(uuid.uuid4())}, puerto=PUERTOS[i % len(PUERTOS)])
    admin.req("POST", f"admin/users/{beto_id}/recharge", {"amount": 3, "idempotency_key": str(uuid.uuid4())})
    with cf.ThreadPoolExecutor(6) as ex:
        res = list(ex.map(pagar, range(6)))
    ok = [r for s, r in res if s == 200]
    check(len(ok) == 1, f"6 envíos simultáneos → solo 1 solicitud ({[s for s, _ in res]})")
    s, r = beto.req("GET", "me/wallet")
    check(r["account"]["held"] == 1, "retención correcta (1 G)")
    barra.req("POST", f"cafe/payments/{ok[0]['request']['id']}/confirm", {})

    print("\n== Reversiones (solo Administración)")
    s, r = admin.req("GET", f"admin/transactions?user_id={ana_id}&type=payment")
    pago_tx = r["rows"][0]["id"]
    s, r = barra.req("POST", f"admin/transactions/{pago_tx}/reverse", {"reason": "x", "idempotency_key": str(uuid.uuid4())})
    check(s == 403, "la barra no puede revertir")
    s, r = admin.req("POST", f"admin/transactions/{pago_tx}/reverse", {"amount": 1, "reason": "Cobro de más", "idempotency_key": str(uuid.uuid4())})
    check(s == 200 and r["tx"]["amount"] == 1, "devolución parcial de 1 G")
    kd = str(uuid.uuid4())
    s, r = admin.req("POST", f"admin/transactions/{pago_tx}/reverse", {"reason": "Cobro duplicado", "idempotency_key": kd})
    check(s == 200 and r["tx"]["amount"] == 3, "devolución del resto (3 G)")
    s, r = admin.req("POST", f"admin/transactions/{pago_tx}/reverse", {"reason": "Cobro duplicado", "idempotency_key": kd})
    check(s == 200 and r["replayed"], "repetir la misma devolución no devuelve dos veces")
    s, r = admin.req("POST", f"admin/transactions/{pago_tx}/reverse", {"reason": "Otra vez", "idempotency_key": str(uuid.uuid4())})
    check(s == 409, "no se puede devolver más de lo cobrado")
    s, r = ana.req("GET", "me/wallet")
    check(r["account"]["balance"] == 20 and r["account"]["spent_today"] == 0, "saldo vuelve a 20 y el gasto de hoy a 0")
    s, r = admin.req("GET", f"admin/transactions?user_id={ana_id}&type=reversal")
    rev = r["rows"][0]["id"]
    s, r = admin.req("POST", f"admin/transactions/{rev}/reverse", {"reason": "revertir", "idempotency_key": str(uuid.uuid4())})
    check(s == 422, "una reversión no se puede revertir")
    s, r = admin.req("GET", f"admin/transactions?user_id={ana_id}&type=recharge")
    rec = r["rows"][0]["id"]
    s, r = ana.req("POST", "me/payments", {"amount": 5, "idempotency_key": str(uuid.uuid4())})
    s, r = admin.req("POST", f"admin/transactions/{rec}/reverse", {"reason": "recarga equivocada", "idempotency_key": str(uuid.uuid4())})
    check(s == 422, "no se anula una recarga si parte está retenida/gastada")
    s, r = admin.req("POST", f"admin/transactions/{rec}/reverse", {"amount": 15, "reason": "recarga equivocada", "idempotency_key": str(uuid.uuid4())})
    check(s == 200 and r["tx"]["amount"] == -15, "anulación parcial de la recarga dentro del disponible")

    print("\n== Solicitud de recarga por QR (el cliente la pide, Jefatura la confirma)")
    s, r = ana.req("GET", "me/recharges/pending")
    check(s == 200 and r["request"] is None, "sin solicitud de recarga pendiente al empezar")
    base = ana.req("GET", "me/wallet")[1]["account"]["balance"]
    k = str(uuid.uuid4())
    s, r = ana.req("POST", "me/recharges", {"amount": 10, "idempotency_key": k})
    check(s == 200 and r["request"]["status"] == "pending" and len(r["request"]["code"]) == 3, "Ana pide 10 G, queda pendiente con código de 3 cifras")
    rec_id = r["request"]["id"]
    s, r = ana.req("POST", "me/recharges", {"amount": 10, "idempotency_key": k})
    check(s == 200 and r["replayed"] and r["request"]["id"] == rec_id, "reintento con la misma clave → la misma solicitud")
    s, r = ana.req("POST", "me/recharges", {"amount": 5, "idempotency_key": str(uuid.uuid4())})
    check(s == 409 and r["error"] == "already_pending", "solo una solicitud de recarga pendiente a la vez")
    s, r = ana.req("POST", "me/recharges", {"amount": 0, "idempotency_key": str(uuid.uuid4())})
    check(s == 422, "no se puede pedir 0 G")
    s, r = barra.req("GET", "admin/recharge-queue?v=-1")
    check(s == 403, "la barra no ve la cola de recargas de Jefatura")
    s, r = admin.req("GET", "admin/recharge-queue?v=-1")
    check(s == 200 and any(p["id"] == rec_id and p["full_name"] == "Ana Pérez Rodríguez" and p["amount"] == 10 for p in r["pending"]), "Jefatura ve el nombre y los Gallarditos pedidos, sin tener que buscarla")

    # Doble confirmación simultánea (doble toque en la pantalla de Jefatura).
    def confirmar_recarga(i):
        return admin.req("POST", f"admin/recharge-requests/{rec_id}/confirm", {"amount": 12}, puerto=PUERTOS[i % len(PUERTOS)])
    with cf.ThreadPoolExecutor(8) as ex:
        res = list(ex.map(confirmar_recarga, range(8)))
    estados = [s for s, _ in res]
    nuevos = [r for s, r in res if s == 200 and not r.get("replayed")]
    check(all(s == 200 for s in estados) and len(nuevos) == 1, f"8 confirmaciones simultáneas con importe ajustado (12 G) → 1 abono real y 7 repeticiones ({estados})")
    s, r = ana.req("GET", "me/wallet")
    check(r["account"]["balance"] == base + 12, "se abonan los 12 G ajustados, no los 10 pedidos")
    s, r = ana.req("GET", "me/recharges/pending")
    check(s == 200 and r["request"] is None, "ya no queda pendiente tras confirmarse")
    base += 12

    print("\n== Recarga rechazada y cancelada")
    s, r = ana.req("POST", "me/recharges", {"amount": 8, "idempotency_key": str(uuid.uuid4())})
    rid2 = r["request"]["id"]
    s, r = ana.req("POST", f"admin/recharge-requests/{rid2}/reject", {"reason": "x"})
    check(s == 403, "el cliente no puede rechazarse su propia solicitud")
    s, r = admin.req("POST", f"admin/recharge-requests/{rid2}/reject", {"reason": "No llevaba suficiente efectivo"})
    check(s == 200 and r["request"]["status"] == "rejected", "Jefatura rechaza la recarga")
    s, r = admin.req("POST", f"admin/recharge-requests/{rid2}/confirm", {})
    check(s == 409, "no se puede confirmar una recarga ya rechazada")
    s, r = ana.req("POST", "me/recharges", {"amount": 6, "idempotency_key": str(uuid.uuid4())})
    rid3 = r["request"]["id"]
    s, r = ana.req("POST", f"me/recharges/{rid3}/cancel", {})
    check(s == 200 and r["request"]["status"] == "cancelled", "el cliente cancela su propia solicitud de recarga")
    s, r = ana.req("GET", f"me/recharges/{rid3}")
    check(r["account"]["balance"] == base, "cancelar una solicitud de recarga no cambia el saldo (nunca retuvo nada)")

    print("\n== Caducidad de la solicitud de recarga")
    s, r = ana.req("POST", "me/recharges", {"amount": 9, "idempotency_key": str(uuid.uuid4())})
    rid4 = r["request"]["id"]
    con = sqlite3.connect(db)
    con.execute("UPDATE recharge_requests SET created_at = datetime('now', '-21 minutes') WHERE id = ?", (rid4,))
    con.commit(); con.close()
    s, r = ana.req("GET", f"me/recharges/{rid4}")
    check(r["request"]["status"] == "expired" and r["account"]["balance"] == base, "tras 20 min sin atenderla, caduca sola (y no se abona nada)")

    print("\n== Desactivar cuenta libera pagos pendientes")
    s, r = admin.req("PATCH", f"admin/users/{ana_id}", {"status": "disabled"})
    s, r = admin.req("GET", f"admin/users/{ana_id}")
    check(r["account"]["held"] == 0, "al desactivar se cancelan sus pagos pendientes")
    s, r = ana.req("GET", "me/wallet")
    check(s == 401, "su sesión deja de valer")
    s, r = admin.req("PATCH", "admin/users/1", {"status": "disabled"})
    check(s == 422, "Administración no puede desactivarse a sí misma")

    print("\n== Integridad y auditoría inmutable")
    s, r = admin.req("GET", "admin/integrity")
    check(s == 200 and r["audit_chain"]["ok"] and r["balances"]["ok"], f"cadena de auditoría y saldos correctos ({r['audit_chain']['rows']} registros)")
    con = sqlite3.connect(db)
    for sql in ("UPDATE audit_log SET amount = 999 WHERE id = 5", "DELETE FROM transactions WHERE id = 1", "UPDATE transactions SET amount = 999 WHERE id = 1"):
        try:
            con.execute(sql); con.commit(); bloqueado = False
        except sqlite3.DatabaseError:
            bloqueado = True
        check(bloqueado, f"la base impide: {sql.split(' WHERE')[0]}")
    # Manipulación saltándose los disparadores → la verificación lo detecta.
    con.execute("DROP TRIGGER audit_no_update")
    con.execute("UPDATE audit_log SET amount = 999 WHERE id = 5")
    con.commit(); con.close()
    s, r = admin.req("GET", "admin/integrity")
    check(s == 200 and not r["audit_chain"]["ok"] and r["audit_chain"]["broken_at"] == 5, "si alguien altera la auditoría a mano, se detecta en qué registro")

    s, r = admin.req("GET", "admin/audit?event=payment_confirmed")
    check(s == 200 and r["total"] >= 2, "la auditoría lista los pagos confirmados")
    s, raw, cab = admin.req("GET", "admin/transactions.csv", crudo=True)
    check(s == 200 and "text/csv" in cab.get("Content-Type", "") and b"gallarditos" in raw, "exporta movimientos en CSV")
    s, r = barra.req("GET", "cafe/summary")
    check(s == 200 and r["payments"] >= 2, f"resumen del día de la barra ({r.get('payments')} pagos, neto {r.get('net_g')} G)")

    print("\n== Ficheros que no se sirven")
    for ruta in ("app/schema.sql", "app/lib/Core.php", "app/cli.php"):
        try:
            urllib.request.urlopen(f"http://127.0.0.1:{PUERTOS[0]}/{ruta}", timeout=5)
            check(False, f"/{ruta} no debería servirse")
        except urllib.error.HTTPError as e:
            check(e.code == 404, f"/{ruta} → {e.code}")


if __name__ == "__main__":
    main()

/* Pedir una recarga desde el QR de Jefatura: el cliente indica cuántos Gallarditos
   compra con el efectivo que lleva y queda a la vista de Jefatura al instante. */
(function () {
  'use strict';
  var PG = window.PG, $ = PG.$, h = PG.h;
  var usuario = null;
  var MAX = 400;

  function cantidad() {
    var n = parseInt($('#cantidad').value, 10);
    return isNaN(n) ? 0 : n;
  }
  function equivalencia() {
    var n = cantidad();
    if (n < 1) return 'Indica una cantidad';
    return PG.gTexto(n) + ' = ' + PG.euros(n) + ' en efectivo';
  }
  function ponerCantidad(n) {
    n = Math.max(1, Math.min(MAX, n | 0));
    $('#cantidad').value = n;
    PG.$$('#rapidas button').forEach(function (b) { b.setAttribute('aria-pressed', String(+b.dataset.g === n)); });
    $('#equivale').textContent = equivalencia();
  }

  async function pedir() {
    var err = $('#error-recarga');
    err.hidden = true;
    var n = cantidad();
    if (n < 1) { err.textContent = 'Indica cuántos Gallarditos vas a recargar.'; err.hidden = false; return; }
    if (n > MAX) { err.textContent = 'El máximo por recarga es de ' + MAX + ' Gallarditos.'; err.hidden = false; return; }

    var b = $('#pedir');
    var prog = $('#progreso-envio');
    b.disabled = true; b.hidden = true; prog.hidden = false;
    var empezo = Date.now();
    var clave = PG.uuid();
    var r = null, ultimoError = null;
    for (var intento = 0; intento < 3 && !r; intento++) {
      try {
        r = await PG.api('POST', 'me/recharges', { amount: n, idempotency_key: clave });
      } catch (ex) {
        ultimoError = ex;
        if (ex.status !== 0 && ex.status !== 503) break;
        await new Promise(function (ok) { setTimeout(ok, 800 * (intento + 1)); });
      }
    }
    var falta = 700 - (Date.now() - empezo);
    if (falta > 0) await new Promise(function (ok) { setTimeout(ok, falta); });
    b.disabled = false; b.hidden = false; prog.hidden = true;
    if (!r) {
      if (ultimoError && ultimoError.code === 'already_pending') { esperar(ultimoError.data.request_id); return; }
      err.textContent = ultimoError ? ultimoError.message : 'No se pudo enviar.'; err.hidden = false;
      return;
    }
    esperar(r.request.id, r.request);
  }

  /** Pantalla de espera: muestra nombre, importe y código hasta que Jefatura responde. */
  function esperar(id, solicitud) {
    var d = PG.dialogo('<div id="espera-rec"></div>', { fijo: true });
    var caja = $('#espera-rec', d.caja);
    var fin = false, fallosRed = 0;

    function pintar(s, cuenta) {
      if (s.status === 'pending') {
        caja.innerHTML =
          '<p class="saldo__etiqueta">Enseña esta pantalla en Jefatura</p>' +
          '<h2>' + h(usuario.full_name) + '</h2>' +
          '<p class="estado-pago__cifra">' + s.amount + ' <small>G</small></p>' +
          '<p class="saldo__euros">' + PG.euros(s.amount) + ' en efectivo</p>' +
          '<p class="peq gris mb0">Código de verificación</p>' +
          '<div class="estado-pago__codigo">' + h(s.code) + '</div>' +
          '<div class="girando" aria-hidden="true"></div>' +
          '<p aria-live="polite">Esperando a que Jefatura lo confirme…</p>' +
          '<button class="boton boton--suave boton--bloque" type="button" id="cancelar-rec">Cancelar esta solicitud</button>';
        $('#cancelar-rec', caja).addEventListener('click', async function () {
          this.disabled = true;
          try { var r = await PG.api('POST', 'me/recharges/' + id + '/cancel', {}); pintar(r.request); }
          catch (ex) { PG.tostada(ex.message, 'error'); this.disabled = false; }
        });
        return;
      }
      fin = true;
      var ok = s.status === 'confirmed';
      var motivos = { rejected: 'Jefatura ha rechazado la solicitud.', cancelled: 'Has cancelado la solicitud.', expired: 'La solicitud ha caducado porque nadie la atendió a tiempo.' };
      caja.innerHTML =
        (ok ? '<div class="saldo__moneda"><div id="moneda-rec-ok"></div></div><h2><span class="estado-pago__marca" aria-hidden="true">✓</span> ¡Recarga hecha!</h2>'
            : '<div class="estado-pago__no" aria-hidden="true">✕</div><h2>Recarga no realizada</h2>') +
        '<p class="estado-pago__cifra">' + s.amount + ' <small>G</small></p>' +
        '<p class="saldo__euros">' + PG.euros(s.amount) + '</p>' +
        (ok ? '<p role="status">Ya tienes <strong>' + (cuenta ? cuenta.available : '') + ' G</strong> (' + (cuenta ? PG.euros(cuenta.available) : '') + ') en tu monedero.</p>'
            : '<p role="alert">' + h(motivos[s.status] || '') + (s.reject_reason && s.status === 'rejected' ? ' Motivo: ' + h(s.reject_reason) : '') + '</p>') +
        '<a class="boton boton--primario boton--bloque" href="app.html">Ir a mi monedero</a>' +
        (ok ? '' : '<button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Volver a pedir</button>');
      if (ok) {
        var m = window.Moneda3D.montar(PG.$('#moneda-rec-ok', caja), { tam: 120, girar: true, interactiva: false });
        m.celebrar();
      }
      if (ok && navigator.vibrate) navigator.vibrate([60, 40, 60]);
    }

    async function sondear() {
      if (fin) return;
      try {
        var r = await PG.api('GET', 'me/recharges/' + id);
        fallosRed = 0;
        pintar(r.request, r.account);
      } catch (ex) {
        fallosRed++;
        if (fallosRed === 3) PG.tostada('Sin conexión: seguimos esperando la confirmación…', 'error', 3000);
      }
      if (!fin) setTimeout(sondear, document.hidden ? 4000 : 1500);
    }
    if (solicitud) pintar(solicitud);
    sondear();
  }

  document.addEventListener('DOMContentLoaded', async function () {
    usuario = await PG.sesion(['user']);
    $('#nombre').textContent = usuario.full_name;
    PG.alObligarCambio = function () { PG.cambiarSecreto(usuario, true); };
    if (usuario.must_change_secret) { PG.cambiarSecreto(usuario, true); return; }
    PG.pie();

    $('#rapidas').innerHTML = [10, 20, 30, 40, 60, 80].map(function (n) {
      return '<button type="button" data-g="' + n + '" aria-pressed="false">' + PG.euros(n) + '<span>' + n + ' G</span></button>';
    }).join('');
    PG.$$('#rapidas button').forEach(function (b) { b.addEventListener('click', function () { ponerCantidad(+b.dataset.g); }); });
    $('#menos').addEventListener('click', function () { ponerCantidad(cantidad() - 1); });
    $('#mas').addEventListener('click', function () { ponerCantidad(cantidad() + 1); });
    $('#cantidad').addEventListener('input', function () { $('#equivale').textContent = equivalencia(); });
    $('#cantidad').max = MAX;
    $('#pedir').addEventListener('click', pedir);
    ponerCantidad(10);

    try {
      var p = await PG.api('GET', 'me/recharges/pending');
      if (p.request) esperar(p.request.id, p.request); // retoma una solicitud que quedó a medias
    } catch (e) { /* sin sesión u otro fallo: ya lo habrá gestionado PG.api */ }
  });
})();

/* Panel del cliente: saldo en tiempo real, pago a la barra e historial. */
(function () {
  'use strict';
  var PG = window.PG, $ = PG.$, h = PG.h;
  var usuario = null, cuenta = null, moneda = null;
  var MAX = 40;
  var sondeoSaldo = null, avisoRecargaTimer = null;

  /** Muestra un momento la barra de "recibiendo saldo" (recarga o devolución mientras el monedero está abierto). */
  function avisarRecarga() {
    var av = $('#aviso-recarga');
    av.hidden = false;
    clearTimeout(avisoRecargaTimer);
    avisoRecargaTimer = setTimeout(function () { av.hidden = true; }, 1600);
  }

  function pintarSaldo(c) {
    if (cuenta && c.available > cuenta.available) avisarRecarga();
    cuenta = c;
    $('#saldo').textContent = c.available;
    $('#saldo-euros').textContent = '= ' + PG.euros(c.available);
    var ret = $('#det-retenido');
    ret.hidden = !c.held;
    ret.textContent = c.held ? 'Pendiente de confirmar: ' + c.held + ' G' : '';
    $('#det-limite').textContent = c.daily_limit === null
      ? 'Sin límite diario'
      : 'Límite diario: ' + c.daily_limit + ' G · hoy te quedan ' + c.remaining_today + ' G';
    $('#equivale').textContent = equivalencia();
  }

  function cantidad() {
    var n = parseInt($('#cantidad').value, 10);
    return isNaN(n) ? 0 : n;
  }
  function equivalencia() {
    var n = cantidad();
    if (n < 1) return 'Indica una cantidad';
    return PG.gTexto(n) + ' = ' + PG.euros(n);
  }
  function ponerCantidad(n) {
    n = Math.max(1, Math.min(MAX, n | 0));
    $('#cantidad').value = n;
    PG.$$('#rapidas button').forEach(function (b) { b.setAttribute('aria-pressed', String(+b.dataset.g === n)); });
    $('#equivale').textContent = equivalencia();
  }

  async function cargarMonedero() {
    var r = await PG.api('GET', 'me/wallet');
    pintarSaldo(r.account);
    return r;
  }

  // ------------------------------------------------------------ pagar
  async function enviar() {
    var err = $('#error-pago');
    err.hidden = true;
    var n = cantidad();
    if (n < 1) { err.textContent = 'Indica cuántos Gallarditos vas a pagar.'; err.hidden = false; return; }
    if (n > MAX) { err.textContent = 'El máximo por pago es de ' + MAX + ' Gallarditos.'; err.hidden = false; return; }
    if (cuenta && n > cuenta.available) { err.textContent = 'No tienes saldo suficiente: te quedan ' + cuenta.available + ' G (' + PG.euros(cuenta.available) + ').'; err.hidden = false; return; }
    if (cuenta && cuenta.remaining_today !== null && n > cuenta.remaining_today) { err.textContent = 'Superas tu límite diario: hoy solo puedes gastar ' + cuenta.remaining_today + ' G más.'; err.hidden = false; return; }

    var b = $('#enviar');
    var prog = $('#progreso-envio');
    b.disabled = true; b.hidden = true; prog.hidden = false;
    var empezo = Date.now();
    // Misma clave en los reintentos: si la red falla a mitad, no se duplica el pago.
    var clave = PG.uuid();
    var r = null, ultimoError = null;
    for (var intento = 0; intento < 3 && !r; intento++) {
      try {
        r = await PG.api('POST', 'me/payments', { amount: n, idempotency_key: clave });
      } catch (ex) {
        ultimoError = ex;
        if (ex.status !== 0 && ex.status !== 503) break; // solo se reintenta si no hubo respuesta
        await new Promise(function (ok) { setTimeout(ok, 800 * (intento + 1)); });
      }
    }
    // Se deja la barra un mínimo de tiempo visible: aunque la red vaya rápida, se nota que algo se está enviando.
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

  /** Pantalla de espera: muestra nombre, importe y código hasta que la barra responde. */
  function esperar(id, solicitud) {
    var d = PG.dialogo('<div id="espera"></div>', { fijo: true });
    var caja = $('#espera', d.caja);
    var fin = false, fallosRed = 0;

    function pintar(s) {
      if (s.status === 'pending') {
        caja.innerHTML =
          '<p class="saldo__etiqueta">Enseña esta pantalla en la barra</p>' +
          '<h2>' + h(usuario.full_name) + '</h2>' +
          '<p class="estado-pago__cifra">' + s.amount + ' <small>G</small></p>' +
          '<p class="saldo__euros">' + PG.euros(s.amount) + '</p>' +
          '<p class="peq gris mb0">Código de verificación</p>' +
          '<div class="estado-pago__codigo">' + h(s.code) + '</div>' +
          '<div class="girando" aria-hidden="true"></div>' +
          '<p aria-live="polite">Esperando a que la barra confirme…</p>' +
          '<button class="boton boton--suave boton--bloque" type="button" id="cancelar">Cancelar este pago</button>';
        $('#cancelar', caja).addEventListener('click', async function () {
          this.disabled = true;
          try { var r = await PG.api('POST', 'me/payments/' + id + '/cancel', {}); pintar(r.request); }
          catch (ex) { PG.tostada(ex.message, 'error'); this.disabled = false; }
        });
        return;
      }
      fin = true;
      var ok = s.status === 'confirmed';
      var motivos = { rejected: 'La barra ha rechazado el pago.', cancelled: 'Has cancelado el pago.', expired: 'El pago ha caducado porque nadie lo confirmó a tiempo.', reversed: 'El pago se ha devuelto.' };
      caja.innerHTML =
        (ok ? '<div class="saldo__moneda"><div id="moneda-ok"></div></div><h2><span class="estado-pago__marca" aria-hidden="true">✓</span> ¡Pago confirmado!</h2>'
            : '<div class="estado-pago__no" aria-hidden="true">✕</div><h2>Pago no realizado</h2>') +
        '<p class="estado-pago__cifra">' + s.amount + ' <small>G</small></p>' +
        '<p class="saldo__euros">' + PG.euros(s.amount) + '</p>' +
        (ok ? '<p role="status">Te quedan <strong>' + (cuenta ? cuenta.available : '') + ' G</strong> (' + (cuenta ? PG.euros(cuenta.available) : '') + ').</p>'
            : '<p role="alert">' + h(motivos[s.status] || '') + (s.reject_reason && s.status === 'rejected' ? ' Motivo: ' + h(s.reject_reason) : '') + ' No se te ha descontado nada.</p>') +
        '<button class="boton boton--primario boton--bloque" type="button" data-cerrar>Hecho</button>';
      PG.$('[data-cerrar]', caja).addEventListener('click', function () { d.cerrar(); cargarHistorial(); });
      if (ok) {
        var m = window.Moneda3D.montar(PG.$('#moneda-ok', caja), { tam: 120, girar: true, interactiva: false });
        m.celebrar();
      }
      if (ok && navigator.vibrate) navigator.vibrate([60, 40, 60]);
    }

    async function sondear() {
      if (fin) return;
      try {
        var r = await PG.api('GET', 'me/payments/' + id);
        fallosRed = 0;
        pintarSaldo(r.account);
        pintar(r.request);
      } catch (ex) {
        fallosRed++;
        if (fallosRed === 3) PG.tostada('Sin conexión: seguimos esperando la confirmación…', 'error', 3000);
      }
      if (!fin) setTimeout(sondear, document.hidden ? 4000 : 1500);
    }
    if (solicitud) pintar(solicitud);
    sondear();
  }

  // ------------------------------------------------------------ historial
  var nombresTipo = { recharge: 'Recarga en Jefatura', payment: 'Pago en Panateca', reversal: 'Devolución / corrección' };
  async function cargarHistorial() {
    var r = await PG.api('GET', 'me/history?limit=60');
    var ul = $('#historial');
    if (!r.movements.length) {
      ul.innerHTML = '<li class="vacio">Aún no tienes movimientos. Recarga Gallarditos en Jefatura de Estudios.</li>';
    } else {
      ul.innerHTML = r.movements.map(function (m) {
        var mas = m.amount > 0;
        var clase = m.type === 'recharge' ? 'recarga' : m.type === 'payment' ? 'pago' : 'reversion';
        var icono = m.type === 'recharge' ? '+' : m.type === 'payment' ? '−' : '↺';
        return '<li><span class="lista__icono lista__icono--' + clase + '" aria-hidden="true">' + icono + '</span>' +
          '<span class="lista__texto"><strong>' + h(nombresTipo[m.type]) + '</strong><small>' + h(PG.fecha(m.created_at)) +
          (m.note ? ' · ' + h(m.note) : '') + '</small></span>' +
          '<span class="lista__importe ' + (mas ? 'mas' : 'menos') + '">' + (mas ? '+' : '') + m.amount + ' G<small>Saldo: ' + m.balance_after + ' G</small></span></li>';
      }).join('');
    }
    var nc = $('#no-completados');
    if (r.not_completed.length) {
      var et = { rejected: 'rechazado', cancelled: 'cancelado', expired: 'caducado' };
      nc.innerHTML = '<h3 class="mt">Pagos no completados</h3><ul class="lista">' + r.not_completed.map(function (p) {
        return '<li><span class="lista__icono lista__icono--reversion" aria-hidden="true">✕</span><span class="lista__texto"><strong>' + p.amount + ' G · ' + h(et[p.status] || p.status) +
          '</strong><small>' + h(PG.fecha(p.created_at)) + (p.reject_reason ? ' · ' + h(p.reject_reason) : '') + '</small></span><span class="lista__importe gris">0 G</span></li>';
      }).join('') + '</ul>';
    } else nc.innerHTML = '';
  }

  function pestana(cual) {
    var pagar = cual === 'pagar';
    $('#tab-pagar').setAttribute('aria-selected', String(pagar));
    $('#tab-historial').setAttribute('aria-selected', String(!pagar));
    $('#panel-pagar').hidden = !pagar;
    $('#panel-historial').hidden = pagar;
    if (!pagar) cargarHistorial().catch(function (e) { PG.tostada(e.message, 'error'); });
  }

  document.addEventListener('DOMContentLoaded', async function () {
    usuario = await PG.sesion(['user']);
    $('#nombre').textContent = usuario.full_name;
    PG.alObligarCambio = function () { PG.cambiarSecreto(usuario, true); };
    if (usuario.must_change_secret) { PG.cambiarSecreto(usuario, true); return; }
    PG.pie();

    moneda = window.Moneda3D.montar($('#moneda'), { tam: 132, girar: true, velocidad: 0.4 });

    $('#rapidas').innerHTML = [1, 2, 3, 4, 5, 6].map(function (n) {
      return '<button type="button" data-g="' + n + '" aria-pressed="false">' + n + ' G<span>' + PG.euros(n) + '</span></button>';
    }).join('');
    PG.$$('#rapidas button').forEach(function (b) { b.addEventListener('click', function () { ponerCantidad(+b.dataset.g); }); });
    $('#menos').addEventListener('click', function () { ponerCantidad(cantidad() - 1); });
    $('#mas').addEventListener('click', function () { ponerCantidad(cantidad() + 1); });
    $('#cantidad').addEventListener('input', function () { $('#equivale').textContent = equivalencia(); });
    $('#cantidad').max = MAX;
    $('#enviar').addEventListener('click', enviar);
    $('#tab-pagar').addEventListener('click', function () { pestana('pagar'); });
    $('#tab-historial').addEventListener('click', function () { pestana('historial'); });
    $('#cambiar-pin').addEventListener('click', function () { PG.cambiarSecreto(usuario, false); });

    try {
      var r = await cargarMonedero();
      ponerCantidad(2);
      if (r.pending) esperar(r.pending.id, r.pending); // retoma un pago que quedó a medias
    } catch (e) { PG.tostada(e.message, 'error'); }

    // Saldo en tiempo real (por si Jefatura recarga mientras está abierto).
    sondeoSaldo = setInterval(function () {
      if (!document.hidden && !PG.$('.velo')) cargarMonedero().catch(function () {});
    }, 2000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) cargarMonedero().catch(function () {}); });
  });
})();

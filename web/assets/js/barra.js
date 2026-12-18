/* Pantalla de la barra: cola de pagos en tiempo real (sondeo cada 1,5 s). */
(function () {
  'use strict';
  var PG = window.PG, $ = PG.$, h = PG.h;
  var version = -1, vistos = {}, primeraCarga = true, sonido = true, ocupado = {};
  var fallos = 0, horaServidor = null, audio = null, avisoTimer = null;
  var nombresEstado = { confirmed: 'Cobrado', rejected: 'Rechazado', cancelled: 'Cancelado', expired: 'Caducado', reversed: 'Devuelto' };

  function pitido() {
    if (!sonido) return;
    try {
      audio = audio || new (window.AudioContext || window.webkitAudioContext)();
      [0, 0.16].forEach(function (t, i) {
        var o = audio.createOscillator(), g = audio.createGain();
        o.frequency.value = i ? 1046 : 784; o.type = 'sine';
        g.gain.setValueAtTime(0.0001, audio.currentTime + t);
        g.gain.exponentialRampToValueAtTime(0.25, audio.currentTime + t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + t + 0.14);
        o.connect(g); g.connect(audio.destination);
        o.start(audio.currentTime + t); o.stop(audio.currentTime + t + 0.15);
      });
    } catch (e) { /* sin audio */ }
  }

  function pintarCola(pendientes) {
    var cola = $('#cola');
    if (!pendientes.length) {
      cola.innerHTML = '<div class="cola-vacia"><img src="assets/img/gallardito-anverso.svg" width="120" height="120" alt="">' +
        '<h2>Sin pagos pendientes</h2><p class="mb0">Cuando alguien pague desde su móvil, aparecerá aquí al instante.</p></div>';
      return;
    }
    var nuevos = false;
    cola.innerHTML = pendientes.map(function (p) {
      if (!vistos[p.id]) { vistos[p.id] = true; if (!primeraCarga) nuevos = true; }
      return '<article class="solicitud" data-id="' + p.id + '" aria-label="Pago de ' + h(p.full_name) + '">' +
        '<div class="solicitud__nombre">' + h(p.full_name) + '</div>' +
        '<div class="solicitud__grupo">' + h(p.group_name || p.username) + '</div>' +
        '<div class="solicitud__cifra"><strong>' + p.amount + ' G</strong><span>' + PG.euros(p.amount) + '</span></div>' +
        '<div class="solicitud__meta"><span>Código <span class="solicitud__codigo">' + h(p.code) + '</span></span><span class="hace" data-creado="' + h(p.created_at) + '">' + h(PG.haceCuanto(p.created_at, horaServidor)) + '</span></div>' +
        '<div class="solicitud__botones">' +
        '<button class="boton boton--primario boton--grande" type="button" data-accion="confirmar"' + (ocupado[p.id] ? ' disabled' : '') + '>✓ Confirmar</button>' +
        '<button class="boton boton--peligro boton--grande" type="button" data-accion="rechazar"' + (ocupado[p.id] ? ' disabled' : '') + '>✕ Rechazar</button>' +
        '</div></article>';
    }).join('');
    if (nuevos) { pitido(); avisarLlegada(); }
  }

  /** Muestra un momento la barra de progreso de "llegando un pago nuevo". */
  function avisarLlegada() {
    var av = $('#aviso-llegada');
    av.hidden = false;
    clearTimeout(avisoTimer);
    avisoTimer = setTimeout(function () { av.hidden = true; }, 1600);
  }

  function pintarRecientes(lista) {
    $('#recientes').innerHTML = lista.length ? lista.slice(0, 10).map(function (p) {
      var ok = p.status === 'confirmed';
      return '<li><span class="lista__icono ' + (ok ? 'lista__icono--recarga' : 'lista__icono--pago') + '" aria-hidden="true">' + (ok ? '✓' : '✕') + '</span>' +
        '<span class="lista__texto"><strong>' + h(p.full_name) + '</strong><small>' + h(PG.fecha(p.resolved_at || p.created_at, true)) + ' · <span class="etiqueta-estado e-' + h(p.status) + '">' + h(nombresEstado[p.status] || p.status) + '</span></small></span>' +
        '<span class="lista__importe">' + p.amount + ' G</span></li>';
    }).join('') : '<li class="vacio">Todavía nada hoy.</li>';
  }

  async function resumen() {
    try {
      var r = await PG.api('GET', 'cafe/summary');
      $('#r-cobrado').textContent = r.net_g;
      $('#r-euros').textContent = PG.euros(r.net_g);
      $('#r-pagos').textContent = r.payments;
      var malos = ((r.by_status.rejected || {}).n || 0) + ((r.by_status.expired || {}).n || 0);
      $('#r-rechazos').textContent = malos;
      var dv = $('#r-devol');
      dv.hidden = !r.refunds;
      dv.textContent = r.refunds ? 'Incluye ' + r.refunds + ' devolución(es) de Jefatura por ' + r.refunds_g + ' G.' : '';
      return r;
    } catch (e) { return null; }
  }

  async function sondear() {
    try {
      var r = await PG.api('GET', 'cafe/queue?v=' + version, undefined, { timeout: 8000 });
      fallos = 0;
      red(true);
      horaServidor = r.server_time;
      PG.$$('#cola .hace').forEach(function (el) { el.textContent = PG.haceCuanto(el.dataset.creado, horaServidor); });
      if (r.changed) {
        version = r.version;
        pintarCola(r.pending);
        pintarRecientes(r.recent);
        resumen();
        primeraCarga = false;
      }
    } catch (e) {
      fallos++;
      if (fallos >= 2) red(false);
      if (e.status === 401) return;
    }
    setTimeout(sondear, document.hidden ? 5000 : 1500);
  }

  function red(bien) {
    var el = $('#estado-red');
    el.textContent = bien ? 'Conectado' : 'Sin conexión…';
    el.classList.toggle('estado-red--mal', !bien);
  }

  async function accion(id, cual, boton) {
    var tarjeta = boton.closest('.solicitud');
    var nombre = tarjeta.querySelector('.solicitud__nombre').textContent;
    var motivo = null;
    if (cual === 'rechazar') {
      motivo = await pedirMotivo(nombre);
      if (motivo === false) return;
    }
    ocupado[id] = true;
    PG.$$('button', tarjeta).forEach(function (b) { b.disabled = true; });
    try {
      var ruta = 'cafe/payments/' + id + '/' + (cual === 'confirmar' ? 'confirm' : 'reject');
      // Confirmar/rechazar son idempotentes: si la red falla, se puede repetir sin cobrar dos veces.
      await PG.api('POST', ruta, cual === 'rechazar' ? { reason: motivo || undefined } : {});
      PG.tostada((cual === 'confirmar' ? 'Cobrado: ' : 'Rechazado: ') + nombre, cual === 'confirmar' ? 'ok' : undefined, 2500);
    } catch (e) {
      PG.tostada(e.message, 'error', 6000);
    } finally {
      delete ocupado[id];
      version = -1; // fuerza repintado
    }
  }

  function pedirMotivo(nombre) {
    return new Promise(function (ok) {
      var d = PG.dialogo('<h2>Rechazar el pago de ' + h(nombre) + '</h2>' +
        '<p>No se le descontará nada.</p>' +
        '<div class="botonera">' +
        ['No es la persona', 'Cantidad equivocada', 'Se ha arrepentido', 'Pago duplicado'].map(function (m) {
          return '<button class="boton boton--suave boton--chico" type="button" data-motivo="' + h(m) + '">' + h(m) + '</button>';
        }).join('') + '</div>' +
        '<div class="botonera mt"><button class="boton boton--peligro" type="button" data-motivo="">Rechazar sin motivo</button>' +
        '<button class="boton boton--suave" type="button" data-cerrar>Volver</button></div>');
      var resuelto = false;
      PG.$$('[data-motivo]', d.caja).forEach(function (b) {
        b.addEventListener('click', function () { resuelto = true; d.cerrar(); ok(b.dataset.motivo); });
      });
      new MutationObserver(function (m, obs) {
        if (!document.body.contains(d.velo)) { obs.disconnect(); if (!resuelto) ok(false); }
      }).observe(document.body, { childList: true });
    });
  }

  async function verResumenDia() {
    var r = await resumen();
    if (!r) return;
    PG.dialogo('<h2>Pagos de hoy</h2>' +
      '<div class="resumen-cifras"><div class="cifra"><strong>' + r.net_g + ' G</strong><span>Neto</span></div><div class="cifra"><strong>' + PG.euros(r.net_g) + '</strong><span>En euros</span></div></div>' +
      '<div class="tabla-env"><table class="tabla"><thead><tr><th>Hora</th><th>Cliente</th><th class="num">G</th><th class="num">€</th></tr></thead><tbody>' +
      (r.list.length ? r.list.map(function (x) {
        return '<tr><td>' + h(PG.fecha(x.created_at, true)) + '</td><td>' + h(x.full_name) + (x.devuelto ? ' <span class="etiqueta-estado e-reversed">devuelto ' + x.devuelto + '</span>' : '') + '</td><td class="num">' + x.amount + '</td><td class="num">' + PG.euros(x.amount) + '</td></tr>';
      }).join('') : '<tr><td colspan="4" class="vacio">Sin pagos todavía.</td></tr>') +
      '</tbody></table></div><button class="boton boton--primario boton--bloque mt" type="button" data-cerrar>Cerrar</button>', { izq: true });
  }

  function reloj() {
    $('#reloj').textContent = new Date().toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' });
  }

  // Mantiene la pantalla encendida en la tableta de la barra.
  async function noApagar() {
    try { if ('wakeLock' in navigator) await navigator.wakeLock.request('screen'); } catch (e) { /* no soportado */ }
  }

  document.addEventListener('DOMContentLoaded', async function () {
    var u = await PG.sesion(['cafe', 'admin']);
    $('#quien').textContent = u.full_name;
    PG.alObligarCambio = function () { PG.cambiarSecreto(u, true); };
    if (u.must_change_secret) { PG.cambiarSecreto(u, true); return; }

    try { sonido = localStorage.getItem('pg_sonido') !== '0'; } catch (e) { /* */ }
    var bs = $('#sonido');
    bs.setAttribute('aria-pressed', String(sonido));
    bs.textContent = sonido ? '🔔 Sonido' : '🔕 Silencio';
    bs.addEventListener('click', function () {
      sonido = !sonido;
      try { localStorage.setItem('pg_sonido', sonido ? '1' : '0'); } catch (e) { /* */ }
      bs.setAttribute('aria-pressed', String(sonido));
      bs.textContent = sonido ? '🔔 Sonido' : '🔕 Silencio';
      if (sonido) pitido();
    });

    $('#cola').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-accion]');
      if (!b || b.disabled) return;
      accion(+b.closest('.solicitud').dataset.id, b.dataset.accion, b);
    });
    $('#ver-resumen').addEventListener('click', verResumenDia);

    reloj(); setInterval(reloj, 10000);
    noApagar();
    document.addEventListener('visibilitychange', function () { if (!document.hidden) noApagar(); });
    sondear();
  });
})();

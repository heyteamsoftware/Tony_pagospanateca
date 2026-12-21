/* Pagos Panateca · utilidades comunes a todas las pantallas. */
(function () {
  'use strict';
  var csrf = null;
  var EUR_POR_G = 0.5;
  // Páginas a las que, además del panel del rol, puede devolver «entrar.html?next=».
  var NEXT_OK = ['recargar.html'];

  /** Escapa texto para insertarlo en HTML. */
  function h(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function $(sel, raiz) { return (raiz || document).querySelector(sel); }
  function $$(sel, raiz) { return Array.prototype.slice.call((raiz || document).querySelectorAll(sel)); }

  /** Llamada a la API. Lanza Error con .status, .code y .data si falla. */
  async function api(metodo, ruta, cuerpo, opciones) {
    var cab = { 'Accept': 'application/json' };
    if (cuerpo !== undefined) cab['Content-Type'] = 'application/json';
    if (metodo !== 'GET' && csrf) cab['X-CSRF-Token'] = csrf;
    var ctrl = new AbortController();
    var t = setTimeout(function () { ctrl.abort(); }, (opciones && opciones.timeout) || 15000);
    var r;
    try {
      r = await fetch('api/' + ruta, {
        method: metodo, headers: cab, credentials: 'same-origin', cache: 'no-store',
        body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo), signal: ctrl.signal
      });
    } catch (e) {
      var err = new Error('Sin conexión con el servidor. Comprueba la red e inténtalo de nuevo.');
      err.status = 0; err.code = 'network';
      throw err;
    } finally { clearTimeout(t); }
    var datos = null;
    try { datos = await r.json(); } catch (e) { datos = null; }
    if (!r.ok) {
      var e2 = new Error((datos && datos.message) || ('Error ' + r.status));
      e2.status = r.status; e2.code = datos && datos.error; e2.data = datos;
      if (r.status === 401 && e2.code === 'no_session' && !(opciones && opciones.sinRedirigir)) {
        location.href = 'entrar.html?caducada=1';
      }
      if (e2.code === 'must_change_secret' && window.PG.alObligarCambio) window.PG.alObligarCambio();
      throw e2;
    }
    if (datos && datos.csrf) csrf = datos.csrf;
    return datos;
  }

  /** Carga la sesión; si el rol no encaja, manda a la pantalla correcta. */
  async function sesion(rolEsperado) {
    var r = await api('GET', 'auth/me');
    if (!r.user) {
      var pagina = location.pathname.split('/').pop();
      var next = NEXT_OK.indexOf(pagina) !== -1 ? '?next=' + encodeURIComponent(pagina) : '';
      location.replace('entrar.html' + next);
      return new Promise(function () {});
    }
    csrf = r.csrf;
    if (rolEsperado && rolEsperado.indexOf(r.user.role) === -1) {
      location.replace({ user: 'app.html', cafe: 'barra.html', admin: 'admin.html' }[r.user.role] || 'entrar.html');
      return new Promise(function () {});
    }
    return r.user;
  }

  async function salir() {
    try { await api('POST', 'auth/logout', {}); } catch (e) { /* da igual */ }
    location.replace('entrar.html');
  }

  /** Doble pitido de aviso (WebAudio, sin ficheros). Se usa en la barra y en las recargas de Jefatura. */
  var audioPitido = null;
  function pitido() {
    try {
      audioPitido = audioPitido || new (window.AudioContext || window.webkitAudioContext)();
      [0, 0.16].forEach(function (t, i) {
        var o = audioPitido.createOscillator(), g = audioPitido.createGain();
        o.frequency.value = i ? 1046 : 784; o.type = 'sine';
        g.gain.setValueAtTime(0.0001, audioPitido.currentTime + t);
        g.gain.exponentialRampToValueAtTime(0.25, audioPitido.currentTime + t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, audioPitido.currentTime + t + 0.14);
        o.connect(g); g.connect(audioPitido.destination);
        o.start(audioPitido.currentTime + t); o.stop(audioPitido.currentTime + t + 0.15);
      });
    } catch (e) { /* sin audio */ }
  }

  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = new Uint8Array(16); crypto.getRandomValues(b);
    return Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
  }

  function euros(g) {
    return (g * EUR_POR_G).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
  function g(n) { return n + ' G'; }
  function gTexto(n) { return n === 1 ? '1 Gallardito' : n + ' Gallarditos'; }

  /** Fecha UTC de la base → hora local legible. */
  function fecha(utc, soloHora) {
    if (!utc) return '';
    var d = new Date(utc.replace(' ', 'T') + 'Z');
    var hoy = new Date();
    var mismoDia = d.toDateString() === hoy.toDateString();
    var hora = d.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' });
    if (soloHora || mismoDia) return (mismoDia && !soloHora ? 'Hoy, ' : '') + hora;
    return d.toLocaleDateString('es-ES', { day: '2-digit', month: '2-digit', year: '2-digit' }) + ' ' + hora;
  }
  function haceCuanto(utc, ahoraServidor) {
    var d = new Date(utc.replace(' ', 'T') + 'Z').getTime();
    var ahora = ahoraServidor ? new Date(ahoraServidor.replace(' ', 'T') + 'Z').getTime() : Date.now();
    var s = Math.max(0, Math.round((ahora - d) / 1000));
    if (s < 60) return 'hace ' + s + ' s';
    return 'hace ' + Math.floor(s / 60) + ' min';
  }
  function hoyLocal() {
    var d = new Date();
    return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
  }

  function tostada(texto, tipo, ms) {
    var caja = $('.tostadas');
    if (!caja) { caja = document.createElement('div'); caja.className = 'tostadas'; caja.setAttribute('aria-live', 'polite'); document.body.appendChild(caja); }
    var t = document.createElement('div');
    t.className = 'tostada' + (tipo ? ' tostada--' + tipo : '');
    t.setAttribute('role', tipo === 'error' ? 'alert' : 'status');
    t.textContent = texto;
    caja.appendChild(t);
    setTimeout(function () { t.remove(); }, ms || 4500);
  }

  /** Abre un diálogo modal con HTML ya escapado. Devuelve {velo, cerrar}. */
  function dialogo(html, opciones) {
    var velo = document.createElement('div');
    velo.className = 'velo';
    velo.innerHTML = '<div class="dialogo' + (opciones && opciones.izq ? ' dialogo--izq' : '') + '" role="dialog" aria-modal="true" tabindex="-1">' + html + '</div>';
    document.body.appendChild(velo);
    var caja = velo.firstChild;
    var previo = document.activeElement;
    var primero = caja.querySelector('input, select, textarea, button');
    (primero || caja).focus();
    function cerrar() { velo.remove(); if (previo && previo.focus) previo.focus(); }
    if (!(opciones && opciones.fijo)) {
      velo.addEventListener('click', function (e) { if (e.target === velo) cerrar(); });
      velo.addEventListener('keydown', function (e) { if (e.key === 'Escape') cerrar(); });
    }
    $$('[data-cerrar]', velo).forEach(function (b) { b.addEventListener('click', cerrar); });
    return { velo: velo, caja: caja, cerrar: cerrar };
  }

  /** Confirmación con el estilo de la app (sustituye a confirm()). Devuelve una promesa booleana. */
  function confirmar(texto, opciones) {
    opciones = opciones || {};
    return new Promise(function (ok) {
      var resuelto = false;
      var d = dialogo('<h2>' + h(opciones.titulo || '¿Seguro?') + '</h2><p>' + h(texto).replace(/\n/g, '<br>') + '</p>' +
        '<div class="botonera botonera--centro"><button class="boton ' + (opciones.peligro ? 'boton--peligro' : 'boton--primario') + '" type="button" data-si>' + h(opciones.si || 'Sí, continuar') + '</button>' +
        '<button class="boton boton--suave" type="button" data-cerrar>' + h(opciones.no || 'Cancelar') + '</button></div>');
      d.caja.querySelector('[data-si]').addEventListener('click', function () { resuelto = true; d.cerrar(); ok(true); });
      d.caja.querySelector('[data-si]').focus();
      new MutationObserver(function (m, obs) {
        if (!document.body.contains(d.velo)) { obs.disconnect(); if (!resuelto) ok(false); }
      }).observe(document.body, { childList: true });
    });
  }

  /** Cambio de PIN/contraseña (obligatorio tras reinicio). */
  function cambiarSecreto(usuario, obligatorio) {
    var esPin = usuario.role === 'user';
    var tipo = esPin ? 'PIN' : 'contraseña';
    var attrs = esPin ? 'inputmode="numeric" pattern="[0-9]{4}" maxlength="4" class="pin" autocomplete="off"' : 'minlength="10" autocomplete="new-password"';
    var d = dialogo(
      '<h2>' + (obligatorio ? 'Elige tu ' + tipo + ' personal' : 'Cambiar ' + tipo) + '</h2>' +
      (obligatorio ? '<p>Por seguridad, cambia el ' + tipo + ' provisional que te dieron en Jefatura.</p>' : '') +
      '<div class="error" hidden></div>' +
      '<form novalidate>' +
      '<div class="campo"><label for="sx-actual">' + (esPin ? 'PIN actual' : 'Contraseña actual') + '</label><input id="sx-actual" type="password" ' + attrs.replace('new-password', 'current-password') + ' required></div>' +
      '<div class="campo"><label for="sx-nuevo">Nuevo ' + tipo + '</label><input id="sx-nuevo" type="password" ' + attrs + ' required>' +
      '<div class="ayuda">' + (esPin ? '4 cifras. No valen repetidas (1111) ni seguidas (1234).' : 'Al menos 10 caracteres.') + '</div></div>' +
      '<div class="campo"><label for="sx-rep">Repite el nuevo ' + tipo + '</label><input id="sx-rep" type="password" ' + attrs + ' required></div>' +
      '<button class="boton boton--primario boton--bloque" type="submit">Guardar</button>' +
      (obligatorio ? '' : '<button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Cancelar</button>') +
      '</form>', { izq: true, fijo: obligatorio });
    var err = d.caja.querySelector('.error');
    d.caja.querySelector('form').addEventListener('submit', async function (e) {
      e.preventDefault();
      err.hidden = true;
      var actual = $('#sx-actual', d.caja).value, nuevo = $('#sx-nuevo', d.caja).value, rep = $('#sx-rep', d.caja).value;
      if (nuevo !== rep) { err.textContent = 'Los dos ' + tipo + ' nuevos no coinciden.'; err.hidden = false; return; }
      if (esPin && !/^\d{4}$/.test(nuevo)) { err.textContent = 'El PIN debe tener 4 cifras.'; err.hidden = false; return; }
      var b = e.submitter || d.caja.querySelector('button[type=submit]');
      b.disabled = true;
      try {
        await api('POST', 'auth/change-secret', { current: actual, new: nuevo });
        d.cerrar();
        tostada(tipo.charAt(0).toUpperCase() + tipo.slice(1) + ' cambiado.', 'ok');
        if (obligatorio) location.reload();
      } catch (ex) {
        err.textContent = ex.message; err.hidden = false; b.disabled = false;
      }
    });
  }

  /** Aviso de cookies: solo hay una cookie técnica, así que es informativo. */
  function avisoCookies() {
    try { if (localStorage.getItem('pg_cookies_ok')) return; } catch (e) { return; }
    var c = document.createElement('div');
    c.className = 'cookies';
    c.setAttribute('role', 'region');
    c.setAttribute('aria-label', 'Aviso de cookies');
    c.innerHTML = '<span>Solo usamos una cookie técnica imprescindible para mantener tu sesión. Sin publicidad ni analítica de terceros. <a href="privacidad.html#cookies">Más información</a></span>' +
      '<button class="boton boton--amarillo boton--chico" type="button">Entendido</button>';
    c.querySelector('button').addEventListener('click', function () {
      try { localStorage.setItem('pg_cookies_ok', '1'); } catch (e) { /* */ }
      c.remove();
    });
    document.body.appendChild(c);
  }

  /** Pie: contador discreto de visitas. */
  async function pie() {
    var v = $('.pie__visitas');
    try {
      var info = await api('GET', 'public/info');
      if (info.eur_per_g) EUR_POR_G = info.eur_per_g;
      if (v) v.textContent = '· ' + info.visits.toLocaleString('es-ES') + ' visitas';
      return info;
    } catch (e) { return null; }
  }

  window.PG = {
    h: h, $: $, $$: $$, api: api, sesion: sesion, salir: salir, uuid: uuid, euros: euros, g: g, gTexto: gTexto,
    fecha: fecha, haceCuanto: haceCuanto, hoyLocal: hoyLocal, tostada: tostada, dialogo: dialogo, pitido: pitido,
    cambiarSecreto: cambiarSecreto, confirmar: confirmar, avisoCookies: avisoCookies, pie: pie, alObligarCambio: null
  };

  document.addEventListener('DOMContentLoaded', function () {
    avisoCookies();
    $$('[data-salir]').forEach(function (b) { b.addEventListener('click', salir); });
  });
})();

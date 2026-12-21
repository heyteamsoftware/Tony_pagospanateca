/* Pantalla de entrada: iniciar sesión y autoregistro. */
(function () {
  'use strict';
  var PG = window.PG, $ = PG.$;
  var t0 = Date.now();
  var modoPersonal = false;
  // Si el QR venía de una pantalla concreta (p. ej. «recargar.html»), se vuelve allí tras entrar.
  var NEXT_OK = ['recargar.html'];
  var next = new URLSearchParams(location.search).get('next');
  var destino = NEXT_OK.indexOf(next) !== -1 ? next : './';

  function pestana(cual) {
    var entrar = cual === 'entrar';
    $('#tab-entrar').setAttribute('aria-selected', String(entrar));
    $('#tab-registro').setAttribute('aria-selected', String(!entrar));
    $('#panel-entrar').hidden = !entrar;
    $('#panel-registro').hidden = entrar;
    if (!entrar) t0 = Date.now();
    (entrar ? $('#login') : $('#r-nombre')).focus();
  }

  function mostrarError(caja, msg) {
    caja.textContent = msg;
    caja.hidden = false;
  }

  document.addEventListener('DOMContentLoaded', async function () {
    if (/caducada=1/.test(location.search)) $('#aviso-caducada').hidden = false;

    // Si ya hay sesión, directo a su panel (el QR lleva aquí si no la hay).
    try {
      var me = await PG.api('GET', 'auth/me', undefined, { sinRedirigir: true });
      if (me.user) { location.replace(destino); return; }
    } catch (e) { /* sin sesión */ }

    PG.pie().then(function (info) {
      if (info && !info.allow_register) {
        $('#registro-cerrado').hidden = false;
        $('#form-registro').hidden = true;
      }
    });

    $('#tab-entrar').addEventListener('click', function () { pestana('entrar'); });
    $('#tab-registro').addEventListener('click', function () { pestana('registro'); });

    $('#modo-personal').addEventListener('click', function () {
      modoPersonal = !modoPersonal;
      var s = $('#secreto');
      s.value = '';
      if (modoPersonal) {
        s.classList.remove('pin'); s.removeAttribute('maxlength'); s.setAttribute('inputmode', 'text');
        $('#etq-secreto').textContent = 'Contraseña';
        this.textContent = 'Soy cliente (entrar con PIN)';
      } else {
        s.classList.add('pin'); s.setAttribute('maxlength', '4'); s.setAttribute('inputmode', 'numeric');
        $('#etq-secreto').textContent = 'PIN (4 cifras)';
        this.textContent = 'Soy personal de barra o de Jefatura';
      }
      s.focus();
    });

    $('#form-entrar').addEventListener('submit', async function (e) {
      e.preventDefault();
      var err = $('#error-entrar');
      err.hidden = true;
      var login = $('#login').value.trim(), secreto = $('#secreto').value;
      if (login.length < 3) { mostrarError(err, 'Escribe tu usuario o tu correo.'); $('#login').focus(); return; }
      if (!modoPersonal && !/^\d{4}$/.test(secreto)) { mostrarError(err, 'El PIN tiene 4 cifras.'); $('#secreto').focus(); return; }
      if (!secreto) { mostrarError(err, 'Escribe tu contraseña.'); return; }
      var b = this.querySelector('button[type=submit]');
      b.disabled = true; b.textContent = 'Entrando…';
      try {
        await PG.api('POST', 'auth/login', { login: login, secret: secreto });
        location.replace(destino);
      } catch (ex) {
        mostrarError(err, ex.message);
        $('#secreto').value = '';
        $('#secreto').focus();
        b.disabled = false; b.textContent = 'Entrar';
      }
    });

    $('#form-registro').addEventListener('submit', async function (e) {
      e.preventDefault();
      var err = $('#error-registro');
      err.hidden = true;
      var f = this;
      var datos = {
        full_name: f.full_name.value.trim(),
        group_name: f.group_name.value.trim(),
        username: f.username.value.trim().toLowerCase(),
        email: f.email.value.trim(),
        pin: f.pin.value,
        website: f.website.value,
        accept: f.accept.checked,
        elapsed_ms: Date.now() - t0
      };
      var fallo = null;
      if (datos.full_name.length < 5) fallo = ['Escribe tu nombre y apellidos.', f.full_name];
      else if (!/^[a-z0-9][a-z0-9._-]{2,31}$/.test(datos.username)) fallo = ['El usuario debe tener de 3 a 32 caracteres: minúsculas sin tilde, números, punto o guion.', f.username];
      else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(datos.email)) fallo = ['Escribe un correo electrónico válido.', f.email];
      else if (!/^\d{4}$/.test(datos.pin)) fallo = ['El PIN debe tener 4 cifras.', f.pin];
      else if (datos.pin !== $('#r-pin2').value) fallo = ['Los dos PIN no coinciden.', $('#r-pin2')];
      else if (!datos.accept) fallo = ['Tienes que aceptar las condiciones y la política de privacidad.', f.accept];
      if (fallo) { mostrarError(err, fallo[0]); fallo[1].setAttribute('aria-invalid', 'true'); fallo[1].focus(); return; }
      PG.$$('[aria-invalid]', f).forEach(function (x) { x.removeAttribute('aria-invalid'); });

      var b = f.querySelector('button[type=submit]');
      b.disabled = true; b.textContent = 'Enviando…';
      try {
        await PG.api('POST', 'auth/register', datos);
        f.hidden = true;
        var ok = $('#ok-registro');
        ok.textContent = '¡Cuenta creada! Pasa por Jefatura de Estudios para activarla y recargar tus primeros Gallarditos. Después podrás entrar con tu usuario «' + datos.username + '» y tu PIN.';
        ok.hidden = false;
      } catch (ex) {
        mostrarError(err, ex.message);
        if (ex.data && ex.data.field && f[ex.data.field]) { f[ex.data.field].setAttribute('aria-invalid', 'true'); f[ex.data.field].focus(); }
        b.disabled = false; b.textContent = 'Crear mi cuenta';
      }
    });
  });
})();

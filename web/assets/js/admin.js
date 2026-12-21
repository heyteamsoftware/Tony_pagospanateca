/* Panel de Administración (Jefatura de Estudios). */
(function () {
  'use strict';
  var PG = window.PG, $ = PG.$, $$ = PG.$$, h = PG.h;
  var yo = null, stats = null, fichaActual = null;
  var rVersion = -1, rVistos = {}, rPrimeraCarga = true, rAvisoTimer = null, rOcupado = {};
  var ROLES = { user: 'Cliente', cafe: 'Cafetería', admin: 'Administración' };
  var ESTADOS = { active: 'Activo', pending: 'Pendiente', disabled: 'Desactivado' };
  var TIPOS = { recharge: 'Recarga', payment: 'Pago', reversal: 'Reversión' };
  var EVENTOS = {
    login: 'Inicio de sesión', logout: 'Cierre de sesión', account_locked: 'Cuenta bloqueada', account_unlocked: 'Cuenta desbloqueada',
    user_created: 'Usuario creado', user_registered: 'Registro desde el QR', user_updated: 'Datos modificados', user_activated: 'Cuenta activada',
    limit_changed: 'Límite diario cambiado', secret_reset: 'PIN/contraseña reiniciado', secret_changed: 'PIN/contraseña cambiado',
    recharge: 'Recarga', payment_requested: 'Pago enviado', payment_confirmed: 'Pago confirmado', payment_rejected: 'Pago rechazado',
    payment_cancelled: 'Pago cancelado', payment_expired: 'Pago caducado', reversal: 'Reversión / devolución', integrity_check: 'Comprobación de integridad',
    recharge_requested: 'Recarga pedida por QR', recharge_request_rejected: 'Recarga rechazada', recharge_request_cancelled: 'Recarga cancelada',
    recharge_request_expired: 'Recarga caducada'
  };
  var ESTADOS_PAGO = { pending: 'Pendiente', confirmed: 'Confirmado', rejected: 'Rechazado', cancelled: 'Cancelado', expired: 'Caducado', reversed: 'Devuelto' };

  function err(e) { PG.tostada(e.message || String(e), 'error', 6000); }
  function qs(o) {
    return Object.keys(o).filter(function (k) { return o[k] !== '' && o[k] != null; })
      .map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(o[k]); }).join('&');
  }
  function debounce(fn, ms) { var t; return function () { clearTimeout(t); t = setTimeout(fn, ms || 300); }; }
  function etiquetaEstado(s) { return '<span class="etiqueta-estado e-' + (s === 'pending' ? 'pending-u' : h(s)) + '">' + h(ESTADOS[s] || s) + '</span>'; }

  // ------------------------------------------------------------ navegación
  function seccion(nombre) {
    $$('.admin-nav [role=tab]').forEach(function (b) { b.setAttribute('aria-selected', String(b.dataset.sec === nombre)); });
    $$('[data-panel]').forEach(function (p) { p.hidden = p.dataset.panel !== nombre; });
    ({ resumen: cargarResumen, usuarios: cargarUsuarios, movimientos: cargarMovimientos, solicitudes: cargarSolicitudes, auditoria: cargarAuditoria, qr: function () {} }[nombre] || function () {})();
    try { history.replaceState(null, '', '#' + nombre); } catch (e) { /* */ }
  }

  // ------------------------------------------------------------ resumen
  async function cargarResumen() {
    try {
      stats = await PG.api('GET', 'admin/stats');
      $('#cifras').innerHTML = [
        [stats.users, 'Clientes activos'], [stats.circulating + ' G', 'En circulación · ' + PG.euros(stats.circulating)],
        [stats.recharged_today + ' G', 'Recargado hoy · ' + PG.euros(stats.recharged_today)], [stats.paid_today + ' G', 'Cobrado hoy · ' + PG.euros(stats.paid_today)],
        [stats.held + ' G', 'Pendiente en barra'], [stats.pending, 'Cuentas por activar'], [stats.locked, 'Cuentas bloqueadas'], [stats.visits, 'Visitas']
      ].map(function (c) { return '<div class="cifra"><strong>' + h(c[0]) + '</strong><span>' + h(c[1]) + '</span></div>'; }).join('');

      var pend = (await PG.api('GET', 'admin/users?status=pending')).users;
      $('#pendientes').innerHTML = pend.length ? '<ul class="lista">' + pend.map(function (u) {
        return '<li><span class="lista__texto"><strong>' + h(u.full_name) + '</strong><small>' + h(u.username) + ' · ' + h(u.email || '') + ' · ' + h(u.group_name || 'sin grupo') + ' · ' + h(PG.fecha(u.created_at)) + '</small></span>' +
          '<button class="boton boton--primario boton--chico" type="button" data-activar="' + u.id + '">Activar</button> ' +
          '<button class="boton boton--suave boton--chico" type="button" data-ver="' + u.id + '">Ver</button></li>';
      }).join('') + '</ul>' : '<p class="vacio">No hay cuentas pendientes.</p>';

      var bloq = (await PG.api('GET', 'admin/users?locked=1')).users;
      $('#bloqueadas').innerHTML = bloq.length ? '<ul class="lista">' + bloq.map(function (u) {
        return '<li><span class="lista__texto"><strong>' + h(u.full_name) + '</strong><small>Hasta ' + h(PG.fecha(u.locked_until)) + '</small></span>' +
          '<button class="boton boton--suave boton--chico" type="button" data-desbloquear="' + u.id + '">Desbloquear</button></li>';
      }).join('') + '</ul>' : '<p class="vacio">Ninguna.</p>';
    } catch (e) { err(e); }
  }

  async function comprobarIntegridad() {
    var caja = $('#integridad');
    caja.innerHTML = '<div class="girando"></div>';
    try {
      var r = await PG.api('GET', 'admin/integrity');
      var a = r.audit_chain, b = r.balances;
      caja.innerHTML =
        '<div class="' + (a.ok ? 'exito' : 'error') + '">Cadena de auditoría: ' + (a.ok ? 'correcta (' + a.rows + ' registros).' : 'ALTERADA a partir del registro ' + h(a.broken_at) + '.') + '</div>' +
        '<div class="' + (b.ok ? 'exito' : 'error') + '">Saldos: ' + (b.ok ? 'todos cuadran con sus movimientos.' : 'hay ' + b.mismatches.length + ' descuadre(s): ' + h(JSON.stringify(b.mismatches))) + '</div>';
    } catch (e) { caja.innerHTML = ''; err(e); }
  }

  // ------------------------------------------------------------ usuarios
  async function cargarUsuarios() {
    $('#usuarios-lista').hidden = false;
    $('#usuario-ficha').hidden = true;
    try {
      var r = await PG.api('GET', 'admin/users?' + qs({ q: $('#u-q').value.trim(), role: $('#u-rol').value, status: $('#u-estado').value }));
      $('#usuarios').innerHTML = r.users.length ? r.users.map(function (u) {
        return '<tr class="fila-clic" data-ver="' + u.id + '" tabindex="0"><td><strong>' + h(u.full_name) + '</strong>' + (u.locked ? ' 🔒' : '') + '</td><td>' + h(u.username) + '</td><td>' + h(u.group_name || '') + '</td>' +
          '<td>' + h(ROLES[u.role]) + '</td><td>' + etiquetaEstado(u.status) + '</td>' +
          '<td class="num">' + (u.balance === null ? '—' : u.balance + ' G') + '</td><td class="num">' + (u.role !== 'user' ? '—' : u.daily_limit === null ? 'Sin límite' : u.daily_limit + ' G') + '</td></tr>';
      }).join('') : '<tr><td colspan="7" class="vacio">No hay usuarios con esos filtros.</td></tr>';
    } catch (e) { err(e); }
  }

  async function verUsuario(id) {
    fichaActual = id;
    seccionSinCargar('usuarios');
    $('#usuarios-lista').hidden = true;
    var f = $('#usuario-ficha');
    f.hidden = false;
    f.innerHTML = '<div class="girando"></div>';
    try {
      var r = await PG.api('GET', 'admin/users/' + id);
      var u = r.user, c = r.account;
      f.innerHTML =
        '<p><button class="boton boton--suave boton--chico" type="button" id="volver">← Volver a la lista</button></p>' +
        '<div class="ficha">' +
        '<section class="tarjeta"><h2>' + h(u.full_name) + '</h2>' +
        '<p>' + etiquetaEstado(u.status) + ' · ' + h(ROLES[u.role]) + (u.locked ? ' · <strong>🔒 Bloqueada hasta ' + h(PG.fecha(u.locked_until)) + '</strong>' : '') + '</p>' +
        (c ? '<div class="resumen-cifras"><div class="cifra"><strong>' + c.balance + ' G</strong><span>Saldo · ' + PG.euros(c.balance) + '</span></div>' +
          '<div class="cifra"><strong>' + c.available + ' G</strong><span>Disponible</span></div>' +
          '<div class="cifra"><strong>' + c.spent_today + ' G</strong><span>Gastado hoy</span></div>' +
          '<div class="cifra"><strong>' + (c.daily_limit === null ? '∞' : c.daily_limit + ' G') + '</strong><span>Límite diario</span></div></div>' : '') +
        '<div class="botonera">' +
        (u.role === 'user' && u.status !== 'disabled' ? '<button class="boton boton--primario" type="button" data-acc="recargar">Recargar Gallarditos</button>' : '') +
        (u.role === 'user' ? '<button class="boton boton--suave" type="button" data-acc="limite">Límite diario</button>' : '') +
        '<button class="boton boton--suave" type="button" data-acc="reiniciar">Reiniciar ' + (u.role === 'user' ? 'PIN' : 'contraseña') + '</button>' +
        (u.locked ? '<button class="boton boton--amarillo" type="button" data-acc="desbloquear">Desbloquear</button>' : '') +
        (u.status === 'pending' ? '<button class="boton boton--primario" type="button" data-acc="activar">Activar cuenta</button>' : '') +
        (u.status === 'active' && u.id !== yo.id ? '<button class="boton boton--peligro" type="button" data-acc="desactivar">Desactivar</button>' : '') +
        (u.status === 'disabled' ? '<button class="boton boton--primario" type="button" data-acc="activar">Reactivar</button>' : '') +
        '</div></section>' +
        '<section class="tarjeta"><h2>Datos</h2><div class="error" hidden id="ed-error"></div><form id="form-editar" novalidate>' +
        '<div class="campo"><label for="ed-nombre">Nombre y apellidos</label><input id="ed-nombre" name="full_name" value="' + h(u.full_name) + '" maxlength="80"></div>' +
        '<div class="campo"><label for="ed-usuario">Usuario</label><input id="ed-usuario" name="username" value="' + h(u.username) + '" maxlength="32" autocapitalize="none"></div>' +
        '<div class="campo"><label for="ed-correo">Correo</label><input id="ed-correo" name="email" type="email" value="' + h(u.email || '') + '" maxlength="120"></div>' +
        '<div class="campo"><label for="ed-grupo">Curso o grupo</label><input id="ed-grupo" name="group_name" value="' + h(u.group_name || '') + '" maxlength="40"></div>' +
        '<button class="boton boton--primario" type="submit">Guardar cambios</button></form>' +
        '<p class="peq gris mt mb0">Alta: ' + h(PG.fecha(u.created_at)) + ' · Último acceso: ' + h(u.last_login_at ? PG.fecha(u.last_login_at) : 'nunca') + '</p></section>' +
        '</div>' +
        (r.history ? '<section class="tarjeta"><h2>Movimientos</h2><div class="tabla-env"><table class="tabla"><thead><tr><th>#</th><th>Fecha</th><th>Tipo</th><th class="num">G</th><th class="num">Saldo</th><th>Nota</th><th></th></tr></thead><tbody>' +
          (r.history.movements.length ? r.history.movements.map(function (m) { return filaMovimiento(m, false); }).join('') : '<tr><td colspan="7" class="vacio">Sin movimientos.</td></tr>') +
          '</tbody></table></div></section>' : '');

      $('#volver', f).addEventListener('click', cargarUsuarios);
      $$('[data-acc]', f).forEach(function (b) {
        b.addEventListener('click', function () { accionUsuario(b.dataset.acc, u, c); });
      });
      $('#form-editar', f).addEventListener('submit', async function (e) {
        e.preventDefault();
        var fm = this, ee = $('#ed-error', f);
        ee.hidden = true;
        try {
          await PG.api('PATCH', 'admin/users/' + u.id, { full_name: fm.full_name.value, username: fm.username.value, email: fm.email.value, group_name: fm.group_name.value });
          PG.tostada('Datos guardados.', 'ok');
          verUsuario(u.id);
        } catch (ex) { ee.textContent = ex.message; ee.hidden = false; }
      });
    } catch (e) { err(e); cargarUsuarios(); }
  }

  function seccionSinCargar(nombre) {
    $$('.admin-nav [role=tab]').forEach(function (b) { b.setAttribute('aria-selected', String(b.dataset.sec === nombre)); });
    $$('[data-panel]').forEach(function (p) { p.hidden = p.dataset.panel !== nombre; });
  }

  async function accionUsuario(acc, u, c) {
    if (acc === 'recargar') return recargar(u, c);
    if (acc === 'limite') return cambiarLimite(u, c);
    if (acc === 'reiniciar') return reiniciar(u);
    if (acc === 'desbloquear') return PG.api('POST', 'admin/users/' + u.id + '/unlock', {}).then(function () { PG.tostada('Desbloqueada.', 'ok'); verUsuario(u.id); }, err);
    if (acc === 'activar' || acc === 'desactivar') {
      var activar = acc === 'activar';
      if (!activar && !(await PG.confirmar('No podrá entrar ni pagar, y se cancelarán sus pagos pendientes. Su saldo se conserva.', { titulo: '¿Desactivar la cuenta de ' + u.full_name + '?', si: 'Desactivar', peligro: true }))) return;
      return PG.api('PATCH', 'admin/users/' + u.id, { status: activar ? 'active' : 'disabled' })
        .then(function () { PG.tostada(activar ? 'Cuenta activada.' : 'Cuenta desactivada.', 'ok'); verUsuario(u.id); }, err);
    }
  }

  function recargar(u, c) {
    var max = (stats && stats.max_recharge) || 400;
    var d = PG.dialogo('<h2>Recargar a ' + h(u.full_name) + '</h2>' +
      '<p class="peq gris">Saldo actual: ' + c.balance + ' G (' + PG.euros(c.balance) + ').</p>' +
      '<div class="error" hidden></div><form novalidate>' +
      '<div class="campo"><label for="rc-g">Gallarditos a recargar</label><input id="rc-g" type="number" inputmode="numeric" min="1" max="' + max + '" step="1" required></div>' +
      '<div class="campo"><label for="rc-e">o importe recibido en efectivo (€)</label><input id="rc-e" type="number" inputmode="decimal" min="0.5" step="0.5"></div>' +
      '<div class="campo"><label for="rc-nota">Nota (opcional)</label><input id="rc-nota" maxlength="120" placeholder="p. ej. recibo n.º 123"></div>' +
      '<p class="equivale" id="rc-eq"></p>' +
      '<button class="boton boton--primario boton--bloque" type="submit">Recargar</button>' +
      '<button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Cancelar</button></form>', { izq: true });
    var g = $('#rc-g', d.caja), e = $('#rc-e', d.caja), eq = $('#rc-eq', d.caja), caja = $('.error', d.caja);
    var clave = PG.uuid(); // la misma clave aunque se pulse dos veces: no se duplica la recarga
    function eqTexto() { var n = parseInt(g.value, 10) || 0; eq.textContent = n ? PG.gTexto(n) + ' = ' + PG.euros(n) + ' en efectivo' : ''; }
    g.addEventListener('input', function () { e.value = g.value ? (parseInt(g.value, 10) * 0.5).toFixed(2) : ''; eqTexto(); });
    e.addEventListener('input', function () { var v = parseFloat(String(e.value).replace(',', '.')); g.value = isNaN(v) ? '' : Math.round(v * 2); eqTexto(); });
    $('form', d.caja).addEventListener('submit', async function (ev) {
      ev.preventDefault();
      caja.hidden = true;
      var n = parseInt(g.value, 10);
      if (!(n >= 1 && n <= max)) { caja.textContent = 'Indica entre 1 y ' + max + ' Gallarditos.'; caja.hidden = false; return; }
      var b = this.querySelector('[type=submit]');
      if (!(await PG.confirmar('Se le recargarán ' + PG.gTexto(n) + '.', { titulo: '¿Has recibido ' + PG.euros(n) + ' en efectivo de ' + u.full_name + '?', si: 'Sí, recibido' }))) return;
      b.disabled = true;
      try {
        var r = await PG.api('POST', 'admin/users/' + u.id + '/recharge', { amount: n, note: $('#rc-nota', d.caja).value.trim() || undefined, idempotency_key: clave });
        d.cerrar();
        PG.tostada('Recarga hecha: +' + n + ' G. Nuevo saldo: ' + r.account.balance + ' G.', 'ok', 6000);
        verUsuario(u.id);
      } catch (ex) { caja.textContent = ex.message; caja.hidden = false; b.disabled = false; }
    });
  }

  function cambiarLimite(u, c) {
    var d = PG.dialogo('<h2>Límite diario de gasto</h2><p>' + h(u.full_name) + '</p><div class="error" hidden></div><form novalidate>' +
      '<div class="campo"><label for="lm">Máximo de Gallarditos por día</label><input id="lm" type="number" inputmode="numeric" min="0" step="1" value="' + (c.daily_limit === null ? '' : c.daily_limit) + '">' +
      '<div class="ayuda">Vacío = sin límite. 0 = no puede pagar. Ej.: 10 G = 5 € al día.</div></div>' +
      '<button class="boton boton--primario boton--bloque" type="submit">Guardar</button><button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Cancelar</button></form>', { izq: true });
    $('form', d.caja).addEventListener('submit', async function (e) {
      e.preventDefault();
      var v = $('#lm', d.caja).value.trim();
      try {
        await PG.api('PATCH', 'admin/users/' + u.id, { daily_limit: v === '' ? null : parseInt(v, 10) });
        d.cerrar(); PG.tostada('Límite guardado.', 'ok'); verUsuario(u.id);
      } catch (ex) { var x = $('.error', d.caja); x.textContent = ex.message; x.hidden = false; }
    });
  }

  async function reiniciar(u) {
    var tipo = u.role === 'user' ? 'PIN' : 'contraseña';
    if (!(await PG.confirmar('Se cerrarán sus sesiones y tendrá que elegir uno nuevo al entrar.', { titulo: '¿Reiniciar ' + (u.role === 'user' ? 'el PIN' : 'la contraseña') + ' de ' + u.full_name + '?', si: 'Reiniciar' }))) return;
    try {
      var r = await PG.api('POST', 'admin/users/' + u.id + '/reset-secret', {});
      mostrarSecreto(u.full_name, u.username, r.secret, tipo);
      verUsuario(u.id);
    } catch (e) { err(e); }
  }

  function mostrarSecreto(nombre, usuario, secreto, tipo) {
    PG.dialogo('<h2>' + h(tipo.charAt(0).toUpperCase() + tipo.slice(1)) + ' provisional</h2>' +
      '<p>Entrégaselo en persona a <strong>' + h(nombre) + '</strong>. Solo se muestra esta vez.</p>' +
      '<p>Usuario: <strong>' + h(usuario) + '</strong></p><div class="secreto">' + h(secreto) + '</div>' +
      '<p class="peq gris">Al entrar se le pedirá cambiarlo por uno personal.</p>' +
      '<button class="boton boton--primario boton--bloque" type="button" data-cerrar>Hecho, ya lo he anotado</button>', { fijo: true });
  }

  function nuevoUsuario() {
    var lim = stats && stats.default_limit !== null && stats.default_limit !== undefined ? stats.default_limit : '';
    var d = PG.dialogo('<h2>Nuevo usuario</h2><div class="error" hidden></div><form novalidate>' +
      '<div class="campo"><label for="nu-rol">Rol</label><select id="nu-rol" name="role"><option value="user">Cliente</option><option value="cafe">Cafetería (barra)</option><option value="admin">Administración</option></select></div>' +
      '<div class="campo"><label for="nu-nombre">Nombre y apellidos</label><input id="nu-nombre" name="full_name" maxlength="80" required></div>' +
      '<div class="campo"><label for="nu-usuario">Usuario</label><input id="nu-usuario" name="username" maxlength="32" autocapitalize="none" required><div class="ayuda">Minúsculas, números, punto o guion.</div></div>' +
      '<div class="campo"><label for="nu-correo">Correo (opcional)</label><input id="nu-correo" name="email" type="email" maxlength="120"></div>' +
      '<div class="campo"><label for="nu-grupo">Curso o grupo (opcional)</label><input id="nu-grupo" name="group_name" maxlength="40"></div>' +
      '<div class="campo" id="nu-lim-caja"><label for="nu-lim">Límite diario (G)</label><input id="nu-lim" name="daily_limit" type="number" min="0" step="1" value="' + h(lim) + '"><div class="ayuda">Vacío = sin límite.</div></div>' +
      '<p class="peq gris">Se generará un PIN (o contraseña) provisional que verás una sola vez.</p>' +
      '<button class="boton boton--primario boton--bloque" type="submit">Crear</button><button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Cancelar</button></form>', { izq: true });
    var f = $('form', d.caja);
    f.role.addEventListener('change', function () { $('#nu-lim-caja', d.caja).hidden = f.role.value !== 'user'; });
    // Propone usuario a partir del nombre.
    f.full_name.addEventListener('input', function () {
      if (f.username.dataset.tocado) return;
      var p = f.full_name.value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9 ]/g, '').trim().split(/\s+/);
      f.username.value = p.length > 1 ? (p[0] + '.' + p[1]).slice(0, 32) : (p[0] || '');
    });
    f.username.addEventListener('input', function () { f.username.dataset.tocado = '1'; });
    f.addEventListener('submit', async function (e) {
      e.preventDefault();
      var x = $('.error', d.caja); x.hidden = true;
      var datos = { role: f.role.value, full_name: f.full_name.value.trim(), username: f.username.value.trim().toLowerCase(), email: f.email.value.trim(), group_name: f.group_name.value.trim() };
      if (datos.role === 'user') datos.daily_limit = f.daily_limit.value === '' ? null : parseInt(f.daily_limit.value, 10);
      try {
        var r = await PG.api('POST', 'admin/users', datos);
        d.cerrar();
        mostrarSecreto(r.user.full_name, r.user.username, r.secret, r.user.role === 'user' ? 'PIN' : 'contraseña');
        cargarUsuarios();
      } catch (ex) { x.textContent = ex.message; x.hidden = false; }
    });
  }

  // ------------------------------------------------------------ movimientos
  function filaMovimiento(m, conUsuario) {
    var revertible = m.type !== 'reversal' && (m.reversed || 0) < Math.abs(m.amount);
    return '<tr><td>' + m.id + '</td><td>' + h(PG.fecha(m.created_at)) + '</td>' +
      (conUsuario ? '<td><a href="#" data-ver="' + m.user_id + '">' + h(m.full_name) + '</a></td>' : '') +
      '<td>' + h(TIPOS[m.type]) + (m.reverses_tx_id ? ' de #' + m.reverses_tx_id : '') + (m.reversed ? ' <span class="etiqueta-estado e-reversed">revertido ' + m.reversed + '</span>' : '') + '</td>' +
      '<td class="num ' + (m.amount > 0 ? 'mas' : 'menos') + '">' + (m.amount > 0 ? '+' : '') + m.amount + '</td>' +
      (conUsuario ? '<td class="num">' + PG.euros(m.amount) + '</td>' : '') +
      '<td class="num">' + m.balance_after + '</td>' +
      (conUsuario ? '<td>' + h(m.actor_name || '') + '</td>' : '') +
      '<td>' + h(m.note || '') + '</td>' +
      '<td>' + (revertible ? '<button class="boton boton--suave boton--chico" type="button" data-revertir="' + m.id + '" data-tipo="' + m.type + '" data-importe="' + Math.abs(m.amount) + '" data-hecho="' + (m.reversed || 0) + '">' + (m.type === 'payment' ? 'Devolver' : 'Anular') + '</button>' : '') + '</td></tr>';
  }

  function enlazarRevertir(raiz, alTerminar) {
    raiz.addEventListener('click', function (e) {
      var b = e.target.closest('[data-revertir]');
      if (!b) return;
      var id = +b.dataset.revertir, tipo = b.dataset.tipo, total = +b.dataset.importe, hecho = +b.dataset.hecho, queda = total - hecho;
      var esPago = tipo === 'payment';
      var d = PG.dialogo('<h2>' + (esPago ? 'Devolver pago' : 'Anular recarga') + ' #' + id + '</h2>' +
        '<p>' + (esPago ? 'Se devolverán los Gallarditos al cliente (cobro erróneo o duplicado).' : 'Se quitarán los Gallarditos de la cuenta (recarga equivocada).') +
        ' El movimiento original no se borra: se añade una reversión enlazada y queda en la auditoría.</p>' +
        '<div class="error" hidden></div><form novalidate>' +
        '<div class="campo"><label for="rv-g">Gallarditos (máx. ' + queda + ')</label><input id="rv-g" type="number" min="1" max="' + queda + '" value="' + queda + '"></div>' +
        '<div class="campo"><label for="rv-motivo">Motivo (obligatorio)</label><input id="rv-motivo" maxlength="200" required placeholder="p. ej. cobro duplicado en barra"></div>' +
        '<button class="boton boton--peligro boton--bloque" type="submit">' + (esPago ? 'Devolver' : 'Anular') + '</button>' +
        '<button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Cancelar</button></form>', { izq: true });
      var clave = PG.uuid();
      $('form', d.caja).addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var x = $('.error', d.caja); x.hidden = true;
        var motivo = $('#rv-motivo', d.caja).value.trim();
        if (motivo.length < 3) { x.textContent = 'Escribe el motivo.'; x.hidden = false; return; }
        var bt = this.querySelector('[type=submit]'); bt.disabled = true;
        try {
          await PG.api('POST', 'admin/transactions/' + id + '/reverse', { amount: parseInt($('#rv-g', d.caja).value, 10) || null, reason: motivo, idempotency_key: clave });
          d.cerrar(); PG.tostada('Reversión registrada.', 'ok'); alTerminar();
        } catch (ex) { x.textContent = ex.message; x.hidden = false; bt.disabled = false; }
      });
    });
  }

  function filtrosMov() {
    return { q: $('#m-q').value.trim(), type: $('#m-tipo').value, from: $('#m-desde').value, to: $('#m-hasta').value };
  }
  async function cargarMovimientos() {
    var f = filtrosMov();
    $('#m-csv').href = 'api/admin/transactions.csv?' + qs(f);
    try {
      var r = await PG.api('GET', 'admin/transactions?' + qs(Object.assign({ limit: 300 }, f)));
      $('#movimientos').innerHTML = r.rows.length ? r.rows.map(function (m) { return filaMovimiento(m, true); }).join('') : '<tr><td colspan="10" class="vacio">Sin movimientos.</td></tr>';
      $('#m-total').textContent = r.total > r.rows.length ? 'Mostrando ' + r.rows.length + ' de ' + r.total + '. Usa los filtros o descarga el CSV para verlos todos.' : r.total + ' movimiento(s).';
    } catch (e) { err(e); }
  }

  // ------------------------------------------------------------ recargas (QR de Jefatura, en vivo)
  function pintarRecargasCola(pendientes) {
    var cola = $('#recargas-cola');
    var badge = $('#recargas-badge');
    badge.textContent = String(pendientes.length);
    badge.hidden = !pendientes.length;
    if (!pendientes.length) {
      cola.innerHTML = '<div class="cola-vacia"><img src="assets/img/gallardito-anverso.svg" width="120" height="120" alt="">' +
        '<h2>Sin solicitudes pendientes</h2><p class="mb0">Cuando alguien escanee el QR de recarga, aparecerá aquí al instante.</p></div>';
      return;
    }
    var nuevos = false;
    cola.innerHTML = pendientes.map(function (p) {
      if (!rVistos[p.id]) { rVistos[p.id] = true; if (!rPrimeraCarga) nuevos = true; }
      return '<article class="solicitud" data-id="' + p.id + '" aria-label="Recarga de ' + h(p.full_name) + '">' +
        '<div class="solicitud__nombre">' + h(p.full_name) + '</div>' +
        '<div class="solicitud__grupo">' + h(p.group_name || p.username) + '</div>' +
        '<div class="solicitud__cifra"><strong>' + p.amount + ' G</strong><span>' + PG.euros(p.amount) + '</span></div>' +
        '<div class="solicitud__meta"><span>Código <span class="solicitud__codigo">' + h(p.code) + '</span></span><span class="hace-r" data-creado="' + h(p.created_at) + '"></span></div>' +
        '<p class="peq mb0"><button class="enlace-boton" type="button" data-accion="ajustar"' + (rOcupado[p.id] ? ' disabled' : '') + '>¿Importe distinto? Ajustar antes de confirmar</button></p>' +
        '<div class="solicitud__botones">' +
        '<button class="boton boton--primario boton--grande" type="button" data-accion="confirmar"' + (rOcupado[p.id] ? ' disabled' : '') + '>✓ Confirmar</button>' +
        '<button class="boton boton--peligro boton--grande" type="button" data-accion="rechazar"' + (rOcupado[p.id] ? ' disabled' : '') + '>✕ Rechazar</button>' +
        '</div></article>';
    }).join('');
    if (nuevos) { PG.pitido(); avisarLlegadaRecarga(); }
  }

  function avisarLlegadaRecarga() {
    var av = $('#recargas-aviso');
    av.hidden = false;
    clearTimeout(rAvisoTimer);
    rAvisoTimer = setTimeout(function () { av.hidden = true; }, 1600);
  }

  function pintarRecargasRecientes(lista) {
    var nombresEstado = { confirmed: 'Confirmada', rejected: 'Rechazada', cancelled: 'Cancelada', expired: 'Caducada' };
    $('#recargas-recientes').innerHTML = lista.length ? lista.slice(0, 10).map(function (p) {
      var ok = p.status === 'confirmed';
      return '<li><span class="lista__icono ' + (ok ? 'lista__icono--recarga' : 'lista__icono--pago') + '" aria-hidden="true">' + (ok ? '✓' : '✕') + '</span>' +
        '<span class="lista__texto"><strong>' + h(p.full_name) + '</strong><small>' + h(PG.fecha(p.resolved_at || p.created_at, true)) + ' · <span class="etiqueta-estado e-' + h(p.status) + '">' + h(nombresEstado[p.status] || p.status) + '</span></small></span>' +
        '<span class="lista__importe">' + p.amount + ' G</span></li>';
    }).join('') : '<li class="vacio">Todavía nada hoy.</li>';
  }

  async function sondearRecargas() {
    try {
      var r = await PG.api('GET', 'admin/recharge-queue?v=' + rVersion, undefined, { timeout: 8000 });
      var hs = Date.now();
      $$('#recargas-cola .hace-r').forEach(function (el) { el.textContent = PG.haceCuanto(el.dataset.creado, r.server_time || null); });
      if (r.changed) {
        rVersion = r.version;
        pintarRecargasCola(r.pending);
        pintarRecargasRecientes(r.recent);
        rPrimeraCarga = false;
      }
    } catch (e) { /* se reintenta solo */ }
    setTimeout(sondearRecargas, document.hidden ? 5000 : 1500);
  }

  function pedirMotivoRecarga(nombre) {
    return new Promise(function (ok) {
      var d = PG.dialogo('<h2>Rechazar la recarga de ' + h(nombre) + '</h2>' +
        '<p>No se le aplicará ningún saldo.</p>' +
        '<div class="botonera">' +
        ['No es la persona', 'Importe equivocado', 'Se ha arrepentido'].map(function (m) {
          return '<button class="boton boton--suave boton--chico" type="button" data-motivo="' + h(m) + '">' + h(m) + '</button>';
        }).join('') + '</div>' +
        '<div class="botonera mt"><button class="boton boton--peligro" type="button" data-motivo="">Rechazar sin motivo</button>' +
        '<button class="boton boton--suave" type="button" data-cerrar>Volver</button></div>');
      var resuelto = false;
      $$('[data-motivo]', d.caja).forEach(function (b) {
        b.addEventListener('click', function () { resuelto = true; d.cerrar(); ok(b.dataset.motivo); });
      });
      new MutationObserver(function (m, obs) {
        if (!document.body.contains(d.velo)) { obs.disconnect(); if (!resuelto) ok(false); }
      }).observe(document.body, { childList: true });
    });
  }

  function ajustarImporteRecarga(id, actual, nombre) {
    var d = PG.dialogo('<h2>Ajustar antes de confirmar</h2><p>' + h(nombre) + ' pidió ' + actual + ' G.</p>' +
      '<div class="error" hidden></div><form novalidate>' +
      '<div class="campo"><label for="aj-g">Gallarditos a aplicar</label><input id="aj-g" type="number" inputmode="numeric" min="1" step="1" value="' + actual + '" required></div>' +
      '<div class="campo"><label for="aj-nota">Nota (opcional)</label><input id="aj-nota" maxlength="120" placeholder="p. ej. solo traía 15 €"></div>' +
      '<p class="equivale" id="aj-eq"></p>' +
      '<button class="boton boton--primario boton--bloque" type="submit">Confirmar con este importe</button>' +
      '<button class="boton boton--suave boton--bloque mt" type="button" data-cerrar>Cancelar</button></form>', { izq: true });
    var g = $('#aj-g', d.caja), eq = $('#aj-eq', d.caja), x = $('.error', d.caja);
    function eqTexto() { var n = parseInt(g.value, 10) || 0; eq.textContent = n ? PG.gTexto(n) + ' = ' + PG.euros(n) : ''; }
    eqTexto();
    g.addEventListener('input', eqTexto);
    $('form', d.caja).addEventListener('submit', async function (e) {
      e.preventDefault();
      x.hidden = true;
      var n = parseInt(g.value, 10);
      if (!(n >= 1)) { x.textContent = 'Indica un importe válido.'; x.hidden = false; return; }
      var b = this.querySelector('[type=submit]');
      b.disabled = true;
      try {
        await PG.api('POST', 'admin/recharge-requests/' + id + '/confirm', { amount: n, note: $('#aj-nota', d.caja).value.trim() || undefined });
        d.cerrar();
        PG.tostada('Recarga confirmada: +' + n + ' G para ' + nombre + '.', 'ok', 6000);
        rVersion = -1;
      } catch (ex) { x.textContent = ex.message; x.hidden = false; b.disabled = false; }
    });
  }

  async function accionRecarga(id, cual, boton) {
    var tarjeta = boton.closest('.solicitud');
    var nombre = tarjeta.querySelector('.solicitud__nombre').textContent;
    if (cual === 'ajustar') {
      var g = tarjeta.querySelector('.solicitud__cifra strong').textContent;
      ajustarImporteRecarga(id, parseInt(g, 10) || 0, nombre);
      return;
    }
    var motivo = null;
    if (cual === 'rechazar') {
      motivo = await pedirMotivoRecarga(nombre);
      if (motivo === false) return;
    }
    rOcupado[id] = true;
    $$('button', tarjeta).forEach(function (b) { b.disabled = true; });
    try {
      var ruta = 'admin/recharge-requests/' + id + '/' + (cual === 'confirmar' ? 'confirm' : 'reject');
      await PG.api('POST', ruta, cual === 'rechazar' ? { reason: motivo || undefined } : {});
      PG.tostada((cual === 'confirmar' ? 'Recarga confirmada: ' : 'Rechazada: ') + nombre, cual === 'confirmar' ? 'ok' : undefined, 3000);
    } catch (e) {
      err(e);
    } finally {
      delete rOcupado[id];
      rVersion = -1;
    }
  }

  // ------------------------------------------------------------ solicitudes del día
  async function cargarSolicitudes() {
    if (!$('#s-dia').value) $('#s-dia').value = PG.hoyLocal();
    try {
      var r = await PG.api('GET', 'admin/payment-requests?day=' + $('#s-dia').value);
      $('#solicitudes').innerHTML = r.rows.length ? r.rows.map(function (p) {
        return '<tr><td>' + p.id + '</td><td>' + h(PG.fecha(p.created_at, true)) + '</td><td>' + h(p.full_name) + '</td><td class="num">' + p.amount + '</td><td>' + h(p.code) + '</td>' +
          '<td><span class="etiqueta-estado e-' + h(p.status) + '">' + h(ESTADOS_PAGO[p.status] || p.status) + '</span></td><td>' + h(p.reject_reason || '') + '</td></tr>';
      }).join('') : '<tr><td colspan="7" class="vacio">Sin pagos ese día.</td></tr>';
    } catch (e) { err(e); }
  }

  // ------------------------------------------------------------ auditoría
  function detalles(d) {
    if (!d) return '';
    return Object.keys(d).map(function (k) {
      var v = d[k];
      if (k === 'cambios' && v && typeof v === 'object') {
        return Object.keys(v).map(function (c) { return c + ': ' + JSON.stringify(v[c][0]) + ' → ' + JSON.stringify(v[c][1]); }).join('; ');
      }
      return k + ': ' + (typeof v === 'object' ? JSON.stringify(v) : v);
    }).join(' · ');
  }
  async function cargarAuditoria() {
    try {
      var r = await PG.api('GET', 'admin/audit?' + qs({ event: $('#a-evento').value, from: $('#a-desde').value, to: $('#a-hasta').value, limit: 300 }));
      $('#auditoria').innerHTML = r.rows.length ? r.rows.map(function (a) {
        return '<tr><td>' + a.id + '</td><td>' + h(PG.fecha(a.created_at)) + '</td><td>' + h(EVENTOS[a.event] || a.event) + '</td><td>' + h(a.actor_name || (a.ip === 'cli' ? 'Consola' : '')) + '</td>' +
          '<td>' + h(a.subject_name || '') + '</td><td class="num">' + (a.amount === null ? '' : a.amount) + '</td><td class="detalle-json">' + h(detalles(a.details)) + '</td><td>' + h(a.ip || '') + '</td><td><code>' + h(a.hash) + '</code></td></tr>';
      }).join('') : '<tr><td colspan="9" class="vacio">Sin registros.</td></tr>';
      $('#a-total').textContent = r.total > r.rows.length ? 'Mostrando los ' + r.rows.length + ' más recientes de ' + r.total + '.' : r.total + ' registro(s).';
    } catch (e) { err(e); }
  }

  document.addEventListener('DOMContentLoaded', async function () {
    yo = await PG.sesion(['admin']);
    $('#quien').textContent = yo.full_name;
    PG.alObligarCambio = function () { PG.cambiarSecreto(yo, true); };
    if (yo.must_change_secret) { PG.cambiarSecreto(yo, true); return; }
    PG.pie();

    $('#a-evento').innerHTML += Object.keys(EVENTOS).map(function (k) { return '<option value="' + k + '">' + h(EVENTOS[k]) + '</option>'; }).join('');
    $$('.admin-nav [role=tab]').forEach(function (b) { b.addEventListener('click', function () { seccion(b.dataset.sec); }); });
    $('#comprobar').addEventListener('click', comprobarIntegridad);
    $('#recargas-cola').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-accion]');
      if (!b || b.disabled) return;
      accionRecarga(+b.closest('.solicitud').dataset.id, b.dataset.accion, b);
    });
    $('#mi-clave').addEventListener('click', function () { PG.cambiarSecreto(yo, false); });
    $('#nuevo-usuario').addEventListener('click', nuevoUsuario);
    ['#u-q'].forEach(function (s) { $(s).addEventListener('input', debounce(cargarUsuarios)); });
    ['#u-rol', '#u-estado'].forEach(function (s) { $(s).addEventListener('change', cargarUsuarios); });
    $('#m-q').addEventListener('input', debounce(cargarMovimientos));
    ['#m-tipo', '#m-desde', '#m-hasta'].forEach(function (s) { $(s).addEventListener('change', cargarMovimientos); });
    $('#s-dia').addEventListener('change', cargarSolicitudes);
    ['#a-evento', '#a-desde', '#a-hasta'].forEach(function (s) { $(s).addEventListener('change', cargarAuditoria); });
    enlazarRevertir($('#movimientos'), cargarMovimientos);
    enlazarRevertir($('#usuario-ficha'), function () { verUsuario(fichaActual); });

    // Clic en filas / enlaces de usuario en cualquier sección.
    document.addEventListener('click', function (e) {
      var v = e.target.closest('[data-ver]');
      if (v) { e.preventDefault(); verUsuario(+v.dataset.ver); return; }
      var a = e.target.closest('[data-activar]');
      if (a) { PG.api('PATCH', 'admin/users/' + a.dataset.activar, { status: 'active' }).then(function () { PG.tostada('Cuenta activada.', 'ok'); cargarResumen(); }, err); return; }
      var dbq = e.target.closest('[data-desbloquear]');
      if (dbq) { PG.api('POST', 'admin/users/' + dbq.dataset.desbloquear + '/unlock', {}).then(function () { PG.tostada('Desbloqueada.', 'ok'); cargarResumen(); }, err); }
    });
    $('#usuarios').addEventListener('keydown', function (e) {
      var tr = e.target.closest('[data-ver]');
      if (tr && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); verUsuario(+tr.dataset.ver); }
    });

    try { $('#qr-url').textContent = (await PG.api('GET', 'admin/stats')).public_url; } catch (e) { /* */ }
    var inicial = (location.hash || '#resumen').slice(1);
    seccion(['resumen', 'recargas', 'usuarios', 'movimientos', 'solicitudes', 'auditoria', 'qr'].indexOf(inicial) >= 0 ? inicial : 'resumen');
    sondearRecargas();
  });
})();

/* Moneda Gallardito en 3D (CSS 3D, sin librerías).
 *   const m = Moneda3D.montar(elemento, { tam: 220, girar: true, interactiva: true });
 *   m.celebrar();   // giro rápido (p. ej. al confirmarse un pago)
 *   m.voltear();    // muestra la otra cara
 * Las caras son assets/img/gallardito-anverso.svg y gallardito-reverso.svg.
 */
(function () {
  'use strict';
  var BASE = (document.currentScript && document.currentScript.src.replace(/js\/moneda3d\.js.*$/, '')) || 'assets/';
  var reducir = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function montar(el, op) {
    op = op || {};
    var tam = op.tam || 220;
    var grosor = Math.max(6, Math.round(tam * 0.075));
    var segmentos = op.segmentos || 64;
    var r = tam / 2;

    el.classList.add('moneda3d');
    el.style.setProperty('--tam', tam + 'px');
    el.setAttribute('role', 'img');
    el.setAttribute('aria-label', op.etiqueta || 'Moneda Gallardito en 3D: anverso con la mascota y reverso con La Isleta. Se puede girar.');

    var cuerpo = document.createElement('div');
    cuerpo.className = 'moneda3d__cuerpo';

    var anverso = new Image();
    anverso.src = BASE + 'img/gallardito-anverso.svg';
    anverso.alt = '';
    anverso.className = 'moneda3d__cara';
    anverso.draggable = false;
    anverso.style.transform = 'translateZ(' + (grosor / 2) + 'px)';

    var reverso = new Image();
    reverso.src = BASE + 'img/gallardito-reverso.svg';
    reverso.alt = '';
    reverso.className = 'moneda3d__cara';
    reverso.draggable = false;
    reverso.style.transform = 'rotateY(180deg) translateZ(' + (grosor / 2) + 'px)';

    // Canto estriado: N rectángulos alrededor del eje de la moneda.
    var ancho = (2 * Math.PI * (r - 1.5)) / segmentos + 0.6;
    var canto = document.createDocumentFragment();
    for (var i = 0; i < segmentos; i++) {
      var s = document.createElement('span');
      var ang = (360 / segmentos) * i;
      var luz = 0.62 + 0.38 * Math.cos(((ang - 35) * Math.PI) / 180);
      s.className = 'moneda3d__canto';
      s.style.width = ancho + 'px';
      s.style.height = grosor + 'px';
      s.style.marginLeft = -ancho / 2 + 'px';
      s.style.marginTop = -grosor / 2 + 'px';
      s.style.filter = 'brightness(' + luz.toFixed(3) + ')';
      s.style.transform = 'rotateZ(' + ang + 'deg) translateY(' + -(r - 1.5) + 'px) rotateX(90deg)';
      canto.appendChild(s);
    }
    cuerpo.appendChild(canto);
    cuerpo.appendChild(anverso);
    cuerpo.appendChild(reverso);
    el.appendChild(cuerpo);

    // ---- estado de giro
    var rotY = op.inicioY || -18, rotX = op.inicioX || 8;
    var vel = (op.girar && !reducir) ? (op.velocidad || 0.35) : 0;
    var velBase = vel;
    var arrastrando = false, ultX = 0, ultY = 0, ultT = 0, inercia = 0;
    var raf = null, visible = true;

    function pintar() {
      cuerpo.style.transform = 'rotateX(' + rotX.toFixed(2) + 'deg) rotateY(' + rotY.toFixed(2) + 'deg)';
    }
    function paso() {
      raf = null;
      if (!arrastrando) {
        if (Math.abs(inercia) > 0.05) {
          rotY += inercia;
          inercia *= 0.95;
        } else {
          inercia = 0;
          rotY += vel;
          rotX += (8 - rotX) * 0.04;
        }
      }
      pintar();
      if (visible && (vel || inercia || arrastrando)) raf = requestAnimationFrame(paso);
    }
    function arrancar() { if (!raf) raf = requestAnimationFrame(paso); }

    if (op.interactiva !== false) {
      el.classList.add('moneda3d--interactiva');
      el.tabIndex = 0;
      el.addEventListener('pointerdown', function (e) {
        arrastrando = true; inercia = 0;
        ultX = e.clientX; ultY = e.clientY; ultT = performance.now();
        el.setPointerCapture(e.pointerId);
        arrancar();
      });
      el.addEventListener('pointermove', function (e) {
        if (!arrastrando) return;
        var dx = e.clientX - ultX, dy = e.clientY - ultY, ahora = performance.now();
        rotY += dx * 0.6;
        rotX = Math.max(-50, Math.min(50, rotX - dy * 0.4));
        inercia = (dx * 0.6) / Math.max(1, (ahora - ultT) / 16);
        ultX = e.clientX; ultY = e.clientY; ultT = ahora;
      });
      function soltar() { arrastrando = false; arrancar(); }
      el.addEventListener('pointerup', soltar);
      el.addEventListener('pointercancel', soltar);
      el.addEventListener('dblclick', function () { voltear(); });
      el.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowLeft') { rotY -= 15; pintar(); }
        else if (e.key === 'ArrowRight') { rotY += 15; pintar(); }
        else if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); voltear(); }
      });
    }

    // Ahorra batería: para la animación cuando no se ve.
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (ents) {
        visible = ents[0].isIntersecting;
        if (visible) arrancar();
      }).observe(el);
    }
    document.addEventListener('visibilitychange', function () {
      visible = !document.hidden;
      if (visible) arrancar();
    });

    function voltear() {
      inercia = 0;
      var destino = Math.round((rotY + 180) / 180) * 180;
      var t0 = performance.now(), desde = rotY, dur = reducir ? 1 : 600;
      var v = vel; vel = 0;
      (function anim(t) {
        var k = Math.min(1, (t - t0) / dur);
        rotY = desde + (destino - desde) * (1 - Math.pow(1 - k, 3));
        pintar();
        if (k < 1) requestAnimationFrame(anim); else { vel = v; arrancar(); }
      })(t0);
    }

    function celebrar() {
      if (reducir) { voltear(); return; }
      inercia = 28;
      arrancar();
    }

    pintar();
    arrancar();
    return { voltear: voltear, celebrar: celebrar, parar: function () { vel = 0; }, seguir: function () { vel = velBase; arrancar(); } };
  }

  window.Moneda3D = { montar: montar };
})();

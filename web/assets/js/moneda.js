/* Página de la moneda: Gallardito en 3D. */
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var ancho = Math.min(320, Math.round(window.innerWidth * 0.7));
  var m = window.Moneda3D.montar(document.getElementById('moneda-grande'), { tam: ancho, girar: true, velocidad: 0.5 });
  document.getElementById('voltear').addEventListener('click', m.voltear);
  document.getElementById('lanzar').addEventListener('click', m.celebrar);
  window.PG.pie();
});

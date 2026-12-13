// Réglages → Matériaux, « Mes matériaux » : seuls les champs utiles au calcul choisi sont montrés
// (par m², rendement, tuile ou ardoise rang par rang, quantité fixe).
(function () {
  'use strict';
  function refresh(box) {
    var select = box.querySelector('[data-custom-rule]');
    if (!select) { return; }
    var rule = select.value;
    box.querySelectorAll('[data-rule-only]').forEach(function (el) {
      el.hidden = el.getAttribute('data-rule-only').split(' ').indexOf(rule) === -1;
    });
  }
  document.querySelectorAll('[data-custom-material]').forEach(function (box) {
    refresh(box);
    box.addEventListener('change', function (event) {
      if (event.target.matches('[data-custom-rule]')) { refresh(box); }
    });
  });
})();

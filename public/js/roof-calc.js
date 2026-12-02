// Calcul de surface de toiture (longueur × largeur, corrigé de la pente) pour remplir la quantité d'une ligne.
(function () {
  'use strict';

  var dialog = document.querySelector('[data-roof-dialog]');
  var tpl = document.getElementById('tpl-roof-pan');
  if (!dialog || !tpl) { return; }

  var pans = dialog.querySelector('[data-roof-pans]');
  var totalBox = dialog.querySelector('[data-roof-total]');
  var deduct = dialog.querySelector('[data-roof-deduct]');
  var target = null;
  var total = 0;

  function num(value) {
    var n = parseFloat(String(value || '').replace(/\s/g, '').replace(',', '.'));
    return isFinite(n) ? n : 0;
  }
  function fmt(n) { return n.toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

  function panSurface(pan) {
    var get = function (key) { return pan.querySelector('[data-roof="' + key + '"]'); };
    var length = num(get('length').value);
    var width = num(get('width').value);
    var slope = num(get('slope').value);
    var count = Math.max(1, Math.round(num(get('count').value) || 1));
    var angle = get('slope_unit').value === 'pct' ? Math.atan(slope / 100) : slope * Math.PI / 180;
    // Mesure au sol : la surface réelle du rampant est plus grande (÷ cos de l'angle).
    var factor = slope > 0 && angle < Math.PI / 2 * 0.95 ? 1 / Math.cos(angle) : 1;
    var surface = length * width * factor * count;
    pan.querySelector('[data-roof-pan-total]').textContent = surface ? fmt(surface) + ' m²' + (factor > 1 ? ' (coefficient de pente ' + factor.toFixed(3).replace('.', ',') + ')' : '') : '';
    return surface;
  }

  function recalc() {
    total = 0;
    pans.querySelectorAll('[data-roof-pan]').forEach(function (pan, index) {
      pan.querySelector('[data-roof-label]').textContent = 'Pan ' + (index + 1);
      total += panSurface(pan);
    });
    total = Math.max(0, total - num(deduct.value));
    total = Math.round(total * 100) / 100;
    totalBox.textContent = fmt(total) + ' m²';
  }

  function addPan() {
    pans.appendChild(tpl.content.cloneNode(true));
    recalc();
  }

  document.addEventListener('click', function (event) {
    var opener = event.target.closest('[data-roof-calc]');
    if (!opener) { return; }
    event.preventDefault();
    target = opener.closest('[data-line]');
    if (!pans.children.length) { addPan(); }
    recalc();
    dialog.showModal();
  });

  dialog.querySelector('[data-roof-add]').addEventListener('click', addPan);
  dialog.addEventListener('click', function (event) {
    var remove = event.target.closest('[data-roof-remove]');
    if (remove) {
      remove.closest('[data-roof-pan]').remove();
      recalc();
    }
  });
  dialog.addEventListener('input', recalc);
  dialog.addEventListener('change', recalc);

  // Remplit la quantité (et l'unité m² ou ml si elle existe) de la ligne qui a ouvert la fenêtre.
  function applyQuantity(text, unitCode) {
    if (!target) { dialog.close(); return; }
    var quantity = target.querySelector('[name$="[quantity]"]');
    quantity.value = text;
    quantity.dispatchEvent(new Event('input', { bubbles: true }));
    var unit = target.querySelector('select[name$="[unit]"]');
    if (unit) {
      var codes = unitCode === 'ml' ? ['ml', 'm'] : ['m²', 'm2'];
      var match = Array.prototype.find.call(unit.options, function (o) { return codes.indexOf(o.value) !== -1; });
      if (match) { unit.value = match.value; unit.dispatchEvent(new Event('change', { bubbles: true })); }
    }
    dialog.close();
  }

  dialog.querySelector('[data-roof-apply]').addEventListener('click', function () {
    if (total <= 0) { dialog.close(); return; }
    applyQuantity(fmt(total).replace(/[\s\u202F]/g, ''), 'm²');
  });

  // Métrés enregistrés : ceux du client du document d'abord ; un total touché remplit la quantité.
  var saved = [];
  try { saved = JSON.parse((document.getElementById('measurements-data') || {}).textContent || '[]'); } catch (e) { saved = []; }
  var savedSelect = dialog.querySelector('[data-roof-saved-select]');
  var savedTotals = dialog.querySelector('[data-roof-saved-totals]');
  function renderSavedTotals() {
    savedTotals.replaceChildren();
    var measurement = saved.filter(function (m) { return String(m.id) === savedSelect.value; })[0];
    if (!measurement) { return; }
    measurement.totals.forEach(function (t) {
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'chip';
      button.textContent = t.label + ' : ' + t.value + ' ' + t.unit;
      button.addEventListener('click', function () { applyQuantity(t.value, t.unit); });
      savedTotals.appendChild(button);
    });
  }
  function fillSaved() {
    if (!savedSelect) { return; }
    var clientSelect = document.querySelector('[data-client-select]');
    var client = clientSelect ? clientSelect.value : '';
    var mine = saved.filter(function (m) { return client !== '' && String(m.client_id) === client; });
    var others = saved.filter(function (m) { return mine.indexOf(m) === -1; });
    savedSelect.replaceChildren();
    [['Ce client', mine], [mine.length ? 'Autres métrés' : 'Métrés récents', others]].forEach(function (pair) {
      if (!pair[1].length) { return; }
      var group = document.createElement('optgroup');
      group.label = pair[0];
      pair[1].forEach(function (m) { group.appendChild(new Option(m.title, String(m.id))); });
      savedSelect.appendChild(group);
    });
    renderSavedTotals();
  }
  if (savedSelect) {
    savedSelect.addEventListener('change', renderSavedTotals);
    document.addEventListener('click', function (event) { if (event.target.closest('[data-roof-calc]')) { fillSaved(); } });
  }
})();

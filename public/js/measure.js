// Métré : lignes ajoutées ou retirées, champs selon la forme, et calcul en direct (sans enregistrer).
(function () {
  'use strict';

  var form = document.querySelector('[data-measure-form]');
  if (!form) { return; }
  var resultBox = form.querySelector('[data-measure-result]');
  var status = form.querySelector('[data-measure-status]');
  var counter = 1000;

  // ----- Surfaces : libellés et champs selon la forme et le type -----
  function refreshSurface(row) {
    var shape = row.querySelector('[data-surface-shape]').value;
    var type = row.querySelector('[data-surface-type]').value;
    row.querySelectorAll('[data-only]').forEach(function (f) { f.hidden = f.getAttribute('data-only') !== shape; });
    row.querySelectorAll('[data-only-type]').forEach(function (f) { f.hidden = f.getAttribute('data-only-type') !== type; });
    ['[data-label-a]', '[data-label-h]'].forEach(function (sel) {
      var label = row.querySelector(sel);
      if (label && label.getAttribute('data-' + shape)) { label.textContent = label.getAttribute('data-' + shape); }
    });
  }

  // ----- Numérotation et liste « Déduire de » des ouvertures -----
  function renumber() {
    var names = [];
    form.querySelectorAll('[data-rows="surfaces"] [data-row]').forEach(function (row, i) {
      var label = row.querySelector('[name$="[label]"]').value.trim();
      row.querySelector('[data-row-number]').textContent = 'Surface ' + (i + 1);
      names.push('Surface ' + (i + 1) + (label ? ' — ' + label : ''));
      refreshSurface(row);
    });
    form.querySelectorAll('[data-rows="openings"] [data-row]').forEach(function (row, i) {
      row.querySelector('[data-row-number]').textContent = 'Ouverture ' + (i + 1);
      var select = row.querySelector('[data-surface-ref]');
      var current = select.value || select.getAttribute('data-selected') || '1';
      select.innerHTML = '';
      names.forEach(function (name, n) {
        var option = document.createElement('option');
        option.value = String(n + 1);
        option.textContent = name;
        if (String(n + 1) === current) { option.selected = true; }
        select.appendChild(option);
      });
    });
    form.querySelectorAll('[data-rows="lengths"] [data-row]').forEach(function (row, i) {
      row.querySelector('[data-row-number]').textContent = 'Longueur ' + (i + 1);
    });
  }

  form.addEventListener('click', function (event) {
    var add = event.target.closest('[data-add-row]');
    if (add) {
      var kind = add.getAttribute('data-add-row');
      var tpl = document.getElementById('tpl-' + kind);
      var html = tpl.innerHTML.replace(/__i__/g, String(counter++));
      var holder = document.createElement('div');
      holder.innerHTML = html;
      var row = holder.firstElementChild;
      form.querySelector('[data-rows="' + kind + '"]').appendChild(row);
      renumber();
      var first = row.querySelector('input[type=text]');
      if (first) { first.focus(); }
      schedule();
      return;
    }
    var remove = event.target.closest('[data-remove-row]');
    if (remove) {
      remove.closest('[data-row]').remove();
      renumber();
      schedule();
    }
  });

  // ----- Adresse du chantier : seulement celles du client choisi -----
  var clientSelect = form.querySelector('[data-measure-client]');
  var worksiteSelect = form.querySelector('[data-measure-worksite]');
  function refreshWorksites() {
    var client = clientSelect.value;
    Array.prototype.forEach.call(worksiteSelect.options, function (option) {
      var owner = option.getAttribute('data-client');
      if (!owner) { return; }
      option.hidden = owner !== client;
      option.disabled = owner !== client;
      if (option.disabled && option.selected) { worksiteSelect.value = ''; }
    });
  }
  clientSelect.addEventListener('change', refreshWorksites);
  refreshWorksites();

  // ----- Calcul en direct -----
  var timer = null;
  var pending = null;
  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(preview, 400);
  }
  function preview() {
    var data = new FormData(form);
    data.delete('_method');
    if (pending) { pending.abort(); }
    pending = window.AbortController ? new AbortController() : null;
    if (status) { status.textContent = 'Calcul…'; }
    fetch(form.getAttribute('data-preview-url'), {
      method: 'POST',
      body: data,
      headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      signal: pending ? pending.signal : undefined
    }).then(function (r) {
      if (!r.ok) { throw new Error(String(r.status)); }
      return r.json();
    }).then(function (json) {
      resultBox.innerHTML = json.html;
      if (status) { status.textContent = ''; }
    }).catch(function (e) {
      if (e && e.name === 'AbortError') { return; }
      if (status) { status.textContent = 'Calcul indisponible (connexion ?) : il sera fait à l\'enregistrement.'; }
    });
  }

  form.addEventListener('input', function (event) {
    if (event.target.matches('[name$="[label]"]')) { renumber(); }
    schedule();
  });
  form.addEventListener('change', function (event) {
    if (event.target.matches('[data-surface-shape], [data-surface-type]')) { refreshSurface(event.target.closest('[data-row]')); }
    schedule();
  });

  renumber();
})();

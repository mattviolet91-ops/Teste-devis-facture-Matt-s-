// Métré : lignes ajoutées ou retirées, champs et schéma selon la forme, modèles de toiture,
// calcul immédiat dans le téléphone (même sans réseau, voir measure-core.js).
// Page « Liste de commande » : copier ou partager la liste.
(function () {
  'use strict';

  function toggle(el, visible) { el.toggleAttribute('hidden', !visible); }

  // ---------- Liste de commande : copier / partager ----------
  var orderText = document.querySelector('[data-order-text]');
  if (orderText) {
    var copyButton = document.querySelector('[data-order-copy]');
    var shareButton = document.querySelector('[data-order-share]');
    var orderStatus = document.querySelector('[data-order-status]');
    if (copyButton) {
      var say = function (text) { if (orderStatus) { orderStatus.textContent = text; } };
      // Sans presse-papiers : le texte s'affiche, sélectionné, pour le copier à la main.
      var fallback = function () {
        orderText.hidden = false;
        orderText.focus();
        orderText.select();
        var copied = false;
        try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
        say(copied ? 'Liste copiée : collez-la dans un SMS, WhatsApp ou un email.' : 'Sélectionnez le texte ci-dessous puis copiez-le.');
      };
      copyButton.addEventListener('click', function () {
        if (navigator.clipboard && window.isSecureContext) {
          navigator.clipboard.writeText(orderText.value).then(function () { say('Liste copiée : collez-la dans un SMS, WhatsApp ou un email.'); }, fallback);
        } else {
          fallback();
        }
      });
    }
    if (shareButton && navigator.share) {
      shareButton.hidden = false;
      shareButton.addEventListener('click', function () {
        navigator.share({ title: document.title, text: orderText.value }).catch(function () {});
      });
    }
  }

  var form = document.querySelector('[data-measure-form]');
  var Core = window.MeasureCore;
  if (!form || !Core) { return; }
  var config = JSON.parse(document.getElementById('measure-config').textContent);
  var resultBox = form.querySelector('[data-measure-result]');
  var counter = 1000;
  var last = null;

  var KEYS = {
    surfaces: ['type', 'shape', 'label', 'a', 'b', 'h', 'h2', 'slope', 'slope_unit', 'count'],
    openings: ['label', 'w', 'h', 'count', 'surface'],
    lengths: ['type', 'label', 'length', 'count'],
    services: ['catalog_item_id', 'basis', 'qty']
  };

  function rows(kind) { return Array.prototype.slice.call(form.querySelectorAll('[data-rows="' + kind + '"] > [data-row]')); }
  function field(row, key) { return row.querySelector('[name$="[' + key + ']"]'); }
  function pick(row, keys) {
    var out = {};
    keys.forEach(function (k) { var f = field(row, k); out[k] = f ? f.value : ''; });
    return out;
  }

  function collect() {
    var data = { margin: form.querySelector('[name="margin"]').value, materials: [] };
    Object.keys(KEYS).forEach(function (kind) { data[kind] = rows(kind).map(function (r) { return pick(r, KEYS[kind]); }); });
    form.querySelectorAll('[data-material]').forEach(function (box) {
      if (box.querySelector('input[type=checkbox]').checked) {
        var coats = box.querySelector('[name$="[coats]"]');
        data.materials.push({ key: box.getAttribute('data-material'), coats: coats ? coats.value : '' });
      }
    });
    return data;
  }

  // ---------- Affichage du résultat (même présentation que measurements/_result) ----------
  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) { node.className = className; }
    if (text !== undefined) { node.textContent = text; }
    return node;
  }
  function money(cents) {
    var euros = Core.format(Math.abs(cents) / 100, 2);
    if (euros.indexOf(',') === -1) { euros += ',00'; } else if (/,\d$/.test(euros)) { euros += '0'; }
    return (cents < 0 ? '−' : '') + euros + ' €';
  }
  function statItem(list, label, value, detail, extra) {
    var li = el('li');
    var span = el('span', '', label);
    if (detail) { span.appendChild(el('br')); span.appendChild(el('span', 'muted small', detail)); }
    var strong = el('strong', '', value);
    if (extra) { strong.appendChild(el('br')); strong.appendChild(el('span', 'small', extra)); }
    li.appendChild(span);
    li.appendChild(strong);
    list.appendChild(li);
    return li;
  }

  function render(result) {
    var box = document.createDocumentFragment();
    result.problems.forEach(function (p) { var n = el('p', 'alert alert-error small', p); n.setAttribute('role', 'alert'); box.appendChild(n); });

    var totals = el('ul', 'stat-list measure-totals');
    Object.keys(result.by_surface).forEach(function (t) {
      if (result.by_surface[t] > 0) { statItem(totals, config.surfaceTotals[t], Core.format(result.by_surface[t]) + ' m²'); }
    });
    Object.keys(result.by_length).forEach(function (t) {
      if (result.by_length[t] > 0) { statItem(totals, config.lengthTypes[t], Core.format(result.by_length[t]) + ' ml'); }
    });
    box.appendChild(totals.children.length ? totals : el('p', 'muted small', 'Saisissez des mesures : les surfaces et les quantités s\'affichent ici.'));

    if (result.surfaces.some(function (s) { return s.gross > 0; })) {
      var details = el('details', 'measure-detail');
      details.appendChild(el('summary', '', 'Détail des surfaces'));
      var list = el('ul', 'stat-list');
      result.surfaces.forEach(function (s) {
        var li = el('li');
        var span = el('span', '', s.number + '. ' + (s.label || s.type_label) + (s.count > 1 ? ' × ' + s.count : ''));
        if (s.rampant !== null) { span.appendChild(el('span', 'muted small', ' · rampant ' + Core.format(s.rampant) + ' m · pente ' + Core.format(s.slope_deg, 1) + '° (' + Core.format(s.slope_pct, 0) + ' %)')); }
        if (s.openings > 0) { span.appendChild(el('span', 'muted small', ' · − ' + Core.format(s.openings) + ' m² d\'ouvertures')); }
        li.appendChild(span);
        li.appendChild(el('strong', '', Core.format(s.area) + ' m²'));
        list.appendChild(li);
      });
      details.appendChild(list);
      box.appendChild(details);
    }

    var services = result.services.filter(function (s) { return s.catalog_item_id && config.catalog[s.catalog_item_id]; });
    if (services.length) {
      box.appendChild(el('h3', 'measure-subtitle', 'Prestations'));
      var slist = el('ul', 'stat-list measure-materials');
      var sum = 0;
      services.forEach(function (s) {
        var item = config.catalog[s.catalog_item_id];
        var amount = Math.round(s.quantity * item.price);
        sum += amount;
        statItem(slist, item.name, money(amount) + ' HT', s.basis_label + ' : ' + Core.format(s.quantity) + ' ' + (item.unit || '') + ' × ' + money(item.price));
      });
      statItem(slist, 'Total des prestations', money(sum) + ' HT');
      box.appendChild(slist);
    }

    if (result.materials.length) {
      box.appendChild(el('h3', 'measure-subtitle', 'Matériaux' + (result.margin > 0 ? ' (marge de ' + Core.format(result.margin) + ' % comprise)' : '')));
      var mlist = el('ul', 'stat-list measure-materials');
      result.materials.forEach(function (m) {
        statItem(mlist, m.name, Core.format(m.quantity) + ' ' + m.unit, m.detail, m.packs !== null ? 'soit ' + m.packs + ' × ' + m.pack_label : null);
      });
      box.appendChild(mlist);
    }

    resultBox.replaceChildren(box);
  }

  // Sous chaque ligne : la surface, le rampant et la pente, ou le montant de la prestation.
  function rowInfos(result) {
    rows('surfaces').forEach(function (row, i) {
      var s = result.surfaces[i];
      var info = row.querySelector('[data-row-info]');
      if (!s || !info) { return; }
      var parts = [];
      if (s.gross > 0) { parts.push('= ' + Core.format(s.area) + ' m²' + (s.count > 1 ? ' (' + s.count + ' identiques)' : '')); }
      if (s.rampant !== null && s.gross > 0) { parts.push('rampant ' + Core.format(s.rampant) + ' m', 'pente ' + Core.format(s.slope_deg, 1) + '° (' + Core.format(s.slope_pct, 0) + ' %)'); }
      if (s.openings > 0) { parts.push('− ' + Core.format(s.openings) + ' m² d\'ouvertures'); }
      info.textContent = parts.join(' · ');
    });
    rows('services').forEach(function (row, i) {
      var s = result.services[i];
      var info = row.querySelector('[data-row-info]');
      var item = s && s.catalog_item_id ? config.catalog[s.catalog_item_id] : null;
      if (!info) { return; }
      info.textContent = item ? '= ' + Core.format(s.quantity) + ' ' + (item.unit || '') + ' × ' + money(item.price) + ' = ' + money(Math.round(s.quantity * item.price)) + ' HT' : '';
    });
  }

  function recalc() {
    last = Core.calculate(collect(), config);
    render(last);
    rowInfos(last);
  }
  var timer = null;
  function schedule() { clearTimeout(timer); timer = setTimeout(recalc, 120); }

  // ---------- Surfaces : champs, libellés et schéma selon la forme et le type ----------
  function refreshSurface(row) {
    var shape = row.querySelector('[data-surface-shape]').value;
    var type = row.querySelector('[data-surface-type]').value;
    row.querySelectorAll('[data-only]').forEach(function (f) { toggle(f, f.getAttribute('data-only') === shape); });
    row.querySelectorAll('[data-only-type]').forEach(function (f) { toggle(f, f.getAttribute('data-only-type') === type); });
    ['[data-label-a]', '[data-label-h]'].forEach(function (sel) {
      var label = row.querySelector(sel);
      if (label && label.getAttribute('data-' + shape)) { label.textContent = label.getAttribute('data-' + shape); }
    });
  }
  function refreshService(row) {
    var basis = row.querySelector('[data-service-basis]').value;
    row.querySelectorAll('[data-only-basis]').forEach(function (f) { toggle(f, f.getAttribute('data-only-basis') === basis); });
  }
  // Prestation choisie : quantité proposée selon son unité (m² → toiture, ml → égout, sinon saisie).
  function defaultBasis(row) {
    var option = row.querySelector('[data-service-item]').selectedOptions[0];
    var unit = option ? (option.getAttribute('data-unit') || '').toLowerCase() : '';
    var basis = row.querySelector('[data-service-basis]');
    var totals = last || { by_surface: {}, by_length: {} };
    if (unit === 'm²' || unit === 'm2') { basis.value = totals.by_surface.roof > 0 ? 'surface:roof' : 'surface:all'; }
    else if (unit === 'ml' || unit === 'm') { basis.value = totals.by_length.eaves > 0 ? 'length:eaves' : 'length:all'; }
    else {
      basis.value = 'fixed';
      var qty = field(row, 'qty');
      if (qty && !qty.value) { qty.value = '1'; }
    }
    refreshService(row);
  }

  // ---------- Numérotation et liste « Déduire de » des ouvertures ----------
  function renumber() {
    var names = [];
    rows('surfaces').forEach(function (row, i) {
      var label = field(row, 'label').value.trim();
      row.querySelector('[data-row-number]').textContent = 'Surface ' + (i + 1);
      names.push('Surface ' + (i + 1) + (label ? ' — ' + label : ''));
      refreshSurface(row);
    });
    rows('openings').forEach(function (row, i) {
      row.querySelector('[data-row-number]').textContent = 'Ouverture ' + (i + 1);
      var select = row.querySelector('[data-surface-ref]');
      var current = select.value || select.getAttribute('data-selected') || '1';
      select.replaceChildren();
      names.forEach(function (name, n) {
        var option = new Option(name, String(n + 1));
        option.selected = String(n + 1) === current;
        select.appendChild(option);
      });
    });
    rows('lengths').forEach(function (row, i) { row.querySelector('[data-row-number]').textContent = 'Longueur ' + (i + 1); });
    rows('services').forEach(function (row, i) {
      row.querySelector('[data-row-number]').textContent = 'Prestation ' + (i + 1);
      refreshService(row);
    });
  }

  function addRow(kind, values) {
    var tpl = document.getElementById('tpl-' + kind);
    if (!tpl) { return null; }
    var holder = document.createElement('div');
    holder.innerHTML = tpl.innerHTML.replace(/__i__/g, String(counter++));
    var row = holder.firstElementChild;
    if (values) {
      Object.keys(values).forEach(function (k) { var f = field(row, k); if (f) { f.value = values[k]; } });
    }
    form.querySelector('[data-rows="' + kind + '"]').appendChild(row);
    return row;
  }

  form.addEventListener('click', function (event) {
    var add = event.target.closest('[data-add-row]');
    if (add) {
      var row = addRow(add.getAttribute('data-add-row'));
      renumber();
      var first = row && row.querySelector('input[type=text], select');
      if (first) { first.focus(); }
      recalc();
      return;
    }
    var remove = event.target.closest('[data-remove-row]');
    if (remove) {
      remove.closest('[data-row]').remove();
      renumber();
      recalc();
    }
  });

  form.addEventListener('input', function (event) {
    if (event.target.matches('[name$="[label]"]')) { renumber(); }
    schedule();
  });
  form.addEventListener('change', function (event) {
    var row = event.target.closest('[data-row]');
    if (event.target.matches('[data-surface-shape], [data-surface-type]')) { refreshSurface(row); }
    if (event.target.matches('[data-service-item]')) { defaultBasis(row); }
    if (event.target.matches('[data-service-basis]')) { refreshService(row); }
    recalc();
  });

  // ---------- Adresse du chantier : seulement celles du client choisi ----------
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

  // ---------- Modèle de toiture ----------
  var dialog = document.querySelector('[data-roof-template]');
  if (dialog) {
    var tpl = function (key) { return dialog.querySelector('[data-tpl="' + key + '"]'); };
    var problemsBox = dialog.querySelector('[data-tpl-problems]');
    var preview = dialog.querySelector('[data-tpl-preview]');
    var params = function () {
      var kind = dialog.querySelector('input[name="tpl_kind"]:checked');
      return {
        kind: kind ? kind.value : 'gable2', length: tpl('length').value, width: tpl('width').value,
        slope: tpl('slope').value, slopeUnit: tpl('slope_unit').value, overhang: tpl('overhang').value, wallHeight: tpl('wall').value
      };
    };
    var labels = function () {
      var shed = params().kind === 'shed';
      dialog.querySelector('[data-tpl-label-length]').textContent = shed ? 'Longueur, le long de la gouttière (m)' : 'Longueur de la maison (m)';
      dialog.querySelector('[data-tpl-label-width]').textContent = shed ? 'Profondeur, dans le sens de la pente (m)' : 'Largeur de la maison (m)';
    };
    var update = function () {
      labels();
      var res = Core.roofTemplate(params());
      if (res.problems.length) { preview.textContent = ''; return res; }
      var calc = Core.calculate({ surfaces: res.surfaces, lengths: res.lengths }, config);
      var bits = ['Toiture ≈ ' + Core.format(calc.by_surface.roof) + ' m²'];
      ['ridge', 'eaves', 'verge', 'hip'].forEach(function (t) { if (calc.by_length[t] > 0) { bits.push(config.lengthTypes[t].toLowerCase() + ' ' + Core.format(calc.by_length[t]) + ' ml'); } });
      if (calc.by_surface.wall > 0) { bits.push('murs ' + Core.format(calc.by_surface.wall) + ' m²'); }
      if (calc.by_surface.gable > 0) { bits.push('pignons ' + Core.format(calc.by_surface.gable) + ' m²'); }
      preview.textContent = bits.join(' · ');
      problemsBox.hidden = true;
      return res;
    };
    dialog.addEventListener('input', update);
    dialog.addEventListener('change', update);
    dialog.querySelector('[data-tpl-apply]').addEventListener('click', function () {
      var res = update();
      if (res.problems.length) {
        problemsBox.textContent = res.problems.join(' ');
        problemsBox.hidden = false;
        return;
      }
      if (tpl('replace').checked) {
        ['surfaces', 'openings', 'lengths'].forEach(function (kind) { rows(kind).forEach(function (r) { r.remove(); }); });
      }
      res.surfaces.forEach(function (values) { addRow('surfaces', values); });
      res.lengths.forEach(function (values) { addRow('lengths', values); });
      renumber();
      recalc();
      dialog.close();
      var target = document.getElementById('surfaces');
      if (target) { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    });
  }

  renumber();
  recalc();
})();

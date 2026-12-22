// Métré : lignes ajoutées, copiées ou retirées, champs et schéma selon la forme, modèles de toiture,
// vue aérienne, dictée, calculs dans les cases, et calcul immédiat dans le téléphone (même sans
// réseau, voir measure-core.js).
// Page « Liste de commande » : copier ou partager la liste, choisir le fournisseur.
(function () {
  'use strict';

  function toggle(el, visible) { el.toggleAttribute('hidden', !visible); }

  // ---------- Liste de commande : copier / partager, fournisseur ----------
  var orderText = document.querySelector('[data-order-text]');
  if (orderText) {
    var copyButton = document.querySelector('[data-order-copy]');
    var shareButton = document.querySelector('[data-order-share]');
    var orderStatus = document.querySelector('[data-order-status]');
    if (copyButton) {
      var sayOrder = function (text) { if (orderStatus) { orderStatus.textContent = text; } };
      // Sans presse-papiers : le texte s'affiche, sélectionné, pour le copier à la main.
      var fallback = function () {
        orderText.hidden = false;
        orderText.focus();
        orderText.select();
        var copied = false;
        try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
        sayOrder(copied ? 'Liste copiée : collez-la dans un SMS, WhatsApp ou un email.' : 'Sélectionnez le texte ci-dessous puis copiez-le.');
      };
      copyButton.addEventListener('click', function () {
        if (navigator.clipboard && window.isSecureContext) {
          navigator.clipboard.writeText(orderText.value).then(function () { sayOrder('Liste copiée : collez-la dans un SMS, WhatsApp ou un email.'); }, fallback);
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
  var supplierSelect = document.querySelector('[data-supplier-select]');
  var supplierEmail = document.querySelector('[data-supplier-email]');
  if (supplierSelect && supplierEmail) {
    supplierSelect.addEventListener('change', function () { if (supplierSelect.value) { supplierEmail.value = supplierSelect.value; } });
  }

  var form = document.querySelector('[data-measure-form]');
  var Core = window.MeasureCore;
  if (!form || !Core) { return; }
  var config = JSON.parse(document.getElementById('measure-config').textContent);
  // Franchise de TVA : prix TTC ; entreprise assujettie : HT (comme les pages du serveur).
  var TAX = ' ' + (config.tax || 'HT');
  var resultBox = form.querySelector('[data-measure-result]');
  var statusBox = form.querySelector('[data-measure-status]');
  var quickSurface = form.querySelector('[data-quick-surface]');
  var counter = 1000;
  var last = null;

  // Message sous les boutons (calcul, dictée, copie) ; effacé au bout de quelques secondes pour garder la place.
  var sayTimer = null;
  function say(text, keep) {
    if (!statusBox) { return; }
    statusBox.textContent = text;
    clearTimeout(sayTimer);
    if (!keep) { sayTimer = setTimeout(function () { statusBox.textContent = ''; }, 8000); }
  }

  var KEYS = {
    surfaces: ['type', 'shape', 'label', 'a', 'b', 'h', 'h2', 'slope', 'slope_unit', 'count'],
    openings: ['kind', 'label', 'w', 'h', 'count', 'surface'],
    lengths: ['type', 'label', 'length', 'count'],
    scaffolds: ['label', 'length', 'height', 'count'],
    services: ['catalog_item_id', 'basis', 'qty', 'hours', 'option'],
    extras: ['name', 'qty', 'unit', 'cost', 'price', 'option', 'keep']
  };
  var NAMES = { surfaces: 'Surface', openings: 'Ouverture', lengths: 'Longueur', scaffolds: 'Façade', services: 'Prestation', extras: 'Matériau' };

  function rows(kind) { return Array.prototype.slice.call(form.querySelectorAll('[data-rows="' + kind + '"] > [data-row]')); }
  function field(row, key) { return row.querySelector('[name$="[' + key + ']"]'); }
  function read(f) { return f ? (f.type === 'checkbox' ? (f.checked ? '1' : '') : f.value) : ''; }
  function write(f, value) {
    if (!f) { return; }
    if (f.type === 'checkbox') { f.checked = ['', '0', 'false'].indexOf(String(value || '')) === -1; } else { f.value = value; }
  }
  function pick(row, keys) {
    var out = {};
    keys.forEach(function (k) { out[k] = read(field(row, k)); });
    return out;
  }
  function value(name) { var f = form.querySelector('[name="' + name + '"]'); return f ? f.value : ''; }

  function collect() {
    var data = {
      margin: value('margin'), team: value('team'), day_hours: value('day_hours'), materials: [], counts: {}, difficulty: {},
      removal: { kind: value('removal[kind]'), kg: value('removal[kg]') }
    };
    form.querySelectorAll('[data-count]').forEach(function (input) { data.counts[input.getAttribute('data-count')] = input.value; });
    form.querySelectorAll('[data-difficulty]').forEach(function (box) { data.difficulty[box.getAttribute('data-difficulty')] = box.checked ? '1' : ''; });
    Object.keys(KEYS).forEach(function (kind) { data[kind] = rows(kind).map(function (r) { return pick(r, KEYS[kind]); }); });
    form.querySelectorAll('[data-material]').forEach(function (box) {
      if (box.querySelector('[name$="[on]"]').checked) {
        data.materials.push({
          key: box.getAttribute('data-material'),
          coats: read(box.querySelector('[name$="[coats]"]')),
          fixing: read(box.querySelector('[name$="[fixing]"]')),
          qty: read(box.querySelector('[name$="[qty]"]')),
          option: read(box.querySelector('[name$="[option]"]'))
        });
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
    return (cents < 0 ? '−' : '') + euros + ' €';
  }
  function plural(n, word) { return word + (n > 1 ? 's' : ''); }
  function badge(text, className) { return el('span', 'badge' + (className ? ' ' + className : ''), text); }
  // Ligne « libellé / valeur » ; labelBadge : pastille « option » après le libellé.
  function statItem(list, label, valueText, detail, extras, labelBadge) {
    var li = el('li');
    var span = el('span', '', label);
    if (labelBadge) { span.appendChild(document.createTextNode(' ')); span.appendChild(labelBadge); }
    if (detail) { span.appendChild(el('br')); span.appendChild(el('span', 'muted small', detail)); }
    var strong = el('strong', '', valueText);
    (extras || []).forEach(function (extra) {
      if (!extra) { return; }
      strong.appendChild(el('br'));
      strong.appendChild(el('span', extra[1] || 'small', extra[0]));
    });
    li.appendChild(span);
    li.appendChild(strong);
    list.appendChild(li);
    return li;
  }

  // Prix de vente d'une fourniture reliée à la bibliothèque (même règle que MeasurementQuote).
  function unitKey(unit) {
    var u = String(unit || '').trim().toLowerCase();
    if (u === 'm2' || u === 'm²') { return 'm²'; }
    if (['m', 'ml', 'mètre', 'mètres'].indexOf(u) !== -1) { return 'ml'; }
    if (['l', 'litre', 'litres'].indexOf(u) !== -1) { return 'l'; }
    if (['u', 'unité', 'unités', 'pièce', 'pièces', 'pce', 'pcs'].indexOf(u) !== -1) { return 'u'; }
    return u;
  }
  function selling(m) {
    var item = m.catalog_item_id ? config.catalog[m.catalog_item_id] : null;
    if (!item) { return m.price ? Math.round(m.quantity * m.price) : null; }
    // Palettes entières, et la palette entamée en fraction (même règle que le serveur).
    var packs = m.packs !== null ? m.packs + (m.loose && m.pack > 0 ? Core.round(m.loose / m.pack, 2) : 0) : null;
    var quantity = unitKey(item.unit) !== unitKey(m.unit) && packs !== null ? packs : m.quantity;
    return Math.round(quantity * item.price);
  }
  // « 7 × palette de 240 », « 6 × palette de 240 + 131 u au détail », « 131 u au détail ».
  function packText(m) {
    if (m.packs === null || m.packs === undefined) { return null; }
    var loose = m.loose ? Core.format(m.loose) + ' ' + m.unit + ' au détail' : '';
    if (m.packs <= 0) { return loose || null; }
    return m.packs + ' × ' + m.pack_label + (loose ? ' + ' + loose : '');
  }

  function render(result) {
    var box = document.createDocumentFragment();
    result.problems.forEach(function (p) { var n = el('p', 'alert alert-error small', p); n.setAttribute('role', 'alert'); box.appendChild(n); });
    (result.warnings || []).forEach(function (w) { box.appendChild(el('p', 'alert alert-warning small measure-warning', w)); });

    var totals = el('ul', 'stat-list measure-totals');
    var hasMeasures = false;
    Object.keys(result.by_surface).forEach(function (t) {
      if (result.by_surface[t] > 0) { hasMeasures = true; statItem(totals, config.surfaceTotals[t], Core.format(result.by_surface[t]) + ' m²'); }
    });
    Object.keys(result.by_length).forEach(function (t) {
      if (result.by_length[t] > 0) { hasMeasures = true; statItem(totals, config.lengthTypes[t], Core.format(result.by_length[t]) + ' ml'); }
    });
    if (hasMeasures) {
      Object.keys(result.counts).forEach(function (t) {
        if (result.counts[t] > 0) { statItem(totals, config.countTypes[t], String(result.counts[t])); }
      });
      if (result.scaffold.area > 0) {
        statItem(totals, 'Échafaudage', Core.format(result.scaffold.area) + ' m²', Core.format(result.scaffold.length) + ' ml de façade');
      }
      var dp = result.downpipe;
      if (dp) {
        statItem(totals, 'Diamètre des descentes conseillé', dp.diameter ? 'Ø ' + dp.diameter + ' mm' : 'ajoutez une descente',
          Core.format(dp.per) + ' m² de toit en plan par descente (1 cm² de section par m²)');
      }
    }
    box.appendChild(hasMeasures ? totals : el('p', 'muted small', 'Saisissez des mesures : les surfaces et les quantités s\'affichent ici.'));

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

    var r = result.removal;
    if (r) {
      box.appendChild(el('h3', 'measure-subtitle', 'Dépose et déchets'));
      var rlist = el('ul', 'stat-list');
      statItem(rlist, r.label, '≈ ' + Core.format(r.weight / 1000, 1) + ' t',
        Core.format(r.area) + ' m² × ' + Core.format(r.kg_per_m2) + ' kg/m² · ≈ ' + Core.format(r.volume, 1) + ' m³',
        [[r.big_bags + ' ' + plural(r.big_bags, 'big bag') + ' ou ' + r.skips + ' ' + plural(r.skips, 'benne') + ' de 8 m³']]);
      box.appendChild(rlist);
    }

    var services = result.services.filter(function (s) { return s.catalog_item_id && config.catalog[s.catalog_item_id]; });
    if (services.length) {
      box.appendChild(el('h3', 'measure-subtitle', 'Prestations'));
      var slist = el('ul', 'stat-list measure-materials');
      var sum = 0;
      var anyOption = false;
      services.forEach(function (s) {
        var item = config.catalog[s.catalog_item_id];
        var amount = Math.round(s.quantity * item.price);
        if (s.option) { anyOption = true; } else { sum += amount; }
        statItem(slist, item.name, money(amount) + TAX,
          s.basis_label + ' : ' + Core.format(s.quantity) + ' ' + (item.unit || '') + ' × ' + money(item.price) + (s.hours > 0 ? ' · ' + Core.format(s.hours) + ' h' : ''),
          null, s.option ? badge('option', 'badge-info') : null);
      });
      // Chantier difficile : plus-value sur la main d'œuvre, au même pourcentage que le temps.
      if (result.time.extra > 0 && sum > 0) {
        var plus = Math.round(sum * result.time.extra / 100);
        statItem(slist, 'Plus-value pour difficulté (+' + Core.format(result.time.extra, 1) + ' %)', money(plus) + TAX, result.time.extra_labels.join(', '));
        sum += plus;
      }
      statItem(slist, 'Total des prestations' + (anyOption ? ' (hors options)' : ''), money(sum) + TAX);
      box.appendChild(slist);
    }

    var t = result.time;
    if (t.hours > 0) {
      box.appendChild(el('h3', 'measure-subtitle', 'Temps de travail'));
      var tlist = el('ul', 'stat-list');
      statItem(tlist, 'Heures estimées (hors options)', Core.format(t.hours) + ' h',
        t.extra > 0 ? Core.format(t.base_hours) + ' h + ' + Core.format(t.extra, 1) + ' % (' + t.extra_labels.join(', ') + ')' : '');
      statItem(tlist, 'Durée pour ' + t.team + ' ' + plural(t.team, 'personne') + ' (' + Core.format(t.day_hours) + ' h par jour)', 'environ ' + Core.format(t.days, 1) + ' ' + plural(t.days, 'jour'));
      box.appendChild(tlist);
    }

    var buy = 0, sell = 0, gain = 0, gainBase = 0, pairs = 0;
    if (result.materials.length) {
      box.appendChild(el('h3', 'measure-subtitle', 'Matériaux' + (result.margin > 0 ? ' (marge de ' + Core.format(result.margin) + ' % comprise)' : '')));
      var mlist = el('ul', 'stat-list measure-materials');
      result.materials.forEach(function (m) {
        var price = selling(m);
        if (!m.option) {
          buy += m.cost || 0;
          sell += price || 0;
          if (m.cost !== null && price !== null) { pairs++; gain += price - m.cost; gainBase += price; }
        }
        var packs = packText(m);
        statItem(mlist, m.name, Core.format(m.quantity) + ' ' + m.unit, m.detail, [
          packs ? ['soit ' + packs] : null,
          config.showCosts && m.cost !== null ? ['achat ' + money(m.cost) + TAX, 'small muted'] : null,
          m.free && price !== null ? ['vente ' + money(price) + TAX, 'small muted'] : null
        ], m.option ? badge('option', 'badge-info') : (m.manual && !m.free ? badge('saisie') : null));
      });
      box.appendChild(mlist);
    }
    (result.notes || []).forEach(function (n) { box.appendChild(el('p', 'alert alert-info small measure-note', n)); });

    if (config.showCosts && (buy > 0 || sell > 0)) {
      var title = el('h3', 'measure-subtitle', 'Achat et marge des fournitures ');
      title.appendChild(badge('vous seul'));
      box.appendChild(title);
      var clist = el('ul', 'stat-list');
      if (buy > 0) { statItem(clist, 'Achat des matériaux (hors options)', money(buy) + TAX); }
      if (sell > 0) { statItem(clist, 'Vente des fournitures (prix de la bibliothèque)', money(sell) + TAX); }
      if (pairs > 0) {
        statItem(clist, 'Marge sur les fournitures', money(gain) + TAX + (gainBase > 0 ? ' (' + Core.format(gain / gainBase * 100, 0) + ' %)' : ''), 'matériaux ayant un prix d\'achat et un prix de vente');
      }
      box.appendChild(clist);
    }

    resultBox.replaceChildren(box);
  }

  // Sous chaque ligne : la surface, le rampant et la pente, ou le montant et le temps de la prestation.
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
      info.textContent = item
        ? '= ' + Core.format(s.quantity) + ' ' + (item.unit || '') + ' × ' + money(item.price) + ' = ' + money(Math.round(s.quantity * item.price)) + TAX
          + (s.hours > 0 ? ' · ' + Core.format(s.hours) + ' h' : '') + (s.option ? ' (option)' : '')
        : '';
    });
    // Pièces de zinguerie : la valeur automatique s'affiche dans la case vide.
    form.querySelectorAll('[data-count]').forEach(function (input) {
      if (input.value.trim() === '') { input.placeholder = 'auto : ' + result.counts[input.getAttribute('data-count')]; }
    });
    // Quantité d'un matériau coché : le calcul s'affiche dans la case (à remplir seulement pour le remplacer).
    var byKey = {};
    result.materials.forEach(function (m) { byKey[m.key] = m; });
    form.querySelectorAll('[data-material-qty]').forEach(function (input) {
      var m = byKey[input.closest('[data-material]').getAttribute('data-material')];
      input.placeholder = m ? 'auto : ' + Core.format(m.manual ? m.calculated : m.quantity) : 'auto';
    });
  }

  // Résumé dans la barre du bas, toujours visible : surfaces et nombre de matériaux.
  var summaryBox = form.querySelector('[data-measure-summary]');
  function summary(result) {
    if (!summaryBox) { return; }
    var parts = [];
    Object.keys(result.by_surface).forEach(function (t) {
      if (result.by_surface[t] > 0) { parts.push(config.surfaceTotals[t] + ' ' + Core.format(result.by_surface[t]) + ' m²'); }
    });
    var count = result.materials.length;
    if (count) { parts.push(count + ' ' + plural(count, 'matériau').replace('matériaus', 'matériaux')); }
    if (result.time.days > 0) { parts.push('≈ ' + Core.format(result.time.days, 1) + ' ' + plural(result.time.days, 'jour')); }
    summaryBox.textContent = parts.join(' · ');
  }

  function recalc() {
    last = Core.calculate(collect(), config);
    render(last);
    rowInfos(last);
    summary(last);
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
  // Ouverture : « Profondeur » pour une cheminée, et ce qui est compté pour ce type.
  var OPENING_INFO = {
    roof_window: 'Compte un raccord d\'étanchéité par fenêtre de toit.',
    chimney: 'Compte un abergement par cheminée, et le tour de la cheminée (largeur et profondeur) en solin.',
    vent: 'Compte une tuile à douille par sortie de toit (dimensions facultatives).'
  };
  function refreshOpening(row) {
    var kind = row.querySelector('[data-opening-kind]').value;
    var hLabel = row.querySelector('[data-opening-h-label]');
    if (hLabel) { hLabel.textContent = kind === 'chimney' ? hLabel.getAttribute('data-chimney') : hLabel.getAttribute('data-default'); }
    var info = row.querySelector('[data-opening-info]');
    if (info) { info.textContent = OPENING_INFO[kind] || ''; info.hidden = !OPENING_INFO[kind]; }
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
      names.push('Surface ' + (i + 1) + (label ? ' — ' + label : ''));
      refreshSurface(row);
    });
    Object.keys(NAMES).forEach(function (kind) {
      rows(kind).forEach(function (row, i) { row.querySelector('[data-row-number]').textContent = NAMES[kind] + ' ' + (i + 1); });
    });
    var fill = function (select, current) {
      select.replaceChildren();
      names.forEach(function (name, n) {
        var option = new Option(name, String(n + 1));
        option.selected = String(n + 1) === current;
        select.appendChild(option);
      });
    };
    rows('openings').forEach(function (row) {
      var select = row.querySelector('[data-surface-ref]');
      // Valeur demandée (ligne copiée, ou enregistrée) en priorité, une seule fois.
      var current = select.getAttribute('data-selected') || select.value || '1';
      select.removeAttribute('data-selected');
      fill(select, current);
    });
    // « Ajouter d'un geste » : la surface choisie, sinon la première façade ou le premier pignon.
    if (quickSurface) {
      var chosen = quickSurface.getAttribute('data-chosen');
      var wall = rows('surfaces').map(function (row) { return read(field(row, 'type')); }).map(function (t) { return t === 'wall' || t === 'gable'; }).indexOf(true);
      fill(quickSurface, chosen && Number(chosen) <= names.length ? chosen : String(wall + 1 || 1));
    }
    rows('services').forEach(refreshService);
    keyboard();
  }

  function addRow(kind, values, after) {
    var tpl = document.getElementById('tpl-' + kind);
    if (!tpl) { return null; }
    var holder = document.createElement('div');
    holder.innerHTML = tpl.innerHTML.replace(/__i__/g, String(counter++));
    var row = holder.firstElementChild;
    if (values) {
      Object.keys(values).forEach(function (k) { write(field(row, k), values[k]); });
      var ref = row.querySelector('[data-surface-ref]');
      if (ref && values.surface) { ref.setAttribute('data-selected', values.surface); }
    }
    if (after) { after.after(row); } else { form.querySelector('[data-rows="' + kind + '"]').appendChild(row); }
    // « Mesurer avec le téléphone » : visible sur un téléphone, comme dans les lignes déjà là.
    row.querySelectorAll('[data-slope-measure]').forEach(function (b) { b.hidden = !canMeasure; });
    return row;
  }

  // Lignes laissées vides (aucune cote) : retirées quand un modèle ou la vue aérienne ajoute des lignes.
  function removeEmpty(kind, keys) {
    rows(kind).forEach(function (row) {
      if (keys.every(function (k) { return read(field(row, k)).trim() === ''; })) { row.remove(); }
    });
  }

  function goTo(id) {
    var target = document.getElementById(id);
    if (target) { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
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
    var copy = event.target.closest('[data-copy-row]');
    if (copy) {
      var original = copy.closest('[data-row]');
      var kind = original.parentElement.getAttribute('data-rows');
      var clone = addRow(kind, pick(original, KEYS[kind]), original);
      renumber();
      recalc();
      if (clone) {
        say(clone.querySelector('[data-row-number]').textContent + ' : copie de la ligne au-dessus, à modifier.');
        var label = field(clone, 'label') || clone.querySelector('input[type=text]');
        if (label) { label.focus(); }
      }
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

  // ---------- Portes et fenêtres courantes ajoutées d'un geste (déduites de la surface choisie) ----------
  function surfaceName(n) {
    var row = rows('surfaces')[n - 1];
    var label = row ? read(field(row, 'label')).trim() : '';
    return 'Surface ' + n + (label ? ' — ' + label : '');
  }
  if (quickSurface) {
    quickSurface.addEventListener('change', function () { quickSurface.setAttribute('data-chosen', quickSurface.value); });
  }
  form.addEventListener('click', function (event) {
    var button = event.target.closest('[data-quick-opening]');
    if (!button) { return; }
    var surfaces = rows('surfaces');
    if (!surfaces.length) { say('Ajoutez d\'abord la façade ou le pan de toit (« Surfaces »), puis ses portes et fenêtres.'); return; }
    var values = {
      kind: button.getAttribute('data-kind'), label: button.getAttribute('data-label'),
      w: button.getAttribute('data-w'), h: button.getAttribute('data-h'), count: '1', surface: quickSurface.value || '1'
    };
    // Fenêtre de toit : sur le premier pan de toiture si la surface choisie est un mur.
    var typeOf = function (n) { return surfaces[n - 1] ? read(field(surfaces[n - 1], 'type')) : ''; };
    if (values.kind === 'roof_window' && typeOf(Number(values.surface)) !== 'roof') {
      for (var n = 1; n <= surfaces.length; n++) { if (typeOf(n) === 'roof') { values.surface = String(n); break; } }
    }
    // La même déjà sur cette surface : une de plus.
    var same = rows('openings').filter(function (row) {
      var o = pick(row, KEYS.openings);
      return o.kind === values.kind && o.label === values.label && o.surface === values.surface
        && Core.number(o.w) === Core.number(values.w) && Core.number(o.h) === Core.number(values.h);
    })[0];
    var total = 1;
    if (same) {
      total = Math.max(1, Math.floor(Core.number(read(field(same, 'count'))))) + 1;
      write(field(same, 'count'), String(total));
    } else {
      removeEmpty('openings', ['kind', 'label', 'w', 'h']);
      addRow('openings', values);
    }
    renumber();
    recalc();
    var size = button.querySelector('.muted') ? button.querySelector('.muted').textContent + ' cm' : values.w + ' × ' + values.h + ' m';
    say(values.label + ' ' + size + (total > 1 ? ' : ' + total + ' déduites de ' : ' déduite de ') + surfaceName(Number(values.surface))
      + '. Dimensions à corriger dans sa ligne si besoin.');
  });

  // ---------- Calculs dans les cases : « 4,20+3,15 » devient « 7,35 » en quittant la case ----------
  function isNumberField(f) {
    return !!(f && f.matches && f.matches('input') && /decimal|numeric/.test(f.getAttribute('data-inputmode') || f.getAttribute('inputmode') || ''));
  }
  function labelOf(f) {
    var label = f.id ? document.querySelector('label[for="' + f.id + '"]') : null;
    return label ? label.textContent.replace(/\s+/g, ' ').trim() : 'Case';
  }
  function compute(f) {
    if (!isNumberField(f)) { return; }
    if (!Core.isExpression(f.value)) { f.removeAttribute('aria-invalid'); return; }
    var text = f.value.trim();
    var n = Core.number(text);
    // Un calcul qui donne 0 (« 2-2 ») est accepté ; un texte incompris vaut aussi 0 : on le signale.
    if (n > 0 || Core.number('1000000000+(' + text + ')') > 0) {
      f.value = Core.input(n);
      f.removeAttribute('aria-invalid');
      say(labelOf(f) + ' : ' + text + ' = ' + f.value);
    } else {
      f.setAttribute('aria-invalid', 'true');
      say(labelOf(f) + ' : calcul « ' + text + ' » non compris, corrigez la case.');
    }
  }

  form.addEventListener('change', function (event) {
    compute(event.target);
    var row = event.target.closest('[data-row]');
    if (event.target.matches('[data-surface-shape], [data-surface-type]')) { refreshSurface(row); }
    if (event.target.matches('[data-service-item]')) { defaultBasis(row); }
    if (event.target.matches('[data-service-basis]')) { refreshService(row); }
    if (event.target.matches('[data-opening-kind]')) { refreshOpening(row); }
    if (event.target.matches('[data-removal-kind]')) {
      var option = event.target.selectedOptions[0];
      var kg = form.querySelector('[data-removal-kg]');
      if (kg) { kg.placeholder = option && option.getAttribute('data-kg') ? option.getAttribute('data-kg') : 'selon le type'; }
    }
    recalc();
  });

  // ---------- Clavier avec + − × ÷ (sur le téléphone, le pavé numérique n'a pas ces touches) ----------
  var keyboardBox = form.querySelector('[data-calc-keyboard]');
  function keyboard() {
    if (!keyboardBox) { return; }
    var full = keyboardBox.checked;
    document.querySelectorAll('[data-measure-form] input, [data-roof-template] input, [data-aerial] input').forEach(function (f) {
      var mode = f.getAttribute('data-inputmode') || f.getAttribute('inputmode');
      if (!/decimal|numeric/.test(mode || '')) { return; }
      if (!f.hasAttribute('data-inputmode')) { f.setAttribute('data-inputmode', mode); }
      f.setAttribute('inputmode', full ? 'text' : f.getAttribute('data-inputmode'));
    });
  }
  if (keyboardBox) {
    try { keyboardBox.checked = window.localStorage.getItem('metre.calcKeyboard') === '1'; } catch (e) { /* stockage indisponible */ }
    keyboardBox.addEventListener('change', function () {
      try { window.localStorage.setItem('metre.calcKeyboard', keyboardBox.checked ? '1' : '0'); } catch (e) { /* stockage indisponible */ }
      keyboard();
    });
  }

  // ---------- Dictée : touchez une case, puis « Dicter » et dites « quatre mètres vingt » ----------
  var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
  var dictateButton = form.querySelector('[data-dictate]');
  var lastField = null;
  form.addEventListener('focusin', function (event) {
    if (event.target.matches('input[type=text]')) { lastField = event.target; }
  });
  if (Recognition && dictateButton) {
    dictateButton.hidden = false;
    var listening = null;
    var dictateLabel = dictateButton.querySelector('[data-dictate-label]');
    dictateButton.addEventListener('click', function () {
      if (listening) { listening.stop(); return; }
      var target = lastField && form.contains(lastField) ? lastField : null;
      if (!target) { say('Touchez d\'abord la case à remplir, puis « Dicter ».'); return; }
      var rec = new Recognition();
      rec.lang = 'fr-FR';
      rec.interimResults = false;
      rec.maxAlternatives = 1;
      rec.onresult = function (event) {
        var text = event.results[0][0].transcript;
        if (isNumberField(target)) {
          var spoken = Core.spoken(text);
          if (!(Core.number(spoken) > 0) && !/^0+([.,]0*)?$/.test(spoken)) { say('Compris « ' + text + ' » : ce n\'est pas une mesure. Réessayez.'); return; }
          target.value = spoken;
        } else {
          target.value = text.trim();
        }
        target.dispatchEvent(new Event('input', { bubbles: true }));
        target.dispatchEvent(new Event('change', { bubbles: true }));
        say(labelOf(target) + ' : « ' + text + ' » → ' + target.value);
      };
      rec.onerror = function (event) {
        say(event.error === 'not-allowed' || event.error === 'service-not-allowed'
          ? 'Micro refusé : autorisez-le pour ce site dans les réglages du navigateur.'
          : 'Rien compris : réessayez en parlant près du téléphone.');
      };
      rec.onend = function () {
        listening = null;
        dictateButton.classList.remove('is-listening');
        if (dictateLabel) { dictateLabel.textContent = 'Dicter'; }
      };
      try {
        rec.start();
        listening = rec;
        dictateButton.classList.add('is-listening');
        if (dictateLabel) { dictateLabel.textContent = 'J\'écoute…'; }
        say('Parlez (case « ' + labelOf(target) + ' »), ex. « quatre mètres vingt » ou « trois fois quatre ».', true);
      } catch (e) {
        say('Dictée indisponible sur ce téléphone.');
      }
    });
  }

  // ---------- Télémètre laser Bluetooth (Leica DISTO, Bosch GLM / PLR) : la mesure remplit la case touchée ----------
  // Chrome sur Android ou ordinateur (l'iPhone ne permet pas le Bluetooth dans le navigateur).
  var laserButton = form.querySelector('[data-laser]');
  var LASERS = [
    {
      name: 'Leica DISTO', service: '3ab10100-f831-4395-b29d-570977d5bf94', characteristic: '3ab10101-f831-4395-b29d-570977d5bf94',
      parse: function (view) { return view.byteLength >= 4 ? view.getFloat32(0, true) : null; }
    },
    {
      // Bosch : envoi automatique des mesures activé à la connexion ; distance (m) dans la réponse « C0 55 10 ».
      name: 'Bosch', service: '02a6c0d0-0451-4000-b000-fb3210111989', characteristic: '02a6c0d1-0451-4000-b000-fb3210111989',
      start: [0xC0, 0x55, 0x02, 0x01, 0x00, 0x1A],
      parse: function (view) {
        return view.byteLength >= 11 && view.getUint8(0) === 0xC0 && view.getUint8(1) === 0x55 && view.getUint8(2) === 0x10 ? view.getFloat32(7, true) : null;
      }
    }
  ];
  if (laserButton && navigator.bluetooth && window.isSecureContext) {
    laserButton.hidden = false;
    var laser = null;
    var laserField = null;
    var laserLabel = laserButton.querySelector('[data-laser-label]');
    var laserScopes = '[data-measure-form], [data-roof-template], [data-aerial]';
    // Case à remplir : la dernière case de mesure touchée, dans le métré ou ses fenêtres (modèle de toiture…).
    document.addEventListener('focusin', function (event) {
      if (isNumberField(event.target) && event.target.closest(laserScopes)) { laserField = event.target; }
    });
    var nextField = function (field) {
      var scope = field.closest('[data-row], [data-roof-template], [data-aerial]') || form;
      var fields = Array.prototype.filter.call(scope.querySelectorAll('input'), function (f) { return isNumberField(f) && f.offsetParent !== null && !f.disabled; });
      return fields[fields.indexOf(field) + 1] || null;
    };
    var laserState = function (model) {
      laser = model;
      laserButton.classList.toggle('is-listening', !!model);
      if (laserLabel) { laserLabel.textContent = model ? model.name + ' connecté' : 'Télémètre'; }
    };
    var onMeasure = function (model, event) {
      var value = model.parse(event.target.value);
      if (value === null || !isFinite(value) || value < 0.02 || value > 300) { return; }
      var target = laserField && document.contains(laserField) ? laserField : null;
      if (!target) { say('Mesure reçue : ' + Core.format(value) + ' m. Touchez d\'abord la case à remplir.'); return; }
      target.value = Core.input(value);
      target.dispatchEvent(new Event('input', { bubbles: true }));
      target.dispatchEvent(new Event('change', { bubbles: true }));
      say(labelOf(target) + ' : ' + target.value + ' m (télémètre).');
      var next = nextField(target);
      if (next) { next.focus(); laserField = next; }
    };
    var connectModel = function (server, i) {
      if (i >= LASERS.length) { return Promise.reject(new Error('unknown')); }
      var model = LASERS[i];
      return server.getPrimaryService(model.service)
        .then(function (service) { return service.getCharacteristic(model.characteristic); })
        .then(function (characteristic) { return characteristic; }, function () { return null; })
        .then(function (characteristic) {
          if (!characteristic) { return connectModel(server, i + 1); }
          characteristic.addEventListener('characteristicvaluechanged', function (event) { onMeasure(model, event); });
          return characteristic.startNotifications()
            .then(function () { return model.start ? characteristic.writeValue(new Uint8Array(model.start)) : null; })
            .then(function () { return model; });
        });
    };
    laserButton.addEventListener('click', function () {
      if (laser) {
        if (laser.device && laser.device.gatt && laser.device.gatt.connected) { laser.device.gatt.disconnect(); }
        laserState(null);
        say('Télémètre déconnecté.');
        return;
      }
      var device = null;
      navigator.bluetooth.requestDevice({
        filters: LASERS.map(function (m) { return { services: [m.service] }; }).concat([{ namePrefix: 'DISTO' }, { namePrefix: 'GLM' }, { namePrefix: 'PLR' }]),
        optionalServices: LASERS.map(function (m) { return m.service; })
      }).then(function (chosen) {
        device = chosen;
        say('Connexion au télémètre…', true);
        device.addEventListener('gattserverdisconnected', function () { if (laser) { laserState(null); say('Télémètre déconnecté.'); } });
        return device.gatt.connect();
      }).then(function (server) {
        return connectModel(server, 0);
      }).then(function (model) {
        laserState({ name: model.name, device: device });
        say('Télémètre ' + model.name + ' connecté : touchez une case, puis mesurez (la case suivante est choisie ensuite).', true);
      }).catch(function (error) {
        if (device && device.gatt && device.gatt.connected) { device.gatt.disconnect(); }
        laserState(null);
        say(error && error.name === 'NotFoundError' ? 'Aucun télémètre choisi.'
          : error && error.message === 'unknown' ? 'Télémètre non reconnu : Leica DISTO et Bosch GLM / PLR (Bluetooth) sont pris en charge.'
            : 'Connexion au télémètre impossible : allumez son Bluetooth et réessayez.');
      });
    });
  }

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

  function setCounts(counts, clear) {
    form.querySelectorAll('[data-count]').forEach(function (input) {
      var key = input.getAttribute('data-count');
      if (counts && Object.prototype.hasOwnProperty.call(counts, key)) { input.value = counts[key]; } else if (clear) { input.value = ''; }
    });
  }

  // ---------- Modèle de toiture ----------
  var dialog = document.querySelector('[data-roof-template]');
  if (dialog) {
    var tpl = function (key) { return dialog.querySelector('[data-tpl="' + key + '"]'); };
    var problemsBox = dialog.querySelector('[data-tpl-problems]');
    var preview = dialog.querySelector('[data-tpl-preview]');
    var kindOf = function () {
      var kind = dialog.querySelector('input[name="tpl_kind"]:checked');
      return kind ? kind.value : 'gable2';
    };
    var params = function () {
      var p = { kind: kindOf(), slopeUnit: tpl('slope_unit').value, wallHeight: tpl('wall').value };
      ['length', 'width', 'wingLength', 'wingWidth', 'slope', 'overhang', 'brisisSlope', 'brisisHeight', 'frontHeight', 'count'].forEach(function (k) { p[k] = tpl(k).value; });
      if (p.kind === 'tower') { p.towerPart = tpl('towerPart') ? tpl('towerPart').value : '1'; }
      if (p.kind === 'dormer') {
        p.overhang = ''; p.wallHeight = '';
        p.dormerType = tpl('dormerType') ? tpl('dormerType').value : 'gable';
        p.dormerSide = tpl('dormerSide') ? tpl('dormerSide').value : 'front';
      }
      return p;
    };
    // Lucarne : la pente demandée dépend de sa sorte.
    var DORMER_SLOPES = {
      gable: 'Pente du toit de la lucarne', hip: 'Pente du toit de la lucarne',
      shed: 'Pente du toit de la lucarne (plus faible que le toit)', reverse: 'Pente du toit du chien-assis (vers l\'arrière)'
    };
    var riseOption = tpl('slope_unit').querySelector('option[value="rise"]');
    var riseText = riseOption ? riseOption.textContent : '';
    var LABELS = {
      gable2: ['Longueur de la maison (m)', 'Largeur de la maison (m)', 'Pente ou hauteur'],
      hip3: ['Longueur de la maison, de la croupe au pignon (m)', 'Largeur de la maison (m)', 'Pente ou hauteur'],
      hip4: ['Longueur de la maison (m)', 'Largeur de la maison (m)', 'Pente ou hauteur'],
      lshape: ['Longueur du corps principal (m)', 'Largeur du corps principal (m)', 'Pente ou hauteur'],
      mansard: ['Longueur de la maison (m)', 'Largeur de la maison (m)', 'Pente du terrasson (partie haute)'],
      shed: ['Longueur, le long de la gouttière (m)', 'Profondeur, dans le sens de la pente (m)', 'Pente ou hauteur'],
      dormer: ['Largeur de la façade de lucarne (m)', 'Profondeur de la lucarne dans le toit (m)', 'Pente du toit de la lucarne'],
      tower: ['Diamètre de la tour, au nu du mur (m)', 'Largeur (m)', 'Pente du toit de la tour']
    };
    var labels = function () {
      var kind = kindOf();
      var text = LABELS[kind] || LABELS.gable2;
      dialog.querySelector('[data-tpl-label-length]').textContent = text[0];
      dialog.querySelector('[data-tpl-label-width]').textContent = text[1];
      var dormerType = tpl('dormerType') ? tpl('dormerType').value : 'gable';
      dialog.querySelector('[data-tpl-label-slope]').textContent = kind === 'dormer' ? (DORMER_SLOPES[dormerType] || text[2]) : text[2];
      if (riseOption) {
        riseOption.textContent = kind === 'tower' ? 'hauteur du sommet au-dessus des murs (m)' : (kind !== 'dormer' ? riseText
          : (dormerType === 'shed' || dormerType === 'reverse' ? 'hauteur entre le haut et le bas de son toit (m)' : 'hauteur de son faîtage au-dessus de ses égouts (m)'));
      }
      dialog.querySelectorAll('[data-tpl-only]').forEach(function (f) { toggle(f, f.getAttribute('data-tpl-only').split(' ').indexOf(kind) !== -1); });
      // Lucarne : le dessin des cotes de la sorte choisie.
      dialog.querySelectorAll('[data-dormer-diagram]').forEach(function (svg) { svg.toggleAttribute('hidden', svg.getAttribute('data-dormer-diagram') !== dormerType); });
      dialog.querySelectorAll('[data-tpl-hide]').forEach(function (f) { toggle(f, f.getAttribute('data-tpl-hide').split(' ').indexOf(kind) === -1); });
    };
    var update = function () {
      labels();
      var res = Core.roofTemplate(params());
      if (res.problems.length) { preview.textContent = ''; return res; }
      var calc = Core.calculate({ surfaces: res.surfaces, lengths: res.lengths, counts: res.counts }, config);
      var bits = ['Toiture ≈ ' + Core.format(calc.by_surface.roof) + ' m²'];
      ['ridge', 'eaves', 'verge', 'hip', 'valley', 'flashing'].forEach(function (t) { if (calc.by_length[t] > 0) { bits.push(config.lengthTypes[t].toLowerCase() + ' ' + Core.format(calc.by_length[t]) + ' ml'); } });
      if (calc.by_surface.wall > 0) { bits.push('murs ' + Core.format(calc.by_surface.wall) + ' m²'); }
      var removed = (res.openings || []).reduce(function (sum, o) { return sum + Core.number(o.w) * Core.number(o.h) * Core.number(o.count); }, 0);
      if (removed > 0) { bits.push('retiré du toit ≈ ' + Core.format(Math.round(removed * 100) / 100) + ' m²'); }
      if (calc.by_surface.gable > 0) { bits.push('pignons ' + Core.format(calc.by_surface.gable) + ' m²'); }
      preview.textContent = bits.join(' · ');
      problemsBox.hidden = true;
      return res;
    };
    dialog.addEventListener('input', update);
    dialog.addEventListener('change', function (event) {
      // La lucarne et la tour s'ajoutent au toit déjà saisi ; les autres modèles le remplacent.
      if (event.target.name === 'tpl_kind') { tpl('replace').checked = ['dormer', 'tower'].indexOf(event.target.value) === -1; }
      if (isNumberField(event.target) && Core.isExpression(event.target.value) && Core.number(event.target.value) > 0) {
        event.target.value = Core.input(Core.number(event.target.value));
      }
      update();
    });
    labels();
    dialog.querySelector('[data-tpl-apply]').addEventListener('click', function () {
      var res = update();
      if (res.problems.length) {
        problemsBox.textContent = res.problems.join(' ');
        problemsBox.hidden = false;
        return;
      }
      if (tpl('replace').checked) {
        ['surfaces', 'openings', 'lengths'].forEach(function (kind) { rows(kind).forEach(function (r) { r.remove(); }); });
        setCounts(res.counts, true);
      } else {
        removeEmpty('surfaces', ['a', 'b', 'h', 'h2']);
        removeEmpty('lengths', ['length']);
        // Tour ajoutée : ses pièces (épi, fonds de gouttière, descente) s'ajoutent à celles du toit déjà saisi ; ses
        // abouts de faîtage restent (l'épi de la tour n'en retire pas).
        if (kindOf() === 'tower') {
          var before = last && last.counts ? last.counts : {};
          var added = Object.assign({ ridge_ends: '0' }, res.counts);
          Object.keys(added).forEach(function (key) {
            var input = form.querySelector('[data-count="' + key + '"]');
            if (input) { input.value = String((Number(before[key]) || 0) + (Number(added[key]) || 0)); }
          });
        }
      }
      res.surfaces.forEach(function (values) { addRow('surfaces', values); });
      res.lengths.forEach(function (values) { addRow('lengths', values); });
      // Lucarne : la partie du toit principal qu'elle couvre est retirée du premier pan de toit (ouverture).
      var deducted = '', missing = false;
      (res.openings || []).forEach(function (values) {
        var main = 0;
        rows('surfaces').some(function (row, i) {
          if (read(field(row, 'type')) === 'roof' && !/lucarne|chien-assis/i.test(read(field(row, 'label')))) { main = i + 1; return true; }
          return false;
        });
        if (!main) { missing = true; return; }
        removeEmpty('openings', ['kind', 'label', 'w', 'h']);
        addRow('openings', Object.assign({}, values, { surface: String(main) }));
        deducted = surfaceName(main);
      });
      keepHouse(params(), tpl('replace').checked);
      renumber();
      recalc();
      dialog.close();
      say('Modèle appliqué : vérifiez les surfaces et les longueurs créées.'
        + (kindOf() === 'tower' ? ' Tour ronde : ardoises ou tuiles à tailler, prévoyez plus de chutes ; son épi est compté avec les « Rencontres d\'arêtiers »'
          + (res.counts.ends === '2' ? ', et ses deux fonds de gouttière.' : '.') : '')
        + (deducted ? ' Le toit sous la lucarne est retiré de « ' + deducted + ' » (ouverture « Sous les lucarnes »).' : '')
        + (missing ? ' Pas de pan de toit principal dans le métré : le toit sous la lucarne n\'est pas retiré.' : ''));
      goTo('surfaces');
    });
  }

  // ---------- Maison en 3D : dimensions gardées avec le métré (champ caché « house ») ----------
  // Un modèle qui remplace le métré, ou le premier modèle, devient la maison ; une lucarne s'y ajoute.
  var houseInput = form.querySelector('[data-measure-house]');
  function currentHouse() { try { return JSON.parse(houseInput.value || 'null'); } catch (e) { return null; } }
  function keepHouse(p, replace) {
    if (!houseInput || !p) { return; }
    // Tour ronde : pas dans la maison 3D (qui reste celle du toit déjà saisi, ou aucune si la tour le remplace).
    if (p.kind === 'tower') {
      if (replace) { houseInput.value = 'null'; }
      return;
    }
    var n = function (v) { return Core.number(v); };
    var house = currentHouse();
    if (p.kind === 'dormer') {
      // Chaque modèle de lucarne ajoute un groupe (4 au plus) ; la pente est gardée en degrés ou en %.
      house = house || {};
      var type = ['gable', 'hip', 'shed', 'reverse'].indexOf(p.dormerType) !== -1 ? p.dormerType : 'gable';
      var width = n(p.length), depth = n(p.width), slope = n(p.slope), unit = p.slopeUnit || 'deg';
      if (unit === 'rise') {
        var run = type === 'shed' || type === 'reverse' ? depth : width / 2;
        slope = run > 0 ? Math.round(Math.atan(slope / run) * 1800 / Math.PI) / 10 : 0;
        unit = 'deg';
      }
      var group = {
        type: type, side: p.dormerSide === 'back' ? 'back' : 'front', count: Math.max(1, Math.min(6, Math.round(n(p.count) || 1))),
        width: width, depth: depth, frontHeight: n(p.frontHeight), slope: slope, slopeUnit: unit
      };
      var groups = Array.isArray(house.dormers) ? house.dormers.slice() : (house.dormers ? [house.dormers] : []);
      if (!groups.some(function (g) { return JSON.stringify(g) === JSON.stringify(group); })) { groups.push(group); }
      house.dormers = groups.slice(-4);
    } else if (replace || !house || !house.kind) {
      // Lucarnes saisies avant le toit (sans remplacer les lignes) : gardées.
      var kept = !replace && house && house.dormers ? house.dormers : null;
      house = {
        kind: p.kind, length: n(p.length), width: n(p.width), overhang: n(p.overhang), wallHeight: n(p.wallHeight),
        slope: n(p.slope), slopeUnit: p.slopeUnit || 'deg', wingLength: n(p.wingLength), wingWidth: n(p.wingWidth),
        brisisSlope: n(p.brisisSlope), brisisHeight: n(p.brisisHeight), source: p.source || 'modele'
      };
      if (kept) { house.dormers = kept; }
      // Mesure automatique : les lucarnes trouvées dans le relevé laser (et prises) remplacent les autres.
      if (Array.isArray(p.dormers) && p.dormers.length) { house.dormers = p.dormers.slice(0, 4); }
      if (p.approx) { house.approx = true; }
    } else {
      return;
    }
    houseInput.value = JSON.stringify(house);
  }

  // ---------- Vue aérienne : surfaces et longueurs mesurées sur la photo (ou automatiquement) ----------
  document.addEventListener('measure:add-rows', function (event) {
    var detail = event.detail || {};
    if (detail.house) { keepHouse(detail.house, !!detail.replace); }
    if (detail.replace) {
      ['surfaces', 'openings', 'lengths'].forEach(function (kind) { rows(kind).forEach(function (r) { r.remove(); }); });
      setCounts(detail.counts || {}, true);
    } else {
      if ((detail.surfaces || []).length) { removeEmpty('surfaces', ['a', 'b', 'h', 'h2']); }
      if ((detail.lengths || []).length) { removeEmpty('lengths', ['length']); }
    }
    // Ouvertures (toit retiré sous les lucarnes) : déduites de leur pan, la surface n° surfaceRow (à partir de 0)
    // parmi celles ajoutées ici.
    var before = rows('surfaces').length;
    (detail.surfaces || []).forEach(function (values) { addRow('surfaces', values); });
    (detail.lengths || []).forEach(function (values) { addRow('lengths', values); });
    if ((detail.openings || []).length) { removeEmpty('openings', ['kind', 'label', 'w', 'h']); }
    (detail.openings || []).forEach(function (o) {
      var values = Object.assign({}, o, { surface: String(before + (Number(o.surfaceRow) || 0) + 1) });
      delete values.surfaceRow;
      addRow('openings', values);
    });
    renumber();
    recalc();
    say(detail.message || 'Ajouté depuis la vue aérienne : vérifiez la pente et les dimensions sur place.');
    if (!detail.keepOpen) { goTo('surfaces'); }
  });
  document.addEventListener('measure:say', function (event) { say(String(event.detail || '')); });

  // Image des tracés de la vue aérienne : gardée à l'enregistrement du métré (photo du chantier).
  var imagesBox = form.querySelector('[data-aerial-images]');
  document.addEventListener('measure:add-aerial-image', function (event) {
    if (!imagesBox || !event.detail || !event.detail.data) { return; }
    var n = counter++;
    var figure = el('figure', 'aerial-image');
    figure.setAttribute('data-aerial-image', '');
    var img = el('img');
    img.src = event.detail.data;
    img.alt = 'Vue aérienne : ' + event.detail.caption;
    var caption = el('figcaption', 'small', 'Vue aérienne · ' + event.detail.caption + ' — gardée en enregistrant le métré. ');
    var remove = el('button', 'link-btn small', 'Retirer');
    remove.type = 'button';
    remove.setAttribute('data-remove-aerial-image', '');
    caption.appendChild(remove);
    figure.appendChild(img);
    figure.appendChild(caption);
    [['data', event.detail.data], ['caption', event.detail.caption]].forEach(function (pair) {
      var input = el('input');
      input.type = 'hidden';
      input.name = 'aerial_images[' + n + '][' + pair[0] + ']';
      input.value = pair[1];
      figure.appendChild(input);
    });
    imagesBox.appendChild(figure);
    imagesBox.hidden = false;
    say(clientSelect && !clientSelect.value
      ? 'Image gardée : choisissez le client du métré pour l\'enregistrer (elle est rangée sur sa fiche).'
      : 'Image de la vue aérienne gardée : elle sera enregistrée avec le métré.');
  });
  form.addEventListener('click', function (event) {
    var remove = event.target.closest('[data-remove-aerial-image]');
    if (remove) {
      remove.closest('[data-aerial-image]').remove();
      if (imagesBox && !imagesBox.querySelector('[data-aerial-image]')) { imagesBox.hidden = true; }
    }
  });

  // ---------- Pente mesurée avec le téléphone posé à plat (capteur d'inclinaison) ----------
  var meter = document.querySelector('[data-slope-meter]');
  // Bouton seulement sur un téléphone ou une tablette (écran tactile, capteur possible).
  var canMeasure = !!window.DeviceOrientationEvent && window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  function showMeasureButtons() {
    document.querySelectorAll('[data-slope-measure]').forEach(function (b) { b.hidden = !canMeasure; });
  }
  if (meter) {
    // sensorOn : capteur écouté (nom distinct de « listening », la dictée, dans la même fonction).
    var slopeTarget = null, slopeUnit = null, samples = [], held = false, current = null, sensorOn = false, sensorTimer = null;
    var degBox = meter.querySelector('[data-slope-deg]'), pctBox = meter.querySelector('[data-slope-pct]');
    var needle = meter.querySelector('[data-slope-needle]'), slopeStatus = meter.querySelector('[data-slope-status]');
    var holdButton = meter.querySelector('[data-slope-hold]'), useButton = meter.querySelector('[data-slope-use]');
    var tell = function (text) { slopeStatus.textContent = text; };
    var showAngle = function (angle) {
      current = angle;
      degBox.textContent = Core.format(angle, 1) + '°';
      pctBox.textContent = '(' + Core.format(Math.tan(angle * Math.PI / 180) * 100, 0) + ' %)';
      needle.setAttribute('transform', 'rotate(' + (-Math.min(90, angle)).toFixed(1) + ' 20 100)');
      useButton.disabled = false;
    };
    // Angle entre l'écran et l'horizontale : téléphone posé à plat, c'est la pente du support.
    var onOrientation = function (event) {
      if (held || event.beta === null || event.gamma === null || event.beta === undefined) { return; }
      clearTimeout(sensorTimer);
      var b = event.beta * Math.PI / 180, g = event.gamma * Math.PI / 180;
      samples.push(Math.acos(Math.min(1, Math.abs(Math.cos(b) * Math.cos(g)))) * 180 / Math.PI);
      if (samples.length > 12) { samples.shift(); }
      var average = samples.reduce(function (sum, v) { return sum + v; }, 0) / samples.length;
      showAngle(average);
      tell(samples.length >= 8 && Math.max.apply(null, samples) - Math.min.apply(null, samples) < 0.8
        ? 'Mesure stable : touchez « Utiliser cette pente » (ou « Figer » avant de reprendre le téléphone).'
        : 'Mesure en cours… gardez le téléphone immobile.');
    };
    var stopMeter = function () {
      window.removeEventListener('deviceorientation', onOrientation);
      sensorOn = false;
      clearTimeout(sensorTimer);
    };
    var startMeter = function () {
      samples = []; held = false; current = null;
      useButton.disabled = true;
      degBox.textContent = '—';
      pctBox.textContent = '';
      holdButton.textContent = 'Figer';
      tell('Mesure en cours…');
      var listen = function () {
        if (!sensorOn) { window.addEventListener('deviceorientation', onOrientation); sensorOn = true; }
        sensorTimer = setTimeout(function () { tell('Aucun capteur d\'inclinaison ne répond sur cet appareil : saisissez la pente à la main.'); }, 3000);
      };
      var Orientation = window.DeviceOrientationEvent;
      if (!Orientation) { tell('Pas de capteur d\'inclinaison sur cet appareil.'); return; }
      if (typeof Orientation.requestPermission === 'function') {
        // iPhone : autorisation demandée au premier usage.
        Orientation.requestPermission().then(function (state) {
          if (state === 'granted') { listen(); } else { tell('Capteur refusé : autorisez « Mouvement et orientation » pour ce site (Réglages → Safari).'); }
        }).catch(function () { tell('Capteur indisponible : saisissez la pente à la main.'); });
      } else {
        listen();
      }
    };
    document.addEventListener('click', function (event) {
      var button = event.target.closest('[data-slope-measure]');
      if (!button) { return; }
      var scope = button.closest('[data-row], [data-roof-template]') || document;
      slopeTarget = scope.querySelector(button.getAttribute('data-slope-measure'));
      slopeUnit = scope.querySelector(button.getAttribute('data-slope-unit'));
      if (meter.showModal) { meter.showModal(); }
      startMeter();
    });
    meter.addEventListener('close', stopMeter);
    holdButton.addEventListener('click', function () {
      held = !held;
      holdButton.textContent = held ? 'Reprendre' : 'Figer';
      tell(held ? 'Valeur figée : reprenez le téléphone puis « Utiliser cette pente ».' : 'Mesure en cours…');
    });
    useButton.addEventListener('click', function () {
      if (current === null || !slopeTarget) { return; }
      slopeTarget.value = Core.input(Core.round(current, 1));
      if (slopeUnit) {
        slopeUnit.value = 'deg';
        slopeUnit.dispatchEvent(new Event('change', { bubbles: true }));
      }
      slopeTarget.dispatchEvent(new Event('input', { bubbles: true }));
      slopeTarget.dispatchEvent(new Event('change', { bubbles: true }));
      meter.close();
      say('Pente mesurée avec le téléphone : ' + slopeTarget.value + '°.');
    });
  }
  showMeasureButtons();

  // ---------- Matériaux : ensembles cochés d'un geste, catégories repliables, « En option » ----------
  function groupCount(group) {
    var n = group.querySelectorAll('[data-material] [name$="[on]"]:checked').length;
    var all = group.querySelectorAll('[data-material]').length;
    var label = group.querySelector('[data-group-count]');
    if (label) { label.textContent = n ? n + ' ' + plural(n, 'choisi') : 'aucun'; }
    // Rien de coché : toute la liste. Sinon « Voir les autres » / « Seulement les cochés ».
    if (!n) { group.classList.remove('only-picked'); }
    var more = group.querySelector('[data-material-more]');
    if (more) {
      more.textContent = !n || n === all ? '' : (group.classList.contains('only-picked') ? 'Voir les ' + (all - n) + ' autres' : 'Seulement les matériaux cochés');
    }
  }
  form.addEventListener('click', function (event) {
    var more = event.target.closest('[data-material-more]');
    if (!more) { return; }
    var group = more.closest('[data-material-group]');
    group.classList.toggle('only-picked');
    groupCount(group);
  });
  function materialState(box) {
    var on = box.querySelector('[name$="[on]"]');
    box.classList.toggle('is-on', !!(on && on.checked));
    var group = box.closest('[data-material-group]');
    if (group) { groupCount(group); }
  }
  form.addEventListener('change', function (event) {
    if (event.target.matches('[data-material] [name$="[on]"]')) { materialState(event.target.closest('[data-material]')); }
  });
  var coverings = config.coverings || [];
  form.querySelectorAll('[data-material-pack]').forEach(function (button) {
    button.addEventListener('click', function () {
      var keys = button.getAttribute('data-material-pack').split(' ');
      // Ensemble de couverture : remplace la couverture déjà cochée (une seule tuile ou ardoise à la fois).
      var hasCover = keys.some(function (k) { return coverings.indexOf(k) !== -1; });
      form.querySelectorAll('[data-material]').forEach(function (box) {
        var key = box.getAttribute('data-material');
        var on = box.querySelector('[name$="[on]"]');
        if (keys.indexOf(key) !== -1) { on.checked = true; } else if (hasCover && coverings.indexOf(key) !== -1) { on.checked = false; }
        if (keys.indexOf(key) !== -1) {
          // Catégorie ouverte, réduite aux matériaux cochés.
          var group = box.closest('[data-material-group]');
          group.open = true;
          group.classList.add('only-picked');
        }
        materialState(box);
      });
      recalc();
      say('Ensemble « ' + button.getAttribute('data-pack-label') + ' » coché (' + keys.length + ' matériaux) : décochez ce qui ne sert pas.');
    });
  });

  renumber();
  recalc();
})();

// Éditeur de devis et de factures : ajout / déplacement / suppression des lignes, bibliothèque,
// étapes types et calcul des totaux en direct. Le serveur recalcule tout à
// l'enregistrement : l'affichage ici n'est qu'un aperçu.
(function () {
  'use strict';

  var form = document.querySelector('[data-quote-editor]');
  if (!form) { return; }

  var data = JSON.parse(document.getElementById('quote-editor-data').textContent);
  var linesBox = form.querySelector('[data-lines]');
  var emptyHint = form.querySelector('[data-empty-lines]');
  var euro = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });

  // ---------- Nombres saisis à la française ----------

  function parseDecimal(value, decimals, signed) {
    value = String(value || '').replace(/[\s  €%]/g, '');
    // Prix « 1.500 » ou « 1.500,50 » : le point sépare les milliers (comme côté serveur).
    if (decimals === 2 && /^-?\d{1,3}(\.\d{3})+(,\d{1,2})?$/.test(value)) { value = value.replace(/\./g, ''); }
    value = value.replace(',', '.');
    if (value === '') { return 0; }
    if (!(signed ? /^-?\d+(\.\d+)?$/ : /^\d+(\.\d+)?$/).test(value)) { return null; }
    var factor = Math.pow(10, decimals);
    return Math.round(parseFloat(value) * factor);
  }
  function roundDiv(a, b) {
    var rounded = Math.floor((Math.abs(a) + Math.floor(b / 2)) / b);
    return a < 0 ? -rounded : rounded;
  }
  function money(cents) { return euro.format(cents / 100); }

  // ---------- Numérotation des champs (ordre visuel = ordre enregistré) ----------

  function lineElements() { return Array.prototype.slice.call(linesBox.querySelectorAll('[data-line]')); }

  function renumber() {
    lineElements().forEach(function (line, index) {
      line.querySelectorAll('[name^="lines["]').forEach(function (field) {
        field.name = field.name.replace(/^lines\[[^\]]*\]/, 'lines[' + index + ']');
      });
    });
    emptyHint.hidden = lineElements().length > 0;
  }

  // ---------- Ajout de lignes ----------

  function createLine(type, values) {
    var template = document.getElementById('tpl-line-' + type);
    var node = template.content.firstElementChild.cloneNode(true);
    if (values) {
      Object.keys(values).forEach(function (key) {
        var field = node.querySelector('[name$="[' + key + ']"]');
        if (!field) { return; }
        if (field.type === 'checkbox') { field.checked = !!values[key]; } else { field.value = values[key]; }
      });
      // Ligne prise dans la bibliothèque : déjà gardée, pas de case « Garder dans ma bibliothèque ».
      var keep = node.querySelector('[data-line-keep]');
      if (keep && values.catalog_item_id) { keep.hidden = true; keep.querySelector('input').checked = false; }
    }
    linesBox.appendChild(node);
    renumber();
    autogrow(node);
    recalc();
    node.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return node;
  }

  form.querySelectorAll('[data-add]').forEach(function (button) {
    button.addEventListener('click', function () {
      var node = createLine(button.getAttribute('data-add'));
      var first = node.querySelector('.line-title, textarea');
      if (first) { first.focus({ preventScroll: true }); }
    });
  });

  // ---------- Actions sur une ligne ----------

  linesBox.addEventListener('click', function (event) {
    var button = event.target.closest('button');
    if (!button) { return; }
    var line = button.closest('[data-line]');
    if (!line) { return; }

    if (button.hasAttribute('data-remove')) {
      var title = (line.querySelector('.line-title') || {}).value;
      if (window.confirm('Supprimer cette ligne' + (title ? ' « ' + title + ' »' : '') + ' ?')) {
        line.remove();
      }
    } else if (button.hasAttribute('data-duplicate')) {
      var copy = line.cloneNode(true);
      // cloneNode ne recopie pas le choix des listes (unité, TVA) : on le reporte.
      var sources = line.querySelectorAll('select');
      copy.querySelectorAll('select').forEach(function (select, i) { select.value = sources[i].value; });
      line.after(copy);
    } else if (button.getAttribute('data-move') === 'up' && line.previousElementSibling) {
      line.previousElementSibling.before(line);
    } else if (button.getAttribute('data-move') === 'down' && line.nextElementSibling) {
      line.nextElementSibling.after(line);
    } else {
      return;
    }
    renumber();
    recalc();
  });

  // Étapes types : ajoutées à la fin du détail de la ligne.
  linesBox.addEventListener('change', function (event) {
    var picker = event.target.closest('[data-step-picker]');
    if (!picker || !picker.value) { return; }
    var textarea = picker.closest('[data-line]').querySelector('textarea');
    textarea.value = (textarea.value.trim() ? textarea.value.replace(/\s+$/, '') + '\n' : '') + picker.value;
    picker.value = '';
    autogrow(textarea);
  });

  // Textes types des conditions et des notes.
  form.querySelectorAll('.template-picker').forEach(function (picker) {
    picker.addEventListener('change', function () {
      if (!picker.value) { return; }
      var target = document.getElementById(picker.getAttribute('data-template-target'));
      if (picker.getAttribute('data-template-mode') === 'replace' || !target.value.trim()) {
        target.value = picker.value;
      } else {
        target.value = target.value.replace(/\s+$/, '') + '\n' + picker.value;
      }
      picker.value = '';
      autogrow(target);
      target.focus();
    });
  });

  // ---------- Zones de texte qui s'agrandissent ----------

  function autogrow(root) {
    var areas = root.matches && root.matches('textarea') ? [root] : root.querySelectorAll('textarea[data-autogrow]');
    Array.prototype.forEach.call(areas, function (area) {
      area.style.height = 'auto';
      area.style.height = (area.scrollHeight + 2) + 'px';
    });
  }
  form.addEventListener('input', function (event) {
    if (event.target.matches('textarea[data-autogrow]')) { autogrow(event.target); }
  });
  autogrow(form);

  // ---------- Client → chantiers ----------

  var clientSelect = form.querySelector('[data-client-select]');
  var worksiteSelect = form.querySelector('[data-worksite-select]');
  function fillWorksites(keepSelected) {
    var selected = keepSelected ? worksiteSelect.getAttribute('data-selected') : null;
    var sites = data.worksites[clientSelect.value] || [];
    worksiteSelect.innerHTML = '<option value="">— Aucun —</option>';
    sites.forEach(function (site, index) {
      var option = new Option(site.label, site.id);
      if (String(site.id) === String(selected) || (!selected && index === 0)) { option.selected = true; }
      worksiteSelect.appendChild(option);
    });
  }
  clientSelect.addEventListener('change', function () { fillWorksites(false); });

  // Facture sans devis : chantier existant du client (le dernier à la même adresse) ou nouveau.
  var projectSelect = form.querySelector('[data-project-select]');
  if (projectSelect) {
    var projectData = JSON.parse(document.getElementById('invoice-projects-data').textContent || '{}');
    var projectChosen = projectSelect.getAttribute('data-selected') !== '';
    projectSelect.addEventListener('change', function () { projectChosen = true; });
    var fillProjects = function () {
      var list = projectData[clientSelect.value] || [];
      var keep = projectChosen ? projectSelect.value : null;
      projectSelect.innerHTML = '';
      list.forEach(function (p) { projectSelect.appendChild(new Option(p.label, p.id)); });
      projectSelect.appendChild(new Option('Nouveau chantier', 'new'));
      var site = worksiteSelect.value;
      var match = list.filter(function (p) { return !site || !p.worksite || String(p.worksite) === String(site); })[0];
      var known = keep && (keep === 'new' || list.some(function (p) { return String(p.id) === String(keep); }));
      projectSelect.value = known ? keep : (match ? String(match.id) : 'new');
    };
    clientSelect.addEventListener('change', function () { projectChosen = false; fillProjects(); });
    worksiteSelect.addEventListener('change', function () { if (!projectChosen) { fillProjects(); } });
    // Au chargement, après le choix du chantier (adresse) : le bon chantier est présélectionné.
    setTimeout(fillProjects, 0);
  }

  // Recherche d'un client : chaque mot doit se retrouver dans le nom, le téléphone, l'email ou la ville.
  var clientSearch = form.querySelector('[data-client-search]');
  var clientResults = form.querySelector('[data-client-results]');
  if (clientSearch) {
    clientSearch.addEventListener('input', function () {
      var terms = normalize(clientSearch.value.replace(/[\s.]/g, function (c) { return c === '.' ? '' : ' '; })).split(/\s+/).filter(Boolean);
      clientResults.innerHTML = '';
      if (!terms.length) { clientResults.hidden = true; return; }
      var matches = Array.prototype.filter.call(clientSelect.options, function (option) {
        var haystack = option.getAttribute('data-search') || '';
        return option.value && terms.every(function (t) { return haystack.indexOf(t) !== -1; });
      }).slice(0, 8);
      if (!matches.length) {
        clientResults.innerHTML = '<p class="small muted">Aucun client trouvé.</p>';
      }
      matches.forEach(function (option) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'client-search-item';
        button.textContent = option.textContent;
        button.addEventListener('click', function () {
          clientSelect.value = option.value;
          clientSelect.dispatchEvent(new Event('change'));
          clientSearch.value = '';
          clientResults.hidden = true;
        });
        clientResults.appendChild(button);
      });
      clientResults.hidden = false;
    });
  }
  fillWorksites(true);

  // ---------- Bibliothèque ----------

  var dialog = document.getElementById('catalog-dialog');
  var search = document.getElementById('catalog-search');
  var list = dialog.querySelector('[data-catalog-list]');

  function normalize(text) { return String(text).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }

  function renderCatalog() {
    var terms = normalize(search.value).split(/\s+/).filter(Boolean);
    var groups = {};
    data.catalog.forEach(function (item) {
      var haystack = normalize(item.name + ' ' + item.description + ' ' + item.category);
      if (terms.every(function (t) { return haystack.indexOf(t) !== -1; })) {
        (groups[item.category] = groups[item.category] || []).push(item);
      }
    });
    list.innerHTML = '';
    var names = Object.keys(groups);
    if (!names.length) {
      list.innerHTML = '<p class="muted">Aucune prestation trouvée. Ajoutez une ligne libre.</p>';
      return;
    }
    names.forEach(function (name) {
      var title = document.createElement('h3');
      title.className = 'catalog-group';
      title.textContent = name;
      list.appendChild(title);
      groups[name].forEach(function (item) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'catalog-item';
        var label = document.createElement('span');
        label.textContent = item.name;
        var price = document.createElement('span');
        price.className = 'muted small';
        price.textContent = item.unit_price ? money(item.unit_price) + ' / ' + item.unit : 'prix à saisir';
        button.appendChild(label);
        button.appendChild(price);
        button.addEventListener('click', function () {
          dialog.close();
          createLine('item', {
            title: item.name,
            description: item.description,
            unit: item.unit,
            unit_price: item.unit_price ? (item.unit_price / 100).toFixed(2).replace('.', ',') : '',
            vat_rate: item.vat_rate,
            catalog_item_id: item.id,
            quantity: '1'
          }).querySelector('[name$="[quantity]"]').select();
        });
        list.appendChild(button);
      });
    });
  }

  form.querySelector('[data-open-catalog]').addEventListener('click', function () {
    search.value = '';
    renderCatalog();
    dialog.showModal();
    search.focus();
  });
  search.addEventListener('input', renderCatalog);

  // ---------- Suggestions de la bibliothèque pendant la saisie d'une ligne libre ----------
  // Dès 3 lettres : jusqu'à 5 prestations dont le nom contient tous les mots tapés (début de mot, sans les petits
  // mots, au singulier). Un appui remplit la ligne (désignation, unité, prix, TVA ; description si elle est vide), la
  // relie à la bibliothèque et garde la quantité tapée.

  var STOP_WORDS = ['de', 'des', 'du', 'd', 'la', 'le', 'les', 'l', 'et', 'en', 'au', 'aux', 'a', 'un', 'une', 'pour', 'avec', 'sur'];
  function nameWords(text) {
    return normalize(text).split(/[^a-z0-9²]+/).filter(function (w) { return w && STOP_WORDS.indexOf(w) === -1; });
  }
  var catalogNames = data.catalog.map(function (item) { return { item: item, words: nameWords(item.name) }; });

  function suggestionsFor(text) {
    var typed = nameWords(text).map(function (w) { return w.length > 3 ? w.replace(/[sx]$/, '') : w; });
    if (normalize(text).replace(/[^a-z0-9²]+/g, '').length < 3 || !typed.length) { return []; }
    return catalogNames.filter(function (entry) {
      return typed.every(function (t) { return entry.words.some(function (w) { return w.indexOf(t) === 0; }); });
    }).sort(function (a, b) { return a.item.name.length - b.item.name.length; }).slice(0, 5).map(function (entry) { return entry.item; });
  }

  function hideSuggestions(line) {
    var box = line.querySelector('[data-line-suggest]');
    if (box) { box.hidden = true; }
  }

  function showSuggestions(line) {
    var title = line.querySelector('.line-title');
    var linked = field(line, 'catalog_item_id');
    var found = title && linked && !linked.value ? suggestionsFor(title.value) : [];
    var box = line.querySelector('[data-line-suggest]');
    if (!found.length) { hideSuggestions(line); return; }
    if (!box) {
      box = document.createElement('div');
      box.className = 'line-suggest';
      box.setAttribute('data-line-suggest', '');
      box.setAttribute('role', 'group');
      box.setAttribute('aria-label', 'Prestations de votre bibliothèque');
      title.after(box);
    }
    box.innerHTML = '';
    var head = document.createElement('p');
    head.className = 'small muted';
    head.textContent = 'Dans votre bibliothèque :';
    box.appendChild(head);
    found.forEach(function (item) {
      var button = document.createElement('button');
      button.type = 'button';
      button.className = 'catalog-item';
      button.setAttribute('data-suggest', String(item.id));
      var label = document.createElement('span');
      label.textContent = item.name;
      var price = document.createElement('span');
      price.className = 'muted small';
      price.textContent = item.unit_price ? money(item.unit_price) + ' / ' + item.unit : 'prix à saisir';
      button.appendChild(label);
      button.appendChild(price);
      box.appendChild(button);
    });
    box.hidden = false;
  }

  function useSuggestion(line, item) {
    var set = function (key, value) { var input = field(line, key); if (input) { input.value = value; } };
    set('title', item.name);
    var description = field(line, 'description');
    if (description && !description.value.trim()) { description.value = item.description || ''; }
    set('unit', item.unit);
    set('unit_price', item.unit_price ? (item.unit_price / 100).toFixed(2).replace('.', ',') : '');
    set('vat_rate', item.vat_rate);
    set('catalog_item_id', item.id);
    // Prise dans la bibliothèque : plus de case « Garder dans ma bibliothèque ».
    var keep = line.querySelector('[data-line-keep]');
    if (keep) { keep.hidden = true; keep.querySelector('input').checked = false; }
    hideSuggestions(line);
    autogrow(line);
    field(line, 'title').dispatchEvent(new Event('input', { bubbles: true }));
    recalc();
    var quantity = field(line, 'quantity');
    if (quantity) { quantity.focus(); quantity.select(); }
  }

  linesBox.addEventListener('input', function (event) {
    var line = event.target.closest('[data-line]');
    if (line && line.getAttribute('data-type') === 'item' && event.target.matches('.line-title')) { showSuggestions(line); }
  });
  linesBox.addEventListener('click', function (event) {
    var button = event.target.closest('[data-suggest]');
    if (!button) { return; }
    var line = button.closest('[data-line]');
    var item = data.catalog.filter(function (entry) { return String(entry.id) === button.getAttribute('data-suggest'); })[0];
    if (line && item) { useSuggestion(line, item); }
  });
  // Sortie du champ : la liste se ferme un peu après (le temps qu'un appui sur une suggestion soit pris).
  linesBox.addEventListener('focusout', function (event) {
    if (!event.target.matches('.line-title')) { return; }
    var line = event.target.closest('[data-line]');
    setTimeout(function () {
      if (line && !line.contains(document.activeElement && document.activeElement.closest('[data-line-suggest]'))) { hideSuggestions(line); }
    }, 300);
  });
  linesBox.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && event.target.matches('.line-title')) { hideSuggestions(event.target.closest('[data-line]')); }
  });

  // ---------- Totaux en direct (même règles que le serveur) ----------

  function field(line, key) { return line.querySelector('[name$="[' + key + ']"]'); }

  function recalc() {
    var subtotal = 0, optional = 0, bases = {}, section = null, sectionTotals = [];
    lineElements().forEach(function (line) {
      var type = line.getAttribute('data-type');
      var totalBox = line.querySelector('[data-line-total]');
      if (type === 'section') {
        section = { box: totalBox, total: 0 };
        sectionTotals.push(section);
        return;
      }
      if (type !== 'item') { totalBox.textContent = ''; return; }

      var qty = parseDecimal(field(line, 'quantity').value, 3);
      var price = parseDecimal(field(line, 'unit_price').value, 2, true);
      var discount = parseDecimal(field(line, 'discount_percent').value, 2);
      var mode = field(line, 'discount_mode');
      var inEuros = mode && mode.value === 'amount';
      if (qty === null || price === null || discount === null) { totalBox.textContent = 'Saisie invalide'; return; }

      var gross = roundDiv(qty * price, 1000);
      // Remise en € HT sur la ligne (jamais plus que la ligne), sinon en %.
      var amount = inEuros ? (gross > 0 ? gross - Math.min(discount, gross) : gross)
        : gross - roundDiv(gross * Math.min(discount, 10000), 10000);
      var optionalLine = field(line, 'is_optional').checked;
      var offered = field(line, 'is_offered').checked;
      totalBox.textContent = offered ? 'Offert' : money(amount) + (optionalLine ? ' (option)' : '');
      line.classList.toggle('is-optional', optionalLine);
      line.classList.toggle('is-offered', offered);

      if (optionalLine) { optional += amount; return; }
      if (offered) { return; }
      subtotal += amount;
      var rate = parseInt(field(line, 'vat_rate').value, 10) || 0;
      bases[rate] = (bases[rate] || 0) + amount;
      if (section) { section.total += amount; }
    });
    sectionTotals.forEach(function (s) { s.box.textContent = 'Sous-total ' + money(s.total); });

    var type = form.querySelector('[name="discount_type"]').value;
    var raw = parseDecimal(form.querySelector('[name="discount_value"]').value, 2) || 0;
    var discount = subtotal <= 0 ? 0 : type === 'percent' ? Math.min(subtotal, roundDiv(subtotal * Math.min(raw, 10000), 10000))
      : type === 'amount' ? Math.min(subtotal, raw) : 0;

    // Répartition de la remise sur les taux, comme côté serveur.
    var rates = Object.keys(bases), remaining = discount, vat = 0, vatRows = [];
    rates.forEach(function (rate, index) {
      var share = index === rates.length - 1 ? remaining : (subtotal ? roundDiv(discount * bases[rate], subtotal) : 0);
      share = Math.min(share, bases[rate], remaining);
      remaining -= share;
      var base = bases[rate] - share;
      var amount = data.franchise ? 0 : roundDiv(base * parseInt(rate, 10), 10000);
      vat += amount;
      if (!data.franchise) { vatRows.push([rate, amount]); }
    });

    var totals = form.querySelector('[data-totals]');
    totals.querySelector('[data-total="subtotal"]').textContent = money(subtotal);
    totals.querySelector('[data-total="discount"]').textContent = discount ? '− ' + money(discount) : '—';
    totals.querySelector('[data-total="total_ht"]').textContent = money(subtotal - discount);
    totals.querySelector('[data-total="total_ttc"]').textContent = money(subtotal - discount + vat);
    totals.querySelector('[data-total="optional_total"]').textContent = money(optional);
    totals.querySelector('[data-optional-row]').hidden = optional === 0;
    var vatBox = totals.querySelector('[data-vat-rows]');
    vatBox.innerHTML = '';
    vatRows.sort(function (a, b) { return b[0] - a[0]; }).forEach(function (row) {
      var div = document.createElement('div');
      var dt = document.createElement('dt');
      dt.textContent = 'TVA ' + (row[0] / 100).toLocaleString('fr-FR') + ' %';
      var dd = document.createElement('dd');
      dd.textContent = money(row[1]);
      div.appendChild(dt); div.appendChild(dd);
      vatBox.appendChild(div);
    });
  }

  // ---------- Régime de TVA du document ----------

  var regime = form.querySelector('[data-vat-regime]');
  function applyRegime() {
    data.franchise = regime.value === 'franchise';
    var roots = [form].concat(Array.prototype.map.call(document.querySelectorAll('template[id^="tpl-line-"]'), function (t) { return t.content; }));
    roots.forEach(function (root) {
      root.querySelectorAll('[data-vat-field]').forEach(function (el) { el.hidden = data.franchise; });
    });
    form.querySelector('[data-franchise-mention]').hidden = !data.franchise;
    form.querySelector('[data-total-label]').textContent = data.franchise ? 'Total' : 'Total TTC';
    recalc();
  }
  if (regime) { regime.addEventListener('change', applyRegime); }

  form.addEventListener('input', function (event) { if (event.target.matches('[data-calc]')) { recalc(); } });
  form.addEventListener('change', function (event) { if (event.target.matches('[data-calc]')) { recalc(); } });

  // Touche Entrée (ou « OK » du clavier du téléphone) dans un champ : on passe au champ
  // suivant au lieu d'enregistrer le devis à moitié rempli. Dans la recherche client,
  // elle choisit le premier client trouvé.
  form.addEventListener('keydown', function (event) {
    var target = event.target;
    if (event.key !== 'Enter' || event.isComposing || !target.matches('input:not([type="checkbox"]):not([type="radio"]):not([type="submit"]):not([type="button"]), select')) { return; }
    event.preventDefault();
    if (target === clientSearch) {
      var first = clientResults.querySelector('.client-search-item');
      if (first) { first.click(); }
      return;
    }
    var fields = Array.prototype.filter.call(form.querySelectorAll('input:not([type="hidden"]), select, textarea'), function (el) {
      return !el.disabled && el.offsetParent !== null && !el.matches('[data-step-picker], .template-picker');
    });
    var next = fields[fields.indexOf(target) + 1];
    if (next) { next.focus(); } else { target.blur(); }
  });

  // Avant l'envoi : champs renumérotés dans l'ordre affiché.
  form.addEventListener('submit', renumber);

  // Prévient la perte d'un brouillon non enregistré.
  var dirty = false;
  form.addEventListener('input', function () { dirty = true; });
  form.addEventListener('submit', function () { dirty = false; });
  window.addEventListener('beforeunload', function (event) {
    if (dirty) { event.preventDefault(); event.returnValue = ''; }
  });

  renumber();
  recalc();
})();

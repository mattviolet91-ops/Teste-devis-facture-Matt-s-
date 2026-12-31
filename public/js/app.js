// Comportements de l'interface. Aucun framework : chaque bloc est autonome.
(function () {
  'use strict';

  // Bascule clair / sombre.
  document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
    button.addEventListener('click', function () {
      var root = document.documentElement;
      var current = root.getAttribute('data-theme')
        || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
      var next = current === 'dark' ? 'light' : 'dark';
      root.setAttribute('data-theme', next);
      try { localStorage.setItem('theme', next); } catch (e) { /* ignoré */ }
    });
  });

  // Listes à cocher (« Tout cocher », « Tout décocher ») : data-check-all / data-check-none = sélecteur de la liste ;
  // [data-check-count] dans la liste affiche le nombre de cases cochées.
  document.querySelectorAll('[data-check-all], [data-check-none]').forEach(function (button) {
    var scope = document.querySelector(button.getAttribute('data-check-all') || button.getAttribute('data-check-none'));
    if (!scope) { return; }
    var count = function () {
      var n = scope.querySelectorAll('input[type="checkbox"]:checked').length;
      scope.querySelectorAll('[data-check-count]').forEach(function (el) { el.textContent = String(n); });
    };
    button.addEventListener('click', function () {
      var on = button.hasAttribute('data-check-all');
      scope.querySelectorAll('input[type="checkbox"]').forEach(function (box) {
        if (box.checked !== on) { box.checked = on; box.dispatchEvent(new Event('change')); }
      });
      count();
    });
    if (!scope.dataset.checkCounted) {
      scope.dataset.checkCounted = '1';
      scope.addEventListener('change', count);
      count();
    }
  });

  // Case qui montre ses champs (data-reveal = id) : cachés et pas envoyés tant qu'elle n'est pas cochée.
  document.querySelectorAll('input[type="checkbox"][data-reveal]').forEach(function (box) {
    var target = document.getElementById(box.getAttribute('data-reveal'));
    if (!target) { return; }
    var sync = function () { target.hidden = !box.checked; target.disabled = !box.checked; };
    box.addEventListener('change', sync);
    sync();
  });

  // Formulaire qui n'envoie que les champs changés (data-default = valeur proposée, reprise par le serveur).
  document.querySelectorAll('form[data-only-changed]').forEach(function (form) {
    var lines = function (value) { return String(value || '').replace(/\r\n?/g, '\n'); };
    form.addEventListener('submit', function () {
      form.querySelectorAll('[data-default]').forEach(function (field) {
        if (lines(field.value) === lines(field.getAttribute('data-default'))) { field.disabled = true; }
      });
    });
    window.addEventListener('pageshow', function () {
      form.querySelectorAll('[data-default]').forEach(function (field) { field.disabled = false; });
    });
  });

  // Options d'affichage de ce téléphone (menu Plus) : grands boutons.
  document.querySelectorAll('[data-pref-toggle]').forEach(function (button) {
    var name = button.getAttribute('data-pref-toggle');
    var attribute = 'data-' + name;
    var sync = function () { button.setAttribute('aria-pressed', document.documentElement.hasAttribute(attribute) ? 'true' : 'false'); };
    sync();
    button.addEventListener('click', function () {
      var on = !document.documentElement.hasAttribute(attribute);
      if (on) { document.documentElement.setAttribute(attribute, ''); } else { document.documentElement.removeAttribute(attribute); }
      try { localStorage.setItem('pref-' + name, on ? '1' : '0'); } catch (e) { /* ignoré */ }
      sync();
    });
  });

  // Feuilles d'actions (bouton « + » et menu « Plus »).
  document.querySelectorAll('[data-open-sheet]').forEach(function (button) {
    button.addEventListener('click', function () {
      var sheet = document.getElementById(button.getAttribute('data-open-sheet'));
      if (sheet && sheet.showModal) { sheet.showModal(); }
    });
  });
  document.querySelectorAll('dialog.sheet').forEach(function (sheet) {
    sheet.addEventListener('click', function (event) {
      if (event.target === sheet) { sheet.close(); }
    });
    sheet.querySelectorAll('[data-close-sheet]').forEach(function (button) {
      button.addEventListener('click', function () { sheet.close(); });
    });
  });

  // Champs couleur : le sélecteur et la saisie hexadécimale restent synchronisés.
  document.querySelectorAll('.color-field').forEach(function (field) {
    var picker = field.querySelector('input[type="color"]');
    var text = field.querySelector('input[type="text"]');
    if (!picker || !text) { return; }
    picker.addEventListener('input', function () {
      text.value = picker.value.toUpperCase();
      text.dispatchEvent(new Event('input'));
    });
    text.addEventListener('input', function () {
      if (/^#[0-9A-Fa-f]{6}$/.test(text.value)) { picker.value = text.value; }
      var target = text.getAttribute('data-preview-var');
      if (target && /^#[0-9A-Fa-f]{6}$/.test(text.value)) {
        document.documentElement.style.setProperty(target, text.value);
      }
    });
  });

  // Aperçu du logo avant envoi.
  document.querySelectorAll('input[type="file"][data-preview]').forEach(function (input) {
    input.addEventListener('change', function () {
      var img = document.getElementById(input.getAttribute('data-preview'));
      if (img && input.files && input.files[0]) {
        img.src = URL.createObjectURL(input.files[0]);
        img.hidden = false;
      }
    });
  });

  // Devis et factures sur téléphone : les deux actions principales restent visibles,
  // les autres sont rangées dans un volet « Plus » (mêmes boutons, simplement déplacés).
  if (window.matchMedia && window.matchMedia('(max-width: 639px)').matches) {
    document.querySelectorAll('[data-collapse-actions]').forEach(function (bar) {
      var items = Array.prototype.slice.call(bar.children);
      if (items.length <= 3) { return; }
      var more = document.createElement('details');
      more.className = 'more-actions';
      var summary = document.createElement('summary');
      summary.className = 'btn btn-secondary';
      summary.textContent = 'Plus d\'actions (' + (items.length - 2) + ')';
      var panel = document.createElement('div');
      panel.className = 'more-panel';
      items.slice(2).forEach(function (item) { panel.appendChild(item); });
      more.appendChild(summary);
      more.appendChild(panel);
      bar.appendChild(more);
    });
  }

  // Demande de confirmation avant une action sensible.
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!window.confirm(form.getAttribute('data-confirm'))) { event.preventDefault(); }
    });
  });

  // Message au client par WhatsApp, SMS ou copie (texte modifiable).
  document.querySelectorAll('[data-share]').forEach(function (box) {
    var text = box.querySelector('[data-share-message]');
    var trackUrl = box.getAttribute('data-track');
    var track = function (channel) {
      if (!trackUrl) { return; }
      var data = new FormData();
      data.append('_token', box.querySelector('[name="_token"]').value);
      data.append('channel', channel);
      if (navigator.sendBeacon) { navigator.sendBeacon(trackUrl, data); }
      else { fetch(trackUrl, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true }); }
    };
    box.querySelectorAll('[data-share-to]').forEach(function (button) {
      button.addEventListener('click', function (event) {
        var message = text.value.trim();
        var kind = button.getAttribute('data-share-to');
        var phone = button.getAttribute('data-phone') || '';
        track(kind);
        if (kind === 'copy') {
          event.preventDefault();
          var done = function () { var old = button.innerHTML; button.textContent = button.getAttribute('data-copied') || 'Message copié ✓'; setTimeout(function () { button.innerHTML = old; }, 2000); };
          if (navigator.clipboard) { navigator.clipboard.writeText(message).then(done, function () { text.select(); }); }
          else { text.select(); document.execCommand('copy'); done(); }
          return;
        }
        if (kind === 'whatsapp') {
          button.href = 'https://wa.me/' + phone + '?text=' + encodeURIComponent(message);
          button.target = '_blank';
        } else {
          // iPhone : « sms:numéro&body= » ; Android : « sms:numéro?body= ».
          var separator = /iPhone|iPad/.test(navigator.userAgent) ? '&' : '?';
          button.href = 'sms:' + phone + separator + 'body=' + encodeURIComponent(message);
        }
      });
    });
  });

  // Copier un lien dans le presse-papiers.
  document.querySelectorAll('[data-copy]').forEach(function (button) {
    button.addEventListener('click', function () {
      var source = button.parentElement.querySelector('[data-copy-source]');
      var done = function () { button.textContent = 'Copié ✓'; setTimeout(function () { button.textContent = 'Copier'; }, 2000); };
      if (navigator.clipboard) { navigator.clipboard.writeText(source.value).then(done, function () { source.select(); }); }
      else { source.select(); document.execCommand('copy'); done(); }
    });
  });

  // Envoi immédiat d'un fichier choisi (documents du client).
  document.querySelectorAll('[data-autosubmit]').forEach(function (input) {
    input.addEventListener('change', function () { if (input.files.length) { submitForm(input.form); } });
  });

  // Facturer un devis : le pourcentage ne concerne que l'acompte et la situation.
  document.querySelectorAll('[data-percent-field]').forEach(function (field) {
    var form = field.closest('form');
    function refresh() {
      var checked = form.querySelector('input[name="kind"]:checked');
      field.hidden = !checked || !checked.hasAttribute('data-kind-percent');
      // Montant en % ou en € TTC : seul le champ choisi est affiché.
      var mode = form.querySelector('input[name="mode"]:checked');
      field.querySelectorAll('[data-mode-field]').forEach(function (box) {
        box.hidden = (mode ? mode.value : 'percent') !== box.getAttribute('data-mode-field');
      });
    }
    form.addEventListener('change', refresh);
    refresh();
  });

  // Photos sur la page « Modifier » d'un devis ou d'une facture : l'ajout recharge la page,
  // donc on demande d'enregistrer d'abord le brouillon s'il a des changements en cours.
  document.querySelectorAll('[data-editor-photos]').forEach(function (card) {
    var editor = document.querySelector('form[data-quote-editor]');
    var warning = card.querySelector('[data-editor-photos-warning]');
    if (!editor || !warning) { return; }
    var dirty = false;
    editor.addEventListener('input', function () { dirty = true; });
    editor.addEventListener('change', function () { dirty = true; });
    editor.addEventListener('submit', function () { dirty = false; });
    function block(event) {
      if (!dirty) { return; }
      event.preventDefault();
      event.stopImmediatePropagation();
      if (event.target.type === 'file') { event.target.value = ''; }
      warning.hidden = false;
      warning.scrollIntoView({ block: 'center' });
    }
    card.addEventListener('click', function (event) {
      if (event.target.closest('label[for], input[type=file], button[type=submit]')) { block(event); }
    }, true);
    card.addEventListener('submit', block, true);
  });

  // Blocs repliables (Photos, Documents, Historique…) : l'état choisi est retenu sur ce téléphone,
  // et un lien vers un élément à l'intérieur (ex. #documents) ouvre le bloc.
  document.querySelectorAll('details[data-fold]').forEach(function (fold) {
    var key = 'fold:' + fold.id;
    try {
      var saved = window.localStorage.getItem(key);
      if (saved === '1') { fold.open = true; } else if (saved === '0' && !fold.querySelector('.alert-error, .error')) { fold.open = false; }
    } catch (e) { /* stockage indisponible : état par défaut */ }
    fold.addEventListener('toggle', function () {
      try { window.localStorage.setItem(key, fold.open ? '1' : '0'); } catch (e) { /* rien */ }
    });
  });
  // Lien vers une partie repliée (ex. #documents, « Frais » → #ajouter) : elle s'ouvre, avec les parties
  // qui l'entourent ; si elle était fermée, son premier champ est prêt.
  function openTarget() {
    if (!location.hash || location.hash.length < 2) { return; }
    var id = location.hash.slice(1);
    try { id = decodeURIComponent(id); } catch (e) { /* adresse mal formée : telle quelle */ }
    var target = document.getElementById(id);
    if (!target) { return; }
    var details = target.tagName === 'DETAILS' ? target : target.closest('details');
    var wasClosed = !!(details && !details.open);
    for (var fold = details; fold; fold = fold.parentElement && fold.parentElement.closest('details')) { fold.open = true; }
    if (wasClosed) {
      var field = details.querySelector('input:not([type=hidden]), select, textarea');
      if (field) { setTimeout(function () { field.focus({ preventScroll: true }); }, 50); }
    }
    target.scrollIntoView({ block: 'start' });
  }
  openTarget();
  window.addEventListener('hashchange', openTarget);

  // Formulaire client : les champs « société » ne concernent que les professionnels.
  document.querySelectorAll('[data-client-type]').forEach(function (group) {
    var form = group.closest('form');
    function refresh() {
      var checked = group.querySelector('input:checked');
      var individual = !checked || checked.value === 'particulier';
      form.querySelectorAll('[data-pro-only]').forEach(function (el) {
        (el.closest('.field') || el).classList.toggle('is-hidden', individual);
      });
    }
    group.addEventListener('change', refresh);
    refresh();
  });

  // Bouton qui remplit une case (ex. « Journée (7 h) » dans les heures passées).
  document.querySelectorAll('[data-set-value]').forEach(function (button) {
    button.addEventListener('click', function () {
      var input = document.getElementById(button.getAttribute('data-set-target'));
      if (!input) { return; }
      input.value = button.getAttribute('data-set-value');
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.focus();
    });
  });

  // Chantier : reprendre l'adresse du client.
  document.querySelectorAll('[data-fill-address]').forEach(function (button) {
    button.addEventListener('click', function () {
      var values = JSON.parse(button.getAttribute('data-fill-address'));
      var form = button.closest('form');
      Object.keys(values).forEach(function (name) {
        var input = form.querySelector('[name="' + name + '"]');
        if (input && values[name]) { input.value = values[name]; }
      });
    });
  });

  // Suggestions d'adresses (Base Adresse Nationale) : remplit aussi le code postal et la ville.
  document.querySelectorAll('[data-address-autocomplete]').forEach(function (input) {
    var form = input.closest('form');
    var field = input.closest('.field');
    field.classList.add('address-field');
    var list = document.createElement('ul');
    list.className = 'suggestions';
    list.setAttribute('role', 'listbox');
    list.hidden = true;
    field.appendChild(list);
    input.setAttribute('aria-autocomplete', 'list');
    var timer = null;
    var items = [];
    var active = -1;

    function close() { list.hidden = true; active = -1; }
    function choose(index) {
      var props = items[index];
      if (!props) { return; }
      input.value = props.name;
      var postal = form.querySelector('[name="postal_code"]');
      var city = form.querySelector('[name="city"]');
      if (postal) { postal.value = props.postcode || ''; }
      if (city) { city.value = props.city || ''; }
      close();
    }
    function render() {
      list.innerHTML = '';
      items.forEach(function (props, index) {
        var li = document.createElement('li');
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', index === active ? 'true' : 'false');
        li.textContent = props.name;
        var small = document.createElement('span');
        small.className = 'small';
        small.textContent = (props.postcode || '') + ' ' + (props.city || '');
        li.appendChild(small);
        li.addEventListener('mousedown', function (event) { event.preventDefault(); choose(index); });
        list.appendChild(li);
      });
      list.hidden = items.length === 0;
    }

    input.addEventListener('input', function () {
      clearTimeout(timer);
      var q = input.value.trim();
      if (q.length < 4) { close(); return; }
      timer = setTimeout(function () {
        // lat/lon : les adresses proches de l'entreprise (Essonne) sont proposées en premier.
        fetch('https://data.geopf.fr/geocodage/search?limit=5&autocomplete=1&lat=48.70&lon=2.25&q=' + encodeURIComponent(q))
          .then(function (response) { return response.ok ? response.json() : Promise.reject(); })
          .then(function (data) {
            items = (data.features || []).map(function (f) { return f.properties; })
              .filter(function (p) { return p.type === 'housenumber' || p.type === 'street'; });
            active = -1;
            render();
          })
          .catch(function () { close(); /* hors ligne : saisie manuelle */ });
      }, 250);
    });
    input.addEventListener('keydown', function (event) {
      if (list.hidden) { return; }
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        active = (active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
        render();
      } else if (event.key === 'Enter' && active >= 0) {
        event.preventDefault();
        choose(active);
      } else if (event.key === 'Escape') {
        close();
      }
    });
    input.addEventListener('blur', function () { setTimeout(close, 150); });
  });

  // Recherche instantanée : les résultats se mettent à jour pendant la saisie.
  document.querySelectorAll('[data-live-search]').forEach(function (input) {
    var target = document.getElementById(input.getAttribute('data-live-search'));
    var form = input.closest('form');
    var timer = null;
    var controller = null;
    input.addEventListener('input', function () {
      clearTimeout(timer);
      timer = setTimeout(function () {
        if (controller) { controller.abort(); }
        controller = new AbortController();
        var url = form.action + '?partial=1&q=' + encodeURIComponent(input.value);
        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: controller.signal })
          .then(function (response) { return response.ok ? response.text() : Promise.reject(); })
          .then(function (html) {
            target.innerHTML = html;
            history.replaceState(null, '', form.action + '?q=' + encodeURIComponent(input.value));
          })
          .catch(function () { /* requête annulée ou hors ligne : on garde l'affichage */ });
      }, 200);
    });
  });
  // Formulaires longs à traiter : bouton désactivé et message d'attente.
  document.querySelectorAll('form[data-busy]').forEach(function (form) {
    form.addEventListener('submit', function () {
      form.querySelectorAll('[type="submit"]').forEach(function (button) {
        button.disabled = true;
        button.textContent = form.getAttribute('data-busy');
      });
    });
  });

  // Bouton « Retour » : revient à la page précédente si elle est dans l'application
  // (et n'est pas un formulaire déjà enregistré), sinon va à la page parente.
  document.querySelectorAll('[data-back]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      var ref = document.referrer;
      if (!ref || window.history.length < 2) { return; }
      try {
        var previous = new URL(ref);
        if (previous.origin !== window.location.origin || previous.href === window.location.href) { return; }
        if (/\/(nouveau|modifier|connexion)(\/|$|\?)/.test(previous.pathname + previous.search)) { return; }
      } catch (e) { return; }
      event.preventDefault();
      window.history.back();
    });
  });

  // Barre d'actions : un bouton peut valider un formulaire de la page (avec sa confirmation).
  document.querySelectorAll('[data-quick-submit]').forEach(function (button) {
    button.addEventListener('click', function () {
      var form = document.getElementById(button.getAttribute('data-quick-submit'));
      if (form) { form.requestSubmit ? form.requestSubmit() : form.submit(); }
    });
  });

  // Glisser vers la gauche une ligne (planning, devis, factures) : affiche ses actions rapides.
  var openSwipe = null;
  function closeSwipe(row) {
    if (!row) { return; }
    row.classList.remove('is-open');
    row.querySelector('.swipe-content').style.transform = '';
    if (openSwipe === row) { openSwipe = null; }
  }
  document.querySelectorAll('[data-swipe]').forEach(function (row) {
    var content = row.querySelector('.swipe-content');
    var actions = row.querySelector('.swipe-actions');
    if (!content || !actions) { return; }
    var startX = 0, startY = 0, dx = 0, dragging = false, decided = false;
    row.addEventListener('touchstart', function (event) {
      if (openSwipe && openSwipe !== row) { closeSwipe(openSwipe); }
      startX = event.touches[0].clientX; startY = event.touches[0].clientY;
      dx = 0; dragging = false; decided = false;
      content.style.transition = 'none';
    }, { passive: true });
    row.addEventListener('touchmove', function (event) {
      var x = event.touches[0].clientX - startX, y = event.touches[0].clientY - startY;
      if (!decided) {
        if (Math.abs(x) < 8 && Math.abs(y) < 8) { return; }
        decided = true;
        dragging = Math.abs(x) > Math.abs(y);
      }
      if (!dragging) { return; }
      event.preventDefault();
      var base = row.classList.contains('is-open') ? -actions.offsetWidth : 0;
      dx = Math.max(-actions.offsetWidth - 24, Math.min(0, base + x));
      content.style.transform = 'translateX(' + dx + 'px)';
    }, { passive: false });
    row.addEventListener('touchend', function () {
      content.style.transition = '';
      if (!dragging) { return; }
      if (dx < -actions.offsetWidth / 2) {
        row.classList.add('is-open');
        content.style.transform = 'translateX(' + (-actions.offsetWidth) + 'px)';
        openSwipe = row;
      } else {
        closeSwipe(row);
      }
    });
    // Ligne ouverte : un appui la referme au lieu d'ouvrir la fiche.
    content.addEventListener('click', function (event) {
      if (row.classList.contains('is-open')) { event.preventDefault(); closeSwipe(row); }
    });
  });

  // Onglets qui défilent (réglages) : l'onglet ouvert est visible, même au bout de la rangée.
  // (après le chargement des polices : avant, les largeurs ne sont pas encore les bonnes).
  window.addEventListener('load', function () {
    document.querySelectorAll('.tabs .is-active, .chips .chip.is-active').forEach(function (tab) {
      var row = tab.parentNode;
      if (row.scrollWidth > row.clientWidth) { row.scrollLeft += tab.getBoundingClientRect().left - row.getBoundingClientRect().left - 16; }
    });
  });

  // ---- Scanner un document : une photo par page, ajoutées une à une (l'appareil photo
  // du téléphone n'en prend qu'une à la fois), puis envoyées ensemble pour faire un PDF. ----
  document.querySelectorAll('[data-scan]').forEach(function (box) {
    if (typeof DataTransfer === 'undefined') { return; }
    var pagesInput = box.querySelector('[data-scan-pages]');
    var camera = box.querySelector('[data-scan-camera]');
    var thumbs = box.querySelector('[data-scan-thumbs]');
    var pages = [];
    try { new DataTransfer(); } catch (e) { return; }
    pagesInput.hidden = true;
    pagesInput.required = false;
    box.querySelector('[data-scan-buttons]').hidden = false;
    function sync() {
      var transfer = new DataTransfer();
      pages.forEach(function (file) { transfer.items.add(file); });
      pagesInput.files = transfer.files;
      thumbs.innerHTML = '';
      pages.forEach(function (file, index) {
        var figure = document.createElement('figure');
        var img = document.createElement('img');
        img.src = URL.createObjectURL(file); img.alt = 'Page ' + (index + 1);
        var caption = document.createElement('figcaption'); caption.textContent = 'Page ' + (index + 1);
        var remove = document.createElement('button');
        remove.type = 'button'; remove.textContent = '×'; remove.setAttribute('aria-label', 'Retirer la page ' + (index + 1));
        remove.addEventListener('click', function () { pages.splice(index, 1); sync(); });
        figure.appendChild(img); figure.appendChild(caption); figure.appendChild(remove);
        thumbs.appendChild(figure);
      });
      box.querySelector('[data-scan-take]').lastChild.textContent = pages.length ? ' Page suivante' : ' Photographier une page';
    }
    function add(input) {
      Array.prototype.forEach.call(input.files, function (file) { pages.push(file); });
      input.value = '';
      sync();
    }
    camera.addEventListener('change', function () { add(camera); });
    var picker = document.createElement('input');
    picker.type = 'file'; picker.accept = 'image/*'; picker.multiple = true; picker.hidden = true;
    box.appendChild(picker);
    picker.addEventListener('change', function () { add(picker); });
    box.querySelector('[data-scan-take]').addEventListener('click', function () { camera.click(); });
    box.querySelector('[data-scan-pick]').addEventListener('click', function () { picker.click(); });
    // Rien de choisi : le formulaire le dit au lieu de partir vide.
    pagesInput.closest('form').addEventListener('submit', function (event) {
      // (sauf quand le scan n'est qu'une des deux façons de fournir le document)
      if (!pages.length && !box.hasAttribute('data-scan-optional')) { event.preventDefault(); event.stopImmediatePropagation(); alert('Photographiez au moins une page.'); }
    }, true);
  });

  // ---- GPS : Apple Plans, Waze ou Google Maps (choix retenu sur ce téléphone si demandé) ----
  var NAV_APPS = {
    apple: function (a) { return 'https://maps.apple.com/?daddr=' + encodeURIComponent(a) + '&dirflg=d'; },
    waze: function (a) { return 'https://waze.com/ul?q=' + encodeURIComponent(a) + '&navigate=yes'; },
    google: function (a) { return 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(a) + '&travelmode=driving'; }
  };
  function navPref() { try { return localStorage.getItem('nav-app') || ''; } catch (e) { return ''; } }
  function setNavPref(value) { try { if (value) { localStorage.setItem('nav-app', value); } else { localStorage.removeItem('nav-app'); } } catch (e) { /* ignoré */ } }
  function go(app, address) { window.open(NAV_APPS[app](address), '_blank', 'noopener'); }

  var navDialog = document.getElementById('nav-dialog');
  var navAddress = null;
  document.addEventListener('click', function (event) {
    var link = event.target.closest ? event.target.closest('[data-nav]') : null;
    if (!link || !navDialog) { return; }
    event.preventDefault();
    var address = link.getAttribute('data-nav');
    var pref = navPref();
    if (NAV_APPS[pref]) { go(pref, address); return; }
    navAddress = address;
    navDialog.querySelector('[data-nav-address]').textContent = address;
    navDialog.querySelector('[data-nav-remember]').checked = false;
    navDialog.showModal();
  });
  if (navDialog) {
    navDialog.querySelectorAll('[data-nav-app]').forEach(function (button) {
      button.addEventListener('click', function () {
        var app = button.getAttribute('data-nav-app');
        if (navDialog.querySelector('[data-nav-remember]').checked) {
          setNavPref(app);
          var select = document.querySelector('[data-nav-pref]');
          if (select) { select.value = app; }
        }
        navDialog.close();
        if (navAddress) { go(app, navAddress); }
      });
    });
  }
  document.querySelectorAll('[data-nav-pref]').forEach(function (select) {
    select.value = NAV_APPS[navPref()] ? navPref() : '';
    select.addEventListener('change', function () { setNavPref(select.value); });
  });

  // ---- Envois de formulaires sur réseau faible ----
  // Chaque formulaire porte un identifiant unique (« _once ») : s'il arrive deux fois au
  // serveur (double appui, réponse perdue, envoi différé rejoué), il n'est traité qu'une fois.
  function newId() {
    if (window.crypto && window.crypto.randomUUID) { return window.crypto.randomUUID(); }
    var id = '';
    while (id.length < 32) { id += Math.random().toString(36).slice(2); }
    return id.slice(0, 32);
  }
  function isPost(form) { return form instanceof HTMLFormElement && (form.getAttribute('method') || '').toLowerCase() === 'post'; }
  // Formulaire envoyé à un autre site (paiement myPOS) : rien n'y est ajouté, sinon sa signature ne correspond plus.
  function isExternal(form) {
    try { return new URL(form.getAttribute('action') || '', window.location.href).origin !== window.location.origin; } catch (e) { return false; }
  }
  // Envoi interrompu (réponse perdue) puis retour au formulaire : on garde le même identifiant,
  // pour que le renvoi ne crée pas de doublon. Toute autre arrivée sur une page repart de zéro.
  var navigation = (window.performance && performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || {};
  var pending = {};
  try {
    if (navigation.type === 'back_forward') { pending = JSON.parse(sessionStorage.getItem('mc-pending') || '{}'); }
    else { sessionStorage.removeItem('mc-pending'); }
  } catch (e) { pending = {}; }
  function remember(form) {
    var input = form.querySelector('input[name="_once"]');
    if (!input) { return; }
    pending[form.action] = input.value;
    try { sessionStorage.setItem('mc-pending', JSON.stringify(pending)); } catch (e) { /* ignoré */ }
  }
  function stamp(form) {
    if (!isPost(form) || isExternal(form) || form.querySelector('input[name="_once"]')) { return; }
    var input = document.createElement('input');
    input.type = 'hidden'; input.name = '_once'; input.value = pending[form.action] || newId();
    form.appendChild(input);
  }
  document.querySelectorAll('form').forEach(stamp);

  function release(form) {
    delete form.dataset.sending;
    clearTimeout(form._watchdog);
    if (form._upload) { form._upload.abort(); form._upload = null; }
    form.querySelectorAll('[type="submit"][data-was-enabled]').forEach(function (b) {
      b.disabled = false; b.removeAttribute('data-was-enabled'); b.removeAttribute('aria-busy');
      if (b._label) { b.innerHTML = b._label; b._label = null; }
    });
    form.querySelectorAll('[data-file-sending]').forEach(function (line) { line.remove(); });
    var notice = form.previousElementSibling;
    if (notice && notice.hasAttribute('data-slow-notice')) { notice.remove(); }
  }
  // Envoi commencé : boutons bloqués, et surveillance du réseau.
  function begin(form) {
    form.dataset.sending = '1';
    remember(form);
    form.querySelectorAll('[type="submit"]').forEach(function (b) {
      if (!b.disabled) { b.disabled = true; b.setAttribute('data-was-enabled', ''); b.setAttribute('aria-busy', 'true'); }
    });
    watchdog(form);
  }
  // Envoi demandé par la page elle-même : contrôles et protections comme pour un appui sur le bouton.
  function submitForm(form, button) {
    if (form.requestSubmit) {
      try { form.requestSubmit(button || undefined); } catch (e) { form.requestSubmit(); }
    } else if (form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))) { form.submit(); }
  }

  // Envoi qui n'aboutit pas : on le dit au-dessus du formulaire, sans perdre la saisie.
  function warn(form, message, canRetry) {
    if (form.previousElementSibling && form.previousElementSibling.hasAttribute('data-slow-notice')) { return; }
    var notice = document.createElement('div');
    notice.className = 'alert alert-warning';
    notice.setAttribute('role', 'alert');
    notice.setAttribute('data-slow-notice', '');
    var text = document.createElement('p');
    text.style.margin = canRetry ? '0 0 .5rem' : '0';
    text.textContent = message;
    notice.appendChild(text);
    if (canRetry) {
      var actions = document.createElement('div');
      actions.className = 'chips';
      var retry = document.createElement('button');
      retry.type = 'button'; retry.className = 'chip'; retry.textContent = 'Réessayer';
      retry.addEventListener('click', function () {
        window.stop();
        release(form);
        submitForm(form, form._button);
      });
      actions.appendChild(retry);
      if (form.hasAttribute('data-offline') && window.mcQueueForm) {
        var keep = document.createElement('button');
        keep.type = 'button'; keep.className = 'chip'; keep.textContent = 'Garder sur le téléphone et envoyer plus tard';
        keep.addEventListener('click', function () {
          window.stop();
          release(form);
          window.mcQueueForm(form);
        });
        actions.appendChild(keep);
      }
      notice.appendChild(actions);
    }
    form.parentNode.insertBefore(notice, form);
    notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  // Le réseau ne répond plus (le téléphone se croit pourtant connecté).
  function watchdog(form) {
    clearTimeout(form._watchdog);
    form._watchdog = setTimeout(function () {
      if (form.dataset.sending) { warn(form, 'Le réseau ne répond pas. Vos informations sont toujours dans le formulaire.', true); }
    }, hasFiles(form) ? 90000 : 20000);
  }
  function hasFiles(form) {
    return Array.prototype.some.call(form.querySelectorAll('input[type="file"]'), function (i) { return i.files && i.files.length; });
  }

  // ---- Formulaires avec un fichier ----
  // Depuis l'été 2026 (iOS 26.5), Safari ne sait plus relire lui-même un fichier joint au moment de
  // l'envoi : le formulaire part entièrement vide, sans prévenir (bugs.webkit.org, n° 319985). Les
  // fichiers sont donc lus ici, l'envoi est préparé en mémoire, et le serveur répond par l'adresse
  // de la page à ouvrir (AnswerFileForm) : messages et erreurs s'affichent comme d'habitude.
  var IN_MEMORY = 150 * 1024 * 1024;
  var canPrepare = !!(window.SubmitEvent && 'submitter' in SubmitEvent.prototype && window.fetch && window.AbortController && window.TextEncoder && window.Blob && Blob.prototype.arrayBuffer && window.FormData && FormData.prototype.forEach);

  function fileBody(data, boundary) {
    var encoder = new TextEncoder();
    var parts = [];
    var size = 0;
    var add = function (part) { parts.push(part); size += part instanceof Blob ? part.size : part.length; };
    var quoted = function (text) { return '"' + text.replace(/\n/g, '%0A').replace(/\r/g, '%0D').replace(/"/g, '%22') + '"'; };
    data.forEach(function (value, name) {
      var head = '--' + boundary + '\r\nContent-Disposition: form-data; name=' + quoted(name);
      if (typeof value === 'string') {
        add(encoder.encode(head + '\r\n\r\n' + value.replace(/\r\n|\r|\n/g, '\r\n') + '\r\n'));
      } else if (value.name || value.size) { // sinon : aucun fichier choisi
        add(encoder.encode(head + '; filename=' + quoted(value.name) + '\r\nContent-Type: ' + (value.type || 'application/octet-stream') + '\r\n\r\n'));
        add(value);
        add(encoder.encode('\r\n'));
      }
    });
    add(encoder.encode('--' + boundary + '--\r\n'));
    var body = new Uint8Array(size);
    var offset = 0;
    return parts.reduce(function (before, part) {
      return before.then(function () {
        return part instanceof Blob ? part.arrayBuffer().then(function (buffer) { return new Uint8Array(buffer); }) : part;
      }).then(function (bytes) {
        if (part instanceof Blob && bytes.length !== part.size) { throw new Error('fichier illisible'); }
        body.set(bytes, offset);
        offset += bytes.length;
      });
    }, Promise.resolve()).then(function () { return body; });
  }

  // Page donnée par le serveur. Même page avec un repère (« #documents ») : il faut la recharger.
  function openPage(address) {
    var target = new URL(address, window.location.href);
    if (target.hash && target.href.split('#')[0] === window.location.href.split('#')[0]) {
      history.replaceState(history.state, '', target.href);
      window.location.reload();
    } else { window.location.assign(target.href); }
  }

  function problem(text, canRetry) { var error = new Error(text); error.said = true; error.canRetry = canRetry; return error; }
  function refusal(status) {
    if (status === 413) { return problem('Ce fichier est trop lourd pour être envoyé. Choisissez-en un plus léger, ou une photo.', false); }
    if (status === 429) { return problem('Trop d\'envois d\'affilée. Patientez une minute, puis réessayez.', true); }
    return problem('L\'enregistrement n\'a pas pu se faire (erreur ' + status + '). Vos informations sont toujours dans le formulaire.', true);
  }

  function sendWithFiles(form, button) {
    var data = new FormData(form);
    if (button && button.name) { data.append(button.name, button.value); }
    var address = new URL((button && button.getAttribute('formaction')) || form.getAttribute('action') || '', window.location.href).href;
    var boundary = '----MattsCouverture' + newId().replace(/-/g, '');
    var upload = new AbortController();
    release(form);
    if (hasFiles(form)) {
      var line = document.createElement('p');
      line.className = 'small muted';
      line.setAttribute('role', 'status');
      line.setAttribute('data-file-sending', '');
      line.textContent = 'Envoi du fichier…';
      form.appendChild(line);
    }
    begin(form);
    form._upload = upload;
    form._button = button;
    fileBody(data, boundary).catch(function () {
      throw problem('Ce fichier ne peut plus être lu. Choisissez-le de nouveau, puis recommencez.', false);
    }).then(function (body) {
      return fetch(address, {
        method: 'POST', body: body, credentials: 'same-origin', signal: upload.signal,
        headers: { Accept: 'text/html', 'Content-Type': 'multipart/form-data; boundary=' + boundary, 'X-File-Form': '1' }
      }).catch(function () { throw problem('La connexion a coupé pendant l\'envoi. Vos informations sont toujours dans le formulaire.', true); });
    }).then(function (response) {
      var type = response.headers.get('Content-Type') || '';
      if (response.redirected) { return openPage(response.url); }
      if (!response.ok) { throw refusal(response.status); }
      if (type.indexOf('application/json') === 0) { return response.json().then(function (json) { openPage(json.url); }); }
      // Page affichée directement (aperçu avant un import).
      return response.text().then(function (html) { document.open(); document.write(html); document.close(); });
    }).catch(function (error) {
      if (form._upload !== upload) { return; } // abandonné : un nouvel envoi l'a remplacé
      form._upload = null;
      release(form);
      warn(form, error.said ? error.message : 'La réponse du serveur n\'est pas arrivée. Vérifiez si c\'est enregistré avant de recommencer.', !error.said || error.canRetry);
    });
  }

  window.addEventListener('submit', function (event) {
    var form = event.target;
    if (!isPost(form) || form.hasAttribute('data-download')) { return; }
    stamp(form);
    // Deuxième appui pendant l'envoi : ignoré.
    if (form.dataset.sending) { event.preventDefault(); event.stopImmediatePropagation(); return; }
    form._button = event.submitter;
    setTimeout(function () {
      if (event.defaultPrevented) { return; } // annulé, gardé hors connexion ou envoyé autrement
      begin(form);
    }, 0);
  }, true);

  // Après tous les autres contrôles de la page (confirmation, préparation des photos, hors connexion).
  window.addEventListener('submit', function (event) {
    var form = event.target;
    if (event.defaultPrevented || !canPrepare || !isPost(form) || isExternal(form) || form.getAttribute('enctype') !== 'multipart/form-data') { return; }
    var weight = 0;
    form.querySelectorAll('input[type="file"]').forEach(function (i) { Array.prototype.forEach.call(i.files || [], function (f) { weight += f.size; }); });
    if (weight > IN_MEMORY) { return; } // trop lourd pour la mémoire du téléphone : envoi ordinaire
    event.preventDefault();
    sendWithFiles(form, event.submitter);
  });

  // « L'envoi n'est pas arrivé en entier » : dit une fois, puis l'adresse redevient normale
  // (sinon le message reviendrait après l'enregistrement suivant, même réussi).
  if (window.location.search === '?envoi=incomplet') { history.replaceState(history.state, '', window.location.pathname + window.location.hash); }

  // Retour arrière vers une page gardée en mémoire : formulaires de nouveau utilisables.
  window.addEventListener('pageshow', function (event) {
    if (event.persisted) { document.querySelectorAll('form[data-sending]').forEach(release); }
  });
})();

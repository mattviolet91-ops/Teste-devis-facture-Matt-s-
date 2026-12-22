// Métré : fenêtre « Maison en 3D ». La maison vient des dimensions gardées avec le métré (modèle de
// toiture, mesure automatique, ou saisies ici) ; ses portes et fenêtres viennent des lignes « Ouvertures ».
// Dans le formulaire, tout est lu dans la page ; sur la page du métré, dans les attributs de la fenêtre.
(function () {
  'use strict';

  var dialog = document.querySelector('[data-house3d]');
  if (!dialog || !window.House3D || !window.House3DCore) { return; }
  var Core3 = window.House3DCore;
  var form = document.querySelector('[data-measure-form]');
  var houseInput = form ? form.querySelector('[data-measure-house]') : null;
  var canvas = dialog.querySelector('[data-h3d-canvas]');
  var overlay = dialog.querySelector('[data-h3d-overlay]');
  var empty = dialog.querySelector('[data-h3d-empty]');
  var info = dialog.querySelector('[data-h3d-info]');
  var notes = dialog.querySelector('[data-h3d-notes]');
  var dims = dialog.querySelector('[data-h3d-dims]');
  var problemsBox = dialog.querySelector('[data-h3d-problems]');
  var cotes = dialog.querySelector('[data-h3d-cotes]');
  var dormerUI = window.House3D.dormerFields(dialog.querySelector('[data-h3d-dormers]'));
  var viewer = null, saved = null;

  function parse(text) { try { return JSON.parse(text || 'null'); } catch (e) { return null; } }
  function number(v) {
    var x = parseFloat(String(v === undefined || v === null ? '' : v).replace(/\s/g, '').replace(',', '.'));
    return isFinite(x) ? x : 0;
  }
  function fr(x) { return String(Math.round(x * 100) / 100).replace('.', ','); }
  function field(key) { return dialog.querySelector('[data-h3d="' + key + '"]'); }

  function house() {
    if (houseInput) { return parse(houseInput.value); }
    return saved || parse(dialog.getAttribute('data-house'));
  }

  // Lignes d'une partie du formulaire (surfaces, ouvertures), dans l'ordre de la page.
  function rowsOf(prefix) {
    var list = [];
    form.querySelectorAll('[data-row]').forEach(function (row) {
      var inputs = row.querySelectorAll('[name^="' + prefix + '["]');
      if (!inputs.length) { return; }
      var r = {};
      inputs.forEach(function (el) { var m = el.name.match(/\]\[(\w+)\]$/); if (m) { r[m[1]] = el.value; } });
      list.push(r);
    });
    return list;
  }

  // Couverture du métré (motif du toit) : dans le formulaire, le premier matériau de couverture coché (hors
  // options d'abord) ; sur la page du métré, celle trouvée à l'enregistrement.
  var coveringMap = parse(dialog.getAttribute('data-coverings')) || {};
  function covering() {
    if (!form) { return dialog.getAttribute('data-covering') || null; }
    var on = [], options = [];
    form.querySelectorAll('input[type="checkbox"][name$="[on]"]').forEach(function (box) {
      var m = box.name.match(/^materials\[([^\]]+)\]\[on\]$/);
      if (!m || !box.checked || !coveringMap[m[1]]) { return; }
      var option = form.querySelector('input[name="materials[' + m[1] + '][option]"]');
      (option && option.checked ? options : on).push(coveringMap[m[1]]);
    });
    return on[0] || options[0] || null;
  }

  function surfaceRows() { return form ? rowsOf('surfaces') : parse(dialog.getAttribute('data-surfaces')); }

  // Lucarnes de la maison ; un ancien métré (maison sans lucarnes gardées) : celles de ses lignes « Façade de lucarne ».
  function dormersOf(h) { return h && h.dormers !== undefined ? h.dormers : Core3.dormersFrom(surfaceRows()); }

  function toggleFields() {
    var kind = field('kind').value;
    dialog.querySelectorAll('[data-h3d-only]').forEach(function (f) { f.hidden = f.getAttribute('data-h3d-only').split(' ').indexOf(kind) === -1; });
    dialog.querySelectorAll('[data-h3d-hide]').forEach(function (f) { f.hidden = f.getAttribute('data-h3d-hide').split(' ').indexOf(kind) !== -1; });
  }

  function fill(h) {
    h = h || {};
    field('kind').value = h.kind || 'gable2';
    ['length', 'width', 'wallHeight', 'slope', 'overhang', 'wingLength', 'wingWidth', 'brisisSlope', 'brisisHeight'].forEach(function (k) {
      field(k).value = h[k] ? fr(h[k]) : '';
    });
    field('slopeUnit').value = h.slopeUnit || 'deg';
    dormerUI.fill(dormersOf(h));
    toggleFields();
  }

  function read() {
    var h = { kind: field('kind').value, slopeUnit: field('slopeUnit').value, source: 'saisie' };
    ['length', 'width', 'wallHeight', 'slope', 'overhang', 'wingLength', 'wingWidth', 'brisisSlope', 'brisisHeight'].forEach(function (k) { h[k] = number(field(k).value); });
    h.dormers = dormerUI.read();
    return h;
  }

  function say(text) {
    empty.hidden = !text;
    empty.textContent = text || '';
  }

  function render() {
    var h = house();
    fill(h);
    problemsBox.hidden = true;
    if (!h || !h.kind) {
      info.textContent = '';
      notes.hidden = true;
      // Métré d'une tour ronde seule : elle n'est pas dessinée en 3D.
      var tower = (surfaceRows() || []).some(function (row) { return /Toit de la tour \(cône\)/.test(row.label || ''); });
      say(tower
        ? 'Les tours rondes ne sont pas dessinées en 3D (leur métré, lui, est complet). Pour voir une maison, donnez ses dimensions ci-dessous.'
        : 'Pas encore de maison : utilisez « Modèle de toiture » ou « Mesure automatique », ou donnez ses dimensions ci-dessous.');
      dims.open = true;
      return;
    }
    if (!viewer) {
      viewer = window.House3D.create(canvas, { overlay: overlay, onError: say });
      if (!viewer) { return; }
    }
    var op = Core3.openingsFrom(form ? rowsOf('openings') : parse(dialog.getAttribute('data-openings')), surfaceRows());
    var params = {};
    Object.keys(h).forEach(function (k) { params[k] = h[k]; });
    params.openings = op.openings;
    params.chimneys = op.chimneys;
    params.roofWindows = op.roofWindows;
    params.vents = op.vents;
    params.dormers = dormersOf(h);
    var res = viewer.setHouse(params);
    if (res.problems.length) {
      problemsBox.textContent = res.problems.join(' ');
      problemsBox.hidden = false;
      say(res.problems.join(' '));
      dims.open = true;
      return;
    }
    say('');
    viewer.setCotes(cotes.checked);
    var cov = covering(), names = window.House3D.coverings || {};
    viewer.setCovering(cov || 'mecanique');
    info.textContent = res.label + ' · toiture ≈ ' + fr(res.roofArea) + ' m² · faîtage à ' + Core3.metres(res.ridge)
      + (cov && names[cov] ? ' · ' + names[cov].label.toLowerCase() : '')
      + (res.dormers ? ' · ' + res.dormers + ' lucarne' + (res.dormers > 1 ? 's' : '') : '')
      + (res.roofWindows ? ' · ' + res.roofWindows + ' fenêtre' + (res.roofWindows > 1 ? 's' : '') + ' de toit' : '');
    var list = res.notes.slice();
    if (h.approx) { list.unshift('Toit à plusieurs pans : montré avec le modèle le plus proche.'); }
    notes.textContent = list.join(' ');
    notes.hidden = !list.length;
  }

  // La fenêtre doit être ouverte (taille connue) avant de dessiner.
  document.querySelectorAll('[data-open-sheet="house3d-dialog"]').forEach(function (button) {
    button.addEventListener('click', function () { window.setTimeout(render, 30); });
  });
  field('kind').addEventListener('change', toggleFields);
  cotes.addEventListener('change', function () { if (viewer) { viewer.setCotes(cotes.checked); } });
  dialog.querySelector('[data-h3d-reset]').addEventListener('click', function () { if (viewer) { viewer.reset(); } });

  dialog.querySelector('[data-h3d-apply]').addEventListener('click', function () {
    var h = read(), check = Core3.build(h);
    if (check.problems.length) {
      problemsBox.textContent = check.problems.join(' ');
      problemsBox.hidden = false;
      return;
    }
    if (houseInput) {
      houseInput.value = JSON.stringify(h);
      houseInput.dispatchEvent(new Event('input', { bubbles: true }));
      render();
      return;
    }
    // Page du métré : gardées tout de suite avec le métré.
    var url = dialog.getAttribute('data-save-url'), token = dialog.querySelector('input[name="_token"]');
    saved = h;
    render();
    if (!url) { return; }
    fetch(url, {
      method: 'PUT', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token ? token.value : '' },
      body: JSON.stringify({ house: h })
    }).then(function (r) {
      if (!r.ok) { throw new Error(); }
      notes.textContent = 'Dimensions gardées avec le métré.';
      notes.hidden = false;
    }).catch(function () {
      notes.textContent = 'La maison s\'affiche, mais ses dimensions n\'ont pas pu être gardées (connexion ?). Réessayez plus tard.';
      notes.hidden = false;
    });
  });

  dialog.querySelector('[data-h3d-download]').addEventListener('click', function () {
    if (!viewer || !house()) { return; }
    var image = viewer.snapshot(), link = document.createElement('a');
    link.download = 'maison-3d-' + new Date().toISOString().slice(0, 10) + '.jpg';
    link.href = image.toDataURL('image/jpeg', 0.92);
    document.body.appendChild(link);
    link.click();
    window.setTimeout(function () { link.remove(); }, 1000);
  });
}());

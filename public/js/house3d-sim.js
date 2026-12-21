// Simulation de couleur sur la maison en 3D : la maison d'un métré du client (ou des dimensions saisies,
// ou une maison type), coloriée partie par partie (toiture, façade, soubassement, menuiseries, zinguerie)
// avec les zones et le nuancier Unikalo de la page (simulate.js envoie « sim:color » et « sim:mode »).
(function () {
  'use strict';

  var root = document.querySelector('[data-sim]');
  var panel = root && root.querySelector('[data-sim-3d]');
  if (!panel || !window.House3D || !window.House3DCore) { return; }
  var Core3 = window.House3DCore;
  var canvas = panel.querySelector('[data-h3d-canvas]');
  var overlay = panel.querySelector('[data-h3d-overlay]');
  var empty = panel.querySelector('[data-h3d-empty]');
  var info = panel.querySelector('[data-h3d-info]');
  var dims = panel.querySelector('[data-h3d-dims]');
  var problemsBox = panel.querySelector('[data-h3d-problems]');
  var cotes = panel.querySelector('[data-h3d-cotes]');
  var pick = panel.querySelector('[data-h3d-pick]');
  var dormerUI = window.House3D.dormerFields(panel.querySelector('[data-h3d-dormers]'));
  // Couverture montrée au client : celle du métré, ou une autre choisie ici.
  var coverSelect = panel.querySelector('[data-h3d-covering]'), coverings = window.House3D.coverings || {};
  if (coverSelect) {
    Object.keys(coverings).forEach(function (key) {
      var option = document.createElement('option');
      option.value = key;
      option.textContent = coverings[key].label;
      coverSelect.appendChild(option);
    });
  }
  function coverOf(h) { if (coverSelect) { coverSelect.value = h && coverings[h.covering] ? h.covering : 'mecanique'; } }
  // Maison type tant qu'aucun métré n'est choisi : 2 pans, 10 × 8 m, 35°.
  var TYPICAL = { kind: 'gable2', length: 10, width: 8, wallHeight: 3, slope: 35, slopeUnit: 'deg', overhang: 0.3 };
  var houses = [], current = null, typed = null, viewer = null, ready = false, colors = {};

  function parse(text) { try { return JSON.parse(text || 'null'); } catch (e) { return null; } }
  function number(v) {
    var x = parseFloat(String(v === undefined || v === null ? '' : v).replace(/\s/g, '').replace(',', '.'));
    return isFinite(x) ? x : 0;
  }
  function fr(x) { return String(Math.round(x * 100) / 100).replace('.', ','); }
  function field(key) { return panel.querySelector('[data-h3d="' + key + '"]'); }
  function say(text) { empty.hidden = !text; empty.textContent = text || ''; }

  houses = parse(panel.getAttribute('data-houses')) || [];
  var selected = panel.getAttribute('data-house-selected');
  current = houses.filter(function (h) { return String(h.id) === String(selected); })[0] || houses[0] || null;
  coverOf(current);

  function toggleFields() {
    var kind = field('kind').value;
    panel.querySelectorAll('[data-h3d-only]').forEach(function (f) { f.hidden = f.getAttribute('data-h3d-only').split(' ').indexOf(kind) === -1; });
    panel.querySelectorAll('[data-h3d-hide]').forEach(function (f) { f.hidden = f.getAttribute('data-h3d-hide').split(' ').indexOf(kind) !== -1; });
  }
  function fill(h) {
    field('kind').value = h.kind || 'gable2';
    ['length', 'width', 'wallHeight', 'slope', 'overhang', 'wingLength', 'wingWidth', 'brisisSlope', 'brisisHeight'].forEach(function (k) {
      field(k).value = h[k] ? fr(h[k]) : '';
    });
    field('slopeUnit').value = h.slopeUnit || 'deg';
    toggleFields();
  }
  function read() {
    var h = { kind: field('kind').value, slopeUnit: field('slopeUnit').value };
    ['length', 'width', 'wallHeight', 'slope', 'overhang', 'wingLength', 'wingWidth', 'brisisSlope', 'brisisHeight'].forEach(function (k) { h[k] = number(field(k).value); });
    h.dormers = dormerUI.read();
    return h;
  }

  function show() {
    if (!viewer) {
      viewer = window.House3D.create(canvas, { overlay: overlay, onError: say });
      if (!viewer) { return; }
      viewer.setCotes(cotes.checked);
    }
    var source = current ? current.house : (typed || TYPICAL);
    // Lucarnes : celles de la maison, ou d'un métré qui ne les a pas gardées (ses lignes « Façade de lucarne »).
    var groups = current ? (current.house.dormers !== undefined ? current.house.dormers : Core3.dormersFrom(current.surfaces)) : (source.dormers || []);
    fill(source);
    dormerUI.fill(groups);
    var op = current ? Core3.openingsFrom(current.openings, current.surfaces) : { openings: null, chimneys: 0, roofWindows: [], vents: 0 };
    var params = {};
    Object.keys(source).forEach(function (k) { params[k] = source[k]; });
    params.openings = op.openings;
    params.chimneys = op.chimneys;
    params.roofWindows = op.roofWindows;
    params.vents = op.vents;
    params.dormers = groups;
    var res = viewer.setHouse(params);
    if (res.problems.length) {
      problemsBox.textContent = res.problems.join(' ');
      problemsBox.hidden = false;
      dims.open = true;
      return;
    }
    problemsBox.hidden = true;
    say('');
    viewer.setCovering(coverSelect ? coverSelect.value : 'mecanique');
    Object.keys(colors).forEach(function (zone) { viewer.setColor(zone, colors[zone]); });
    var where = current ? 'Métré « ' + current.title + ' »' : (typed ? 'Dimensions saisies' : 'Maison type (ses dimensions se changent ci-dessous)');
    info.textContent = where + ' · ' + res.label + ' · ' + Core3.metres(source.length || 0).replace(' m', '') + ' × ' + Core3.metres(source.width || 0)
      + (res.dormers ? ' · ' + res.dormers + ' lucarne' + (res.dormers > 1 ? 's' : '') : '')
      + (res.roofWindows ? ' · ' + res.roofWindows + ' fenêtre' + (res.roofWindows > 1 ? 's' : '') + ' de toit' : '');
    ready = true;
    root.dispatchEvent(new CustomEvent('sim:3d-ready'));
  }

  // Pour simulate.js : la vue est prête, et son image (enregistrement, partage, téléchargement).
  root.sim3d = {
    ready: function () { return ready; },
    snapshot: function () { return viewer.snapshot(); },
    // Couverture montrée (pour la légende de l'image).
    covering: function () { return coverSelect && coverSelect.selectedIndex >= 0 ? coverSelect.options[coverSelect.selectedIndex].textContent : ''; }
  };

  root.addEventListener('sim:mode', function (event) {
    if (!event.detail || event.detail.mode !== '3d') { return; }
    // La vue doit être affichée (taille connue) avant de dessiner.
    window.setTimeout(function () { if (viewer && ready) { viewer.resize(); } else { show(); } }, 30);
  });
  root.addEventListener('sim:color', function (event) {
    var d = event.detail || {};
    if (!d.zone || d.zone === 'autre') { return; }
    colors[d.zone] = d.hex;
    if (viewer) { viewer.setColor(d.zone, d.hex); }
  });
  if (pick) {
    pick.addEventListener('change', function () {
      current = houses.filter(function (h) { return String(h.id) === pick.value; })[0] || null;
      if (current) { coverOf(current); }
      if (!current) { dims.open = true; }
      show();
    });
  }
  field('kind').addEventListener('change', toggleFields);
  if (coverSelect) { coverSelect.addEventListener('change', function () { if (viewer) { viewer.setCovering(coverSelect.value); } }); }
  cotes.addEventListener('change', function () { if (viewer) { viewer.setCotes(cotes.checked); } });
  panel.querySelector('[data-h3d-reset]').addEventListener('click', function () { if (viewer) { viewer.reset(); } });
  panel.querySelector('[data-h3d-apply]').addEventListener('click', function () {
    var h = read(), check = Core3.build(h);
    if (check.problems.length) {
      problemsBox.textContent = check.problems.join(' ');
      problemsBox.hidden = false;
      return;
    }
    typed = h;
    current = null;
    if (pick) { pick.value = ''; }
    show();
  });
  // La page s'ouvre déjà en 3D (depuis un métré) : simulate.js, chargé avant ce script, a déjà affiché le panneau.
  if (!panel.hidden) { window.setTimeout(show, 30); }
}());

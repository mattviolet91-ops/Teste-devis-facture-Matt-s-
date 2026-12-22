// Vue aérienne du métré : photos aériennes de l'IGN. Mode « Automatique » : bâtiment touché, mesuré
// avec son contour et le relevé laser de l'IGN (public/js/roof-auto.js). Mode « Surface » : contour du
// toit touché coin par coin (surface au sol, pente → vraie surface). Mode « Longueur » : gouttière,
// faîtage, rive… (rives, arêtiers et noues corrigés avec la pente). Plusieurs tracés à la suite ; l'image
// des tracés peut être gardée avec le métré (photo du chantier, imprimée en annexe du devis).
(function () {
  'use strict';

  var dialog = document.querySelector('[data-aerial]');
  var Core = window.MeasureCore;
  if (!dialog || !Core) { return; }
  var Auto = window.RoofAuto;
  var config = {};
  try { config = JSON.parse(document.getElementById('measure-config').textContent) || {}; } catch (e) { config = {}; }

  var map = null, tiles = null, cadastre = null, outline = null, markers = [], points = [];
  var done = [];          // tracés déjà ajoutés au métré : { kind, points, text, layer }
  var mode = 'surface';
  var searched = null;
  var status = dialog.querySelector('[data-aerial-status]');
  var resultBox = dialog.querySelector('[data-aerial-result]');
  var addedBox = dialog.querySelector('[data-aerial-added]');
  var q = function (sel) { return dialog.querySelector(sel); };

  function say(text) { status.textContent = text; }

  function angle() {
    var slope = Core.number(q('[data-aerial-slope]').value);
    var a = slope > 0 ? (q('[data-aerial-unit]').value === 'pct' ? Math.atan(slope / 100) : slope / 180 * Math.PI) : 0;
    return a > 0 && a < 85 / 180 * Math.PI ? a : 0;
  }

  // Longueur d'une ligne brisée (sans refermer).
  function lineLength(pts) {
    var total = 0;
    for (var i = 1; i < pts.length; i++) { total += Core.polygon([pts[i - 1], pts[i]]).perimeter; }
    return Core.round(total);
  }

  // Vraie longueur : les rives montent avec le pan ; arêtiers et noues en diagonale (pans de même pente).
  function realLength(horizontal, type) {
    var a = angle();
    if (!a) { return horizontal; }
    if (type === 'verge') { return Core.round(horizontal / Math.cos(a)); }
    if (type === 'hip' || type === 'valley') { return Core.round(horizontal * Math.sqrt(1 + Math.pow(Math.tan(a), 2) / 2)); }
    return horizontal;
  }

  function measure() {
    if (mode === 'length') {
      if (points.length < 2) {
        resultBox.textContent = 'Touchez le début puis la fin de la longueur (plusieurs points pour un tracé qui tourne).';
        return null;
      }
      var flat = lineLength(points);
      var type = q('[data-aerial-type]').value;
      var real = realLength(flat, type);
      resultBox.textContent = 'Longueur mesurée : ' + Core.format(flat) + ' m (vue du dessus)'
        + (real !== flat ? ' · vraie longueur avec la pente : ' + Core.format(real) + ' m' : '');
      return { flat: flat, real: real };
    }
    var p = Core.polygon(points);
    if (points.length < 3) {
      resultBox.textContent = points.length ? points.length + ' coin(s) : touchez au moins 3 coins du toit.' : 'Touchez au moins 3 coins du toit.';
      return p;
    }
    var a = angle();
    var realArea = a ? Core.round(p.area / Math.cos(a)) : null;
    resultBox.textContent = 'Surface au sol : ' + Core.format(p.area) + ' m²' + (realArea ? ' · avec la pente : ' + Core.format(realArea) + ' m²' : '')
      + ' · contour ' + Core.format(p.perimeter) + ' m · côtés : ' + p.edges.map(function (e) { return Core.format(e); }).join(' / ') + ' m';
    return p;
  }

  function redraw() {
    var L = window.L;
    if (outline) { outline.remove(); outline = null; }
    if (points.length && map) {
      outline = mode === 'length'
        ? L.polyline(points, { color: '#3CBDE8', weight: 4 }).addTo(map)
        : L.polygon(points, { color: '#3CBDE8', weight: 3, fillOpacity: 0.25 }).addTo(map);
    }
    measure();
  }

  function addPoint(latlng) {
    points.push([latlng.lat, latlng.lng]);
    markers.push(window.L.circleMarker(latlng, { radius: 6, color: '#0B2530', weight: 2, fillColor: '#FFFFFF', fillOpacity: 1 }).addTo(map));
    redraw();
  }

  function clear() {
    points = [];
    markers.forEach(function (m) { m.remove(); });
    markers = [];
    if (outline) { outline.remove(); outline = null; }
    measure();
  }

  function setup() {
    if (map || !window.L) { return; }
    var L = window.L;
    map = L.map(q('[data-aerial-map]'), { zoomControl: true, attributionControl: true }).setView([46.6, 2.4], 6);
    // Accès « anonyme » aux photos : l'image des tracés peut ensuite être dessinée et gardée.
    tiles = L.tileLayer(dialog.getAttribute('data-tiles'), { maxNativeZoom: 19, maxZoom: 21, crossOrigin: 'anonymous', attribution: '© IGN – Géoplateforme' }).addTo(map);
    cadastre = L.tileLayer(dialog.getAttribute('data-cadastre'), { maxNativeZoom: 19, maxZoom: 21, opacity: 0.8 });
    tiles.on('tileerror', function () { say('Photos aériennes indisponibles (réseau ?). Réessayez avec du réseau.'); });
    map.on('click', function (e) {
      if (mode === 'auto') { selectBuilding(e.latlng.lat, e.latlng.lng); } else { addPoint(e.latlng); }
    });
  }

  // Adresse du chantier choisie dans le formulaire, sinon celle du client, sinon celle enregistrée.
  function currentAddress() {
    var pick = function (selector) {
      var select = document.querySelector(selector);
      var option = select && select.selectedOptions ? select.selectedOptions[0] : null;
      return option ? (option.getAttribute('data-address') || '') : '';
    };
    return pick('[data-measure-worksite]') || pick('[data-measure-client]') || dialog.getAttribute('data-address') || '';
  }

  function search(text) {
    if (!text) { return; }
    searched = text;
    say('Recherche de l\'adresse…');
    fetch(dialog.getAttribute('data-geocode') + '?limit=1&q=' + encodeURIComponent(text))
      .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
      .then(function (json) {
        var feature = json.features && json.features[0];
        if (!feature) { say('Adresse introuvable : précisez la ville ou le code postal.'); return; }
        var c = feature.geometry.coordinates;
        map.setView([c[1], c[0]], 19);
        say(feature.properties && feature.properties.label ? feature.properties.label : '');
        found = [c[1], c[0]];
        if (mode === 'auto') { selectBuilding(c[1], c[0]); }
      })
      .catch(function () { say('Recherche impossible (réseau ?). Déplacez la carte à la main.'); });
  }

  function setMode(value) {
    mode = value;
    dialog.querySelectorAll('[data-aerial-mode]').forEach(function (radio) { radio.checked = radio.value === mode; });
    dialog.querySelectorAll('[data-aerial-only]').forEach(function (el) { el.hidden = el.getAttribute('data-aerial-only').split(' ').indexOf(mode) === -1; });
    dialog.querySelectorAll('[data-aerial-hide]').forEach(function (el) { el.hidden = el.getAttribute('data-aerial-hide').split(' ').indexOf(mode) !== -1; });
    if (mode !== 'auto') { autoClear(); }
    clear();
  }

  // ---------- Mesure automatique : bâtiment touché, contour et relevé laser de l'IGN ----------
  var found = null;      // point de l'adresse trouvée
  // pans : pans de la forme choisie (Auto.panList), on : pans pris (clé → oui/non), dormerOn : lucarnes prises,
  // hosts : pan de chaque lucarne, shapes : dessin des pans et lucarnes sur la photo.
  var auto = { seq: 0, layer: null, lines: null, result: null, latlngs: null, pans: [], on: {}, dormerOn: [], hosts: [], shapes: null, items: {} };
  var autoBox = q('[data-auto-result]');
  var autoFields = q('[data-auto-fields]');
  var autoProblems = q('[data-auto-problems]');
  var autoPreview = q('[data-auto-preview]');
  var field = function (name) { return q('[data-auto-' + name + ']'); };
  var panBox = q('[data-auto-pans]'), panListBox = q('[data-auto-pan-list]');
  var dormerBox = q('[data-auto-dormer-box]'), dormerListBox = q('[data-auto-dormer-list]');
  var PAN_COLORS = ['#2563EB', '#E11D48', '#16A34A', '#9333EA', '#EA580C', '#A16207', '#DB2777', '#7C2D12'];
  var DORMER_COLOR = '#0D9488';
  var DORMER_NAMES = { gable: 'Lucarne à 2 pans', hip: 'Lucarne à croupe', shed: 'Lucarne rampante', reverse: 'Chien-assis' };

  function autoSay(text, warn) {
    autoBox.textContent = '';
    var p = document.createElement('p');
    p.className = warn ? 'alert alert-warning small' : 'small';
    p.textContent = text;
    autoBox.appendChild(p);
  }

  function autoClear() {
    auto.seq++;
    auto.result = null;
    if (auto.layer) { auto.layer.remove(); auto.layer = null; }
    if (auto.lines) { auto.lines.remove(); auto.lines = null; }
    clearPans();
    autoFields.hidden = true;
    autoProblems.hidden = true;
    autoPreview.textContent = '';
  }

  // Téléchargement (25 s au plus), une seconde tentative après une erreur passagère du service.
  function download(url, kind) {
    var once = function () {
      var ctrl = window.AbortController ? new AbortController() : null;
      var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, 25000) : null;
      return fetch(url, ctrl ? { signal: ctrl.signal } : {}).then(function (r) {
        if (timer) { clearTimeout(timer); }
        if (!r.ok) { throw new Error('IGN ' + r.status); }
        return kind === 'json' ? r.json() : r.arrayBuffer();
      });
    };
    return once().catch(function () { return new Promise(function (resolve) { setTimeout(resolve, 1200); }).then(once); });
  }

  function selectBuilding(lat, lon) {
    if (!Auto) { autoSay('Mesure automatique indisponible : rechargez la page.', true); return; }
    autoClear();
    var seq = auto.seq;
    autoSay('Recherche du bâtiment…');
    download(Auto.buildingsUrl(dialog.getAttribute('data-buildings'), lat, lon, 30), 'json').then(function (json) {
      if (seq !== auto.seq) { return null; }
      var list = Auto.buildings(json, lat, lon);
      var building = Auto.pick(list, lat, lon);
      if (!building) { autoSay('Aucun bâtiment ici : touchez le toit de la maison sur la photo.', true); return null; }
      var fr = Auto.frame(building, list);
      auto.latlngs = fr.latlngs;
      auto.layer = window.L.polygon(fr.latlngs, { color: '#F59E0B', weight: 3, fillOpacity: 0.18 }).addTo(map);
      map.fitBounds(auto.layer.getBounds(), { maxZoom: 20, padding: [30, 30] });
      autoSay('Maison trouvée. Lecture du relevé laser de l\'IGN…');
      var base = dialog.getAttribute('data-elevation');
      var grid = function (layer) {
        return download(Auto.gridUrl(base, layer, fr), 'buffer').then(function (buf) { return Auto.grid(buf, fr.w, fr.h); }, function () { return null; });
      };
      return Promise.all([grid('surface'), grid('ground')]).then(function (grids) {
        if (seq !== auto.seq) { return; }
        showResult(Auto.analyse(fr, grids[0], grids[1]));
      });
    }).catch(function () {
      if (seq === auto.seq) { autoSay('Service de l\'IGN injoignable (réseau ?) : touchez de nouveau la maison dans un instant, ou mesurez avec « Surface ».', true); }
    });
  }

  function showResult(res) {
    auto.result = res;
    // Faîtages (rouge), arêtiers (jaune), noues (bleu) et murs au-dessus d'un toit plus bas (violet) trouvés,
    // sur la photo, avec un liseré blanc.
    var colors = { ridge: '#E53935', hip: '#FDD835', valley: '#1E88E5', step: '#AB47BC' };
    var drawn = (res.lines || []).concat((res.steps || []).map(function (st) { return { kind: 'step', latlngs: st.latlngs }; }));
    if (drawn.length) {
      auto.lines = window.L.layerGroup(drawn.reduce(function (all, l) {
        return all.concat([
          window.L.polyline(l.latlngs, { color: '#FFFFFF', weight: 7, opacity: 0.9, interactive: false }),
          window.L.polyline(l.latlngs, { color: colors[l.kind], weight: 4, interactive: false })
        ]);
      }, [])).addTo(map);
    }
    autoBox.textContent = '';
    var list = document.createElement('ul');
    list.className = 'auto-summary';
    var line = function (strong, text) {
      var li = document.createElement('li');
      if (strong) { var b = document.createElement('strong'); b.textContent = strong; li.appendChild(b); }
      li.appendChild(document.createTextNode(text));
      list.appendChild(li);
    };
    var kinds = Auto.KINDS;
    if (res.lidar) {
      line(kinds[res.kind] || 'Toit', res.kind === 'flat' ? '' : ' · pente ' + Core.format(res.slope, 0) + '°'
        + (res.pans.length > 1 && res.kind === 'complex' ? ' (pans de ' + res.pans.map(function (p) { return Core.format(p.slope, 0) + '°'; }).join(', ') + ')' : ''));
    } else {
      line('Relevé laser indisponible ici', ' : choisissez la forme du toit et indiquez la pente.');
    }
    line('', 'Au sol : ' + Core.format(res.footprint, 1) + ' m² (' + Core.format(res.rect.L, 1) + ' × ' + Core.format(res.rect.W, 1) + ' m)'
      + (res.lidar && res.kind !== 'flat' ? ' · débord ' + Core.format(res.overhang) + ' m' : ''));
    if (res.wallHeight > 0) {
      line('', 'Murs : ' + Core.format(res.wallHeight, 1) + ' m à l\'égout' + (res.ridgeHeight > 0 && res.kind !== 'flat' ? ' · faîtage à ' + Core.format(res.ridgeHeight, 1) + ' m du sol' : ''));
    }
    if (res.sharedLength > 0) { line('', 'Mur mitoyen non compté : ' + Core.format(res.sharedLength) + ' m'); }
    autoBox.appendChild(list);
    res.warnings.forEach(function (w) {
      var p = document.createElement('p');
      p.className = 'alert alert-warning small';
      p.textContent = w;
      autoBox.appendChild(p);
    });
    field('kind').value = res.kind || 'gable2';
    field('slope').value = res.slope !== null && res.kind !== 'flat' ? Core.input(res.slope) : '';
    field('overhang').value = res.overhang !== null && res.kind !== 'flat' ? Core.input(res.overhang) : '';
    field('wall').value = res.wallHeight > 0 ? Core.input(Core.round(res.wallHeight, 1)) : '';
    // Métré encore vide : les lignes de la mesure prennent la place des lignes vides.
    field('replace').checked = !Array.prototype.some.call(document.querySelectorAll('[data-rows="surfaces"] [data-row] [name$="[a]"], [data-rows="lengths"] [data-row] [name$="[length]"]'), function (input) {
      return input.value.trim() !== '';
    });
    autoFields.hidden = false;
    autoPreview.textContent = '';
    buildPans();
    preview();
  }

  // ---------- Pans et lucarnes à mesurer : tous au départ ; cochés dans la liste ou touchés sur la photo ----------
  function clearPans() {
    if (auto.shapes) { auto.shapes.remove(); auto.shapes = null; }
    auto.pans = [];
    auto.on = {};
    auto.dormerOn = [];
    auto.hosts = [];
    auto.items = {};
    panListBox.textContent = '';
    dormerListBox.textContent = '';
    panBox.hidden = true;
    dormerBox.hidden = true;
  }

  // Une ligne de la liste : case, pastille (numéro, couleur du dessin), nom, surface.
  function panItem(box, badge, color, text, onChange) {
    var label = document.createElement('label');
    label.className = 'check small';
    var input = document.createElement('input');
    input.type = 'checkbox';
    input.checked = true;
    input.addEventListener('change', function () { onChange(input.checked); });
    var dot = document.createElement('span');
    dot.className = 'auto-pan-badge';
    dot.style.background = color;
    dot.textContent = badge;
    var name = document.createElement('span');
    name.textContent = text;
    var area = document.createElement('span');
    area.className = 'auto-pan-area';
    var words = document.createElement('span');
    words.appendChild(name);
    words.appendChild(document.createTextNode(' '));
    words.appendChild(area);
    label.appendChild(input);
    label.appendChild(dot);
    label.appendChild(words);
    box.appendChild(label);
    return { input: input, area: area };
  }

  // Dessin d'un pan ou d'une lucarne sur la photo : forme en couleur (barrée de blanc si laissée) et son numéro.
  // Formes en bandes (relevé point par point : pans d'un toit découpé, lucarnes) : sans contour, seulement colorées.
  function panShape(shape, center, color, badge, onTap) {
    var L = window.L, dormer = badge.charAt(0) === 'L', strips = shape.length > 1;
    var poly = L.polygon(shape.map(function (ring) { return [ring]; }), { stroke: !strips, color: color, weight: 2, fillColor: color, fillOpacity: 0.3, bubblingMouseEvents: false });
    poly.on('click', onTap);
    // Numéro du pan au-dessus de ceux des lucarnes.
    var mark = center ? L.marker(center, {
      icon: L.divIcon({ className: 'auto-map-label' + (dormer ? ' is-dormer' : ''), html: badge, iconSize: dormer ? [28, 20] : [28, 28] }),
      interactive: false, keyboard: false, zIndexOffset: dormer ? 0 : 1000
    }) : null;
    auto.shapes.addLayer(poly);
    if (mark) { auto.shapes.addLayer(mark); }
    return { poly: poly, mark: mark, color: color, badge: badge, strips: strips };
  }

  function paintShape(item, on) {
    if (!item) { return; }
    item.poly.setStyle(item.strips
      ? { fillColor: on ? item.color : '#0B2530', fillOpacity: on ? 0.38 : 0.15 }
      : (on
        ? { color: item.color, weight: 2, dashArray: null, fillColor: item.color, fillOpacity: 0.3 }
        : { color: '#FFFFFF', weight: 2, dashArray: '5 5', fillColor: '#0B2530', fillOpacity: 0.12 }));
    var el = item.mark && item.mark.getElement();
    if (el) {
      el.textContent = item.badge;
      el.style.borderColor = item.color;
      el.classList.toggle('is-off', !on);
    }
  }

  // Pans de la forme choisie (2 pans, 4 pans, un pan par ligne…) et lucarnes trouvées, tous pris.
  function buildPans() {
    clearPans();
    var res = auto.result, kind = field('kind').value;
    if (!res || !window.L) { return; }
    auto.shapes = window.L.layerGroup().addTo(map);
    auto.pans = Auto.panList(res, kind);
    auto.hosts = Auto.dormerHosts(res, kind);
    auto.pans.forEach(function (p, i) {
      var color = PAN_COLORS[i % PAN_COLORS.length], badge = String(i + 1);
      auto.on[p.key] = true;
      var croupe = (kind === 'hip3' || kind === 'hip4') && (p.key === 'c' || p.key === 'd') ? ' (croupe)' : '';
      var item = panItem(panListBox, badge, color, kind === 'flat' ? 'Toit plat' : 'Pan ' + p.name + croupe + (p.slope ? ' · ' + Core.format(p.slope, 0) + '°' : ''), function (on) { setPan(p.key, on); });
      if (p.shape && p.shape.length) { item.shape = panShape(p.shape, p.center, color, badge, function () { setPan(p.key, !auto.on[p.key]); }); }
      auto.items[p.key] = item;
    });
    (res.dormers || []).forEach(function (d, i) {
      var badge = 'L' + (i + 1), host = auto.pans.filter(function (p) { return p.key === auto.hosts[i]; })[0];
      auto.dormerOn[i] = true;
      var item = panItem(dormerListBox, badge, DORMER_COLOR, (DORMER_NAMES[d.type] || 'Lucarne') + ' · ' + Core.format(d.width, 1) + ' × ' + Core.format(d.depth, 1)
        + '\u00a0m, façade ' + Core.format(d.frontHeight, 1) + '\u00a0m' + (host ? ' · pan ' + host.name : ''), function (on) { setDormer(i, on); });
      if (d.shape && d.shape.length) { item.shape = panShape(d.shape, d.center, DORMER_COLOR, badge, function () { setDormer(i, !auto.dormerOn[i]); }); }
      auto.items['L' + i] = item;
    });
    // Faîtages, arêtiers et noues restent visibles par-dessus.
    if (auto.lines) { auto.lines.eachLayer(function (l) { l.bringToFront(); }); }
    dormerBox.hidden = !(res.dormers || []).length;
    panBox.hidden = !auto.pans.length && dormerBox.hidden;
    syncPans();
  }

  // Pan pris ou laissé : ses lucarnes le suivent.
  function setPan(key, on) {
    auto.on[key] = on;
    auto.hosts.forEach(function (host, i) { if (host === key) { auto.dormerOn[i] = on; } });
    syncPans();
    preview();
  }
  function setDormer(i, on) {
    auto.dormerOn[i] = on;
    syncPans();
    preview();
  }
  function syncPans() {
    auto.pans.forEach(function (p) {
      var item = auto.items[p.key];
      item.input.checked = !!auto.on[p.key];
      paintShape(item.shape, !!auto.on[p.key]);
    });
    auto.dormerOn.forEach(function (on, i) {
      var item = auto.items['L' + i];
      item.input.checked = on;
      paintShape(item.shape, on);
    });
    field('all').checked = auto.pans.every(function (p) { return auto.on[p.key]; });
  }
  field('all').addEventListener('change', function () {
    var on = field('all').checked;
    auto.pans.forEach(function (p) { auto.on[p.key] = on; });
    auto.dormerOn = auto.dormerOn.map(function () { return on; });
    syncPans();
    preview();
  });

  // Surface de chaque pan seul (sans ses lucarnes), à côté de son nom.
  function panAreas() {
    var base = choice();
    auto.pans.forEach(function (p) {
      var rows = Auto.rows(auto.result, Object.assign({}, base, { pans: [p.key], dormers: [], walls: false, roof: true }), Core);
      var area = rows.problems.length ? 0 : Core.calculate({ surfaces: rows.surfaces, lengths: [], counts: {} }, config).by_surface.roof;
      auto.items[p.key].area.textContent = area > 0 ? '· ' + Core.format(area, 1) + ' m²' : '';
    });
  }

  function choice() {
    var keys = auto.pans.filter(function (p) { return auto.on[p.key]; }).map(function (p) { return p.key; });
    var dormers = [];
    auto.dormerOn.forEach(function (on, i) { if (on) { dormers.push(i); } });
    return {
      kind: field('kind').value, slope: field('slope').value.trim(), overhang: field('overhang').value.trim(), wallHeight: field('wall').value.trim(),
      roof: field('roof').checked, walls: field('walls').checked,
      pans: keys.length === auto.pans.length ? null : keys, dormers: dormers.length === auto.dormerOn.length ? null : dormers
    };
  }

  // Ce qui sera ajouté (calcul du métré sur les lignes préparées).
  function preview() {
    if (!auto.result) { return null; }
    var rows = Auto.rows(auto.result, choice(), Core);
    // Pans et lucarnes : seulement avec la toiture (leur dessin aussi).
    var roofOn = field('roof').checked;
    panBox.hidden = !roofOn || (!auto.pans.length && !auto.dormerOn.length);
    if (auto.shapes) {
      if (roofOn && !map.hasLayer(auto.shapes)) { auto.shapes.addTo(map); syncPans(); }
      if (!roofOn && map.hasLayer(auto.shapes)) { auto.shapes.remove(); }
    }
    if (roofOn && auto.pans.length) { panAreas(); }
    autoProblems.hidden = !rows.problems.length;
    autoProblems.textContent = rows.problems.join(' ');
    if (rows.problems.length || (!rows.surfaces.length && !rows.lengths.length)) { autoPreview.textContent = ''; return rows; }
    // Le toit sous les lucarnes est retiré de leur pan (n° de sa ligne parmi celles ajoutées).
    var openings = rows.openings.map(function (o) { return Object.assign({}, o, { surface: String(o.surfaceRow + 1) }); });
    var calc = Core.calculate({ surfaces: rows.surfaces, openings: openings, lengths: rows.lengths, counts: rows.counts }, config);
    var bits = [];
    if (calc.by_surface.roof > 0) { bits.push('Toiture ≈ ' + Core.format(calc.by_surface.roof) + ' m²'); }
    ['ridge', 'eaves', 'verge', 'hip', 'valley'].forEach(function (t) {
      if (calc.by_length[t] > 0) { bits.push(((config.lengthTypes || {})[t] || t).toLowerCase() + ' ' + Core.format(calc.by_length[t]) + ' ml'); }
    });
    if (calc.by_surface.wall > 0) { bits.push('façades ' + Core.format(calc.by_surface.wall) + ' m²'); }
    if (calc.by_surface.gable > 0) { bits.push('pignons ' + Core.format(calc.by_surface.gable) + ' m²'); }
    autoPreview.textContent = bits.join(' · ');
    return rows;
  }

  autoFields.addEventListener('input', function (event) { if (event.target.type !== 'checkbox') { preview(); } });
  autoFields.addEventListener('change', function (event) {
    var t = event.target;
    if (t.matches('input[type="text"]') && Core.isExpression(t.value) && Core.number(t.value) > 0) { t.value = Core.input(Core.number(t.value)); }
    // Autre forme : d'autres pans, tous pris.
    if (t === field('kind')) { buildPans(); }
    if (!t.closest('[data-auto-pans]')) { preview(); }
  });

  q('[data-auto-apply]').addEventListener('click', function () {
    var rows = preview();
    if (!rows || rows.problems.length) { return; }
    if (!rows.surfaces.length && !rows.lengths.length) {
      autoProblems.hidden = false;
      autoProblems.textContent = field('roof').checked ? 'Prenez au moins un pan ou une lucarne (ou cochez les façades).' : 'Cochez la toiture, les façades, ou les deux.';
      return;
    }
    var replace = field('replace').checked;
    // La maison mesurée, pour la voir en 3D : forme, dimensions, pente, débord, hauteur des murs.
    var ch = choice(), res = auto.result, kind = ch.kind || res.kind;
    var model = ['gable2', 'hip3', 'hip4', 'shed', 'flat'].indexOf(kind) !== -1 ? kind : 'gable2';
    var dims = (res.dims && (res.dims[model] || res.dims.gable2)) || { L: 0, W: 0 };
    // (Tour ronde : pas de maison 3D.)
    var house = ch.roof && kind !== 'tower' && dims.L > 0 && dims.W > 0 ? {
      kind: model, length: Core.round(dims.L), width: Core.round(dims.W), slope: ch.slope, slopeUnit: 'deg', overhang: ch.overhang,
      wallHeight: Core.number(ch.wallHeight) > 0 ? ch.wallHeight : Core.round(res.wallHeight || 0), source: 'auto', approx: model !== kind
    } : null;
    // Lucarnes prises : dans la 3D aussi, par sorte et par pan (avant : le pan a ; cotes moyennes), 4 groupes au plus
    // (une capucine rejoint alors les lucarnes à 2 pans de son pan). Celles d'une croupe : au métré seulement.
    var taken = ch.roof ? (res.dormers || []).filter(function (d, i) { return auto.dormerOn[i]; }) : [];
    var onEnds = taken.filter(function (d) { return d.side === 'end'; }).length;
    if (house && taken.length > onEnds) {
      var groups3d = function (sort) {
        var out = [];
        taken.forEach(function (d) {
          if (d.side === 'end') { return; }
          var type = sort(d.type), side = d.side === 'back' ? 'back' : 'front';
          var g = out.filter(function (o) { return o.type === type && o.side === side; })[0];
          if (!g) { g = { type: type, side: side, n: 0, width: 0, depth: 0, frontHeight: 0, slope: 0 }; out.push(g); }
          g.n++;
          ['width', 'depth', 'frontHeight', 'slope'].forEach(function (k) { g[k] += d[k]; });
        });
        return out.map(function (g) {
          return {
            type: g.type, side: g.side, count: Math.min(6, g.n), width: Core.round(g.width / g.n, 1), depth: Core.round(g.depth / g.n, 1),
            frontHeight: Core.round(g.frontHeight / g.n, 1), slope: Math.round(g.slope / g.n), slopeUnit: 'deg'
          };
        });
      };
      var groups = groups3d(function (t) { return t; });
      if (groups.length > 4) { groups = groups3d(function (t) { return t === 'hip' ? 'gable' : t; }); }
      house.dormers = groups.slice(0, 4);
    }
    dialog.dispatchEvent(new CustomEvent('measure:add-rows', { bubbles: true, detail: {
      house: house,
      surfaces: rows.surfaces, lengths: rows.lengths, openings: rows.openings, counts: replace ? rows.counts : null, replace: replace, keepOpen: true,
      message: 'Mesure automatique ajoutée' + (taken.length ? ', avec ' + taken.length + (taken.length > 1 ? ' lucarnes (sortes et cotes à vérifier)' : ' lucarne (sorte et cotes à vérifier)') : '')
        + (house && onEnds ? (onEnds > 1 ? ' ; les ' + onEnds + ' lucarnes des croupes sont au métré mais pas dessinées en 3D' : ' ; la lucarne de la croupe est au métré mais pas dessinée en 3D') : '')
        + ' : vérifiez sur place, puis ajoutez portes et fenêtres d\'un geste dans « Ouvertures ».'
    } }));
    // Le bâtiment reste affiché en gris (et figure sur l'image gardée avec le métré).
    var text = (autoPreview.textContent.split(' · ')[0] || 'Bâtiment') + ' (auto)';
    auto.layer.setStyle({ color: '#5F6F7D', weight: 2, dashArray: '6 6', fillOpacity: 0.15 });
    done.push({ kind: 'surface', points: auto.latlngs.slice(), text: text, layer: auto.layer });
    auto.layer = null;
    addedBox.textContent = 'Ajouté au métré : ' + done.map(function (d) { return d.text; }).join(' · ') + '. Touchez un autre bâtiment (garage…), ou « Terminer ».';
    autoClear();
    autoSay('Ajouté. Touchez un autre bâtiment pour le mesurer aussi.');
  });

  // Tracé ajouté au métré : il reste affiché en gris pour la suite.
  function keep(kind, text) {
    var L = window.L;
    var layer = kind === 'length'
      ? L.polyline(points, { color: '#5F6F7D', weight: 3, dashArray: '6 6' }).addTo(map)
      : L.polygon(points, { color: '#5F6F7D', weight: 2, dashArray: '6 6', fillOpacity: 0.15 }).addTo(map);
    done.push({ kind: kind, points: points.slice(), text: text, layer: layer });
    addedBox.textContent = 'Ajouté au métré : ' + done.map(function (d) { return d.text; }).join(' · ') + '. Tracez la suite, ou « Terminer ».';
    clear();
    q('[data-aerial-label]').value = '';
  }

  q('[data-aerial-apply]').addEventListener('click', function () {
    var p = measure();
    if (points.length < 3 || !p || p.area <= 0) { resultBox.textContent = 'Touchez au moins 3 coins du toit avant de créer la surface.'; return; }
    // Rectangle équivalent : le plus long côté (le long de la gouttière) × la profondeur moyenne.
    var longest = Math.max.apply(null, p.edges);
    var label = q('[data-aerial-label]').value.trim() || 'Toiture (vue aérienne)';
    var surface = {
      type: 'roof', shape: 'rect', label: label,
      a: Core.input(longest), h: Core.input(p.area / longest), slope: q('[data-aerial-slope]').value.trim(), slope_unit: q('[data-aerial-unit]').value, count: '1'
    };
    var lengths = q('[data-aerial-eaves]').checked
      ? [{ type: 'eaves', label: 'Contour — ' + label, length: Core.input(p.perimeter), count: '1' }] : [];
    dialog.dispatchEvent(new CustomEvent('measure:add-rows', { bubbles: true, detail: { surfaces: [surface], lengths: lengths, keepOpen: true } }));
    var a = angle();
    keep('surface', label + ' ' + Core.format(a ? Core.round(p.area / Math.cos(a)) : p.area) + ' m²');
  });

  q('[data-aerial-apply-length]').addEventListener('click', function () {
    var m = measure();
    if (!m || m.flat <= 0) { resultBox.textContent = 'Touchez au moins 2 points avant d\'ajouter la longueur.'; return; }
    var type = q('[data-aerial-type]');
    var typeLabel = type.selectedOptions[0].textContent.trim();
    var count = String(Math.max(1, Math.floor(Core.number(q('[data-aerial-count]').value) || 1)));
    var label = q('[data-aerial-label]').value.trim() || typeLabel + ' (vue aérienne)';
    dialog.dispatchEvent(new CustomEvent('measure:add-rows', { bubbles: true, detail: {
      surfaces: [], lengths: [{ type: type.value, label: label, length: Core.input(m.real), count: count }], keepOpen: true
    } }));
    keep('length', typeLabel.toLowerCase() + ' ' + Core.format(m.real) + ' m' + (count !== '1' ? ' × ' + count : ''));
  });

  // ---------- Image des tracés : photos IGN, contours, mesures, échelle, source ----------
  function snapshot(shapes) {
    var L = window.L;
    if (!shapes.length || !map) { return Promise.resolve(null); }
    var all = [];
    shapes.forEach(function (s) { s.points.forEach(function (pt) { all.push(L.latLng(pt[0], pt[1])); }); });
    // Zoom des photos, puis agrandissement (jusqu'à × 4) pour qu'un petit toit reste lisible.
    var z = Math.min(19, Math.floor(map.getZoom()));
    var box, scale;
    var measureBox = function () {
      var px = all.map(function (ll) { return map.project(ll, z); });
      var xs = px.map(function (p) { return p.x; }), ys = px.map(function (p) { return p.y; });
      box = { minX: Math.min.apply(null, xs), maxX: Math.max.apply(null, xs), minY: Math.min.apply(null, ys), maxY: Math.max.apply(null, ys) };
      box.span = Math.max(box.maxX - box.minX, box.maxY - box.minY, 1);
      scale = Math.min(4, Math.max(1, 640 / box.span));
    };
    measureBox();
    while (box.span * scale > 1300 && z > 15) { z--; measureBox(); }
    var pad = Math.max(80, 0.25 * box.span * scale);
    var width = Math.max(560, Math.ceil((box.maxX - box.minX) * scale + 2 * pad));
    var height = Math.max(400, Math.ceil((box.maxY - box.minY) * scale + 2 * pad));
    var origin = { x: (box.minX + box.maxX) / 2 * scale - width / 2, y: (box.minY + box.maxY) / 2 * scale - height / 2 };
    var size = 256 * scale;

    var canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    var ctx = canvas.getContext('2d');
    ctx.fillStyle = '#D9DEE2';
    ctx.fillRect(0, 0, width, height);
    ctx.imageSmoothingQuality = 'high';

    var template = dialog.getAttribute('data-tiles');
    var loads = [];
    var load = function (tx, ty) {
      return new Promise(function (resolve) {
        var img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = function () { ctx.drawImage(img, tx * size - origin.x, ty * size - origin.y, size, size); resolve(true); };
        img.onerror = function () { resolve(false); };
        img.src = template.replace('{z}', z).replace('{x}', tx).replace('{y}', ty);
      });
    };
    for (var tx = Math.floor(origin.x / size); tx <= Math.floor((origin.x + width) / size); tx++) {
      for (var ty = Math.floor(origin.y / size); ty <= Math.floor((origin.y + height) / size); ty++) { loads.push(load(tx, ty)); }
    }

    return Promise.all(loads).then(function (ok) {
      if (ok.indexOf(true) === -1) { return null; }
      var toCanvas = function (pt) { var p = map.project(L.latLng(pt[0], pt[1]), z); return [p.x * scale - origin.x, p.y * scale - origin.y]; };
      var font = Math.max(15, Math.round(width / 50));
      var tag = function (text, x, y, strong) {
        ctx.font = (strong ? '800 ' : '700 ') + font + 'px system-ui, -apple-system, sans-serif';
        var w = ctx.measureText(text).width + font * 0.6;
        ctx.fillStyle = strong ? 'rgba(11, 37, 48, 0.88)' : 'rgba(255, 255, 255, 0.92)';
        ctx.fillRect(x - w / 2, y - font * 0.75, w, font * 1.5);
        ctx.fillStyle = strong ? '#FFFFFF' : '#0B2530';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(text, x, y);
      };
      shapes.forEach(function (s) {
        var pts = s.points.map(toCanvas);
        var cx = 0, cy = 0;
        pts.forEach(function (p) { cx += p[0]; cy += p[1]; });
        cx /= pts.length;
        cy /= pts.length;
        ctx.beginPath();
        pts.forEach(function (p, i) { if (i) { ctx.lineTo(p[0], p[1]); } else { ctx.moveTo(p[0], p[1]); } });
        if (s.kind !== 'length') { ctx.closePath(); ctx.fillStyle = 'rgba(60, 189, 232, 0.22)'; ctx.fill(); }
        ctx.strokeStyle = s.kind === 'length' ? '#FDD835' : '#3CBDE8';
        ctx.lineWidth = Math.max(3, width / 250);
        ctx.stroke();
        // Longueur de chaque côté (vue du dessus), écartée du tracé vers l'extérieur.
        // Ligne d'un seul segment : sa mesure (vraie longueur) suffit, posée sur la ligne.
        var n = s.kind === 'length' ? (pts.length > 2 ? pts.length - 1 : 0) : pts.length;
        for (var i = 0; i < n; i++) {
          var pa = pts[i], pb = pts[(i + 1) % pts.length];
          var dx = pb[0] - pa[0], dy = pb[1] - pa[1], len = Math.sqrt(dx * dx + dy * dy);
          if (len < font * 2) { continue; }
          var mx = (pa[0] + pb[0]) / 2, my = (pa[1] + pb[1]) / 2;
          var nx = -dy / len, ny = dx / len;
          if (s.kind !== 'length' && (mx + nx - cx) * nx + (my + ny - cy) * ny < 0) { nx = -nx; ny = -ny; }
          var metres = Core.polygon([s.points[i], s.points[(i + 1) % s.points.length]]).perimeter;
          tag(Core.format(metres, 1) + ' m', mx + nx * font * 1.4, my + ny * font * 1.4);
        }
        if (s.kind === 'length') {
          var mid = pts[Math.floor((pts.length - 1) / 2)], next = pts[Math.floor((pts.length - 1) / 2) + 1];
          tag(s.text, (mid[0] + next[0]) / 2, (mid[1] + next[1]) / 2, true);
        } else {
          tag(s.text, cx, cy, true);
        }
      });
      // Échelle (10 m, ou 5 m de près), nord en haut, source.
      var metresPerPixel = 156543.03392 * Math.cos(all[0].lat * Math.PI / 180) / Math.pow(2, z) / scale;
      var metres = 10 / metresPerPixel > width / 4 ? 5 : 10;
      var bar = metres / metresPerPixel;
      ctx.fillStyle = 'rgba(255, 255, 255, 0.92)';
      ctx.fillRect(12, height - font * 2.6, bar + 24, font * 2.2);
      ctx.fillStyle = '#0B2530';
      ctx.fillRect(24, height - font * 1.1, bar, Math.max(3, font / 5));
      ctx.textAlign = 'left';
      ctx.textBaseline = 'alphabetic';
      ctx.font = '600 ' + font + 'px system-ui, -apple-system, sans-serif';
      ctx.fillText(metres + ' m', 24, height - font * 1.4);
      tag('N ↑', width - font * 2, font * 1.4);
      var source = 'Source : IGN – Géoplateforme · vue du dessus';
      ctx.font = '600 ' + Math.round(font * 0.8) + 'px system-ui, -apple-system, sans-serif';
      var sw = ctx.measureText(source).width + 16;
      ctx.fillStyle = 'rgba(255, 255, 255, 0.92)';
      ctx.fillRect(width - sw - 8, height - font * 1.6, sw, font * 1.3);
      ctx.fillStyle = '#0B2530';
      ctx.textAlign = 'right';
      ctx.fillText(source, width - 16, height - font * 0.6);
      try { return canvas.toDataURL('image/jpeg', 0.85); } catch (e) { return null; }
    });
  }

  // Fermeture : les tracés ajoutés deviennent une image gardée avec le métré (si la case est cochée).
  function finish() {
    var captured = done;
    done = [];
    captured.forEach(function (d) { d.layer.remove(); });
    addedBox.textContent = '';
    if (!captured.length || !q('[data-aerial-keep]').checked) { return; }
    document.dispatchEvent(new CustomEvent('measure:say', { detail: 'Image de la vue aérienne en préparation…' }));
    snapshot(captured).then(function (data) {
      document.dispatchEvent(data
        ? new CustomEvent('measure:add-aerial-image', { detail: { data: data, caption: captured.map(function (d) { return d.text; }).join(' · ') } })
        : new CustomEvent('measure:say', { detail: 'Image de la vue aérienne non gardée : photos indisponibles (réseau ?).' }));
    });
  }

  document.addEventListener('click', function (event) {
    var opener = event.target.closest('[data-open-sheet="aerial-dialog"]');
    if (opener) {
      // « Mesure automatique » ouvre la vue aérienne dans ce mode ; « Vue aérienne », en traçant.
      var start = opener.getAttribute('data-aerial-start');
      if (start && start !== mode) { setMode(start); } else if (!start && mode === 'auto') { setMode('surface'); }
      // La carte se dimensionne une fois la fenêtre ouverte, puis se place sur l'adresse du chantier.
      setTimeout(function () {
        setup();
        if (!map) { say('Carte indisponible : rechargez la page avec du réseau.'); return; }
        map.invalidateSize();
        var address = currentAddress();
        if (address && address !== searched) {
          q('#aerial-address').value = address;
          search(address);
        } else if (mode === 'auto' && found && !auto.result) {
          selectBuilding(found[0], found[1]);
        }
      }, 60);
    }
  });

  q('[data-aerial-search]').addEventListener('submit', function (event) {
    event.preventDefault();
    setup();
    search(q('#aerial-address').value.trim());
  });
  q('[data-aerial-locate]').addEventListener('click', function () {
    setup();
    if (!navigator.geolocation) { say('Position indisponible sur ce téléphone.'); return; }
    say('Recherche de votre position…');
    navigator.geolocation.getCurrentPosition(function (pos) {
      map.setView([pos.coords.latitude, pos.coords.longitude], 19);
      say('Carte centrée sur votre position.');
    }, function () { say('Position refusée ou indisponible : cherchez l\'adresse.'); }, { enableHighAccuracy: true, timeout: 10000 });
  });
  q('[data-aerial-undo]').addEventListener('click', function () {
    points.pop();
    var m = markers.pop();
    if (m) { m.remove(); }
    redraw();
  });
  q('[data-aerial-clear]').addEventListener('click', clear);
  q('[data-aerial-cadastre]').addEventListener('change', function (event) {
    setup();
    if (event.target.checked) { cadastre.addTo(map); } else { cadastre.remove(); }
  });
  dialog.querySelectorAll('[data-aerial-mode]').forEach(function (radio) {
    radio.addEventListener('change', function () { if (radio.checked) { setMode(radio.value); } });
  });
  ['[data-aerial-slope]', '[data-aerial-type]'].forEach(function (sel) { q(sel).addEventListener('input', measure); q(sel).addEventListener('change', measure); });
  q('[data-aerial-unit]').addEventListener('change', measure);
  q('[data-aerial-done]').addEventListener('click', function () { dialog.close(); });
  // Fermeture (Terminer, croix, retour) : l'image des tracés ajoutés est gardée si demandé.
  dialog.addEventListener('close', function () { clear(); autoClear(); finish(); });
})();

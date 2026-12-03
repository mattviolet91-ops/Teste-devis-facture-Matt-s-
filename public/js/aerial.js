// Vue aérienne du métré : photos aériennes de l'IGN. Mode « Surface » : contour du toit touché coin
// par coin (surface au sol, pente → vraie surface). Mode « Longueur » : gouttière, faîtage, rive…
// (rives, arêtiers et noues corrigés avec la pente). Plusieurs tracés à la suite ; l'image des tracés
// peut être gardée avec le métré (photo du chantier, imprimée en annexe du devis).
(function () {
  'use strict';

  var dialog = document.querySelector('[data-aerial]');
  var Core = window.MeasureCore;
  if (!dialog || !Core) { return; }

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
    map.on('click', function (e) { addPoint(e.latlng); });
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
      })
      .catch(function () { say('Recherche impossible (réseau ?). Déplacez la carte à la main.'); });
  }

  function setMode(value) {
    mode = value;
    dialog.querySelectorAll('[data-aerial-only]').forEach(function (el) { el.hidden = el.getAttribute('data-aerial-only') !== mode; });
    clear();
  }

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
    if (event.target.closest('[data-open-sheet="aerial-dialog"]')) {
      // La carte se dimensionne une fois la fenêtre ouverte, puis se place sur l'adresse du chantier.
      setTimeout(function () {
        setup();
        if (!map) { say('Carte indisponible : rechargez la page avec du réseau.'); return; }
        map.invalidateSize();
        var address = currentAddress();
        if (address && address !== searched) {
          q('#aerial-address').value = address;
          search(address);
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
  dialog.addEventListener('close', function () { clear(); finish(); });
})();

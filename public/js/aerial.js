// Vue aérienne du métré : photos aériennes de l'IGN, contour du toit touché coin par coin,
// surface au sol et longueurs (MeasureCore.polygon), puis une surface ajoutée au métré.
(function () {
  'use strict';

  var dialog = document.querySelector('[data-aerial]');
  var Core = window.MeasureCore;
  if (!dialog || !Core) { return; }

  var map = null, tiles = null, cadastre = null, outline = null, markers = [], points = [];
  var status = dialog.querySelector('[data-aerial-status]');
  var resultBox = dialog.querySelector('[data-aerial-result]');

  function say(text) { status.textContent = text; }

  function measure() {
    var p = Core.polygon(points);
    if (points.length < 3) {
      resultBox.textContent = points.length ? points.length + ' coin(s) : touchez au moins 3 coins du toit.' : 'Touchez au moins 3 coins du toit.';
      return p;
    }
    var slope = Core.number(dialog.querySelector('[data-aerial-slope]').value);
    var unit = dialog.querySelector('[data-aerial-unit]').value;
    var angle = slope > 0 ? (unit === 'pct' ? Math.atan(slope / 100) : slope / 180 * Math.PI) : 0;
    var real = angle > 0 && angle < 85 / 180 * Math.PI ? Core.round(p.area / Math.cos(angle)) : null;
    resultBox.textContent = 'Surface au sol : ' + Core.format(p.area) + ' m²' + (real ? ' · avec la pente : ' + Core.format(real) + ' m²' : '')
      + ' · contour ' + Core.format(p.perimeter) + ' m · côtés : ' + p.edges.map(function (e) { return Core.format(e); }).join(' / ') + ' m';
    return p;
  }

  function redraw() {
    if (outline) { outline.setLatLngs(points); } else { outline = window.L.polygon(points, { color: '#3CBDE8', weight: 3, fillOpacity: 0.25 }).addTo(map); }
    measure();
  }

  function addPoint(latlng) {
    points.push([latlng.lat, latlng.lng]);
    markers.push(window.L.circleMarker(latlng, { radius: 6, color: '#0B2530', weight: 2, fillColor: '#FFFFFF', fillOpacity: 1 }).addTo(map));
    redraw();
  }

  function setup() {
    if (map || !window.L) { return; }
    var L = window.L;
    map = L.map(dialog.querySelector('[data-aerial-map]'), { zoomControl: true, attributionControl: true }).setView([46.6, 2.4], 6);
    tiles = L.tileLayer(dialog.getAttribute('data-tiles'), { maxNativeZoom: 19, maxZoom: 21, attribution: '© IGN – Géoplateforme' }).addTo(map);
    cadastre = L.tileLayer(dialog.getAttribute('data-cadastre'), { maxNativeZoom: 19, maxZoom: 21, opacity: 0.8 });
    tiles.on('tileerror', function () { say('Photos aériennes indisponibles (réseau ?). Réessayez avec du réseau.'); });
    map.on('click', function (e) { addPoint(e.latlng); });
  }

  // Adresse du chantier choisie dans le formulaire, sinon celle du client, sinon celle enregistrée.
  var searched = null;
  function currentAddress() {
    var pick = function (selector) {
      var select = document.querySelector(selector);
      var option = select && select.selectedOptions ? select.selectedOptions[0] : null;
      return option ? (option.getAttribute('data-address') || '') : '';
    };
    return pick('[data-measure-worksite]') || pick('[data-measure-client]') || dialog.getAttribute('data-address') || '';
  }

  function search(q) {
    if (!q) { return; }
    searched = q;
    say('Recherche de l\'adresse…');
    fetch(dialog.getAttribute('data-geocode') + '?limit=1&q=' + encodeURIComponent(q))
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

  function clear() {
    points = [];
    markers.forEach(function (m) { m.remove(); });
    markers = [];
    if (outline) { outline.remove(); outline = null; }
    measure();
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
          dialog.querySelector('#aerial-address').value = address;
          search(address);
        }
      }, 60);
    }
  });

  dialog.querySelector('[data-aerial-search]').addEventListener('submit', function (event) {
    event.preventDefault();
    setup();
    search(dialog.querySelector('#aerial-address').value.trim());
  });
  dialog.querySelector('[data-aerial-locate]').addEventListener('click', function () {
    setup();
    if (!navigator.geolocation) { say('Position indisponible sur ce téléphone.'); return; }
    say('Recherche de votre position…');
    navigator.geolocation.getCurrentPosition(function (pos) {
      map.setView([pos.coords.latitude, pos.coords.longitude], 19);
      say('Carte centrée sur votre position.');
    }, function () { say('Position refusée ou indisponible : cherchez l\'adresse.'); }, { enableHighAccuracy: true, timeout: 10000 });
  });
  dialog.querySelector('[data-aerial-undo]').addEventListener('click', function () {
    points.pop();
    var m = markers.pop();
    if (m) { m.remove(); }
    if (outline) { if (points.length) { outline.setLatLngs(points); } else { outline.remove(); outline = null; } }
    measure();
  });
  dialog.querySelector('[data-aerial-clear]').addEventListener('click', clear);
  dialog.querySelector('[data-aerial-cadastre]').addEventListener('change', function (event) {
    setup();
    if (event.target.checked) { cadastre.addTo(map); } else { cadastre.remove(); }
  });
  dialog.querySelector('[data-aerial-slope]').addEventListener('input', measure);
  dialog.querySelector('[data-aerial-unit]').addEventListener('change', measure);

  dialog.querySelector('[data-aerial-apply]').addEventListener('click', function () {
    var p = measure();
    if (points.length < 3 || p.area <= 0) { resultBox.textContent = 'Touchez au moins 3 coins du toit avant de créer la surface.'; return; }
    // Rectangle équivalent : le plus long côté (le long de la gouttière) × la profondeur moyenne.
    var longest = Math.max.apply(null, p.edges);
    var slope = dialog.querySelector('[data-aerial-slope]').value.trim();
    var surface = {
      type: 'roof', shape: 'rect', label: dialog.querySelector('[data-aerial-label]').value.trim() || 'Toiture (vue aérienne)',
      a: Core.input(longest), h: Core.input(p.area / longest), slope: slope, slope_unit: dialog.querySelector('[data-aerial-unit]').value, count: '1'
    };
    var lengths = dialog.querySelector('[data-aerial-eaves]').checked
      ? [{ type: 'eaves', label: 'Contour du toit (vue aérienne)', length: Core.input(p.perimeter), count: '1' }] : [];
    dialog.dispatchEvent(new CustomEvent('measure:add-rows', { bubbles: true, detail: { surfaces: [surface], lengths: lengths } }));
    clear();
    dialog.close();
  });
})();

// Calcul du métré dans le téléphone (même résultat que app/Services/MeasurementCalculator.php,
// vérifié par un test) et modèles de toiture (2 pans, 4 pans, appentis).
// Sans dépendance : utilisable dans la page et dans Node (tests).
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(); } else { root.MeasureCore = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  var NUMERIC = /^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/;

  /** Nombre décimal saisi (« 12,5 », « 12.5 », « 1 250 ») ; 0 si vide ou invalide. */
  function number(value) {
    var text = String(value === null || value === undefined ? '' : value).trim().replace(/[   ]/g, '').replace(/,/g, '.');
    if (text === '' || !NUMERIC.test(text)) { return 0; }
    return Math.max(0, parseFloat(text));
  }

  /** Arrondi au plus proche d'un nombre positif (identique au serveur). */
  function round(value, decimals) {
    var factor = Math.pow(10, decimals === undefined ? 2 : decimals);
    return Math.floor(value * factor + 0.5 + 1e-9) / factor;
  }

  /** « 1 250,5 » : décimales inutiles retirées, espace fine entre les milliers. */
  function format(value, decimals) {
    decimals = decimals === undefined ? 2 : decimals;
    var parts = Math.abs(value).toFixed(decimals).split('.');
    var int = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    var dec = parts[1] ? parts[1].replace(/0+$/, '') : '';
    return (value < 0 ? '−' : '') + int + (dec ? ',' + dec : '');
  }

  /** Valeur à mettre dans un champ : « 3,65 » (pas d'espace, deux décimales au plus). */
  function input(value) {
    return format(round(value), 2).replace(/ /g, '');
  }

  function trunc(n) { return n < 0 ? Math.ceil(n) : Math.floor(n); }
  function has(obj, key) { return Object.prototype.hasOwnProperty.call(obj, key); }

  var SHAPES = ['rect', 'trapeze', 'triangle', 'gable'];

  function surface(s, num, problems, types) {
    var type = has(types, s.type) ? s.type : 'other';
    var shape = SHAPES.indexOf(s.shape) !== -1 ? s.shape : 'rect';
    var a = number(s.a), b = number(s.b), h = number(s.h), h2 = number(s.h2);
    var count = Math.max(1, trunc(number(s.count === undefined ? 1 : s.count)));
    var top = h2 > 0 ? h2 : h;
    var area;
    if (shape === 'trapeze') { area = (a + b) / 2 * h; }
    else if (shape === 'triangle') { area = a * h / 2; }
    else if (shape === 'gable') { area = a * Math.min(h, top) + a * Math.max(0, top - h) / 2; }
    else { area = a * h; }
    if (shape === 'gable' && top < h) {
      problems.push('Surface ' + num + ' : la hauteur au faîtage est plus petite que la hauteur à l\'égout.');
    }

    var factor = 1, angle = null;
    var slope = number(s.slope);
    if (type === 'roof' && slope > 0) {
      var unit = s.slope_unit || 'deg';
      if (unit === 'rise') { angle = h > 0 ? Math.atan(slope / h) : null; }
      else { angle = unit === 'pct' ? Math.atan(slope / 100) : slope / 180 * Math.PI; }
      if (angle !== null && angle >= 85 / 180 * Math.PI) {
        problems.push('Surface ' + num + ' : pente trop forte (85° maximum).');
        angle = null;
      }
      if (angle !== null) { factor = 1 / Math.cos(angle); }
    }

    var gross = round(area * factor * count);
    return {
      number: num, type: type, type_label: types[type], shape: shape, label: String(s.label || '').trim(),
      factor: round(factor, 3), count: count, gross: gross, openings: 0, area: gross,
      rampant: angle !== null ? round(h * factor) : null,
      slope_deg: angle !== null ? round(angle * 180 / Math.PI, 1) : null,
      slope_pct: angle !== null ? round(Math.tan(angle) * 100, 0) : null
    };
  }

  function material(m, choice, bySurface, byLength, margin) {
    var totals = m.basis === 'length' ? byLength : bySurface;
    var base = round((m.applies || []).reduce(function (sum, t) { return sum + (totals[t] || 0); }, 0));
    var baseUnit = m.basis === 'length' ? 'ml' : 'm²';
    var raw, detail, coats = null;
    if (m.mode === 'coverage') {
      coats = Math.max(1, trunc(number(choice.coats) || Number(m.coats) || 1));
      var coverage = Math.max(0.01, Number(m.coverage));
      raw = base * coats / coverage;
      detail = format(base) + ' ' + baseUnit + ' × ' + coats + ' couche' + (coats > 1 ? 's' : '') + ' ÷ ' + format(coverage) + ' ' + baseUnit + '/L';
    } else {
      var per = Number(m.per);
      raw = base * per;
      detail = per === 1 && m.unit === baseUnit ? format(base) + ' ' + baseUnit
        : format(base) + ' ' + baseUnit + ' × ' + format(per) + ' ' + m.unit + '/' + baseUnit;
    }
    var needed = raw * (1 + margin / 100);
    needed = m.unit === 'u' ? Math.ceil(round(needed, 6)) : round(Math.ceil(round(needed * 100, 6)) / 100);
    var pack = Number(m.pack || 0);
    return {
      key: m.key, name: m.name, category: m.category, base: base, base_unit: baseUnit, coats: coats,
      detail: detail + (margin > 0 ? ' + ' + format(margin) + ' % de marge' : ''),
      quantity: needed, unit: m.unit, pack: pack > 0 ? pack : null, pack_label: m.pack_label || null,
      packs: pack > 0 ? Math.ceil(round(needed / pack, 6)) : null,
      catalog_item_id: m.catalog_item_id || null
    };
  }

  function sumValues(obj) {
    return round(Object.keys(obj).reduce(function (sum, k) { return sum + obj[k]; }, 0));
  }

  /**
   * Même calcul que le serveur. config : { library, surfaceTypes, lengthTypes, serviceBases }.
   */
  function calculate(data, config) {
    data = data || {};
    var problems = [];
    var margin = Math.min(100, number(data.margin));
    var surfaces = (data.surfaces || []).map(function (s, i) { return surface(s || {}, i + 1, problems, config.surfaceTypes); });

    (data.openings || []).forEach(function (o) {
      o = o || {};
      var area = number(o.w) * number(o.h) * Math.max(1, trunc(number(o.count === undefined ? 1 : o.count)));
      if (area <= 0) { return; }
      var target = parseInt(o.surface, 10) - 1;
      if (!(target >= 0 && target < surfaces.length)) {
        problems.push('Ouverture « ' + (o.label || '') + ' » : choisissez la surface dont elle est déduite.');
        return;
      }
      surfaces[target].openings = round(surfaces[target].openings + area);
      surfaces[target].area = round(Math.max(0, surfaces[target].gross - surfaces[target].openings));
    });

    var bySurface = {};
    Object.keys(config.surfaceTypes).forEach(function (t) { bySurface[t] = 0; });
    surfaces.forEach(function (s) { bySurface[s.type] = round(bySurface[s.type] + s.area); });

    var byLength = {};
    Object.keys(config.lengthTypes).forEach(function (t) { byLength[t] = 0; });
    var lengths = (data.lengths || []).map(function (l) {
      l = l || {};
      var type = has(config.lengthTypes, l.type) ? l.type : 'other';
      var total = round(number(l.length) * Math.max(1, trunc(number(l.count === undefined ? 1 : l.count))));
      byLength[type] = round(byLength[type] + total);
      return { type: type, type_label: config.lengthTypes[type], label: String(l.label || '').trim(), total: total };
    });

    var materials = [];
    (data.materials || []).forEach(function (choice) {
      choice = typeof choice === 'object' && choice ? choice : { key: choice };
      var m = config.library[choice.key];
      if (m) { materials.push(material(m, choice, bySurface, byLength, margin)); }
    });

    var services = (data.services || []).map(function (s) {
      s = s || {};
      var basis = has(config.serviceBases, s.basis) ? s.basis : 'fixed';
      var quantity;
      if (basis === 'fixed') { quantity = round(number(s.qty)); }
      else if (basis === 'surface:all') { quantity = sumValues(bySurface); }
      else if (basis === 'length:all') { quantity = sumValues(byLength); }
      else if (basis.indexOf('surface:') === 0) { quantity = bySurface[basis.slice(8)] || 0; }
      else { quantity = byLength[basis.slice(7)] || 0; }
      return { catalog_item_id: parseInt(s.catalog_item_id, 10) || null, basis: basis, basis_label: config.serviceBases[basis], quantity: quantity };
    });

    return { surfaces: surfaces, lengths: lengths, by_surface: bySurface, by_length: byLength, materials: materials, services: services, margin: margin, problems: problems };
  }

  /**
   * Modèle de toiture : pans, longueurs (et murs si leur hauteur est donnée) à partir
   * des dimensions de la maison. kind : 'gable2' (2 pans), 'hip4' (4 pans), 'shed' (appentis).
   * slopeUnit : 'deg', 'pct' ou 'rise' (hauteur de l'égout au faîtage, en mètres).
   */
  function roofTemplate(p) {
    var problems = [];
    var L = number(p.length), W = number(p.width), d = number(p.overhang), hw = number(p.wallHeight);
    var slope = number(p.slope), unit = p.slopeUnit || 'deg', kind = p.kind;
    if (kind === 'hip4' && W > L) { var swap = L; L = W; W = swap; }
    if (L <= 0 || W <= 0) { problems.push('Indiquez la longueur et la largeur de la maison.'); }

    var angle = 0;
    if (unit === 'rise') { angle = W > 0 ? Math.atan(slope / (kind === 'shed' ? W : W / 2)) : 0; }
    else if (unit === 'pct') { angle = Math.atan(slope / 100); }
    else { angle = slope / 180 * Math.PI; }
    if (!(slope > 0) || angle >= 85 / 180 * Math.PI) { problems.push('Indiquez la pente (en degrés, en % ou par la hauteur du faîtage).'); }
    if (problems.length) { return { surfaces: [], lengths: [], problems: problems }; }

    // La pente des pans : telle que saisie, ou en degrés si elle vient de la hauteur.
    var panSlope = unit === 'rise' ? input(angle * 180 / Math.PI) : input(slope);
    var panUnit = unit === 'rise' ? 'deg' : unit;
    var tan = Math.tan(angle), cos = Math.cos(angle);
    var L2 = L + 2 * d, W2 = W + 2 * d;
    var pan = function (shape, label, a, b, h, count) {
      return { type: 'roof', shape: shape, label: label, a: input(a), b: b === null ? '' : input(b), h: input(h), h2: '', slope: panSlope, slope_unit: panUnit, count: String(count) };
    };
    var wall = function (shape, type, label, a, b, h, h2, count) {
      return { type: type, shape: shape, label: label, a: input(a), b: b === null ? '' : input(b), h: input(h), h2: h2 === null ? '' : input(h2), slope: '', slope_unit: 'deg', count: String(count) };
    };
    var length = function (type, label, value, count) { return { type: type, label: label, length: input(value), count: String(count) }; };

    var surfaces = [], lengths = [];
    if (kind === 'hip4') {
      surfaces.push(pan('trapeze', 'Long pans', L2, Math.max(0, L2 - W2), W2 / 2, 2));
      surfaces.push(pan('triangle', 'Croupes', W2, null, W2 / 2, 2));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façades (long pans)', L, null, hw, null, 2));
        surfaces.push(wall('rect', 'wall', 'Façades (croupes)', W, null, hw, null, 2));
      }
      if (L2 - W2 > 0.005) { lengths.push(length('ridge', 'Faîtage', L2 - W2, 1)); }
      lengths.push(length('eaves', 'Égouts (long pans)', L2, 2));
      lengths.push(length('eaves', 'Égouts (croupes)', W2, 2));
      lengths.push(length('hip', 'Arêtiers', W2 / 2 * Math.sqrt(2 + tan * tan), 4));
    } else if (kind === 'shed') {
      surfaces.push(pan('rect', 'Pan de toiture', L2, null, W2, 1));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façade basse', L, null, hw, null, 1));
        surfaces.push(wall('trapeze', 'wall', 'Murs de côté', hw + W * tan, hw, W, null, 2));
      }
      lengths.push(length('eaves', 'Égout', L2, 1));
      lengths.push(length('other', 'Haut de pente (solin)', L2, 1));
      lengths.push(length('verge', 'Rives', W2 / cos, 2));
    } else {
      surfaces.push(pan('rect', 'Pans de toiture', L2, null, W2 / 2, 2));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façades (long pans)', L, null, hw, null, 2));
        surfaces.push(wall('gable', 'gable', 'Pignons', W, null, hw, hw + W / 2 * tan, 2));
      }
      lengths.push(length('ridge', 'Faîtage', L2, 1));
      lengths.push(length('eaves', 'Égouts', L2, 2));
      lengths.push(length('verge', 'Rives', W2 / 2 / cos, 4));
    }
    return { surfaces: surfaces, lengths: lengths, problems: [] };
  }

  return { number: number, round: round, format: format, input: input, calculate: calculate, roofTemplate: roofTemplate };
}));

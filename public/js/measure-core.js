// Calcul du métré dans le téléphone (même résultat que app/Services/MeasurementCalculator.php,
// vérifié par un test) et modèles de toiture (2 pans, 4 pans, appentis, toit en L, mansarde, lucarne).
// Sans dépendance : utilisable dans la page et dans Node (tests).
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(); } else { root.MeasureCore = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  var NUMERIC = /^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/;

  // ---------- Petite calculatrice : 4,2×2+1,5 ou (12-0,5)/2 (même grammaire que le serveur) ----------
  function evaluate(s) {
    var i = 0;
    function factor() {
      if (i >= s.length) { return null; }
      if (s[i] === '-') { i++; var v = factor(); return v === null ? null : -v; }
      if (s[i] === '(') {
        i++;
        var inner = sum();
        if (inner === null || i >= s.length || s[i] !== ')') { return null; }
        i++;
        return inner;
      }
      var m = /^(?:\d+(?:\.\d*)?|\.\d+)/.exec(s.slice(i));
      if (!m) { return null; }
      i += m[0].length;
      return parseFloat(m[0]);
    }
    function product() {
      var value = factor();
      while (value !== null && i < s.length && (s[i] === '*' || s[i] === '/')) {
        var op = s[i++];
        var right = factor();
        if (right === null || (op === '/' && right === 0)) { return null; }
        value = op === '*' ? value * right : value / right;
      }
      return value;
    }
    function sum() {
      var value = product();
      while (value !== null && i < s.length && (s[i] === '+' || s[i] === '-')) {
        var op = s[i++];
        var right = product();
        if (right === null) { return null; }
        value = op === '+' ? value + right : value - right;
      }
      return value;
    }
    var result = sum();
    return result === null || i !== s.length || !isFinite(result) ? null : result;
  }

  /** Nombre saisi (« 12,5 », « 1 250 ») ou petit calcul (« 4,2×2+1,5 ») ; 0 si vide ou invalide, jamais négatif. */
  function number(value) {
    var text = String(value === null || value === undefined ? '' : value).trim().replace(/[   ]/g, '').replace(/,/g, '.');
    if (text === '') { return 0; }
    if (NUMERIC.test(text)) { return Math.max(0, parseFloat(text)); }
    var expression = text.replace(/[×xX]/g, '*').replace(/[÷:]/g, '/');
    if (!/^[0-9.+\-*/()]+$/.test(expression)) { return 0; }
    var result = evaluate(expression);
    return result === null ? 0 : round(Math.max(0, result), 6);
  }

  /** Le texte saisi est-il un calcul (et non un simple nombre) ? */
  function isExpression(value) {
    var text = String(value || '').trim().replace(/[   ]/g, '').replace(/,/g, '.');
    return text !== '' && !NUMERIC.test(text) && /[+\-*/×xX÷:()]/.test(text.replace(/^-/, ''));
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

  /** Valeur à mettre dans un champ : « 3,65 » (pas d'espace, deux décimales au plus, sauf demande). */
  function input(value, decimals) {
    decimals = decimals === undefined ? 2 : decimals;
    return format(round(value, decimals), decimals).replace(/ /g, '');
  }

  function trunc(n) { return n < 0 ? Math.ceil(n) : Math.floor(n); }
  function has(obj, key) { return Object.prototype.hasOwnProperty.call(obj, key); }
  function flag(value) { return ['', '0', 'false', 'undefined', 'null'].indexOf(String(value === undefined || value === null ? '' : value)) === -1; }
  function countOf(value) { return Math.max(1, trunc(number(value === undefined ? 1 : value))); }

  var SHAPES = ['rect', 'trapeze', 'triangle', 'gable'];
  // Cotes A et H de chaque forme de surface, pour dire laquelle manque (comme le serveur).
  var DIMENSIONS = {
    rect: ['la longueur (A)', 'la largeur (H)'],
    trapeze: ['la grande base (A)', 'la hauteur (H)'],
    triangle: ['la base (A)', 'la hauteur (H)'],
    gable: ['la largeur (A)', 'la hauteur à l\'égout (H)']
  };

  function surface(s, num, problems, types) {
    var type = has(types, s.type) ? s.type : 'other';
    var shape = SHAPES.indexOf(s.shape) !== -1 ? s.shape : 'rect';
    var a = number(s.a), b = number(s.b), h = number(s.h), h2 = number(s.h2);
    var count = countOf(s.count);
    var top = h2 > 0 ? h2 : h;
    var area;
    if (shape === 'trapeze') { area = (a + b) / 2 * h; }
    else if (shape === 'triangle') { area = a * h / 2; }
    else if (shape === 'gable') { area = a * Math.min(h, top) + a * Math.max(0, top - h) / 2; }
    else { area = a * h; }
    if (shape === 'gable' && top < h) {
      problems.push('Surface ' + num + ' : la hauteur au faîtage est plus petite que la hauteur à l\'égout.');
    }
    // Cote oubliée : la surface compterait 0 m² sans rien dire (et ses matériaux 0).
    if (area <= 0 && (a > 0 || h > 0 || (shape === 'trapeze' && b > 0))) {
      problems.push('Surface ' + num + ' : indiquez aussi ' + DIMENSIONS[shape][h <= 0 ? 1 : 0] + ', sinon cette surface compte 0 m².');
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
      slope_pct: angle !== null ? round(Math.tan(angle) * 100, 0) : null,
      a: a, top: shape === 'trapeze' ? b : (shape === 'triangle' ? 0 : a), run: h * factor
    };
  }

  // m², ml, litres, kg, m³ : au centième supérieur ; pièces, sacs, rouleaux… : nombre entier (comme le serveur).
  var DECIMAL_UNITS = ['m²', 'ml', 'L', 'kg', 'm³'];
  function roundUp(value, unit) {
    return DECIMAL_UNITS.indexOf(unit) !== -1 ? round(Math.ceil(round(value * 100, 6)) / 100) : Math.ceil(round(value, 6));
  }

  function tilesByRows(surfaces, applies, pureau, width) {
    var tiles = 0, rowsTotal = 0;
    surfaces.forEach(function (s) {
      if (applies.indexOf(s.type) === -1 || s.gross <= 0 || s.run <= 0 || s.a <= 0) { return; }
      var rows = Math.ceil(round(s.run / pureau, 6));
      var perSurface = 0;
      for (var k = 0; k < rows; k++) {
        var y = Math.min(s.run, (k + 0.5) * pureau);
        var length = s.a - (s.a - s.top) * y / s.run;
        perSurface += Math.ceil(round(length / width, 6));
      }
      tiles += perSurface * s.count * s.area / s.gross;
      rowsTotal += rows * s.count;
    });
    return [tiles, rowsTotal];
  }

  // Liteaux : une ligne par rang de tuiles et une à l'égout, à la largeur du pan à cette hauteur.
  function battens(surfaces, applies, pureau) {
    var length = 0, lines = 0;
    surfaces.forEach(function (s) {
      if (applies.indexOf(s.type) === -1 || s.gross <= 0 || s.run <= 0 || s.a <= 0) { return; }
      var rows = Math.ceil(round(s.run / pureau, 6));
      var perSurface = s.a;
      for (var k = 0; k < rows; k++) {
        var y = Math.min(s.run, (k + 0.5) * pureau);
        perSurface += s.a - (s.a - s.top) * y / s.run;
      }
      length += perSurface * s.count * s.area / s.gross;
      lines += (rows + 1) * s.count;
    });
    return [length, lines];
  }

  // Plaques d'un pan, posées depuis son milieu : [[nombre, longueur], …]. Rectangle : toutes à la longueur du rampant.
  // Trapèze ou triangle (croupe, long pan d'un toit à 4 pans) : chaque plaque à la longueur du pan à son endroit le plus
  // haut, puis coupée en biais sur place. first : 0 (un joint au milieu) ou 0,5 (une plaque à cheval sur le milieu).
  function sheetLayout(s, width, first) {
    // Cône d'une tour : chaque plaque, taillée en pointe, monte jusqu'au sommet.
    var half = Math.max(s.a, s.top) / 2, flat = /\(cône\)/.test(s.label) ? half : Math.min(s.a, s.top) / 2;
    var list = first > 0 ? [[1, s.run]] : [];
    var side = Math.max(0, Math.ceil(round(half / width - first, 6)));
    for (var k = 0; k < side; k++) {
      var inner = (k + first) * width;
      list.push([2, inner <= flat ? s.run : s.run * (half - inner) / (half - flat)]);
    }
    // Au centimètre supérieur ; moins de 10 cm : prise dans une chute.
    return list.map(function (x) { return [x[0], Math.ceil(round(x[1] * 100, 6)) / 100]; }).filter(function (x) { return x[1] >= 0.1; });
  }

  // Par pan, la pose qui demande le moins de métal : un joint au milieu, ou une plaque à cheval.
  function sheetsFor(surfaces, applies, width) {
    var byLength = {}, order = [], area = 0;
    var metres = function (list) { return round(list.reduce(function (sum, x) { return sum + x[0] * x[1]; }, 0), 6); };
    surfaces.forEach(function (s) {
      if (applies.indexOf(s.type) === -1 || s.gross <= 0 || s.run <= 0) { return; }
      var joint = sheetLayout(s, width, 0), astride = sheetLayout(s, width, 0.5);
      (metres(astride) < metres(joint) ? astride : joint).forEach(function (x) {
        var key = x[1].toFixed(2);
        if (!has(byLength, key)) { byLength[key] = 0; order.push(key); }
        byLength[key] += x[0] * s.count;
        area += x[0] * s.count * width * x[1];
      });
    });
    var list = order.map(function (key) { return { length: parseFloat(key), count: byLength[key] }; });
    list.sort(function (x, y) { return y.length - x.length; });
    return [list, area];
  }

  // Tuiles dont les tuiles de rive existent en gauche et en droite.
  var SIDED_TILES = ['tuile_meca_gm', 'tuile_meca_pm'];

  function material(m, choice, surfaces, bySurface, byLength, counts, margin, config, tile) {
    var countTypes = config.countTypes || {};
    var applies = m.applies || [];
    var marginText = margin > 0 ? ' + ' + format(margin) + ' % de marge' : '';
    var coats = null, sheets = null, rows = null, follows = null, base, baseUnit, needed, detail;
    var follow = String(m.follow || '');
    var tileText = tile ? tile.name + ', pureau ' + format(Number(tile.pureau) * 100, 1) + ' cm' : '';

    if (m.basis === 'fixed') {
      // Votre matériau « quantité fixe par chantier » : sans marge.
      base = 1;
      baseUnit = 'chantier';
      needed = roundUp(Number(m.per), m.unit);
      detail = 'quantité par chantier';
    } else if (m.basis === 'count') {
      base = applies.reduce(function (sum, t) { return sum + (counts[t] || 0); }, 0);
      baseUnit = 'u';
      var perCount = Number(m.per);
      needed = Math.ceil(round(base * perCount, 6));
      detail = format(base) + ' (' + applies.map(function (t) { return String(countTypes[t] || t).toLowerCase(); }).join(' + ') + ')' + (perCount !== 1 ? ' × ' + format(perCount) : '');
    } else {
      var totals = m.basis === 'length' ? byLength : bySurface;
      base = round(applies.reduce(function (sum, t) { return sum + (totals[t] || 0); }, 0));
      baseUnit = m.basis === 'length' ? 'ml' : 'm²';
      var pureau = Number(m.pureau || 0), width = Number(m.width || 0);
      if (follow === 'battens' && tile && m.basis === 'surface') {
        var b = battens(surfaces, applies, Number(tile.pureau));
        needed = roundUp(b[0] * (1 + margin / 100), m.unit);
        detail = 'un liteau par rang (' + tileText + ') : ' + format(b[1], 0) + ' lignes, ' + format(round(b[0])) + ' ml' + marginText;
        follows = follow;
      } else if (follow === 'verge' && tile && m.basis === 'length') {
        // Une tuile de rive par rang, sur chaque rive ; tuiles mécaniques : autant de gauches que de droites.
        needed = Math.ceil(round(base / Number(tile.pureau) * (1 + margin / 100), 6));
        var sides = SIDED_TILES.indexOf(tile.key) !== -1 && needed > 0;
        if (sides) { needed = 2 * Math.ceil(needed / 2); }
        detail = format(base) + ' ml de rive, une tuile par rang (' + tileText + ')' + marginText
          + (sides ? ' ; ' + format(needed / 2, 0) + ' gauches et ' + format(needed / 2, 0) + ' droites' : '');
        follows = follow;
      } else if (follow === 'fixing' && tile && !tile.slate && m.basis === 'surface') {
        // Tuiles fixées : toujours aux rives, à l'égout, au faîtage, aux arêtiers et aux noues ; ailleurs selon la règle choisie.
        var all = tilesByRows(surfaces, tile.applies || [], Number(tile.pureau), Number(tile.width));
        var rules = config.fixing || { '': ['', 0, 'partie courante non fixée'] };
        var rule = has(rules, String(choice.fixing || '')) ? String(choice.fixing || '') : '';
        var share = Number(rules[rule][1]), ruleText = rules[rule][2];
        var vergeTiles = Math.ceil(round(byLength.verge / Number(tile.pureau), 6));
        var eavesTiles = Math.ceil(round(byLength.eaves / Number(tile.width), 6));
        var topTiles = Math.ceil(round(2 * (byLength.ridge + byLength.hip + byLength.valley) / Number(tile.width), 6));
        var current = Math.max(0, Math.ceil(round(all[0], 6)) - eavesTiles - topTiles);
        var part = Math.ceil(round(current * share, 6));
        var fixed = vergeTiles + eavesTiles + topTiles + part;
        needed = Math.ceil(round(fixed * (1 + margin / 100), 6));
        detail = 'rives ' + format(vergeTiles, 0) + ' + égout ' + format(eavesTiles, 0) + ' + faîtage, arêtiers et noues ' + format(topTiles, 0)
          + (share > 0 ? ' + ' + ruleText + ' ' + format(part, 0) : '')
          + ' = ' + format(fixed, 0) + (share > 0 ? '' : ', ' + ruleText) + ' (' + tile.name + ')' + marginText;
        follows = follow;
      } else if (follow === 'ardoise' && tile && tile.slate) {
        var slates = tilesByRows(surfaces, tile.applies || [], Number(tile.pureau), Number(tile.width));
        needed = Math.ceil(round(slates[0] * (1 + margin / 100), 6));
        detail = 'un crochet par ardoise : ' + format(needed, 0) + ' u' + (margin > 0 ? ', marge comprise' : '');
        follows = follow;
      } else if (m.mode === 'rows' && m.basis === 'surface' && pureau > 0 && width > 0) {
        var t = tilesByRows(surfaces, applies, pureau, width);
        rows = t[1];
        needed = Math.ceil(round(t[0] * (1 + margin / 100), 6));
        detail = format(rows, 0) + ' rangs (pureau ' + format(pureau * 100, 1) + ' cm, largeur utile ' + format(width * 100, 1) + ' cm) : ' + format(Math.ceil(round(t[0], 6)), 0) + ' u' + marginText;
      } else if (m.mode === 'sheets' && m.basis === 'surface' && width > 0) {
        var sh = sheetsFor(surfaces, applies, width);
        sheets = sh[0];
        needed = round(Math.ceil(round(sh[1] * 100, 6)) / 100);
        detail = sheets.map(function (x) { return x.count + ' plaque' + (x.count > 1 ? 's' : '') + ' de ' + format(x.length) + ' m'; }).join(' + ') + ' (largeur utile ' + format(width) + ' m)';
      } else if (m.mode === 'coverage') {
        coats = Math.max(1, trunc(number(choice.coats) || Number(m.coats) || 1));
        var coverage = Math.max(0.01, Number(m.coverage));
        needed = roundUp(base * coats / coverage * (1 + margin / 100), m.unit);
        detail = format(base) + ' ' + baseUnit + ' × ' + coats + ' couche' + (coats > 1 ? 's' : '') + ' ÷ ' + format(coverage) + ' ' + baseUnit + '/L' + marginText;
      } else {
        var per = Number(m.per);
        needed = roundUp(base * per * (1 + margin / 100), m.unit);
        detail = (per === 1 && m.unit === baseUnit ? format(base) + ' ' + baseUnit
          : format(base) + ' ' + baseUnit + ' × ' + format(per) + ' ' + m.unit + '/' + baseUnit) + marginText;
      }
    }
    // Quantité saisie dans le métré : elle remplace le calcul (gardé pour comparer).
    var calculated = needed;
    var manual = String(choice.qty === undefined || choice.qty === null ? '' : choice.qty).trim() !== '';
    if (manual) {
      needed = round(number(choice.qty));
      detail = 'quantité saisie (calcul : ' + format(calculated) + ' ' + m.unit + ') · ' + detail;
      sheets = null;
    }

    // Conditionnement ; vendu aussi à l'unité : le reste au détail, sauf si un conditionnement entier revient moins cher.
    var pack = Number(m.pack || 0);
    var cost = trunc(Number(m.cost || 0));
    var detailCost = trunc(Number(m.detail_cost || 0));
    var packs = null, loose = null;
    if (pack > 0 && sheets === null) {
      packs = Math.ceil(round(needed / pack, 6));
      if (cost > 0 && detailCost > 0) {
        var full = Math.floor(round(needed / pack, 6));
        var rest = round(needed - full * pack);
        if (rest > 0 && rest * detailCost < cost) { packs = full; loose = rest; }
      }
    }
    var price = trunc(Number(m.price || 0));
    return {
      key: m.key, name: m.name, category: m.category, mode: m.mode, base: base, base_unit: baseUnit, coats: coats,
      detail: detail, quantity: needed, unit: m.unit, pack: pack > 0 ? pack : null, pack_label: m.pack_label || null,
      packs: packs, loose: loose, rows: rows, sheets: sheets,
      unit_cost: cost > 0 ? cost : null, detail_cost: detailCost > 0 ? detailCost : null,
      cost: cost > 0 ? round((packs !== null ? packs : needed) * cost + (loose || 0) * detailCost, 0) : null,
      option: flag(choice.option), catalog_item_id: m.catalog_item_id || null, follows: follows,
      manual: manual, calculated: calculated, price: price > 0 ? price : null, free: false
    };
  }

  // Ce qui manque pour calculer un matériau : « aucune longueur « Descente » saisie ».
  function missing(m, config) {
    var applies = m.applies || [];
    if (m.basis === 'count') {
      return 'aucune pièce comptée (' + applies.map(function (t) { return String((config.countTypes || {})[t] || t).toLowerCase(); }).join(', ') + ')';
    }
    var types = m.basis === 'length' ? config.lengthTypes : config.surfaceTypes;
    return (m.basis === 'length' ? 'aucune longueur « ' : 'aucune surface « ') + applies.map(function (t) { return types[t] || t; }).join(' » ou « ') + ' » saisie';
  }

  function sumValues(obj) {
    return round(Object.keys(obj).reduce(function (sum, k) { return sum + obj[k]; }, 0));
  }

  // Oublis : ce qui couvre une longueur mesurée (conseil affiché quand rien n'est prévu) ;
  // pièce comptée → matériau qui la couvre (le second groupe seulement pour une couverture en tuiles ou ardoises).
  var FORGOTTEN_LENGTHS = { ridge: 'faîtières, closoir…', hip: 'arêtières, closoir…', valley: 'noue en zinc…', verge: 'tuiles de rive ou bande de rive…', flashing: 'bande de solin…' };
  var FORGOTTEN_COUNTS = { roof_windows: 'raccords_fenetre', chimneys: 'abergements', vents: 'tuiles_douille' };
  var FORGOTTEN_TILE_COUNTS = { ridge_ends: 'abouts_faitage', hip_meets: 'rencontres', hip_ends: 'abouts_aretier' };

  function forgotten(config, choices, services, byLength, counts, tiled, removal) {
    var library = config.library;
    var chosen = choices.map(function (c) { return library[c.key]; });
    var lengthCovered = function (type) {
      return chosen.some(function (m) { return m.basis === 'length' && (m.applies || []).indexOf(type) !== -1; })
        || services.some(function (s) { return s.catalog_item_id && (s.basis === 'length:' + type || s.basis === 'length:all'); });
    };
    var countCovered = function (type) { return chosen.some(function (m) { return m.basis === 'count' && (m.applies || []).indexOf(type) !== -1; }); };
    var coverings = config.coverings || [];
    var reroof = removal || choices.some(function (c) { return coverings.indexOf(c.key) !== -1 && !flag(c.option); });
    var notes = [];
    if (reroof) {
      Object.keys(FORGOTTEN_LENGTHS).forEach(function (type) {
        if (byLength[type] > 0 && !lengthCovered(type)) {
          notes.push('Oubli ? ' + config.lengthTypes[type] + ' : ' + format(byLength[type]) + ' ml mesurés, sans matériau ni prestation (' + FORGOTTEN_LENGTHS[type] + ').');
        }
      });
      var toCheck = Object.assign({}, FORGOTTEN_COUNTS, tiled ? FORGOTTEN_TILE_COUNTS : {});
      Object.keys(toCheck).forEach(function (type) {
        var key = toCheck[type];
        if (counts[type] > 0 && !countCovered(type) && library[key] && library[key].enabled) {
          notes.push('Oubli ? ' + config.countTypes[type] + ' : ' + counts[type] + ', « ' + library[key].name + ' » n\'est pas coché.');
        }
      });
    }
    var gutter = chosen.some(function (m) { return m.category === 'zinguerie' && m.basis === 'length' && (m.applies || []).indexOf('eaves') !== -1; });
    if (gutter && !lengthCovered('downpipe')) {
      if (counts.downpipes <= 0 && byLength.downpipe <= 0) {
        notes.push('Oubli ? Gouttière sans descente : ajoutez une longueur « Descente » (ou le nombre de descentes).');
      } else if (library.descente && library.descente.enabled) {
        notes.push('Oubli ? Descentes : ' + (counts.downpipes > 0 ? counts.downpipes + ' à poser' : format(byLength.downpipe) + ' ml mesurés')
          + ', « ' + library.descente.name + ' » n\'est pas coché.');
      }
    }
    return notes;
  }

  /**
   * Même calcul que le serveur. config : { library, surfaceTypes, lengthTypes, countTypes, serviceBases, removal }.
   */
  function calculate(data, config) {
    data = data || {};
    var problems = [];
    var margin = Math.min(100, number(data.margin));
    var surfaces = (data.surfaces || []).map(function (s, i) { return surface(s || {}, i + 1, problems, config.surfaceTypes); });

    // Fenêtres de toit, cheminées et sorties de toit : comptées pour leurs raccords ; tour des cheminées en solin.
    var openingKinds = config.openingCounts || {};
    var openingCounts = {};
    Object.keys(openingKinds).forEach(function (k) { openingCounts[openingKinds[k]] = 0; });
    var chimneyFlashing = 0;
    var openingNotes = [];
    (data.openings || []).forEach(function (o, i) {
      o = o || {};
      var times = countOf(o.count);
      var kind = String(o.kind || '');
      // Cote de plus de 20 : tapée en centimètres (fenêtre de toit 78 × 98). Lue en mètres,
      // l'ouverture couvrirait tout le pan, et ses tuiles, écran et liteaux tomberaient à 0.
      var w = number(o.w), h = number(o.h);
      if (w > 20 || h > 20) {
        w = w > 20 ? w / 100 : w;
        h = h > 20 ? h / 100 : h;
        var label = String(o.label || '').trim();
        openingNotes.push('Ouverture ' + (i + 1) + (label !== '' ? ' (« ' + label + ' »)' : '') + ' : cotes lues en centimètres, soit ' + format(round(w)) + ' × ' + format(round(h)) + ' m.');
      }
      if (has(openingKinds, kind)) {
        openingCounts[openingKinds[kind]] += times;
        if (kind === 'chimney') { chimneyFlashing += 2 * (w + h) * times; }
      }
      var area = w * h * times;
      if (area <= 0) { return; }
      var target = parseInt(o.surface, 10) - 1;
      if (!(target >= 0 && target < surfaces.length)) {
        problems.push('Ouverture « ' + (o.label || '') + ' » : choisissez la surface dont elle est déduite.');
        return;
      }
      surfaces[target].openings = round(surfaces[target].openings + area);
      surfaces[target].area = round(Math.max(0, surfaces[target].gross - surfaces[target].openings));
    });
    // Ouvertures aussi grandes que la surface : elle compterait 0 m² sans rien dire.
    surfaces.forEach(function (s) {
      if (s.gross > 0 && s.openings >= s.gross) {
        problems.push('Surface ' + s.number + ' : les ouvertures (' + format(s.openings) + ' m²) couvrent toute la surface (' + format(s.gross) + ' m²), qui compte donc 0 m² : vérifiez leurs cotes, en mètres.');
      }
    });

    var bySurface = {};
    Object.keys(config.surfaceTypes).forEach(function (t) { bySurface[t] = 0; });
    surfaces.forEach(function (s) { bySurface[s.type] = round(bySurface[s.type] + s.area); });

    var byLength = {}, lengthCounts = {};
    Object.keys(config.lengthTypes).forEach(function (t) { byLength[t] = 0; lengthCounts[t] = 0; });
    var lengths = (data.lengths || []).map(function (l) {
      l = l || {};
      var type = has(config.lengthTypes, l.type) ? l.type : 'other';
      var count = countOf(l.count);
      var total = round(number(l.length) * count);
      byLength[type] = round(byLength[type] + total);
      if (total > 0) { lengthCounts[type] += count; }
      return { type: type, type_label: config.lengthTypes[type], label: String(l.label || '').trim(), total: total };
    });

    if (chimneyFlashing > 0) {
      var flashTotal = round(chimneyFlashing);
      lengths.push({ type: 'flashing', type_label: config.lengthTypes.flashing, label: 'Tour des cheminées', total: flashTotal });
      byLength.flashing = round(byLength.flashing + flashTotal);
    }

    // Pièces comptées (saisies, sinon déduites) : comme le serveur.
    var given = data.counts || {};
    var explicit = function (key) { return String(given[key] === undefined || given[key] === null ? '' : given[key]).trim() !== ''; };
    var countValue = function (key, auto) { return explicit(key) ? trunc(number(given[key])) : auto; };
    var hipRows = lengthCounts.hip || 0, ridgeRows = lengthCounts.ridge || 0;
    var hipMeets = countValue('hip_meets', hipRows > 0 ? (ridgeRows > 0 ? Math.min(2 * ridgeRows, Math.ceil(hipRows / 2)) : 1) : 0);
    var counts = {
      downpipes: countValue('downpipes', lengthCounts.downpipe || 0),
      ends: countValue('ends', 2 * (lengthCounts.eaves || 0)),
      corners: countValue('corners', 0),
      ridge_ends: countValue('ridge_ends', Math.max(0, 2 * ridgeRows - hipMeets)),
      hip_meets: hipMeets,
      hip_ends: countValue('hip_ends', hipRows)
    };
    Object.keys(openingCounts).forEach(function (k) { counts[k] = openingCounts[k]; });

    var scaffold = { area: 0, length: 0 };
    (data.scaffolds || []).forEach(function (row) {
      row = row || {};
      var times = countOf(row.count);
      var long = number(row.length);
      scaffold.area = round(scaffold.area + long * number(row.height) * times);
      scaffold.length = round(scaffold.length + long * times);
    });

    var removal = null;
    var kinds = config.removal || {};
    var kind = String((data.removal || {}).kind || '');
    if (has(kinds, kind) && bySurface.roof > 0) {
      var kg = number((data.removal || {}).kg) || Number(kinds[kind].kg);
      var weight = round(bySurface.roof * kg, 0);
      var volume = round(weight / Number(kinds[kind].density), 1);
      removal = {
        kind: kind, label: kinds[kind].label, kg_per_m2: kg, area: bySurface.roof, weight: weight, volume: volume,
        big_bags: Math.ceil(round(Math.max(weight / 1000, volume), 6)),
        skips: Math.ceil(round(Math.max(volume / 8, weight / 8000), 6))
      };
    }

    var choices = [];
    (data.materials || []).forEach(function (choice) {
      choice = typeof choice === 'object' && choice ? choice : { key: choice };
      if (has(config.library, choice.key)) { choices.push(choice); }
    });
    // Tuile ou ardoise posée rang par rang (la première hors option) : liteaux, tuiles de rive, crochets d'ardoise.
    var tile = null;
    choices.forEach(function (choice) {
      var m = config.library[choice.key], option = flag(choice.option);
      if (m.mode === 'rows' && m.basis === 'surface' && Number(m.pureau || 0) > 0 && Number(m.width || 0) > 0 && (tile === null || (tile.option && !option))) {
        tile = Object.assign({}, m, { option: option });
      }
    });
    var materials = choices.map(function (choice) {
      return material(config.library[choice.key], choice, surfaces, bySurface, byLength, counts, margin, config, tile);
    });

    // Matériau coché sans rien de mesuré pour lui : quantité 0, à compléter (pas pour une pièce que ce toit n'a pas).
    var notes = [];
    var shapeCounts = config.shapeCounts || [];
    if (sumValues(bySurface) + sumValues(byLength) > 0) {
      materials.forEach(function (m) {
        var lib = config.library[m.key];
        var applies = lib.applies || [];
        var zeroIsFine = m.manual || (lib.basis === 'count' && applies.filter(function (t) { return shapeCounts.indexOf(t) !== -1 || explicit(t); }).length === applies.length);
        if (m.base <= 0 && !zeroIsFine) { notes.push('« ' + m.name + ' » : quantité 0, ' + missing(lib, config) + '.'); }
      });
    }

    // Matériaux ajoutés au métré (pas dans la liste) : nom, quantité et unité saisis, prix facultatifs.
    var units = config.units || {};
    (data.extras || []).forEach(function (row, i) {
      row = row || {};
      var name = String(row.name || '').trim();
      if (name === '') { return; }
      var unit = has(units, String(row.unit || '')) ? String(row.unit) : 'u';
      var quantity = round(number(row.qty));
      var cost = Math.round(number(row.cost) * 100);
      var price = Math.round(number(row.price) * 100);
      if (quantity <= 0) { notes.push('« ' + name + ' » : quantité 0, indiquez la quantité.'); }
      materials.push({
        key: 'libre-' + (i + 1), name: name, category: 'divers', mode: 'free',
        base: quantity, base_unit: unit, coats: null, detail: 'ajouté à ce métré',
        quantity: quantity, unit: unit, pack: null, pack_label: null, packs: null, loose: null,
        rows: null, sheets: null, unit_cost: cost > 0 ? cost : null, detail_cost: null,
        cost: cost > 0 ? round(quantity * cost, 0) : null,
        option: flag(row.option), catalog_item_id: null, follows: null,
        manual: true, calculated: null, price: price > 0 ? price : null, free: true
      });
    });

    var services = (data.services || []).map(function (s) {
      s = s || {};
      var basis = has(config.serviceBases, s.basis) ? s.basis : 'fixed';
      var quantity;
      if (basis === 'fixed') { quantity = round(number(s.qty)); }
      else if (basis === 'surface:all') { quantity = sumValues(bySurface); }
      else if (basis === 'length:all') { quantity = sumValues(byLength); }
      else if (basis === 'scaffold:area') { quantity = scaffold.area; }
      else if (basis === 'scaffold:length') { quantity = scaffold.length; }
      else if (basis.indexOf('surface:') === 0) { quantity = bySurface[basis.slice(8)] || 0; }
      else { quantity = byLength[basis.slice(7)] || 0; }
      var perUnit = number(s.hours);
      return {
        catalog_item_id: parseInt(s.catalog_item_id, 10) || null, basis: basis, basis_label: config.serviceBases[basis],
        quantity: quantity, hours_per_unit: perUnit, hours: round(quantity * perUnit), option: flag(s.option)
      };
    });

    // Oublis : ce qui est mesuré sans rien de prévu pour le couvrir.
    notes = notes.concat(forgotten(config, choices, services, byLength, counts, tile !== null, removal !== null));

    // Temps : majoré si le chantier est difficile (pente forte, hauteur, accès).
    var team = Math.max(1, trunc(number(data.team) || 2));
    var dayHours = number(data.day_hours) || 7;
    var baseHours = round(services.reduce(function (sum, s) { return sum + (s.option ? 0 : s.hours); }, 0));
    var chosenDifficulty = data.difficulty || {};
    var difficulty = config.difficulty || {};
    var extra = 0, extraLabels = [];
    Object.keys(difficulty).forEach(function (key) {
      if (flag(chosenDifficulty[key]) && Number(difficulty[key].percent) > 0) { extra += Number(difficulty[key].percent); extraLabels.push(difficulty[key].short); }
    });
    var hours = round(baseHours * (1 + extra / 100));
    var time = {
      hours: hours, base_hours: baseHours, extra: extra, extra_labels: extraLabels, team: team, day_hours: dayHours,
      days: hours > 0 ? Math.ceil(round(hours / (team * dayHours) * 2, 6)) / 2 : 0
    };

    // Descentes : diamètre conseillé, 1 cm² de section par m² de toit en plan.
    var plan = 0;
    surfaces.forEach(function (s) { if (s.type === 'roof' && s.area > 0) { plan += s.area / s.factor; } });
    plan = round(plan);
    var downpipe = null;
    if (plan > 0 && counts.downpipes > 0) {
      var per = round(plan / counts.downpipes);
      var diameter = null;
      [80, 100, 120].some(function (size) {
        if (Math.PI * Math.pow(size / 20, 2) >= per) { diameter = size; return true; }
        return false;
      });
      downpipe = { plan: plan, per: per, diameter: diameter };
    }

    // Alertes : couverture sous sa pente minimale (réglages), dépose de fibrociment (amiante).
    var warnings = openingNotes.slice();
    var coverings = config.coverings || [];
    choices.forEach(function (choice) {
      var m = config.library[choice.key];
      var min = Number(m.min_slope || 0);
      if (!(min > 0) || coverings.indexOf(m.key) === -1) { return; }
      var low = surfaces.filter(function (s) { return s.type === 'roof' && s.gross > 0 && s.slope_pct !== null && s.slope_pct < min; });
      if (low.length) {
        warnings.push('« ' + m.name + ' » : pente minimale ' + format(min, 1) + ' % (réglages) ; en dessous : '
          + low.map(function (s) { return '« ' + (s.label !== '' ? s.label : 'Surface ' + s.number) + ' » (' + format(s.slope_pct, 0) + ' %)'; }).join(', ')
          + '. Vérifiez la notice du fabricant (écran, recouvrement) ou choisissez une autre couverture.');
      }
    });
    if (removal && removal.kind === 'fibrociment') {
      warnings.push('Fibrociment : les plaques posées avant juillet 1997 peuvent contenir de l\'amiante. Repérage amiante avant travaux obligatoire (à demander au client), retrait par une entreprise certifiée amiante, déchets en filière agréée avec bordereau de suivi (BSDA).');
    }

    return {
      surfaces: surfaces, lengths: lengths, by_surface: bySurface, by_length: byLength, counts: counts,
      scaffold: scaffold, removal: removal, materials: materials, services: services, time: time,
      cost: materials.reduce(function (sum, m) { return sum + (m.option ? 0 : (m.cost || 0)); }, 0),
      margin: margin, problems: problems, notes: notes, warnings: warnings, downpipe: downpipe
    };
  }

  // ---------- Modèles de toiture ----------

  // Sortes de lucarnes (modèle « Lucarne ou chien-assis »).
  var DORMER_TYPES = { gable: 'À 2 pans (jacobine)', hip: 'À croupe (capucine)', shed: 'Rampante (1 pan)', reverse: 'Chien-assis (pente inversée)' };

  function slopeAngle(slope, unit, run) {
    if (unit === 'rise') { return run > 0 ? Math.atan(slope / run) : 0; }
    if (unit === 'pct') { return Math.atan(slope / 100); }
    return slope / 180 * Math.PI;
  }

  /**
   * Pièces comptées d'un métré (saisies dans counts, sinon déduites de ses longueurs), comme calculate() les compte
   * (sans les pièces des ouvertures) : pour en ajouter d'autres sans changer celles déjà là.
   */
  function countsOf(lengths, given) {
    var rows = {};
    (lengths || []).forEach(function (l) {
      l = l || {};
      var count = countOf(l.count);
      if (round(number(l.length) * count) > 0) { rows[l.type] = (rows[l.type] || 0) + count; }
    });
    given = given || {};
    var explicit = function (key) { return String(given[key] === undefined || given[key] === null ? '' : given[key]).trim() !== ''; };
    var value = function (key, auto) { return explicit(key) ? trunc(number(given[key])) : auto; };
    var hipRows = rows.hip || 0, ridgeRows = rows.ridge || 0;
    var hipMeets = value('hip_meets', hipRows > 0 ? (ridgeRows > 0 ? Math.min(2 * ridgeRows, Math.ceil(hipRows / 2)) : 1) : 0);
    return {
      downpipes: value('downpipes', rows.downpipe || 0), ends: value('ends', 2 * (rows.eaves || 0)), corners: value('corners', 0),
      ridge_ends: value('ridge_ends', Math.max(0, 2 * ridgeRows - hipMeets)), hip_meets: hipMeets, hip_ends: value('hip_ends', hipRows)
    };
  }

  /**
   * Modèle de toiture : pans, longueurs (et murs si leur hauteur est donnée) à partir
   * des dimensions de la maison.
   * kind : 'gable2' (2 pans), 'hip3' (3 pans : une croupe, un pignon), 'hip4' (4 pans), 'shed' (appentis ou auvent), 'lshape' (toit en L),
   * 'mansard' (toit à la Mansart), 'dormer' (lucarne ou chien-assis, ajoutée aux surfaces existantes), 'tower' (tour
   * ronde : toit en cône, L = diamètre au nu du mur ; towerPart : 1 entière, 0.75 ou 0.5 engagée dans la maison).
   * slopeUnit : 'deg', 'pct' ou 'rise' (hauteur du faîtage au-dessus des murs, en mètres ; mansarde : brisis compris).
   * dormerType (lucarne) : 'gable' (2 pans, jacobine), 'hip' (à croupe, capucine), 'shed' (rampante, 1 pan)
   * ou 'reverse' (chien-assis, 1 pan en pente inversée).
   * faces (mesure automatique, 2, 3 ou 4 pans) : pans choisis [{ key, name, on }] ; 2 pans : a et b ; 3 pans : a et b
   * (long pans), c (croupe), dans l'ordre a, c, b ; 4 pans : a et b (long pans), c et d (croupes), dans l'ordre du
   * tour du toit a, c, b, d. Absent : tout le toit.
   */
  function roofTemplate(p) {
    var problems = [];
    var kind = p.kind;
    var L = number(p.length), W = number(p.width), d = number(p.overhang), hw = number(p.wallHeight);
    var slope = number(p.slope), unit = p.slopeUnit || 'deg';
    var dtype = has(DORMER_TYPES, p.dormerType) ? p.dormerType : 'gable', onePan = dtype === 'shed' || dtype === 'reverse';
    if ((kind === 'hip4' || kind === 'hip3') && W > L) { var swap = L; L = W; W = swap; }
    if (kind === 'tower' ? L <= 0 : (L <= 0 || W <= 0)) {
      problems.push(kind === 'dormer' ? 'Indiquez la largeur et la profondeur de la lucarne.'
        : (kind === 'tower' ? 'Indiquez le diamètre de la tour.' : 'Indiquez la longueur et la largeur de la maison.'));
    }
    // « Hauteur » : du faîtage au-dessus des égouts (lucarne à 2 pans ou à croupe : sur sa demi-largeur),
    // ou du haut au bas du pan (lucarne à 1 pan : sur sa profondeur).
    var run = kind === 'shed' ? W : (kind === 'dormer' ? (onePan ? W : L / 2) : (kind === 'tower' ? L / 2 : W / 2));
    var rise = slope;
    var brisisAngle = number(p.brisisSlope) / 180 * Math.PI, brisisHeight = number(p.brisisHeight);
    var brisisRun = brisisAngle > 0 ? brisisHeight / Math.tan(brisisAngle) : 0;
    // Mansarde : la « hauteur du faîtage » comprend le brisis ; le reste est la montée du terrasson.
    if (kind === 'mansard' && unit === 'rise') {
      run = W / 2 + d - brisisRun;
      rise = Math.max(0, slope - brisisHeight);
      if (slope > 0 && brisisHeight > 0 && rise <= 0) { problems.push('La hauteur du faîtage doit dépasser celle du brisis.'); }
    }
    var angle = slopeAngle(rise, unit, run);
    if (!(slope > 0) || angle >= 85 / 180 * Math.PI) { problems.push('Indiquez la pente (en degrés, en % ou par la hauteur du faîtage).'); }

    var L2w = number(p.wingLength), W2w = number(p.wingWidth);
    if (kind === 'lshape') {
      if (L2w <= 0 || W2w <= 0) { problems.push('Indiquez la longueur et la largeur de l\'aile.'); }
      else if (W > 0 && W2w > W + 0.005) { problems.push('L\'aile est plus large que le corps principal : inversez les deux (le corps principal est la partie la plus large).'); }
      else if (L > 0 && W2w > L + 0.005) { problems.push('L\'aile est plus large que la longueur du corps principal : vérifiez les cotes.'); }
    }
    if (kind === 'mansard') {
      if (!(brisisAngle > 0) || brisisAngle >= 85 / 180 * Math.PI || brisisHeight <= 0) { problems.push('Indiquez la pente (de 45 à 84°) et la hauteur du brisis.'); }
      else if (brisisRun >= (W + 2 * d) / 2) { problems.push('Le brisis est trop large pour cette maison : vérifiez sa pente et sa hauteur.'); }
    }
    var frontHeight = number(p.frontHeight), times = Math.max(1, trunc(number(p.count) || 1));
    if (kind === 'dormer' && frontHeight <= 0) { problems.push('Indiquez la hauteur de la façade de la lucarne.'); }
    // Chien-assis : son toit descend vers l'arrière ; il doit encore rejoindre le toit principal.
    if (kind === 'dormer' && dtype === 'reverse' && !problems.length && frontHeight / W - Math.tan(angle) < 0.05) {
      problems.push('Chien-assis : avec cette pente, son toit ne rejoint pas le toit principal. Vérifiez la hauteur de la façade, la profondeur et la pente.');
    }
    if (problems.length) { return { surfaces: [], lengths: [], counts: {}, openings: [], problems: problems }; }

    var panSlope = unit === 'rise' ? input(angle * 180 / Math.PI) : input(slope);
    var panUnit = unit === 'rise' ? 'deg' : unit;
    var tan = Math.tan(angle), cos = Math.cos(angle);
    var L2 = L + 2 * d, W2 = W + 2 * d;
    var pan = function (shape, label, a, b, h, count, slopeValue, slopeUnit) {
      return { type: 'roof', shape: shape, label: label, a: input(a), b: b === null ? '' : input(b), h: input(h), h2: '', slope: slopeValue === undefined ? panSlope : slopeValue, slope_unit: slopeUnit || panUnit, count: String(count) };
    };
    var wall = function (shape, type, label, a, b, h, h2, count) {
      return { type: type, shape: shape, label: label, a: input(a), b: b === null ? '' : input(b), h: input(h), h2: h2 === null ? '' : input(h2), slope: '', slope_unit: 'deg', count: String(count) };
    };
    var length = function (type, label, value, count) { return { type: type, label: label, length: input(value), count: String(count) }; };
    var hipLength = function (halfWidth) { return halfWidth * Math.sqrt(2 + tan * tan); };
    // Descentes : une par égout (au milieu, elle sert 10 m de chaque côté), une de plus tous les 20 m.
    // Avec la hauteur des murs, une longueur « Descente » ; sans, seulement leur nombre (naissances, coudes…).
    var perEave = function (eave) { return Math.max(1, Math.ceil(round(eave / 20, 6))); };
    var downpipes = function (n) {
      if (hw > 0) { lengths.push(length('downpipe', 'Descentes', hw, n)); } else { counts.downpipes = String(n); }
    };

    var surfaces = [], lengths = [], counts = {}, openings = [];
    // Une partie des pans seulement (mesure automatique) : un pan par ligne, avec ses longueurs.
    var faces = Array.isArray(p.faces) ? p.faces : null, on = {}, names = {};
    if (faces) { faces.forEach(function (f) { on[f.key] = !!f.on; names[f.key] = String(f.name || f.key); }); }
    var partial = !!faces && faces.some(function (f) { return !f.on; });
    if (kind === 'hip4' && partial) {
      // Long pans a et b, croupes c et d ; arêtiers entre un long pan et une croupe ; gouttière : un angle entre
      // deux pans voisins choisis, deux fonds par bout de gouttière.
      ['a', 'b'].forEach(function (k) { if (on[k]) { surfaces.push(pan('trapeze', 'Pan ' + names[k], L2, Math.max(0, L2 - W2), W2 / 2, 1)); } });
      ['c', 'd'].forEach(function (k) { if (on[k]) { surfaces.push(pan('triangle', 'Pan ' + names[k] + ' (croupe)', W2, null, W2 / 2, 1)); } });
      if ((on.a || on.b) && L2 - W2 > 0.005) { lengths.push(length('ridge', 'Faîtage', L2 - W2, 1)); }
      ['a', 'b', 'c', 'd'].forEach(function (k) {
        if (on[k]) { lengths.push(length('eaves', 'Égout (pan ' + names[k] + ')', k === 'a' || k === 'b' ? L2 : W2, 1)); }
      });
      var hips = 0, corners = 0, ring = ['a', 'c', 'b', 'd'];
      ring.forEach(function (k, i) {
        var next = ring[(i + 1) % 4];
        if (on[k] || on[next]) { hips++; }
        if (on[k] && on[next]) { corners++; }
      });
      if (hips) { lengths.push(length('hip', 'Arêtiers', hipLength(W2 / 2), hips)); }
      var chosen = ring.filter(function (k) { return on[k]; }).length;
      counts = { ends: String(2 * (chosen - corners)), corners: String(corners) };
      downpipes(((on.a ? 1 : 0) + (on.b ? 1 : 0)) * perEave(L2));
    } else if (kind === 'hip3' && partial) {
      // 3 pans, une partie seulement : long pans a et b (un bout en croupe, l'autre au pignon), croupe c ; les
      // arêtiers entre un long pan et la croupe ; une rive par long pan, au pignon ; la gouttière va de a à b par c.
      var ridge3 = Math.max(0, L2 - W2 / 2);
      ['a', 'b'].forEach(function (k) { if (on[k]) { surfaces.push(pan('trapeze', 'Pan ' + names[k], L2, ridge3, W2 / 2, 1)); } });
      if (on.c) { surfaces.push(pan('triangle', 'Pan ' + names.c + ' (croupe)', W2, null, W2 / 2, 1)); }
      if ((on.a || on.b) && ridge3 > 0.005) { lengths.push(length('ridge', 'Faîtage', ridge3, 1)); }
      ['a', 'b', 'c'].forEach(function (k) {
        if (on[k]) { lengths.push(length('eaves', 'Égout (pan ' + names[k] + ')', k === 'c' ? W2 : L2, 1)); }
      });
      var hips3 = (on.a || on.c ? 1 : 0) + (on.b || on.c ? 1 : 0), corners3 = (on.a && on.c ? 1 : 0) + (on.b && on.c ? 1 : 0);
      if (hips3) { lengths.push(length('hip', 'Arêtiers', hipLength(W2 / 2), hips3)); }
      ['a', 'b'].forEach(function (k) { if (on[k]) { lengths.push(length('verge', 'Rive (pan ' + names[k] + ')', W2 / 2 / cos, 1)); } });
      var chosen3 = ['a', 'b', 'c'].filter(function (k) { return on[k]; }).length;
      counts = { ends: String(2 * (chosen3 - corners3)), corners: String(corners3) };
      if ((on.a || on.b) && ridge3 > 0.005) { counts.ridge_ends = '1'; }
      downpipes(((on.a ? 1 : 0) + (on.b ? 1 : 0)) * perEave(L2));
    } else if (kind === 'hip3') {
      // 3 pans : une croupe d'un côté, un pignon de l'autre ; faîtage du pignon jusqu'aux arêtiers.
      var ridgeLen = Math.max(0, L2 - W2 / 2);
      surfaces.push(pan('trapeze', 'Long pans', L2, ridgeLen, W2 / 2, 2));
      surfaces.push(pan('triangle', 'Croupe', W2, null, W2 / 2, 1));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façades (long pans)', L, null, hw, null, 2));
        surfaces.push(wall('rect', 'wall', 'Façade (croupe)', W, null, hw, null, 1));
        surfaces.push(wall('gable', 'gable', 'Pignon', W, null, hw, hw + W / 2 * tan, 1));
      }
      if (ridgeLen > 0.005) { lengths.push(length('ridge', 'Faîtage', ridgeLen, 1)); }
      lengths.push(length('eaves', 'Égouts (long pans)', L2, 2));
      lengths.push(length('eaves', 'Égout (croupe)', W2, 1));
      lengths.push(length('hip', 'Arêtiers', hipLength(W2 / 2), 2));
      lengths.push(length('verge', 'Rives (pignon)', W2 / 2 / cos, 2));
      // Gouttière des long pans et de la croupe d'un seul tenant : 2 angles, 2 fonds (au pignon) ; un about de
      // faîtage (au pignon), une rencontre faîtage-arêtiers, un about par arêtier.
      counts = { ends: '2', corners: '2', ridge_ends: '1', hip_meets: '1', hip_ends: '2' };
      downpipes(2 * perEave(L2));
    } else if (kind === 'hip4') {
      surfaces.push(pan('trapeze', 'Long pans', L2, Math.max(0, L2 - W2), W2 / 2, 2));
      surfaces.push(pan('triangle', 'Croupes', W2, null, W2 / 2, 2));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façades (long pans)', L, null, hw, null, 2));
        surfaces.push(wall('rect', 'wall', 'Façades (croupes)', W, null, hw, null, 2));
      }
      if (L2 - W2 > 0.005) { lengths.push(length('ridge', 'Faîtage', L2 - W2, 1)); }
      lengths.push(length('eaves', 'Égouts (long pans)', L2, 2));
      lengths.push(length('eaves', 'Égouts (croupes)', W2, 2));
      lengths.push(length('hip', 'Arêtiers', hipLength(W2 / 2), 4));
      counts = { ends: '0', corners: '4' };
      // Gouttière tout autour : les descentes sur les long pans.
      downpipes(2 * perEave(L2));
    } else if (kind === 'shed') {
      // Contre un mur : débord en bas et sur les côtés, pas en haut.
      surfaces.push(pan('rect', 'Pan de toiture', L2, null, W + d, 1));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façade basse', L, null, hw, null, 1));
        surfaces.push(wall('trapeze', 'wall', 'Murs de côté', hw + W * tan, hw, W, null, 2));
      }
      lengths.push(length('eaves', 'Égout', L2, 1));
      lengths.push(length('flashing', 'Haut de pente (contre le mur)', L2, 1));
      lengths.push(length('verge', 'Rives', (W + d) / cos, 2));
      downpipes(perEave(L2));
    } else if (kind === 'lshape') {
      var wingW = W2w + 2 * d;
      surfaces.push(pan('rect', 'Pans du corps principal', L2, null, W2 / 2, 2));
      surfaces.push(pan('rect', 'Pans de l\'aile', L2w, null, wingW / 2, 2));
      if (hw > 0) {
        // Du côté de l'aile, la façade s'arrête contre elle : ce mur caché n'est pas compté.
        surfaces.push(wall('rect', 'wall', 'Façade du corps principal', L, null, hw, null, 1));
        if (L - W2w > 0.005) { surfaces.push(wall('rect', 'wall', 'Façade du corps principal, côté aile', L - W2w, null, hw, null, 1)); }
        surfaces.push(wall('gable', 'gable', 'Pignons du corps principal', W, null, hw, hw + W / 2 * tan, 2));
        surfaces.push(wall('rect', 'wall', 'Façades de l\'aile', L2w, null, hw, null, 2));
        surfaces.push(wall('gable', 'gable', 'Pignon de l\'aile', W2w, null, hw, hw + W2w / 2 * tan, 1));
      }
      lengths.push(length('ridge', 'Faîtage principal', L2, 1));
      lengths.push(length('ridge', 'Faîtage de l\'aile', L2w + wingW / 2, 1));
      lengths.push(length('eaves', 'Égouts du corps principal', 2 * L2 - wingW, 1));
      lengths.push(length('eaves', 'Égouts de l\'aile', L2w, 2));
      lengths.push(length('verge', 'Rives du corps principal', W2 / 2 / cos, 4));
      lengths.push(length('verge', 'Rives de l\'aile', wingW / 2 / cos, 2));
      lengths.push(length('valley', 'Noues', hipLength(wingW / 2), 2));
      // Abouts : les deux bouts du faîtage principal et le bout du faîtage de l'aile.
      counts = { ends: '6', corners: '2', ridge_ends: '3' };
      // Façade avant, et de chaque côté de l'aile : égout du corps principal puis de l'aile.
      downpipes(perEave(L2) + 2 * perEave(L2w + (L2 - wingW) / 2));
    } else if (kind === 'mansard') {
      // Le brisis part du bord du débord (corniche), à la hauteur des murs ; vu du dessus il est étroit : au millimètre.
      var brisisSlope = input(number(p.brisisSlope));
      var terrassonRun = W2 / 2 - brisisRun;
      var brisis = pan('rect', 'Brisis (partie raide)', L2, null, brisisRun, 2, brisisSlope, 'deg');
      brisis.h = input(brisisRun, 3);
      surfaces.push(brisis);
      surfaces.push(pan('rect', 'Terrassons (partie haute)', L2, null, terrassonRun, 2));
      lengths.push(length('ridge', 'Faîtage', L2, 1));
      lengths.push(length('eaves', 'Égouts', L2, 2));
      lengths.push(length('other', 'Lignes de bris', L2, 2));
      lengths.push(length('verge', 'Rives', brisisHeight / Math.sin(brisisAngle) + terrassonRun / cos, 4));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façades', L, null, hw, null, 2));
        // Pignons : ils suivent le toit, droits jusqu'au brisis, puis entre les deux brisis, puis la pointe sous les terrassons.
        var rising = d * Math.tan(brisisAngle);
        if (rising < brisisHeight) {
          surfaces.push(wall('rect', 'gable', 'Pignons, partie droite', W, null, hw + rising, null, 2));
          surfaces.push(wall('trapeze', 'gable', 'Pignons, entre les brisis', W, 2 * terrassonRun, brisisHeight - rising, null, 2));
          surfaces.push(wall('triangle', 'gable', 'Pignons, pointe', 2 * terrassonRun, null, terrassonRun * tan, null, 2));
        } else {
          surfaces.push(wall('gable', 'gable', 'Pignons', W, null, hw + brisisHeight + (d - brisisRun) * tan, hw + brisisHeight + terrassonRun * tan, 2));
        }
      }
      downpipes(2 * perEave(L2));
    } else if (kind === 'dormer') {
      // Lucarne : L = largeur de la façade, W = profondeur dans le toit (au sol), hf = hauteur de la façade (du toit
      // principal à l'égout de la lucarne, ou au bord de son toit). Les jouées sont des triangles (hf devant, rien au
      // fond) ; la pente du toit principal s'en déduit, et avec elle les noues et les solins des jouées.
      var hf = frontHeight, half = L / 2;
      var solin = function (tanMain) { return W * Math.sqrt(1 + tanMain * tanMain); };
      // Le toit principal sous la lucarne (au sol : L × run), retiré de ce toit : une ouverture, dans sa pente.
      var hole = function (run, tanMain) {
        openings.push({ kind: '', label: 'Sous les lucarnes (toit retiré)', w: input(L), h: input(run * Math.sqrt(1 + tanMain * tanMain)), count: String(times), surface: '' });
      };
      if (dtype === 'gable' || dtype === 'hip') {
        // 2 pans ou croupe : égouts horizontaux, ils rejoignent le toit au fond (W) ; le faîtage, plus haut, va
        // plus loin (W + e) ; les noues (noulets) vont du bout des égouts au bout du faîtage.
        var tanMain = hf / W, e = half * tan / tanMain;
        var valley = Math.sqrt(half * half + e * e + Math.pow(half * tan, 2));
        if (dtype === 'gable') {
          surfaces.push(pan('trapeze', 'Toit de lucarne', W + e, W, half, 2 * times));
          surfaces.push(wall('triangle', 'wall', 'Jouées de lucarne', W, null, hf, null, 2 * times));
          surfaces.push(wall('gable', 'wall', 'Façade de lucarne', L, null, hf, hf + half * tan, times));
          lengths.push(length('ridge', 'Faîtage de lucarne', W + e, times));
          lengths.push(length('eaves', 'Égouts de lucarne', W, 2 * times));
          lengths.push(length('verge', 'Rives de lucarne', half / cos, 2 * times));
        } else {
          // Croupe à l'avant, de même pente : le faîtage commence à une demi-largeur de la façade.
          var ridgeLength = Math.max(0, W + e - half);
          surfaces.push(pan('trapeze', 'Toit de lucarne à croupe', Math.max(W, ridgeLength), Math.min(W, ridgeLength), half, 2 * times));
          surfaces.push(pan('triangle', 'Croupe de lucarne', L, null, half, times));
          surfaces.push(wall('triangle', 'wall', 'Jouées de lucarne', W, null, hf, null, 2 * times));
          surfaces.push(wall('rect', 'wall', 'Façade de lucarne à croupe', L, null, hf, null, times));
          if (ridgeLength > 0.005) { lengths.push(length('ridge', 'Faîtage de lucarne', ridgeLength, times)); }
          lengths.push(length('hip', 'Arêtiers de lucarne', half * Math.sqrt(2 + tan * tan), 2 * times));
          lengths.push(length('eaves', 'Égout avant de lucarne', L, times));
          lengths.push(length('eaves', 'Égouts de lucarne', W, 2 * times));
        }
        lengths.push(length('valley', 'Noues de lucarne (noulets)', valley, 2 * times));
        lengths.push(length('flashing', 'Solins des jouées', solin(tanMain), 2 * times));
        hole(W + e / 2, tanMain);
      } else if (dtype === 'shed') {
        // Rampante : un pan dans le sens du toit, moins pentu ; il rejoint le toit en haut, au fond.
        surfaces.push(pan('rect', 'Toit de lucarne rampante', L, null, W, times));
        surfaces.push(wall('triangle', 'wall', 'Jouées de lucarne', W, null, hf, null, 2 * times));
        surfaces.push(wall('rect', 'wall', 'Façade de lucarne rampante', L, null, hf, null, times));
        lengths.push(length('eaves', 'Égout de lucarne rampante', L, times));
        lengths.push(length('verge', 'Rives de lucarne rampante', W / cos, 2 * times));
        lengths.push(length('flashing', 'Raccord haut de lucarne (contre le toit)', L, times));
        lengths.push(length('flashing', 'Solins des jouées', solin(tan + hf / W), 2 * times));
        hole(W, tan + hf / W);
      } else {
        // Chien-assis : un pan en pente inversée, haut devant ; l'eau descend vers le toit, au fond (noue).
        surfaces.push(pan('rect', 'Toit de chien-assis', L, null, W, times));
        surfaces.push(wall('triangle', 'wall', 'Jouées de chien-assis', W, null, hf, null, 2 * times));
        surfaces.push(wall('rect', 'wall', 'Façade de chien-assis', L, null, hf, null, times));
        lengths.push(length('ridge', 'Faîtage avant de chien-assis (bord haut)', L, times));
        lengths.push(length('verge', 'Rives de chien-assis', W / cos, 2 * times));
        lengths.push(length('valley', 'Noue arrière de chien-assis (raccord bas)', L, times));
        lengths.push(length('flashing', 'Solins des jouées', solin(hf / W - tan), 2 * times));
        hole(W, hf / W - tan);
      }
    } else if (kind === 'tower') {
      // Tour ronde : toit en cône (diamètre L au nu du mur, débord d), entière ou engagée dans la maison (aux trois
      // quarts, à moitié). Le cône s'écrit comme un triangle : base = longueur de l'égout, hauteur = rayon vu de
      // dessus ; avec la pente, c'est sa surface exacte (π × rayon × longueur de pente).
      var part = [1, 0.75, 0.5].indexOf(number(p.towerPart)) !== -1 ? number(p.towerPart) : 1;
      var Re = L / 2 + d, eaveLength = 2 * Math.PI * Re * part;
      surfaces.push(pan('triangle', 'Toit de la tour (cône)', eaveLength, null, Re, 1));
      if (hw > 0) { surfaces.push(wall('rect', 'wall', 'Mur de la tour', Math.PI * L * part, null, hw, null, 1)); }
      lengths.push(length('eaves', 'Égout de la tour (cintré)', eaveLength, 1));
      // Engagée : le cône s'arrête contre la maison, de l'égout au sommet, de chaque côté.
      if (part < 1) { lengths.push(length('flashing', 'Raccords de la tour contre la maison', Re / cos, 2)); }
      // Sommet : un épi (compté avec les rencontres d'arêtiers) ; gouttière ronde : pas de fond, sauf contre la maison.
      counts.hip_meets = '1';
      counts.ends = part < 1 ? '2' : '0';
      counts.corners = '0';
      downpipes(perEave(eaveLength));
    } else if (kind === 'gable2' && partial) {
      // 2 pans, un seul choisi : son pan, son égout, ses rives ; le faîtage (refait avec lui).
      var chosenPans = ['a', 'b'].filter(function (k) { return on[k]; });
      chosenPans.forEach(function (k) { surfaces.push(pan('rect', 'Pan ' + names[k], L2, null, W2 / 2, 1)); });
      if (chosenPans.length) { lengths.push(length('ridge', 'Faîtage', L2, 1)); }
      chosenPans.forEach(function (k) {
        lengths.push(length('eaves', 'Égout (pan ' + names[k] + ')', L2, 1));
        lengths.push(length('verge', 'Rives (pan ' + names[k] + ')', W2 / 2 / cos, 2));
      });
      downpipes(chosenPans.length * perEave(L2));
    } else {
      surfaces.push(pan('rect', 'Pans de toiture', L2, null, W2 / 2, 2));
      if (hw > 0) {
        surfaces.push(wall('rect', 'wall', 'Façades (long pans)', L, null, hw, null, 2));
        surfaces.push(wall('gable', 'gable', 'Pignons', W, null, hw, hw + W / 2 * tan, 2));
      }
      lengths.push(length('ridge', 'Faîtage', L2, 1));
      lengths.push(length('eaves', 'Égouts', L2, 2));
      lengths.push(length('verge', 'Rives', W2 / 2 / cos, 4));
      downpipes(2 * perEave(L2));
    }
    return { surfaces: surfaces, lengths: lengths, counts: counts, openings: openings, problems: [] };
  }

  // ---------- Dictée : « douze virgule cinq », « 3 fois 4 » → « 12,5 », « 3*4 » ----------
  var WORDS = {
    'zéro': 0, 'zero': 0, 'un': 1, 'une': 1, 'deux': 2, 'trois': 3, 'quatre': 4, 'cinq': 5, 'six': 6, 'sept': 7, 'huit': 8, 'neuf': 9,
    'dix': 10, 'onze': 11, 'douze': 12, 'treize': 13, 'quatorze': 14, 'quinze': 15, 'seize': 16, 'vingt': 20, 'trente': 30,
    'quarante': 40, 'cinquante': 50, 'soixante': 60
  };
  function spoken(text) {
    var t = String(text || '').toLowerCase().replace(/(\d)\s+(\d{3})\b/g, '$1$2');
    t = t.replace(/\b(fois|multiplié par|x)\b/g, '*').replace(/\b(plus)\b/g, '+').replace(/\b(moins)\b/g, '-').replace(/\b(divisé par|sur)\b/g, '/');
    t = t.replace(/\b(virgule|point)\b/g, ',');
    t = t.replace(/[a-zéèêàùç-]+/g, function (word) {
      if (has(WORDS, word)) { return String(WORDS[word]); }
      var parts = word.split('-');
      if (parts.length > 1 && parts.every(function (w) { return has(WORDS, w) || w === 'et'; })) {
        return String(parts.reduce(function (sum, w) { return sum + (WORDS[w] || 0); }, 0));
      }
      return word;
    });
    // « 4 mètres 20 » : 4,20 m.
    t = t.replace(/(\d+)\s*(?:mètres?|m)\s+(\d{1,2})(?!\d)/g, function (all, metres, cm) { return metres + ',' + (cm.length === 1 ? '0' + cm : cm); });
    t = t.replace(/\b(mètres?|m|centimètres?|cm)\b/g, '');
    t = t.replace(/\s*,\s*/g, ',').replace(/\s*([+*/-])\s*/g, '$1').replace(/\s+/g, '');
    return t;
  }

  // ---------- Vue aérienne : surface et longueurs d'un contour (latitude, longitude) ----------
  function polygon(points) {
    if (!points || points.length < 2) { return { area: 0, perimeter: 0, edges: [] }; }
    var R = 6371008.8, lat0 = 0;
    points.forEach(function (p) { lat0 += p[0]; });
    lat0 = lat0 / points.length * Math.PI / 180;
    var xy = points.map(function (p) { return [R * p[1] * Math.PI / 180 * Math.cos(lat0), R * p[0] * Math.PI / 180]; });
    var area = 0, edges = [];
    for (var i = 0; i < xy.length; i++) {
      var j = (i + 1) % xy.length;
      area += xy[i][0] * xy[j][1] - xy[j][0] * xy[i][1];
      if (xy.length > 2 || i === 0) { edges.push(Math.sqrt(Math.pow(xy[j][0] - xy[i][0], 2) + Math.pow(xy[j][1] - xy[i][1], 2))); }
    }
    return {
      area: xy.length > 2 ? round(Math.abs(area) / 2) : 0,
      perimeter: round(edges.reduce(function (s, e) { return s + e; }, 0)),
      edges: edges.map(function (e) { return round(e); })
    };
  }

  return {
    number: number, isExpression: isExpression, round: round, format: format, input: input,
    calculate: calculate, countsOf: countsOf, roofTemplate: roofTemplate, spoken: spoken, polygon: polygon
  };
}));

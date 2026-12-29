// Mesure automatique (vue aérienne) : contour du bâtiment (BD TOPO de l'IGN) et relevé laser LiDAR HD
// de l'IGN (hauteur du dessus des toits et du sol, un point tous les 50 cm). Trouve les pans et leur
// pente, le débord du toit, la hauteur des murs, les pignons et les murs collés au voisin, puis prépare
// les lignes du métré (modèle de toiture, ou un pan par ligne si le toit est découpé).
// Sans dépendance : utilisable dans la page (window.RoofAuto) et dans Node (tests).
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(); } else { root.RoofAuto = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  var R = 6371008.8;
  var DEG = Math.PI / 180;
  var PIXEL = 0.5;       // taille visée d'un point du relevé (m)
  var MARGIN = 3;        // marge autour du bâtiment (m)
  var MAX_PIXELS = 360;  // côté maximum de la grille demandée
  var ROOF_ABOVE = 1.2;  // un point de toit est au moins à 1,2 m au-dessus du sol
  // Le relevé voit le bord des toits environ 40 cm trop loin (largeur du faisceau laser, point le plus haut de chaque case,
  // sol absent contre les murs) : écart étalonné sur les points laser bruts de vraies maisons et de toits plats sans débord.
  var EDGE_SPREAD = 0.4;
  var LAYERS = {
    surface: 'IGNF_LIDAR-HD_MNS_ELEVATION.ELEVATIONGRIDCOVERAGE.LAMB93',
    ground: 'IGNF_LIDAR-HD_MNT_ELEVATION.ELEVATIONGRIDCOVERAGE.LAMB93'
  };
  var KINDS = {
    gable2: 'Toit à 2 pans', hip3: 'Toit à 3 pans (une croupe)', hip4: 'Toit à 4 pans (croupes)', shed: 'Toit à 1 pan (appentis)',
    flat: 'Toit plat', complex: 'Toit à plusieurs pans', tower: 'Tour ronde (toit en cône)'
  };
  var COMPASS = ['nord', 'nord-est', 'est', 'sud-est', 'sud', 'sud-ouest', 'ouest', 'nord-ouest'];

  function round(x, d) { var f = Math.pow(10, d === undefined ? 2 : d); return Math.round(x * f) / f; }
  function num(v) { var x = Number(v); return isFinite(x) ? x : NaN; }
  // Direction (vecteur est, nord) → « sud-ouest »…
  function compass(vx, vy) { var deg = Math.atan2(vx, vy) / DEG; return COMPASS[Math.round((deg + 360) % 360 / 45) % 8]; }
  function sorted(values) { return values.slice().sort(function (a, b) { return a - b; }); }
  function quantile(values, p) {
    if (!values.length) { return NaN; }
    var s = sorted(values), at = (s.length - 1) * p, lo = Math.floor(at);
    return lo + 1 < s.length ? s[lo] + (s[lo + 1] - s[lo]) * (at - lo) : s[lo];
  }

  // ---------- Adresses des services de l'IGN ----------

  function box(south, west, north, east) {
    return [south, west, north, east].map(function (v) { return v.toFixed(7); }).join(',');
  }
  // Bâtiments autour d'un point (rayon en mètres), BD TOPO en GeoJSON.
  function buildingsUrl(base, lat, lon, radius) {
    var dLat = (radius || 30) / (R * DEG), dLon = dLat / Math.cos(lat * DEG);
    return base + '?SERVICE=WFS&VERSION=2.0.0&REQUEST=GetFeature&TYPENAMES=BDTOPO_V3:batiment&OUTPUTFORMAT=application/json'
      + '&SRSNAME=EPSG:4326&COUNT=100&BBOX=' + box(lat - dLat, lon - dLon, lat + dLat, lon + dLon) + ',urn:ogc:def:crs:EPSG::4326';
  }
  // Relevé laser sur le cadre du bâtiment : grille brute (flottants 32 bits, ligne du haut au nord).
  function gridUrl(base, layer, fr) {
    return base + '?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap&LAYERS=' + (LAYERS[layer] || layer) + '&STYLES=&CRS=EPSG:4326'
      + '&BBOX=' + box(fr.south, fr.west, fr.north, fr.east) + '&WIDTH=' + fr.w + '&HEIGHT=' + fr.h + '&FORMAT=image/x-bil;bits=32';
  }
  // Réponse du relevé → Float32Array (NaN là où il n'y a pas de mesure), ou null.
  function grid(buffer, w, h) {
    if (!buffer || buffer.byteLength !== w * h * 4) { return null; }
    var view = new DataView(buffer), out = new Float32Array(w * h), valid = 0;
    for (var i = 0; i < w * h; i++) {
      var v = view.getFloat32(i * 4, true);
      if (v > -500 && v < 9000) { valid++; } else { v = NaN; }
      out[i] = v;
    }
    return valid ? out : null;
  }

  // ---------- Géométrie (mètres : x vers l'est, y vers le nord) ----------

  function signedArea(ring) {
    var a = 0;
    for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) { a += ring[j][0] * ring[i][1] - ring[i][0] * ring[j][1]; }
    return a / 2;
  }
  function dist(p, q) { return Math.sqrt((p[0] - q[0]) * (p[0] - q[0]) + (p[1] - q[1]) * (p[1] - q[1])); }
  function inside(x, y, rings) {
    var c = false;
    for (var k = 0; k < rings.length; k++) {
      var ring = rings[k];
      for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) {
        var xi = ring[i][0], yi = ring[i][1], xj = ring[j][0], yj = ring[j][1];
        if ((yi > y) !== (yj > y) && x < (xj - xi) * (y - yi) / (yj - yi) + xi) { c = !c; }
      }
    }
    return c;
  }
  function segDist(x, y, a, b) {
    var dx = b[0] - a[0], dy = b[1] - a[1], l2 = dx * dx + dy * dy;
    var t = l2 > 0 ? Math.max(0, Math.min(1, ((x - a[0]) * dx + (y - a[1]) * dy) / l2)) : 0;
    var ex = a[0] + t * dx - x, ey = a[1] + t * dy - y;
    return Math.sqrt(ex * ex + ey * ey);
  }
  function ringDist(x, y, ring) {
    var d = Infinity;
    for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) { d = Math.min(d, segDist(x, y, ring[j], ring[i])); }
    return d;
  }
  // Contour sans point en double, sans petits décrochements (< 25 cm) ni coins presque plats (< 8°),
  // tourné dans le sens inverse des aiguilles d'une montre (l'extérieur est à droite de chaque côté).
  function simplify(ring) {
    var pts = ring.slice();
    if (pts.length > 1 && dist(pts[0], pts[pts.length - 1]) < 1e-6) { pts.pop(); }
    var changed = true;
    while (changed && pts.length > 3) {
      changed = false;
      for (var i = 0; i < pts.length && pts.length > 3; i++) {
        var a = pts[(i - 1 + pts.length) % pts.length], b = pts[i], c = pts[(i + 1) % pts.length];
        var t1 = Math.atan2(b[1] - a[1], b[0] - a[0]), t2 = Math.atan2(c[1] - b[1], c[0] - b[0]);
        var turn = Math.abs(((t2 - t1) + 3 * Math.PI) % (2 * Math.PI) - Math.PI);
        if (dist(a, b) < 0.25 || turn < 8 * DEG) { pts.splice(i, 1); changed = true; i--; }
      }
    }
    return signedArea(pts) < 0 ? pts.reverse() : pts;
  }
  // Plus petit rectangle orienté autour du contour : longueur L ≥ largeur W, direction de L.
  // Cercle passant au mieux par des points (moindres carrés) : centre, rayon, plus grand écart au cercle.
  function circleOf(pts) {
    var n = pts.length, mx = 0, my = 0;
    pts.forEach(function (p) { mx += p[0] / n; my += p[1] / n; });
    var suu = 0, svv = 0, suv = 0, b1 = 0, b2 = 0;
    pts.forEach(function (p) {
      var u = p[0] - mx, v = p[1] - my;
      suu += u * u; svv += v * v; suv += u * v; b1 += (u * u * u + u * v * v) / 2; b2 += (v * v * v + v * u * u) / 2;
    });
    var det = suu * svv - suv * suv;
    if (Math.abs(det) < 1e-9) { return null; }
    var cx = mx + (b1 * svv - b2 * suv) / det, cy = my + (suu * b2 - suv * b1) / det;
    var rs = pts.map(function (p) { return Math.sqrt((p[0] - cx) * (p[0] - cx) + (p[1] - cy) * (p[1] - cy)); });
    var r = rs.reduce(function (s, x) { return s + x; }, 0) / n;
    return { cx: cx, cy: cy, r: r, err: Math.max.apply(null, rs.map(function (x) { return Math.abs(x - r); })) };
  }

  // Tour ronde : contour en cercle (10 sommets au moins, rayon de 1 à 12 m), entier, aux trois quarts ou à moitié
  // contre la maison ; toit en cône : le relevé descend régulièrement du centre vers le bord (pente de 15 à 75°).
  // ring : contour complet ; roof : points du toit ; z : relevé. Rend { cx, cy, r, part, slope } ou null.
  function towerOf(ring, footprint, roof, z, X, Y, w) {
    if (ring.length < 10) { return null; }
    // Les sommets hors du cercle (3 au plus : le coin de la maison d'une tour engagée) sont écartés.
    var pts = ring.slice(), fit = circleOf(pts);
    for (var drop = 0; drop < 3 && fit && fit.err > Math.max(0.3, fit.r * 0.08); drop++) {
      var worst = 0, far = -1;
      pts.forEach(function (p, k) { var e = Math.abs(Math.sqrt((p[0] - fit.cx) * (p[0] - fit.cx) + (p[1] - fit.cy) * (p[1] - fit.cy)) - fit.r); if (e > far) { far = e; worst = k; } });
      pts.splice(worst, 1);
      fit = circleOf(pts);
    }
    if (!fit || fit.r < 1 || fit.r > 12 || fit.err > Math.max(0.3, fit.r * 0.08)) { return null; }
    var share = footprint / (Math.PI * fit.r * fit.r);
    var part = [1, 0.75, 0.5].filter(function (q) { return Math.abs(share - q) <= 0.12; })[0];
    if (!part) { return null; }
    var best = coneIn(fit, roof, z, X, Y, w);
    if (!best || !(best.slope >= 15 && best.slope <= 75) || best.r2 < 0.6) { return null; }
    // eave : hauteur du cône au droit du mur (relevé).
    return { cx: best.cx, cy: best.cy, r: fit.r, part: part, slope: best.slope, eave: best.eave };
  }

  // Cône dans le cercle fit (cx, cy, r) : la hauteur baisse régulièrement avec la distance à son sommet, tout autour.
  // Le contour du cadastre est souvent décalé d'un mètre du relevé : on essaie le centre du cercle et le sommet du
  // relevé (le plus haut, une fois lissé sur 3 × 3 points : pas une antenne ni une branche), et on garde le meilleur.
  // Rend { cx, cy, slope, r2, eave (hauteur au droit du mur) } ou null.
  function coneIn(fit, roof, z, X, Y, w) {
    var xy = function (i) { return [X(i % w), Y(Math.floor(i / w))]; };
    var apex = null, apexZ = -Infinity;
    roof.forEach(function (i) {
      var q = xy(i);
      if ((q[0] - fit.cx) * (q[0] - fit.cx) + (q[1] - fit.cy) * (q[1] - fit.cy) > fit.r * fit.r) { return; }
      var around = [];
      for (var dr = -1; dr <= 1; dr++) { for (var dc = -1; dc <= 1; dc++) { var v = z[i + dr * w + dc]; if (!isNaN(v)) { around.push(v); } } }
      var m = around.length >= 5 ? quantile(around, 0.5) : NaN;
      if (m > apexZ) { apexZ = m; apex = q; }
    });
    var cone = function (cx, cy) {
      var rs = [], hs = [];
      roof.forEach(function (i) {
        var q = xy(i), r = Math.sqrt((q[0] - cx) * (q[0] - cx) + (q[1] - cy) * (q[1] - cy));
        if (r <= fit.r * 0.95 && !isNaN(z[i])) { rs.push(r); hs.push(z[i]); }
      });
      if (rs.length < 12) { return null; }
      var n = rs.length, mr = rs.reduce(function (s, x) { return s + x; }, 0) / n, mh = hs.reduce(function (s, x) { return s + x; }, 0) / n;
      var srr = 0, srh = 0, shh = 0;
      rs.forEach(function (r, k) { srr += (r - mr) * (r - mr); srh += (r - mr) * (hs[k] - mh); shh += (hs[k] - mh) * (hs[k] - mh); });
      if (!(srr > 0) || !(shh > 0)) { return null; }
      var b = srh / srr;
      return { cx: cx, cy: cy, slope: Math.atan(-b) / DEG, r2: srh * srh / (srr * shh), eave: mh + b * (fit.r - mr) };
    };
    var best = cone(fit.cx, fit.cy);
    if (apex && Math.sqrt((apex[0] - fit.cx) * (apex[0] - fit.cx) + (apex[1] - fit.cy) * (apex[1] - fit.cy)) <= Math.max(1.5, fit.r * 0.6)) {
      var atApex = cone(apex[0], apex[1]);
      if (atApex && (!best || atApex.r2 > best.r2)) { best = atApex; }
    }
    return best;
  }

  // Tours rondes dans le contour d'une maison : un arc de cercle (6 sommets au moins, côtés courts et réguliers qui
  // tournent dans le même sens, rayon de 1 à 6 m, sur 150° et plus) et, dedans, un cône dans le relevé (pente de 20 à
  // 75°). Rend [{ cx, cy, r, part (3/4 ou 1/2 hors de la maison), slope, eave }].
  function turretsOf(ring, roof, z, X, Y, w) {
    var n = ring.length, found = [], used = new Uint8Array(n), area = Math.abs(signedArea(ring));
    if (n < 8) { return found; }
    for (var i = 0; i < n; i++) {
      if (used[i]) { continue; }
      var best = null;
      for (var len = 6; len <= Math.min(n - 1, 48); len++) {
        var pts = [];
        for (var k = 0; k < len; k++) { pts.push(ring[(i + k) % n]); }
        var fit = circleOf(pts);
        if (!fit || fit.r < 1 || fit.r > 6 || fit.err > Math.max(0.15, fit.r * 0.06)) { break; }
        var steps = [];
        for (var j = 1; j < len; j++) {
          var d = Math.atan2(pts[j][1] - fit.cy, pts[j][0] - fit.cx) - Math.atan2(pts[j - 1][1] - fit.cy, pts[j - 1][0] - fit.cx);
          while (d > Math.PI) { d -= 2 * Math.PI; }
          while (d < -Math.PI) { d += 2 * Math.PI; }
          steps.push(d);
        }
        if (!steps.every(function (x) { return x * steps[0] > 0 && Math.abs(x) >= 5 * DEG && Math.abs(x) <= 50 * DEG; })) { break; }
        var span = Math.abs(steps.reduce(function (a, x) { return a + x; }, 0)) / DEG;
        if (span >= 150) { best = { fit: fit, len: len, span: span, arc: pts.slice() }; }
      }
      // Le contour entier en arc (tour octogonale, rotonde) : ce n'est pas une tourelle accolée à une maison.
      if (!best || area < 2.5 * Math.PI * best.fit.r * best.fit.r) { continue; }
      for (var u = 0; u < best.len; u++) { used[(i + u) % n] = 1; }
      var c = coneIn(best.fit, roof, z, X, Y, w);
      if (!c || !(c.slope >= 20 && c.slope <= 75) || c.r2 < 0.55) { continue; }
      found.push({ cx: c.cx, cy: c.cy, r: best.fit.r, part: best.span >= 300 ? 1 : (best.span >= 225 ? 0.75 : 0.5), slope: c.slope, eave: c.eave, arc: best.arc });
    }
    return found;
  }

  // Contour de la maison sans l'arc de ses tourelles : les deux murs qui y arrivent sont prolongés jusqu'à leur coin
  // (tourelle d'angle), ou l'arc est remplacé par le mur droit (tourelle contre une façade). hidden : n° des côtés
  // derrière une tourelle (ni façade ni égout). null si aucun arc n'est retrouvé.
  function houseWithout(ring, turrets) {
    var pts = ring.slice(), behind = pts.map(function () { return false; }), changed = false;
    turrets.forEach(function (t) {
      // Sommets du contour qui sont ceux de l'arc du mur de la tourelle (le contour simplifié en garde une partie).
      var n = pts.length, on = pts.map(function (p) { return t.arc.some(function (q) { return dist(p, q) < 1e-6; }); });
      var start = on.indexOf(false);
      if (start === -1) { return; }
      // Plus longue suite de sommets sur le cercle (en tournant à partir d'un sommet qui n'y est pas).
      var best = null, run = null;
      for (var k = 1; k <= n; k++) {
        var i = (start + k) % n;
        if (on[i] && k < n) {
          if (!run) { run = { from: i, len: 0 }; }
          run.len++;
        } else if (run) {
          if (!best || run.len > best.len) { best = run; }
          run = null;
        }
      }
      if (!best || best.len < 3 || best.len > n - 2) { return; }
      var ia = best.from, ib = (best.from + best.len - 1) % n;
      var A = pts[ia], B = pts[ib], P = pts[(ia - 1 + n) % n], N = pts[(ib + 1) % n];
      var d1 = [A[0] - P[0], A[1] - P[1]], d2 = [N[0] - B[0], N[1] - B[1]], cross = d1[0] * d2[1] - d1[1] * d2[0];
      var corner = null;
      if (Math.abs(cross) > 0.2 * Math.sqrt(d1[0] * d1[0] + d1[1] * d1[1]) * Math.sqrt(d2[0] * d2[0] + d2[1] * d2[1])) {
        var u = ((B[0] - A[0]) * d2[1] - (B[1] - A[1]) * d2[0]) / cross, C = [A[0] + u * d1[0], A[1] + u * d1[1]];
        if (u > 0 && dist(C, A) <= 2.2 * t.r && dist(C, B) <= 2.2 * t.r) { corner = C; }
      }
      // Nouveau contour : B, N … P, A, (coin) ; les côtés A → coin → B (ou A → B) sont derrière la tourelle.
      var next = [B], flags = [behind[ib]];
      for (var q = (ib + 1) % n; q !== ia; q = (q + 1) % n) { next.push(pts[q]); flags.push(behind[q]); }
      next.push(A);
      flags.push(true);
      if (corner) { next.push(corner); flags.push(true); }
      pts = next;
      behind = flags;
      changed = true;
    });
    if (!changed || pts.length < 3 || signedArea(pts) <= 0) { return null; }
    // Murs visibles dans le prolongement d'un mur caché (le reste d'un pignon ou d'un long pan).
    var n2 = pts.length, partial = [];
    var unit = function (k) { var a = pts[k], b = pts[(k + 1) % n2], l = dist(a, b) || 1; return [(b[0] - a[0]) / l, (b[1] - a[1]) / l]; };
    behind.forEach(function (b, k) {
      if (b) { return; }
      [(k - 1 + n2) % n2, (k + 1) % n2].forEach(function (j) {
        var u = unit(k), v = unit(j);
        if (behind[j] && Math.abs(u[0] * v[1] - u[1] * v[0]) < 0.1 && partial.indexOf(k) === -1) { partial.push(k); }
      });
    });
    return { ring: pts, partial: partial, hidden: behind.map(function (b, k) { return b ? k : -1; }).filter(function (k) { return k >= 0; }) };
  }

  // Aire sous un pignon : ∫ max(0, half − |s|) ds de s0 à s1 (s : position en travers, depuis le milieu du pignon).
  function tentArea(s0, s1, half) {
    var F = function (x) { x = Math.max(-half, Math.min(half, x)); return x < 0 ? half * x + x * x / 2 : half * x - x * x / 2; };
    return Math.abs(F(Math.max(s0, s1)) - F(Math.min(s0, s1)));
  }

  function minRect(pts) {
    var best = null;
    for (var i = 0; i < pts.length; i++) {
      var a = pts[i], b = pts[(i + 1) % pts.length], len = dist(a, b);
      if (len < 1e-6) { continue; }
      var ux = (b[0] - a[0]) / len, uy = (b[1] - a[1]) / len;
      var e1 = extent(pts, ux, uy), e2 = extent(pts, -uy, ux);
      if (!best || e1 * e2 < best.area) {
        best = e1 >= e2 ? { area: e1 * e2, L: e1, W: e2, dir: [ux, uy] } : { area: e1 * e2, L: e2, W: e1, dir: [-uy, ux] };
      }
    }
    return best || { area: 0, L: 0, W: 0, dir: [1, 0] };
  }
  function extent(pts, ux, uy) {
    var lo = Infinity, hi = -Infinity;
    pts.forEach(function (p) { var t = p[0] * ux + p[1] * uy; lo = Math.min(lo, t); hi = Math.max(hi, t); });
    return pts.length ? hi - lo : 0;
  }

  // ---------- Bâtiments de la BD TOPO ----------

  // GeoJSON → bâtiments { rings: [[lat, lon]…] (contour, puis cours intérieures), area, props }.
  // L'ordre des coordonnées (lon, lat ou lat, lon) est celui qui tombe près du point cherché.
  function buildings(json, lat, lon) {
    var list = [];
    var features = json && json.features ? json.features : [];
    var swap = null;
    features.forEach(function (f, n) {
      var g = f && f.geometry;
      var polys = !g ? [] : g.type === 'Polygon' ? [g.coordinates] : g.type === 'MultiPolygon' ? g.coordinates : [];
      polys.forEach(function (poly, part) {
        if (!poly || !poly[0] || poly[0].length < 4) { return; }
        if (swap === null) {
          var c = poly[0][0];
          swap = Math.abs(c[0] - lat) + Math.abs(c[1] - lon) < Math.abs(c[1] - lat) + Math.abs(c[0] - lon);
        }
        var rings = poly.map(function (ring) { return ring.map(function (c) { return swap ? [c[0], c[1]] : [c[1], c[0]]; }); });
        list.push({ id: String(f.id || n) + '/' + part, rings: rings, props: f.properties || {} });
      });
    });
    return list;
  }

  // Bâtiment sous le point (le plus petit s'il y en a plusieurs), sinon le plus proche à moins de 15 m.
  function pick(list, lat, lon) {
    var kLat = R * DEG, kLon = kLat * Math.cos(lat * DEG);
    var best = null, bestD = 15, bestArea = Infinity;
    list.forEach(function (b) {
      var rings = b.rings.map(function (ring) { return ring.map(function (p) { return [(p[1] - lon) * kLon, (p[0] - lat) * kLat]; }); });
      var area = Math.abs(signedArea(rings[0]));
      if (inside(0, 0, rings)) {
        if (bestD > 0 || area < bestArea) { best = b; bestD = 0; bestArea = area; }
      } else if (bestD > 0) {
        var d = ringDist(0, 0, rings[0]);
        if (d < bestD) { best = b; bestD = d; }
      }
    });
    return best;
  }

  // Cadre de calcul du bâtiment : contour en mètres, voisins, grille du relevé demandée.
  function frame(building, all) {
    var outer = building.rings[0];
    var lat0 = 0, lon0 = 0;
    outer.forEach(function (p) { lat0 += p[0]; lon0 += p[1]; });
    lat0 /= outer.length;
    lon0 /= outer.length;
    var kLat = R * DEG, kLon = kLat * Math.cos(lat0 * DEG);
    var local = function (p) { return [(p[1] - lon0) * kLon, (p[0] - lat0) * kLat]; };
    var full = outer.map(local);
    var ring = simplify(full);
    var holes = building.rings.slice(1).map(function (r) { return r.map(local); });
    var xs = ring.map(function (p) { return p[0]; }), ys = ring.map(function (p) { return p[1]; });
    var xmin = Math.min.apply(null, xs) - MARGIN, xmax = Math.max.apply(null, xs) + MARGIN;
    var ymin = Math.min.apply(null, ys) - MARGIN, ymax = Math.max.apply(null, ys) + MARGIN;
    var w = Math.max(8, Math.min(MAX_PIXELS, Math.ceil((xmax - xmin) / PIXEL)));
    var h = Math.max(8, Math.min(MAX_PIXELS, Math.ceil((ymax - ymin) / PIXEL)));
    // Voisins qui touchent presque le cadre : murs mitoyens, débord à ne pas compter chez eux.
    var neighbours = (all || []).filter(function (b) { return b !== building && b.id !== building.id; }).map(function (b) {
      return b.rings[0].map(local);
    }).filter(function (r) {
      return r.some(function (p) { return p[0] > xmin - 2 && p[0] < xmax + 2 && p[1] > ymin - 2 && p[1] < ymax + 2; });
    });
    return {
      lat0: lat0, lon0: lon0, kLat: kLat, kLon: kLon,
      outer: ring, outerFull: full, holes: holes, neighbours: neighbours, props: building.props || {},
      latlngs: outer.slice(0, outer.length > 1 && outer[0][0] === outer[outer.length - 1][0] && outer[0][1] === outer[outer.length - 1][1] ? -1 : outer.length),
      xmin: xmin, xmax: xmax, ymin: ymin, ymax: ymax, w: w, h: h, px: (xmax - xmin) / w, py: (ymax - ymin) / h,
      south: lat0 + ymin / kLat, north: lat0 + ymax / kLat, west: lon0 + xmin / kLon, east: lon0 + xmax / kLon
    };
  }

  // ---------- Pans : regroupement des directions du toit ----------

  function normalize(v) { var l = Math.sqrt(v[0] * v[0] + v[1] * v[1] + v[2] * v[2]) || 1; return [v[0] / l, v[1] / l, v[2] / l]; }
  function dot(a, b) { return a[0] * b[0] + a[1] * b[1] + a[2] * b[2]; }

  // Départs : direction la plus fréquente, puis les directions fréquentes les plus éloignées.
  function seeds(vecs, k) {
    var bins = [];
    for (var b = 0; b < 72; b++) { bins.push({ sum: [0, 0, 0], n: 0 }); }
    vecs.forEach(function (v) {
      var slope = Math.acos(Math.min(1, v[2])) / DEG;
      var aspect = (Math.atan2(v[0], v[1]) / DEG + 360) % 360;
      var bin = Math.floor(aspect / 10) % 36 + (slope >= 30 ? 36 : 0);
      bins[bin].sum[0] += v[0]; bins[bin].sum[1] += v[1]; bins[bin].sum[2] += v[2]; bins[bin].n++;
    });
    var minCount = Math.max(3, vecs.length * 0.02);
    var cands = bins.filter(function (x) { return x.n >= minCount; }).map(function (x) { return { v: normalize(x.sum), n: x.n }; });
    if (!cands.length) { cands = [{ v: normalize(vecs.reduce(function (s, v) { return [s[0] + v[0], s[1] + v[1], s[2] + v[2]]; }, [0, 0, 0])), n: vecs.length }]; }
    cands.sort(function (x, y) { return y.n - x.n; });
    var out = [cands[0].v];
    while (out.length < k) {
      var far = null, farD = -1;
      cands.forEach(function (c) {
        var d = Math.min.apply(null, out.map(function (s) { return 1 - dot(c.v, s); }));
        if (d > farD) { far = c; farD = d; }
      });
      if (!far || farD < 0.005) { break; }
      out.push(far.v);
    }
    return out;
  }

  function kmeans(vecs, init) {
    var cents = init.map(function (c) { return c.slice(); }), assign = new Int16Array(vecs.length).fill(-1), sizes = [];
    for (var it = 0; it < 30; it++) {
      var moved = false, sums = cents.map(function () { return [0, 0, 0]; });
      sizes = cents.map(function () { return 0; });
      for (var i = 0; i < vecs.length; i++) {
        var best = 0, bestDot = -2;
        for (var j = 0; j < cents.length; j++) { var d = dot(vecs[i], cents[j]); if (d > bestDot) { bestDot = d; best = j; } }
        if (assign[i] !== best) { moved = true; assign[i] = best; }
        sums[best][0] += vecs[i][0]; sums[best][1] += vecs[i][1]; sums[best][2] += vecs[i][2];
        sizes[best]++;
      }
      cents = sums.map(function (s, j) { return sizes[j] ? normalize(s) : cents[j]; });
      if (!moved) { break; }
    }
    var inertia = 0;
    for (var m = 0; m < vecs.length; m++) { inertia += 2 - 2 * dot(vecs[m], cents[assign[m]]); }
    return { cents: cents, sizes: sizes, assign: assign, inertia: inertia };
  }

  // Nombre de pans : on essaie de 1 à 6 groupes et on garde celui qui donne le plus de vrais pans (6 % des points
  // au moins, à plus de 12° les uns des autres), si les directions du toit en sont nettement mieux expliquées. On
  // ne s'arrête pas au premier essai moins bon : sur un toit peu pentu en tuiles (relevé bruité), une seule croupe
  // explique peu, les deux ensemble beaucoup.
  // whole(r, j) : le groupe j est-il un pan d'un seul tenant sur le toit (les joues de plusieurs lucarnes, des
  // points épars, non) ?
  function clusters(vecs, whole, cautious) {
    if (vecs.length < 12) { return null; }
    var real = function (r) {
      var big = [];
      r.cents.forEach(function (c, j) { if (r.sizes[j] >= vecs.length * 0.06 && (!whole || whole(r, j))) { big.push(c); } });
      for (var i = 0; i < big.length; i++) {
        for (var j = i + 1; j < big.length; j++) { if (dot(big[i], big[j]) >= Math.cos(12 * DEG)) { return 0; } }
      }
      return big.length;
    };
    var best = kmeans(vecs, seeds(vecs, 1)), bestReal = 1;
    for (var k = 2; k <= 6; k++) {
      // Directions déjà bien expliquées (bruit du relevé ≈ 4 à 6°) : on s'arrête.
      if (best.inertia / vecs.length < 0.012) { break; }
      var init = seeds(vecs, k);
      if (init.length < k) { break; }
      var next = kmeans(vecs, init), n = real(next);
      if (cautious) {
        // Prudent : un groupe de plus seulement s'il explique nettement mieux (on s'arrête au premier qui n'aide pas).
        if (next.inertia < best.inertia * 0.6) { best = next; } else { break; }
      } else if (n > bestReal && next.inertia < best.inertia * 0.85) { best = next; bestReal = n; }
    }
    return best;
  }

  // ---------- Analyse d'un bâtiment ----------

  function analyse(fr, mns, mnt) {
    var w = fr.w, h = fr.h, px = fr.px, py = fr.py, n = w * h;
    var props = fr.props || {};
    var outer = fr.outer, rings = [outer].concat(fr.holes || []);
    var nbs = (fr.neighbours || []).map(function (r) {
      var xs = r.map(function (p) { return p[0]; }), ys = r.map(function (p) { return p[1]; });
      return { ring: r, x0: Math.min.apply(null, xs), x1: Math.max.apply(null, xs), y0: Math.min.apply(null, ys), y1: Math.max.apply(null, ys) };
    });
    var inNeighbour = function (x, y) {
      for (var i = 0; i < nbs.length; i++) {
        var b = nbs[i];
        if (x >= b.x0 && x <= b.x1 && y >= b.y0 && y <= b.y1 && inside(x, y, [b.ring])) { return true; }
      }
      return false;
    };
    var X = function (c) { return fr.xmin + (c + 0.5) * px; };
    var Y = function (r) { return fr.ymax - (r + 0.5) * py; };
    var latlng = function (p) { return [round(fr.lat0 + p[1] / fr.kLat, 7), round(fr.lon0 + p[0] / fr.kLon, 7)]; };
    var geo = { w: w, h: h, px: px, py: py, X: X, Y: Y, xmin: fr.xmin, ymax: fr.ymax, z: mns, latlng: latlng };
    var at = function (g, x, y) {
      if (!g) { return NaN; }
      var c = Math.floor((x - fr.xmin) / px), r = Math.floor((fr.ymax - y) / py);
      return c < 0 || r < 0 || c >= w || r >= h ? NaN : g[r * w + c];
    };

    var footprint = Math.abs(signedArea(fr.outerFull || outer));
    var rect = minRect(outer);
    var rectangularity = rect.L * rect.W > 0 ? footprint / (rect.L * rect.W) : 0;
    var warnings = [];

    // Pixels dans le contour, et leur distance au bord.
    var edgeDist = new Float32Array(n), insideList = [];
    for (var r = 0; r < h; r++) {
      for (var c = 0; c < w; c++) {
        var x = X(c), y = Y(r), i = r * w + c;
        if (inside(x, y, rings)) {
          var d = Infinity;
          rings.forEach(function (ring) { d = Math.min(d, ringDist(x, y, ring)); });
          edgeDist[i] = d;
          insideList.push(i);
        }
      }
    }

    // Sol : relevé laser du sol sous le bâtiment, sinon BD TOPO.
    var groundVals = [];
    insideList.forEach(function (i) { if (mnt && !isNaN(mnt[i])) { groundVals.push(mnt[i]); } });
    var ground = groundVals.length >= insideList.length * 0.5 ? quantile(groundVals, 0.5) : num(props.altitude_minimale_sol);

    var validInside = 0;
    insideList.forEach(function (i) { if (mns && !isNaN(mns[i])) { validInside++; } });
    var lidar = !!mns && insideList.length >= 12 && validInside >= insideList.length * 0.6 && isFinite(ground);

    // Murs : chaque côté du contour, avec la part collée à un bâtiment voisin.
    var edgesOf = function (ring, hidden) {
      return ring.map(function (a, k) {
      var b = ring[(k + 1) % ring.length], len = dist(a, b);
      var dir = [(b[0] - a[0]) / len, (b[1] - a[1]) / len], out = [dir[1], -dir[0]];
      var steps = Math.max(1, Math.floor((len - 0.6) / 0.5) + 1), shared = 0, grounds = [], profile = [];
      for (var s = 0; s < steps; s++) {
        var t = steps === 1 ? len / 2 : 0.3 + s * (len - 0.6) / (steps - 1);
        var sx = a[0] + dir[0] * t, sy = a[1] + dir[1] * t;
        if (inNeighbour(sx + out[0] * 0.35, sy + out[1] * 0.35)) { shared++; continue; }
        var g = at(mnt, sx + out[0] * 0.9, sy + out[1] * 0.9);
        if (!isNaN(g) && !inNeighbour(sx + out[0] * 0.9, sy + out[1] * 0.9)) { grounds.push(g); }
        profile.push({ t: t, z: at(mns, sx - out[0] * 0.4, sy - out[1] * 0.4) });
      }
      // Mur de la maison caché derrière une tourelle : ni façade ni égout (compté comme un mur mitoyen, sans en être un).
      var behind = !!hidden && hidden.indexOf(k) !== -1, sharedPart = behind ? 1 : shared / steps;
      return {
        a: a, len: len, dir: dir, out: out, compass: compass(out[0], out[1]), hidden: behind,
        shared: round(len * sharedPart), counted: round(len * (1 - sharedPart)),
        ground: grounds.length ? quantile(grounds, 0.5) : ground, profile: profile, height: 0, gableArea: 0
      };
      });
    };
    var edges = edgesOf(outer);
    var openLength = edges.reduce(function (s, e) { return s + e.counted; }, 0);
    var sharedLength = round(edges.reduce(function (s, e) { return s + e.shared; }, 0));

    var result = {
      ok: true, lidar: lidar, footprint: round(footprint), perimeter: round(edges.reduce(function (s, e) { return s + e.len; }, 0)),
      rect: { L: round(rect.L), W: round(rect.W) }, rectangularity: round(rectangularity, 3),
      sharedLength: sharedLength, openLength: round(openLength), warnings: warnings, pans: [], edges: edges,
      kind: '', slope: null, overhang: null, wallHeight: null, ridgeHeight: null, roofArea: null, axis: null, dims: {}
    };

    // Sans relevé laser : contour et hauteur de la BD TOPO, la pente est à mesurer.
    if (!lidar) {
      var eave = num(props.hauteur) > 1 ? num(props.hauteur) : num(props.altitude_minimale_toit) - num(props.altitude_minimale_sol);
      result.wallHeight = eave > 1 && eave < 60 ? round(eave, 1) : null;
      edges.forEach(function (e) { e.height = result.wallHeight || 0; delete e.a; delete e.profile; });
      result.kind = rectangularity >= 0.85 ? 'gable2' : 'complex';
      result.axis = [-rect.dir[1], rect.dir[0]];
      result.dims = dimsFor(outer, rect, result.axis, footprint);
      result.croupe = [-result.axis[1], result.axis[0]];
      result.faces = modelFaces(outer, result.axis, latlng, result.croupe);
      result.dormers = [];
      result.open = result.openRect = openness(edges, result.axis);
      warnings.push('Relevé laser indisponible ici : forme et pente du toit à indiquer (mesurez la pente avec le téléphone).');
      if (!result.wallHeight) { warnings.push('Hauteur des murs inconnue : indiquez-la pour les façades.'); }
      return result;
    }

    // Pixels de toit (au moins 1,2 m au-dessus du sol) ; intérieurs = à plus de 60 cm des murs.
    var roof = [], interior = [];
    insideList.forEach(function (i) {
      if (!isNaN(mns[i]) && mns[i] - ground >= ROOF_ABOVE) {
        roof.push(i);
        if (edgeDist[i] >= 0.6) { interior.push(i); }
      }
    });
    if (roof.length < insideList.length * 0.7) {
      warnings.push('Le relevé laser ne couvre pas tout le contour (construction récente, contour décalé ou cour) : vérifiez les dimensions.');
    }
    if (interior.length < 12) { interior = roof.slice(); }
    var zs = interior.map(function (i) { return mns[i]; });
    var low = quantile(zs, 0.05), mid = quantile(zs, 0.5), high = quantile(zs, 0.98);

    // Pente de chaque point intérieur (différences centrées sur le relevé).
    var flatN = 0, steepN = 0, vecs = [], cells = [];
    interior.forEach(function (i) {
      var rr = Math.floor(i / w), cc = i % w;
      if (rr < 1 || cc < 1 || rr >= h - 1 || cc >= w - 1) { return; }
      var zl = mns[i - 1], zr = mns[i + 1], zu = mns[i - w], zd = mns[i + w];
      if (isNaN(zl) || isNaN(zr) || isNaN(zu) || isNaN(zd)) { return; }
      var v = normalize([-(zr - zl) / (2 * px), -(zu - zd) / (2 * py), 1]);
      var slope = Math.acos(Math.min(1, v[2])) / DEG;
      if (slope < 6) { flatN++; } else if (slope > 65) { steepN++; } else { vecs.push(v); cells.push(i); }
    });
    var measured = flatN + steepN + vecs.length;
    var tower = towerOf(fr.outerFull || outer, footprint, roof, mns, X, Y, w);
    // Tours rondes dans le contour de la maison : mesurées à part (leur cône n'est pas dans les pans de la maison).
    var turrets = tower ? [] : turretsOf(fr.outerFull || outer, roof, mns, X, Y, w), houseCut = false;
    if (turrets.length) {
      var inTurret = function (i) {
        var x = X(i % w), y = Y(Math.floor(i / w));
        return turrets.some(function (t) { return (x - t.cx) * (x - t.cx) + (y - t.cy) * (y - t.cy) <= (t.r + 0.4) * (t.r + 0.4); });
      };
      var keepV = [], keepC = [];
      cells.forEach(function (i, k) { if (!inTurret(i)) { keepV.push(vecs[k]); keepC.push(i); } });
      vecs = keepV;
      cells = keepC;
      roof = roof.filter(function (i) { return !inTurret(i); });
      insideList = insideList.filter(function (i) { return !inTurret(i); });
      // La maison sans ses tourelles : ses dimensions, ses façades et ses égouts ; le mur rond de chaque tourelle est
      // compté à part, à sa hauteur.
      var house = houseWithout(outer, turrets);
      if (house) {
        houseCut = true;
        outer = house.ring;
        footprint = Math.abs(signedArea(outer));
        rect = minRect(outer);
        // Forme : une tourelle qui comble un creux du contour, ou qui dépasse d'un angle, ne rend pas le toit découpé.
        rectangularity = Math.max(rectangularity, rect.L * rect.W > 0 ? footprint / (rect.L * rect.W) : 0);
        edges = edgesOf(outer, house.hidden);
        house.partial.forEach(function (k) { edges[k].partial = true; });
        openLength = edges.reduce(function (s, e) { return s + e.counted; }, 0);
        sharedLength = round(edges.reduce(function (s, e) { return s + (e.hidden ? 0 : e.shared); }, 0));
        Object.assign(result, {
          footprint: round(footprint), perimeter: round(edges.reduce(function (s, e) { return s + e.len; }, 0)),
          rect: { L: round(rect.L), W: round(rect.W) }, rectangularity: round(rectangularity, 3),
          sharedLength: sharedLength, openLength: round(openLength), edges: edges
        });
      }
    }
    if (measured && steepN > measured * 0.2) {
      warnings.push('Végétation au-dessus du toit, ou toit très découpé : vérifiez la pente et les surfaces.');
    }

    // Pans principaux (les petites parties : cheminée, lucarne, châssis… sont rattachées au pan voisin), d'après
    // les directions vs des points cs ; cautious : regroupement prudent (un groupe de plus seulement s'il explique
    // nettement mieux), sinon on cherche aussi les croupes.
    var findPans = function (vecs, cells, cautious) {
    var pans = [];
    // Un vrai pan : la moitié de ses points au moins d'un seul tenant (voisins directs et en biais).
    var whole = function (r, j) {
      var mine = new Uint8Array(n), list = [];
      for (var k = 0; k < vecs.length; k++) { if (r.assign[k] === j) { mine[cells[k]] = 1; list.push(cells[k]); } }
      var best = 0, seenW = new Uint8Array(n);
      list.forEach(function (start) {
        if (seenW[start]) { return; }
        var stack = [start], size = 0;
        seenW[start] = 1;
        while (stack.length) {
          var i = stack.pop(), r0 = Math.floor(i / w), c0 = i % w;
          size++;
          for (var dr = -1; dr <= 1; dr++) {
            for (var dc = -1; dc <= 1; dc++) {
              var rr = r0 + dr, cc = c0 + dc, jj = rr * w + cc;
              if (rr >= 0 && cc >= 0 && rr < h && cc < w && mine[jj] && !seenW[jj]) { seenW[jj] = 1; stack.push(jj); }
            }
          }
        }
        best = Math.max(best, size);
      });
      return best >= list.length * 0.5;
    };
    var km = vecs.length >= 12 && flatN < measured * 0.6 ? clusters(vecs, whole, cautious) : null;
    if (km) {
      var cents = [];
      km.sizes.forEach(function (s, j) { if (s >= vecs.length * 0.06 && (cautious || whole(km, j))) { cents.push(km.cents[j]); } });
      if (!cents.length) { cents = [km.cents[km.sizes.indexOf(Math.max.apply(null, km.sizes))]]; }
      var assignAll = function () {
        var gs = cents.map(function () { return { cells: [], vecs: [] }; });
        vecs.forEach(function (v, k) {
          var best = 0, bestDot = -2;
          cents.forEach(function (c, m) { var d = dot(v, c); if (d > bestDot) { bestDot = d; best = m; } });
          gs[best].cells.push(cells[k]);
          gs[best].vecs.push(v);
        });
        return gs;
      };
      // Direction de chaque pan sans les points à cheval sur deux pans (faîtage, arêtier, noue).
      var refine = function (gs) {
        cents = gs.map(function (g, m) {
          var c = cents[m];
          for (var it = 0; it < 3; it++) {
            var sum = [0, 0, 0], kept = 0;
            g.vecs.forEach(function (v) { if (dot(v, c) >= Math.cos(10 * DEG)) { sum[0] += v[0]; sum[1] += v[1]; sum[2] += v[2]; kept++; } });
            if (kept < 5) { break; }
            c = normalize(sum);
          }
          return c;
        });
      };
      var groups = assignAll();
      refine(groups);
      // Pans presque identiques regroupés ; petite partie presque plate au milieu de pans pentus : écartée.
      var slopeOf = function (c) { return Math.acos(Math.min(1, c[2])) / DEG; };
      var steepest = Math.max.apply(null, cents.map(slopeOf));
      var keep = cents.map(function () { return true; });
      cents.forEach(function (c, m) {
        var share = groups[m].cells.length / vecs.length;
        if (slopeOf(c) < 15 && share < 0.12 && steepest > 25) { keep[m] = false; }
        // Bande étroite le long d'une marche entre deux niveaux de toit : pas un pan.
        if (share < 0.2 && thinBand(groups[m].cells, w, h, px, py)) { keep[m] = false; }
        cents.forEach(function (o, k) {
          if (k !== m && keep[k] && keep[m] && dot(c, o) >= Math.cos(12 * DEG) && groups[k].cells.length >= groups[m].cells.length) { keep[m] = false; }
        });
      });
      if (keep.indexOf(false) !== -1 && keep.indexOf(true) !== -1) {
        cents = cents.filter(function (c, m) { return keep[m]; });
        groups = assignAll();
        refine(groups);
      }
      groups.forEach(function (g, m) {
        if (!g.cells.length) { return; }
        var nv = cents[m], slope = slopeOf(nv);
        var hl = Math.sqrt(nv[0] * nv[0] + nv[1] * nv[1]) || 1, u = [nv[0] / hl, nv[1] / hl];
        // Longueur le long de la gouttière : étendue des points du pan à travers la pente.
        var pts = g.cells.map(function (i) { return [X(i % w), Y(Math.floor(i / w))]; });
        pans.push({
          count: g.cells.length, slope: round(slope, 1), u: u, compass: compass(u[0], u[1]),
          span: round(extent(pts, -u[1], u[0]) + px), depth: round(extent(pts, u[0], u[1]) + py), cells: g.cells
        });
      });
      pans.sort(function (p1, p2) { return p2.count - p1.count; });
    }
    return pans;
    };

    // Lucarnes et chiens-assis (voir dormersIn) : trouvées avec les pans du regroupement prudent (les joues des
    // lucarnes n'y deviennent pas des pans) ; puis la forme du toit, d'après les pans sans les points des lucarnes,
    // en cherchant aussi les croupes.
    var pans = findPans(vecs, cells, true);
    var foundDormers = pans.length && !tower ? dormersIn(geo, roof, pans) : [];
    var inDormer = {}, vecs2 = [], cells2 = [];
    foundDormers.forEach(function (d) { d.cells.forEach(function (i) { inDormer[i] = 1; }); });
    vecs.forEach(function (v, k) { if (!inDormer[cells[k]]) { vecs2.push(v); cells2.push(cells[k]); } });
    var pansCautious = findPans(vecs2, cells2, true), pansFull = findPans(vecs2, cells2, false);

    // Forme du toit.
    var opp = function (p, q) { return p.u[0] * q.u[0] + p.u[1] * q.u[1] < -0.85; };
    var perp = function (p, q) { return Math.abs(p.u[0] * q.u[0] + p.u[1] * q.u[1]) < 0.4; };
    // Une croupe monte jusqu'au faîtage, à peu près à la même pente que les long pans (un appentis plus bas contre
    // le pignon, non) : le haut de ses points (9 sur 10 plus bas) au moins aux 6/10 de la hauteur du toit.
    var topOf = function (p) { return quantile(p.cells.map(function (i) { return mns[i]; }).filter(function (v) { return !isNaN(v); }), 0.9); };
    var isCroupe = function (c, longs) {
      var top = Math.max.apply(null, longs.map(topOf)), slope = longs.reduce(function (sum, p) { return sum + p.slope; }, 0) / longs.length;
      return Math.abs(c.slope - slope) <= 15 && topOf(c) >= low + 0.6 * (top - low);
    };
    var shapeOf = function (pans) {
      var kind = 'complex', croupe = null, longPans = null;
      if (!pans.length || flatN >= measured * 0.6) {
        kind = 'flat';
      } else if (pans.length === 1) {
        kind = rectangularity >= 0.8 ? 'shed' : 'complex';
      } else if (pans.length === 2) {
        kind = opp(pans[0], pans[1]) && rectangularity >= 0.8 ? 'gable2' : 'complex';
      } else if (pans.length === 3 && rectangularity >= 0.8) {
        // Deux long pans opposés et une croupe à angle droit, à un bout : 3 pans (un pignon à l'autre bout).
        [[0, 1, 2], [0, 2, 1], [1, 2, 0]].some(function (t) {
          if (!opp(pans[t[0]], pans[t[1]]) || !perp(pans[t[0]], pans[t[2]]) || !isCroupe(pans[t[2]], [pans[t[0]], pans[t[1]]])) { return false; }
          kind = 'hip3';
          croupe = pans[t[2]].u;
          longPans = [pans[t[0]], pans[t[1]]];
          return true;
        });
      } else if (pans.length === 4 && rectangularity >= 0.85) {
        // Deux paires de pans opposés, à angle droit : 4 pans (croupes).
        var a0 = pans[0], partner = pans.slice(1).filter(function (p) { return opp(a0, p); })[0];
        var rest = pans.slice(1).filter(function (p) { return p !== partner; });
        if (partner && rest.length === 2 && opp(rest[0], rest[1]) && perp(a0, rest[0]) && isCroupe(rest[0], [a0, partner]) && isCroupe(rest[1], [a0, partner])) { kind = 'hip4'; }
      }
      return { kind: kind, croupe: croupe, longPans: longPans };
    };
    // Un bout du toit (murs en travers du faîtage des deux pans) qui ne monte pas en pignon ?
    var rises = function (e) {
      var zsE = e.profile.map(function (q) { return q.z; }).filter(function (z) { return !isNaN(z); });
      if (zsE.length < 3) { return false; }
      var base = quantile(zsE, 0.1), span = quantile(zsE, 0.9) - base;
      return span > 0.8 && span > 0.45 * (high - low);
    };
    var flatEnd = function (pair) {
      var ax = [pair[0].u[0] - pair[1].u[0], pair[0].u[1] - pair[1].u[1]], al = Math.sqrt(ax[0] * ax[0] + ax[1] * ax[1]) || 1;
      ax = [ax[0] / al, ax[1] / al];
      var sides = {};
      edges.forEach(function (e) {
        if (e.counted < 1 || Math.abs(e.dir[0] * ax[0] + e.dir[1] * ax[1]) < 0.9) { return; }
        var key = e.out[0] * -ax[1] + e.out[1] * ax[0] >= 0 ? 'plus' : 'minus', sd = sides[key] = sides[key] || { len: 0, up: 0 };
        sd.len += e.counted;
        if (rises(e)) { sd.up += e.counted; }
      });
      return Object.keys(sides).some(function (k) { return sides[k].up < sides[k].len * 0.5; });
    };
    // Regroupement complet gardé seulement s'il donne un toit à 3 ou 4 pans (croupes à angle droit qui montent au
    // faîtage ; sur un toit vu à 2 pans, si un de ses bouts ne monte pas en pignon), ou 2 pans là où le prudent n'en
    // voyait qu'un. Sinon le prudent : pas de « pans » en trop (partie plus raide d'un pan, lucarnes non reconnues).
    var shapeC = shapeOf(pansCautious), shapeF = shapeOf(pansFull), useFull = false;
    // Un seul « pan » bien moins pentu que ses points (pans symétriques dont les directions s'annulent, comme les
    // quatre pans d'une pyramide) : ce n'est pas un pan, le regroupement complet est gardé.
    var tilts = vecs2.map(function (v) { return Math.acos(Math.min(1, v[2])) / DEG; });
    var flattened = pansCautious.length === 1 && tilts.length >= 12 && quantile(tilts, 0.5) - pansCautious[0].slope > 10;
    if (flattened && pansFull.length > 1) { useFull = true; } else if (pansFull.length > pansCautious.length) {
      var hipped = shapeF.kind === 'hip3' || shapeF.kind === 'hip4';
      if (shapeC.kind === 'gable2') { useFull = hipped && flatEnd(pansCautious); }
      else { useFull = hipped || (pansCautious.length === 1 && shapeF.kind === 'gable2'); }
    }
    pans = useFull ? pansFull : pansCautious;
    var shape = useFull ? shapeF : shapeC, kind = tower ? 'tower' : shape.kind, croupe = shape.croupe, longPans = shape.longPans;

    // Pente retenue : moyenne des pans principaux (pondérée par leur taille).
    var totalCount = pans.reduce(function (s, p) { return s + p.count; }, 0);
    var slopeAll = totalCount ? pans.reduce(function (s, p) { return s + p.slope * p.count; }, 0) / totalCount : 0;
    if (kind === 'gable2' || kind === 'hip3' || kind === 'hip4') {
      var top2 = pans.slice(0, kind === 'gable2' ? 2 : (kind === 'hip3' ? 3 : 4));
      var tc = top2.reduce(function (s, p) { return s + p.count; }, 0);
      slopeAll = top2.reduce(function (s, p) { return s + p.slope * p.count; }, 0) / tc;
    }
    if (tower) { slopeAll = tower.slope; }
    var tan = Math.tan(slopeAll * DEG);

    // Axe de la pente (vers le bas du pan principal) : sert aux 2 pans et à l'appentis. Les murs étant
    // plus précis que le relevé, on prend la direction des murs la plus proche (à 25° près).
    var axis = [-rect.dir[1], rect.dir[0]];
    if (pans.length && kind !== 'hip4') {
      axis = pans[0].u;
      if (kind === 'gable2' || kind === 'hip3') {
        var pa = kind === 'hip3' ? longPans[0] : pans[0], pb = kind === 'hip3' ? longPans[1] : pans[1];
        var ax = pa.u[0] - pb.u[0], ay = pa.u[1] - pb.u[1], al = Math.sqrt(ax * ax + ay * ay) || 1;
        axis = [ax / al, ay / al];
      }
      [[-rect.dir[1], rect.dir[0]], rect.dir].forEach(function (c) {
        var d = c[0] * axis[0] + c[1] * axis[1];
        if (Math.abs(d) >= Math.cos(25 * DEG)) { axis = d < 0 ? [-c[0], -c[1]] : [c[0], c[1]]; }
      });
    }

    // Mur en partie caché par une tourelle : sa place en travers du toit, depuis le milieu (pour la pointe du pignon).
    var acrossAll = outer.map(function (q) { return q[0] * axis[0] + q[1] * axis[1]; });
    var acrossMid = (Math.max.apply(null, acrossAll) + Math.min.apply(null, acrossAll)) / 2;
    result.halfAcross = round((Math.max.apply(null, acrossAll) - Math.min.apply(null, acrossAll)) / 2, 3);
    edges.forEach(function (e) {
      if (!e.partial) { return; }
      var s0 = e.a[0] * axis[0] + e.a[1] * axis[1] - acrossMid;
      e.span = [round(s0, 3), round(s0 + e.len * (e.dir[0] * axis[0] + e.dir[1] * axis[1]), 3)];
    });

    var zsByEdge = [];
    edges.forEach(function (e, i) {
      // Pignon : le toit monte le long de ce mur (surface au-dessus de l'égout, mesurée à 40 cm du mur).
      var zsEdge = zsByEdge[i] = e.profile.map(function (p) { return p.z; }).filter(function (z) { return !isNaN(z); });
      if (kind !== 'flat' && zsEdge.length >= 3) {
        var base = quantile(zsEdge, 0.1), span = quantile(zsEdge, 0.9) - base;
        if (span > 0.8 && span > 0.45 * (high - low)) {
          var step = e.len / Math.max(1, e.profile.length);
          e.gableArea = round(e.profile.reduce(function (s, p) { return s + (isNaN(p.z) ? 0 : Math.max(0, p.z - base)) * step; }, 0), 2);
        }
      }
      delete e.profile;
    });

    // Le long de chaque mur libre (tous les 50 cm) : hauteur du toit à 60 cm à l'intérieur (le contour
    // peut être décalé de quelques dizaines de centimètres), débord (là où le toit retombe à mi-hauteur
    // vers l'extérieur, hauteurs lissées entre les points du relevé, moins l'écart du relevé) et ce qui reste
    // haut contre le mur.
    var bilinear = function (g, x, y) {
      var fx = (x - fr.xmin) / px - 0.5, fy = (fr.ymax - y) / py - 0.5, c0 = Math.floor(fx), r0 = Math.floor(fy);
      if (c0 < 0 || r0 < 0 || c0 + 1 >= w || r0 + 1 >= h) { return NaN; }
      var tx = fx - c0, ty = fy - r0, i0 = r0 * w + c0;
      return g[i0] * (1 - tx) * (1 - ty) + g[i0 + 1] * tx * (1 - ty) + g[i0 + w] * (1 - tx) * ty + g[i0 + w + 1] * tx * ty;
    };
    // Hauteur à l'égout, mur par mur : toit mesuré à 60 cm, 1 m et 1,5 m du mur, moins ce que le pan
    // monte sur cette distance (le plus haut des trois : un contour qui déborde du toit est sans effet).
    var slopeToward = function (e) {
      var best = null;
      pans.forEach(function (p) { var d = p.u[0] * e.out[0] + p.u[1] * e.out[1]; if (d > 0.7 && (!best || d > best.d)) { best = { d: d, slope: p.slope }; } });
      return best ? best.slope : slopeAll;
    };
    var isEave = function (e) {
      if (kind === 'flat' || kind === 'hip4' || kind === 'tower') { return true; }
      if (kind === 'gable2') { return Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]) < 0.5; }
      if (kind === 'hip3') { return Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]) < 0.5 || e.out[0] * croupe[0] + e.out[1] * croupe[1] > 0.5; }
      if (kind === 'shed') { return e.out[0] * axis[0] + e.out[1] * axis[1] > 0.5; }
      return !(e.gableArea > 0);
    };
    edges.forEach(function (e) {
      var inner = [], found = [], tall = 0, tried = 0;
      var eave = isEave(e), tanE = kind === 'flat' ? 0 : Math.tan(slopeToward(e) * DEG);
      var steps = Math.max(1, Math.floor((e.len - 0.6) / 0.5) + 1);
      for (var s = 0; s < steps && e.counted >= 0.4; s++) {
        var t0 = steps === 1 ? e.len / 2 : 0.3 + s * (e.len - 0.6) / (steps - 1);
        var sx = e.a[0] + e.dir[0] * t0, sy = e.a[1] + e.dir[1] * t0;
        if (inNeighbour(sx + e.out[0] * 0.35, sy + e.out[1] * 0.35)) { continue; }
        var zi = bilinear(mns, sx - e.out[0] * 0.6, sy - e.out[1] * 0.6);
        if (isNaN(zi) || zi - e.ground < ROOF_ABOVE) { continue; }
        tried++;
        if (eave) {
          var cands = [0.6, 1.0, 1.5].map(function (d) {
            var z = bilinear(mns, sx - e.out[0] * d, sy - e.out[1] * d);
            return isNaN(z) || z - e.ground < ROOF_ABOVE ? -Infinity : z - d * tanE;
          });
          inner.push(Math.max.apply(null, cands));
        }
        var half = e.ground + (zi - e.ground) / 2, hit = NaN;
        for (var t = 0; t <= 1.5; t += 0.05) {
          var z = bilinear(mns, sx + e.out[0] * t, sy + e.out[1] * t);
          if (isNaN(z)) { break; }
          if (z < half) { hit = t; break; }
        }
        if (isNaN(hit)) { tall++; } else { found.push(hit); }
      }
      delete e.a;
      e.overhang = found.length >= 2 ? round(Math.max(0, quantile(found, 0.5) - EDGE_SPREAD), 2) : null;
      // Toit ou objet haut qui continue au-delà du mur : bâtiment collé (absent du cadastre) ou arbre.
      e.attached = tried >= 3 && tall >= tried * 0.6;
      if (!e.attached && inner.length >= 2) { e.eave = quantile(inner, 0.5); }
    });
    // Tour ronde : ses côtés sont trop courts pour le relevé mur par mur. Égout : la hauteur du cône au droit du mur ;
    // débord : là où le toit retombe à mi-hauteur, sur des rayons tout autour (côté libre de la tour).
    if (tower) {
      var reach = [];
      for (var deg = 0; deg < 360; deg += 10) {
        var ux = Math.cos(deg * DEG), uy = Math.sin(deg * DEG), cxT = tower.cx, cyT = tower.cy, rT = tower.r;
        var xin = cxT + ux * (rT - 0.6), yin = cyT + uy * (rT - 0.6);
        if (!inside(xin, yin, rings) || inside(cxT + ux * (rT + 0.35), cyT + uy * (rT + 0.35), rings) || inNeighbour(cxT + ux * (rT + 0.35), cyT + uy * (rT + 0.35))) { continue; }
        var zin = bilinear(mns, xin, yin), halfT = ground + (zin - ground) / 2;
        for (var tt = 0; tt <= 1.5; tt += 0.05) {
          var zt = bilinear(mns, cxT + ux * (rT + tt), cyT + uy * (rT + tt));
          if (isNaN(zt)) { break; }
          if (zt < halfT) { reach.push(tt); break; }
        }
      }
      // (un arbre contre la tour allonge quelques rayons : on prend le bas de la fourchette)
      var towerOver = reach.length >= 3 ? Math.max(0, quantile(reach, 0.3) - EDGE_SPREAD) : null;
      edges.forEach(function (e) {
        e.attached = false;
        e.eave = tower.eave;
        if (e.counted >= 0.4) { e.overhang = towerOver; }
      });
    }

    // Forme à vérifier : un pignon monte le long de son mur, une croupe non. Les bouts du toit (murs en travers du
    // faîtage) disent si le relevé a vu les croupes ; sinon, la forme probable est proposée. Un bout mitoyen ne dit
    // rien ; quelque chose de haut contre le mur (bâtiment voisin, arbre) peut faire croire à un pignon, pas à une croupe.
    if (kind === 'gable2' || kind === 'hip3' || kind === 'hip4') {
      // Chaque bout (les murs en travers du faîtage, d'un côté puis de l'autre) monte s'il monte sur la moitié de sa
      // longueur ; un bout qui ne monte qu'à cause des murs où quelque chose de haut touche ne dit rien, ni un bout plat
      // mur par mur qui monte pourtant, sur tout le côté, au moins de moitié comme un vrai pignon (demi-largeur de la
      // maison × pente) : mur coupé par une encoche, annexe, toit à plusieurs niveaux.
      var across = outer.map(function (p) { return p[0] * axis[0] + p[1] * axis[1]; });
      var gableRise = (Math.max.apply(null, across) - Math.min.apply(null, across)) / 2 * tan;
      var alongA = [-axis[1], axis[0]], bySide = {};
      edges.forEach(function (e, i) {
        if (e.counted < 1 || Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]) < 0.9) { return; }
        var key = e.out[0] * alongA[0] + e.out[1] * alongA[1] >= 0 ? 'plus' : 'minus';
        var side = bySide[key] = bySide[key] || { len: 0, up: 0, lenSure: 0, upSure: 0, zs: [] }, up = e.gableArea > 0;
        side.len += e.counted;
        if (up) { side.up += e.counted; }
        if (!(e.attached && up)) { side.lenSure += e.counted; if (up) { side.upSure += e.counted; } }
        side.zs = side.zs.concat(zsByEdge[i]);
      });
      var ends = Object.keys(bySide).map(function (k) { return bySide[k]; }).filter(function (sd) {
        if (sd.up < sd.len * 0.5) { return !(sd.zs.length >= 3 && quantile(sd.zs, 0.9) - quantile(sd.zs, 0.1) >= 0.5 * gableRise); }
        return sd.lenSure > 0 && sd.upSure >= sd.lenSure * 0.5;
      });
      var rising = ends.filter(function (sd) { return sd.up >= sd.len * 0.5; }).length, flatEnds = ends.length - rising;
      // Un seul bout lisible (l'autre mitoyen ou caché) : une croupe vue, ou un pignon vu, fait penser à 3 pans.
      var guess = null;
      if (kind === 'gable2' && flatEnds) { guess = flatEnds > 1 ? 'hip4' : 'hip3'; }
      if (kind === 'hip4' && rising) { guess = rising > 1 ? 'gable2' : 'hip3'; }
      if (kind === 'hip3' && ends.length >= 2 && rising !== 1) { guess = rising ? 'gable2' : 'hip4'; }
      if (guess) {
        var shapes = { gable2: '2 pans', hip3: '3 pans (une croupe)', hip4: '4 pans (croupes)' };
        var seen = rising > 1 ? 'les deux bouts du toit montent en pignon'
          : rising ? 'un bout du toit monte en pignon' + (flatEnds ? ', l\'autre non' : '')
            : flatEnds > 1 ? 'aucun bout du toit ne monte en pignon' : 'un bout du toit ne monte pas en pignon';
        warnings.push('Forme à vérifier : ' + seen + ' : c\'est peut-être un toit à ' + shapes[guess] + '. Regardez la photo et changez « Forme du toit » si besoin.');
      }
    }

    var levels = [];
    edges.forEach(function (e) { if (e.eave !== undefined) { levels.push({ z: e.eave, w: e.counted }); } });
    // Égout de référence (pignons, murs sans mesure) : médiane des égouts, pondérée par leur longueur.
    var eaveLine = kind === 'flat' ? mid : low - 0.6 * tan;
    if (levels.length) {
      levels.sort(function (l1, l2) { return l1.z - l2.z; });
      var half = levels.reduce(function (s, l) { return s + l.w; }, 0) / 2, acc = 0;
      for (var li = 0; li < levels.length; li++) { acc += levels[li].w; if (acc >= half) { eaveLine = levels[li].z; break; } }
    }
    var attached = [];
    var overSum = 0, overLen = 0;
    edges.forEach(function (e) {
      e.height = Math.max(0, round((e.eave !== undefined ? e.eave : eaveLine) - e.ground, 2));
      if (e.attached && e.counted >= 1 && attached.indexOf(e.compass) === -1) { attached.push(e.compass); }
      if (e.overhang !== null && !e.attached) { overSum += e.overhang * e.counted; overLen += e.counted; }
      delete e.eave;
    });
    if (attached.length) {
      warnings.push('Côté ' + attached.join(', ') + ' : quelque chose de haut touche le mur (bâtiment voisin, arbre ?) : vérifiez s\'il faut compter cette façade.');
    }
    var overhang = kind === 'flat' || !overLen ? 0 : Math.round(Math.min(1, overSum / overLen) / 0.05) * 0.05;

    // Surface du toit (débords compris) : surface vue de dessus ÷ cosinus de la pente de chaque pan.
    var projected = footprint * roof.length / Math.max(1, insideList.length) + overhang * openLength;
    var factor = 1;
    if (totalCount) {
      factor = pans.reduce(function (s, p) { return s + p.count / Math.cos(p.slope * DEG); }, 0) / totalCount;
    }
    if (tower) { factor = 1 / Math.cos(tower.slope * DEG); }

    result.kind = kind;
    result.pans = pans.map(function (p) {
      return {
        slope: p.slope, compass: p.compass, share: round(p.count / Math.max(1, totalCount), 3), span: p.span, depth: p.depth, u: p.u,
        shape: strips(p.cells, geo), center: centerOf(p.cells, geo)
      };
    });
    result.slope = kind === 'flat' ? 0 : Math.round(slopeAll);
    result.overhang = round(overhang);
    result.wallHeight = round(quantile(edges.filter(function (e) { return e.counted > 0.4; }).map(function (e) { return e.height; }), 0.5) || 0, 2);
    result.ridgeHeight = round(high - ground, 2);
    result.roofArea = round(projected * factor, 1);
    result.projected = round(projected, 1);
    result.axis = axis;
    result.dims = dimsFor(outer, rect, axis, footprint, houseCut);
    // Tour ronde : son diamètre au nu du mur, et sa part (entière, aux trois quarts, à moitié contre la maison).
    if (tower) {
      result.dims.tower = { L: round(2 * tower.r), W: round(2 * tower.r) };
      result.towerPart = tower.part;
      warnings.push('Tour ronde : toit en cône (surface exacte, égout cintré), l\'épi du sommet compté avec les « Rencontres d\'arêtiers » ; ardoises ou tuiles à tailler, prévoyez plus de chutes.'
        + (tower.part < 1 ? ' Tour engagée dans la maison : ses deux raccords contre elle sont comptés.' : ''));
    }
    result.turrets = turrets.map(function (t) {
      var cx0 = 0, cy0 = 0;
      outer.forEach(function (q) { cx0 += q[0] / outer.length; cy0 += q[1] / outer.length; });
      var dx = t.cx - cx0, dy = t.cy - cy0, dl = Math.sqrt(dx * dx + dy * dy) || 1, circle = [];
      for (var a = 0; a < 24; a++) { circle.push(latlng([t.cx + t.r * Math.cos(a * 15 * DEG), t.cy + t.r * Math.sin(a * 15 * DEG)])); }
      return {
        diameter: round(2 * t.r), part: t.part, slope: Math.round(t.slope), wallHeight: round(Math.max(0, t.eave - ground), 2),
        compass: compass(dx / dl, dy / dl), center: latlng([t.cx, t.cy]), shape: [circle]
      };
    });
    result.turrets.forEach(function (t) {
      warnings.push('Tour ronde côté ' + t.compass + ' (Ø ' + String(t.diameter).replace('.', ',') + ' m, toit en cône à ' + t.slope + '°) : mesurée à part, avec le modèle de la tour ; son toit n\'est pas compté dans les pans de la maison.');
    });
    result.open = openness(edges, axis);
    result.openRect = openness(edges, [-rect.dir[1], rect.dir[0]]);
    // 3 pans : sens de la croupe (vers l'extérieur, au bout du faîtage), le long du faîtage.
    var along0 = [-axis[1], axis[0]];
    result.croupe = croupe ? (croupe[0] * along0[0] + croupe[1] * along0[1] >= 0 ? along0 : [-along0[0], -along0[1]]) : along0;
    // Pans des modèles (pour les choisir sur la photo) ; lucarnes : côté pour la 3D (avant : tournée comme l'axe).
    result.faces = modelFaces(outer, axis, latlng, result.croupe);
    var hostOf = function (du) {
      var best = -1, bestDot = -2;
      pans.forEach(function (p, i) { var v = p.u[0] * du[0] + p.u[1] * du[1]; if (v > bestDot) { bestDot = v; best = i; } });
      return best;
    };
    result.dormers = foundDormers.map(function (d) {
      return {
        type: d.type, width: d.width, depth: d.depth, frontHeight: d.frontHeight, slope: d.slope, pan: hostOf(d.u),
        // Côté pour la 3D : avant, arrière, ou « end » (sur une croupe, tournée vers un bout du toit).
        compass: d.compass, u: d.u, side: Math.abs(d.u[0] * axis[0] + d.u[1] * axis[1]) < 0.5 ? 'end' : (d.u[0] * axis[0] + d.u[1] * axis[1] >= 0 ? 'front' : 'back'),
        shape: strips(d.cells, geo), center: centerOf(d.cells, geo)
      };
    });
    if (result.dormers.length) {
      warnings.push(result.dormers.length + (result.dormers.length > 1 ? ' lucarnes repérées' : ' lucarne repérée') + ' dans le relevé (en bleu-vert sur la photo) : sorte et cotes estimées, à vérifier sur place.');
    }
    var roofMap = new Uint8Array(n);
    roof.forEach(function (i) { roofMap[i] = 1; });
    result.steps = steps({
      w: w, h: h, X: X, Y: Y, px: px, py: py, z: mns, roof: roofMap, ground: ground,
      bilinear: function (x, y) { return bilinear(mns, x, y); }, inside: function (x, y) { return inside(x, y, rings); }, latlng: latlng,
      ringDist: function (x, y) { return ringDist(x, y, outer); }
    });
    result.lines = [];
    if (kind === 'complex') {
      result.lines = meetings(pans, { w: w, h: h, X: X, Y: Y, px: px, py: py, z: mns, outer: outer, overhang: overhang, shared: inNeighbour, latlng: latlng });
      warnings.push(result.lines.length
        ? 'Toit à plusieurs pans : un pan par ligne ; faîtages (en rouge sur la photo), arêtiers (jaune) et noues (bleu) calculés d\'après le relevé : vérifiez-les, et mesurez ceux qui manquent (mode « Longueur »).'
        : 'Toit à plusieurs pans : un pan par ligne ; faîtages, arêtiers et noues à mesurer (mode « Longueur »).');
    }
    if (result.steps.length) {
      warnings.push('Mur au-dessus d\'un toit plus bas (en violet sur la photo) : compté en façade, avec un solin le long ; vérifiez sur place.');
    }
    if (kind === 'flat') {
      warnings.push('Toit plat : surface du dessus du toit ; relevés d\'étanchéité et acrotères à vérifier.');
    }
    return result;
  }

  // ---------- Morceaux et formes dans le relevé ----------

  // Morceaux d'un seul tenant d'un ensemble de points du relevé (voisins à 2 points près : un trou d'un
  // point dans le relevé ne coupe pas un morceau).
  function pieces(cells, w, h) {
    var set = {}, seen = {}, out = [];
    cells.forEach(function (i) { set[i] = 1; });
    cells.forEach(function (start) {
      if (seen[start]) { return; }
      var part = [start], stack = [start];
      seen[start] = 1;
      while (stack.length) {
        var i = stack.pop(), r = Math.floor(i / w), c = i % w;
        for (var dr = -2; dr <= 2; dr++) {
          for (var dc = -2; dc <= 2; dc++) {
            var rr = r + dr, cc = c + dc, j = rr * w + cc;
            if (rr < 0 || cc < 0 || rr >= h || cc >= w || !set[j] || seen[j]) { continue; }
            seen[j] = 1;
            part.push(j);
            stack.push(j);
          }
        }
      }
      out.push(part);
    });
    return out;
  }

  // Forme d'un nuage de points (en mètres) : centre, direction principale, écarts-types le long et en travers.
  function spread(pts) {
    var n = pts.length || 1, mx = 0, my = 0, sxx = 0, sxy = 0, syy = 0;
    pts.forEach(function (p) { mx += p[0]; my += p[1]; });
    mx /= n; my /= n;
    pts.forEach(function (p) { var ex = p[0] - mx, ey = p[1] - my; sxx += ex * ex; sxy += ex * ey; syy += ey * ey; });
    sxx /= n; sxy /= n; syy /= n;
    var d = Math.sqrt((sxx - syy) * (sxx - syy) / 4 + sxy * sxy), th = Math.atan2(2 * sxy, sxx - syy) / 2;
    return { c: [mx, my], dir: [Math.cos(th), Math.sin(th)], major: Math.sqrt((sxx + syy) / 2 + d), minor: Math.sqrt(Math.max(0, (sxx + syy) / 2 - d)) };
  }

  // Bande étroite (marche entre deux niveaux de toit) : son plus grand morceau fait moins de 1,15 m de large
  // (écart-type de 33 cm en travers) et s'allonge (2,5 fois plus long que large).
  function thinBand(cells, w, h, px, py) {
    var main = pieces(cells, w, h).sort(function (a, b) { return b.length - a.length; })[0] || [];
    var shape = spread(main.map(function (i) { return [(i % w) * px, -Math.floor(i / w) * py]; }));
    return main.length > 0 && shape.minor < 0.33 && shape.major >= 2.5 * shape.minor;
  }

  // ---------- Murs au-dessus d'un toit plus bas (pignon au-dessus d'un appentis, étage en retrait) ----------

  // Marche dans le toit : d'un point du relevé à son voisin, le toit tombe d'un coup (au moins 50 cm de plus
  // que la pente autour : un pan raide, lui, descend régulièrement). Les marches alignées forment un mur ;
  // hauteur visible = toit haut prolongé jusqu'au mur moins toit bas au même endroit, tous les 50 cm.
  // Résultat : [{ length, area, compass (côté du toit bas), gable, h, h2 }], le plus grand d'abord.
  function steps(g) {
    var w = g.w, h = g.h, z = g.z, size = w * h, high = {}, cells = [];
    var isRoof = function (i) { return i >= 0 && i < size && g.roof[i] === 1; };
    for (var i = 0; i < size; i++) {
      if (!isRoof(i)) { continue; }
      [i % w + 1 < w ? 1 : 0, w].forEach(function (d) {
        var j = i + d;
        if (!d || !isRoof(j)) { return; }
        var hi = z[i] >= z[j] ? i : j, lo = hi === i ? j : i, step = lo - hi, drop = z[hi] - z[lo];
        var before = isRoof(hi - step) ? z[hi - step] - z[hi] : 0, after = isRoof(lo + step) ? z[lo] - z[lo + step] : 0;
        if (drop < 0.5 || drop < Math.max(0, before, after) + 0.4) { return; }
        if (!high[hi]) { high[hi] = [0, 0]; cells.push(hi); }
        // Sens de la descente (est, nord), vers le toit bas.
        high[hi][0] += step === 1 ? 1 : step === -1 ? -1 : 0;
        high[hi][1] += step === w ? -1 : step === -w ? 1 : 0;
      });
    }
    var out = [];
    pieces(cells, w, h).forEach(function (part) {
      if (part.length < 4) { return; }
      var down = [0, 0];
      var pts = part.map(function (i) {
        var v = high[i], l = Math.sqrt(v[0] * v[0] + v[1] * v[1]) || 1;
        down[0] += v[0] / l;
        down[1] += v[1] / l;
        return [g.X(i % w) + v[0] / l * g.px / 2, g.Y(Math.floor(i / w)) + v[1] / l * g.py / 2];
      });
      // En ligne droite seulement (pas un arbre, une cheminée ou le tour d'une lucarne), et à l'intérieur de
      // la maison : une marche le long d'un mur extérieur vient d'un contour un peu décalé (toit du voisin,
      // haie ou auvent sous l'égout).
      var line = spread(pts);
      var fromWall = pts.map(function (p) { return g.ringDist(p[0], p[1]); });
      if (line.minor > 0.35 || quantile(fromWall, 0.5) < 1.5) { return; }
      var e = line.dir, n = [-e[1], e[0]];
      if (n[0] * down[0] + n[1] * down[1] < 0) { n = [-n[0], -n[1]]; }
      var along = pts.map(function (p) { return (p[0] - line.c[0]) * e[0] + (p[1] - line.c[1]) * e[1]; });
      var s0 = Math.min.apply(null, along), s1 = Math.max.apply(null, along);
      var height = function (t) {
        var x = line.c[0] + e[0] * t, y = line.c[1] + e[1] * t;
        var at = function (d) { return g.bilinear(x + n[0] * d, y + n[1] * d); };
        var h1 = at(-0.6), h2 = at(-1.2), h3 = at(-1.8), l1 = at(0.6), l2 = at(1.2), l3 = at(1.8);
        // De part et d'autre, un toit qui continue à plat ou en pente régulière sur près de 2 m (une cheminée
        // ou une lucarne, elles, s'arrêtent avant) ; le bas est bien un toit.
        if (isNaN(h1 + h2 + h3 + l1 + l2 + l3) || l1 - g.ground < ROOF_ABOVE || !g.inside(x + n[0] * 0.6, y + n[1] * 0.6)
          || Math.min(h1, h2) - l1 < 0.3 || Math.abs(h1 - 2 * h2 + h3) > 0.25 || Math.abs(l1 - 2 * l2 + l3) > 0.25) { return null; }
        return (2 * h1 - h2) - (2 * l1 - l2);
      };
      var hs = [];
      for (var t = s0; t <= s1 + 1e-9; t += 0.5) { hs.push(height(t)); }
      // Au-delà des marches nettes, tant que le mur dépasse encore (bouts d'un pignon), 3 m au plus.
      [[s0, -1], [s1, 1]].forEach(function (end) {
        for (var k = 1; k <= 6; k++) {
          var v = height(end[0] + end[1] * 0.5 * k);
          if (v === null || v < 0.15) { break; }
          if (end[1] < 0) { hs.unshift(v); } else { hs.push(v); }
        }
      });
      var hv = hs.map(function (v) { return v === null ? 0 : Math.max(0, v); });
      var length = hv.filter(function (v) { return v >= 0.1; }).length * 0.5;
      var area = hv.reduce(function (sum, v) { return sum + v * 0.5; }, 0);
      if (length < 2.5 || area < 2) { return; }
      // Pignon : plus haut au milieu qu'aux bouts ; sinon mur de hauteur moyenne.
      var top = Math.max.apply(null, hv), peak = hv.indexOf(top), ends = (hv[0] + hv[hv.length - 1]) / 2;
      var gable = top - ends >= 0.6 && peak >= hv.length * 0.2 && peak <= hv.length * 0.8;
      out.push({
        length: round(length), area: round(area, 1), compass: compass(n[0], n[1]), gable: gable,
        h: round(gable ? Math.max(0, 2 * area / length - top) : area / length), h2: gable ? round(top) : null,
        latlngs: [g.latlng([line.c[0] + e[0] * s0, line.c[1] + e[1] * s0]), g.latlng([line.c[0] + e[0] * s1, line.c[1] + e[1] * s1])]
      });
    });
    return out.sort(function (a, b) { return b.area - a.area; });
  }

  // ---------- Faîtages, arêtiers et noues d'un toit découpé ----------

  // Plan d'un pan, z = a x + b y + c : moindres carrés sur ses points, puis une seconde fois sans les
  // points trop écartés (cheminée, châssis, point à cheval sur deux pans).
  function planeFit(pts) {
    var fit = function (list) {
      var n = list.length, mx = 0, my = 0, mz = 0;
      list.forEach(function (p) { mx += p[0]; my += p[1]; mz += p[2]; });
      mx /= n; my /= n; mz /= n;
      var sxx = 0, sxy = 0, syy = 0, sxz = 0, syz = 0;
      list.forEach(function (p) {
        var dx = p[0] - mx, dy = p[1] - my, dz = p[2] - mz;
        sxx += dx * dx; sxy += dx * dy; syy += dy * dy; sxz += dx * dz; syz += dy * dz;
      });
      var det = sxx * syy - sxy * sxy;
      if (Math.abs(det) < 1e-9) { return null; }
      var a = (sxz * syy - syz * sxy) / det, b = (syz * sxx - sxz * sxy) / det;
      return { a: a, b: b, c: mz - a * mx - b * my };
    };
    var first = pts.length >= 6 ? fit(pts) : null;
    if (!first) { return first; }
    var res = pts.map(function (p) { return p[2] - (first.a * p[0] + first.b * p[1] + first.c); });
    var rms = Math.sqrt(res.reduce(function (s, r) { return s + r * r; }, 0) / res.length);
    var kept = pts.filter(function (p, k) { return Math.abs(res[k]) <= Math.max(0.12, 2.5 * rms); });
    return kept.length >= 6 ? fit(kept) || first : first;
  }

  // Lignes où deux pans voisins se rencontrent : leur trace en plan est là où les deux plans ont la même
  // hauteur. Toit plus bas de part et d'autre (« en bosse ») : faîtage entre deux pans opposés, arêtier
  // entre deux pans en angle ; toit plus haut de part et d'autre (« en creux ») : noue. Longueur vraie
  // (avec sa pente), prolongée jusqu'au bord du toit, débord compris (les points près des murs ne sont
  // pas mesurés). Résultat : { kind, length, ends (pièces de bout), latlngs (les deux bouts) }.
  function meetings(pans, g) {
    var w = g.w, h = g.h, part = new Int32Array(w * h).fill(-1);
    // Pans d'un seul tenant (deux pans tournés vers le nord, de part et d'autre d'une noue, sont deux
    // pans distincts) ; les petits morceaux (moins de 3 m² mesurés) sont ignorés.
    var parts = [];
    pans.forEach(function (p, k) { pieces(p.cells, w, h).forEach(function (cells) { parts.push({ cells: cells, pan: k }); }); });
    parts.forEach(function (q, id) { q.cells.forEach(function (i) { part[i] = id; }); });
    var planes = parts.map(function (q) {
      if (q.cells.length * g.px * g.py < 3) { q.cells.forEach(function (i) { part[i] = -1; }); return null; }
      return planeFit(q.cells.map(function (i) { return [g.X(i % w), g.Y(Math.floor(i / w)), g.z[i]]; }));
    });
    // Contacts entre pans (points à moins d'un mètre l'un de l'autre).
    var pairs = {};
    parts.forEach(function (q, k) {
      if (!planes[k]) { return; }
      q.cells.forEach(function (i) {
        var r = Math.floor(i / w), c = i % w;
        for (var dr = -2; dr <= 2; dr++) {
          for (var dc = -2; dc <= 2; dc++) {
            var rr = r + dr, cc = c + dc;
            if (rr < 0 || cc < 0 || rr >= h || cc >= w) { continue; }
            var m = part[rr * w + cc];
            if (m <= k) { continue; }
            var key = k + ':' + m, pair = pairs[key] || (pairs[key] = { a: k, b: m, pts: [], near: {} });
            pair.pts.push([(g.X(c) + g.X(cc)) / 2, (g.Y(r) + g.Y(rr)) / 2]);
            pair.near[i] = 1;
          }
        }
      });
    });
    var ring = g.outer;
    // Sortie du contour en partant de e dans la direction v (au plus 2 m) : distance, et mur collé au
    // voisin (pas de débord, pas de pièce de bout : le toit continue chez lui) ; ou null.
    var exit = function (e, v) {
      var best = null;
      for (var i = 0, j = ring.length - 1; i < ring.length; j = i++) {
        var p = ring[j], s = [ring[i][0] - p[0], ring[i][1] - p[1]];
        var den = v[0] * s[1] - v[1] * s[0];
        if (Math.abs(den) < 1e-9) { continue; }
        var qx = p[0] - e[0], qy = p[1] - e[1];
        var t = (qx * s[1] - qy * s[0]) / den, u = (qx * v[1] - qy * v[0]) / den;
        if (t >= 0 && t <= 2 && u >= 0 && u <= 1 && (best === null || t < best)) { best = t; }
      }
      return best === null ? null : { d: best, shared: g.shared(e[0] + v[0] * (best + 0.35), e[1] + v[1] * (best + 0.35)) };
    };
    var lines = [];
    Object.keys(pairs).forEach(function (key) {
      var pair = pairs[key], A = planes[pair.a], B = planes[pair.b];
      if (!A || !B || Object.keys(pair.near).length < 4) { return; }
      var da = A.a - B.a, db = A.b - B.b, dc = A.c - B.c, gn = Math.sqrt(da * da + db * db);
      // Sens de la pente de chaque pan (vers le bas) : tournés du même côté, ce n'est pas une ligne de
      // faîtage, d'arêtier ou de noue (marche entre deux niveaux, ligne de bris).
      var ga = Math.sqrt(A.a * A.a + A.b * A.b), gb = Math.sqrt(B.a * B.a + B.b * B.b);
      if (gn < 0.05 || ga < 0.05 || gb < 0.05) { return; }
      var facing = (A.a * B.a + A.b * B.b) / (ga * gb);
      if (facing > 0.7) { return; }
      var dir = [-db / gn, da / gn];
      // La zone de contact doit s'allonger dans le sens de la trace (à 25° près), et presque tous ses points
      // être sur la trace (à 75 cm près) : sinon les deux pans ne se rejoignent pas vraiment (marche, mur,
      // toit plus bas qui vient buter).
      var n = pair.pts.length, zone = spread(pair.pts), mx = zone.c[0], my = zone.c[1];
      if (zone.major * zone.major < 2 * zone.minor * zone.minor || Math.abs(zone.dir[0] * dir[0] + zone.dir[1] * dir[1]) < Math.cos(25 * DEG)) { return; }
      var off = (da * mx + db * my + dc) / gn, p0 = [mx - off * da / gn, my - off * db / gn];
      var ts = [];
      pair.pts.forEach(function (p) {
        if (Math.abs((da * p[0] + db * p[1] + dc) / gn) <= 0.75) { ts.push((p[0] - p0[0]) * dir[0] + (p[1] - p0[1]) * dir[1]); }
      });
      if (ts.length < 4 || ts.length < n * 0.8) { return; }
      var t0 = Math.min.apply(null, ts) - g.px / 2, t1 = Math.max.apply(null, ts) + g.px / 2;
      // Chaque pan s'étend de part et d'autre de la ligne (90 % de ses points le long de la ligne à moins de
      // 90 cm : bande étroite le long d'une marche ou d'un mur, pas un pan).
      var depth = function (q) {
        var ds = [];
        q.cells.forEach(function (i) {
          var x = g.X(i % w), y = g.Y(Math.floor(i / w)), t = (x - p0[0]) * dir[0] + (y - p0[1]) * dir[1];
          if (t >= t0 && t <= t1) { ds.push(Math.abs((da * x + db * y + dc) / gn)); }
        });
        return ds.length >= 4 ? quantile(ds, 0.9) : 0;
      };
      if (depth(parts[pair.a]) < 0.9 || depth(parts[pair.b]) < 0.9) { return; }
      // En bosse ou en creux : à côté de la ligne, côté A, le toit suit le plus bas (bosse) ou le plus haut (creux) des deux plans.
      var cx = 0, cy = 0, near = Object.keys(pair.near).map(Number);
      near.forEach(function (i) { cx += g.X(i % w); cy += g.Y(Math.floor(i / w)); });
      cx /= near.length; cy /= near.length;
      var convex = (B.a * cx + B.b * cy + B.c) - (A.a * cx + A.b * cy + A.c) > 0;
      // Faîtage : pans opposés (ligne horizontale) ; arêtier : pans en angle ; noue : en creux.
      var kind = !convex ? 'valley' : facing < -0.7 ? 'ridge' : 'hip';
      var tanLine = kind === 'ridge' ? 0 : Math.abs(A.a * dir[0] + A.b * dir[1]);
      lines.push({ kind: kind, p0: p0, dir: dir, raw: [t0, t1], t: [t0, t1], end: [null, null], tan: tanLine, pans: [parts[pair.a].pan, parts[pair.b].pan] });
    });
    // Bouts de chaque ligne : d'abord là où elle rencontre une autre ligne (faîtage et arêtiers d'une
    // croupe, faîtage d'une aile et ses noues), à 1,2 m près, la première rencontrée en partant du milieu
    // de la ligne (une noue s'arrête au faîtage de l'aile, avant celui du corps de la maison) ; sinon, près
    // du bord, prolongée jusqu'au mur puis du débord (en biais pour arêtiers et noues), sauf contre un mur
    // collé au voisin.
    var point = function (l, t) { return [l.p0[0] + l.dir[0] * t, l.p0[1] + l.dir[1] * t]; };
    lines.forEach(function (l) {
      [0, 1].forEach(function (k) {
        var tk = l.raw[k], best = null;
        lines.forEach(function (o) {
          if (o === l) { return; }
          var den = l.dir[0] * o.dir[1] - l.dir[1] * o.dir[0];
          if (Math.abs(den) < 0.05) { return; }
          var qx = o.p0[0] - l.p0[0], qy = o.p0[1] - l.p0[1];
          var t = (qx * o.dir[1] - qy * o.dir[0]) / den, u = (qx * l.dir[1] - qy * l.dir[0]) / den;
          if (Math.abs(t - tk) > 1.2 || u < o.raw[0] - 1.2 || u > o.raw[1] + 1.2) { return; }
          if (best === null || (k ? t < best : t > best)) { best = t; }
        });
        if (best !== null) { l.t[k] = best; l.end[k] = 'line'; return; }
        var sign = k ? 1 : -1, e = point(l, tk);
        if (ringDist(e[0], e[1], ring) > 1.6) { return; }
        var wall = exit(e, [l.dir[0] * sign, l.dir[1] * sign]);
        if (wall === null) { return; }
        l.t[k] = tk + sign * (wall.d + (wall.shared ? 0 : g.overhang * (l.kind === 'ridge' ? 1 : Math.SQRT2)));
        l.end[k] = wall.shared ? 'shared' : 'edge';
      });
    });
    // Ligne gardée si elle tient au moins par un bout (par les deux si elle fait moins de 2 m) : un bout de
    // ligne isolé vient d'une cheminée, d'un châssis ou d'une lucarne. Pièces de bout (abouts) : aux bouts
    // qui ne rejoignent ni une autre ligne ni le toit du voisin.
    var out = [];
    lines.forEach(function (l) {
      var length = Math.abs(l.t[1] - l.t[0]) * Math.sqrt(1 + l.tan * l.tan);
      var held = (l.end[0] ? 1 : 0) + (l.end[1] ? 1 : 0);
      if (length < 0.8 || !held || (length < 2 && held < 2)) { return; }
      var free = l.end.filter(function (e) { return e === null || e === 'edge'; }).length;
      out.push({ kind: l.kind, length: round(length, 2), ends: free, pans: l.pans, latlngs: [g.latlng(point(l, l.t[0])), g.latlng(point(l, l.t[1]))] });
    });
    var order = { ridge: 0, hip: 1, valley: 2 };
    return out.sort(function (l1, l2) { return order[l1.kind] - order[l2.kind] || l2.length - l1.length; });
  }

  // Dimensions pour les modèles de toiture : 4 pans selon le rectangle, 2 pans et appentis selon la pente
  // (L le long du faîtage ou de la gouttière, W dans le sens de la pente). Maison presque rectangulaire :
  // rectangle de même surface que le contour, pour ne pas compter les décrochements deux fois.
  // cut : maison mesurée sans ses tourelles (le creux où elles s'engagent n'est pas du toit de la maison) : rectangle
  // toujours ramené à la surface de la maison.
  function dimsFor(outer, rect, axis, footprint, cut) {
    var along = extent(outer, -axis[1], axis[0]), across = extent(outer, axis[0], axis[1]);
    var fit = function (L, W) {
      var k = L * W > 0 && (cut || footprint / (L * W) >= 0.8) ? Math.sqrt(Math.min(1, footprint / (L * W))) : 1;
      return { L: round(L * k), W: round(W * k) };
    };
    var round0 = round(2 * Math.sqrt(footprint / Math.PI));
    return { hip4: fit(rect.L, rect.W), gable2: fit(along, across), hip3: fit(along, across), shed: fit(along, across), flat: fit(rect.L, rect.W), tower: { L: round0, W: round0 } };
  }

  // Part des murs non mitoyens : côtés dans le sens de la pente (pignons, côtés d'appentis) et en travers (égouts).
  function openness(edges, axis) {
    var t = { along: [0, 0], across: [0, 0] };
    edges.forEach(function (e) {
      var k = Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]) >= 0.7 ? 'along' : 'across';
      t[k][0] += e.counted;
      t[k][1] += e.len;
    });
    return { along: t.along[1] > 0 ? round(t.along[0] / t.along[1], 3) : 1, across: t.across[1] > 0 ? round(t.across[0] / t.across[1], 3) : 1 };
  }

  // ---------- Pans à choisir, lucarnes ----------

  // Moindres carrés à 3 inconnues (un rien de régularisation : une colonne sans variation donne 0).
  function lsq3(xs, ys) {
    var m = [[1e-6, 0, 0], [0, 1e-6, 0], [0, 0, 1e-6]], v = [0, 0, 0];
    xs.forEach(function (x, k) {
      for (var i = 0; i < 3; i++) {
        v[i] += x[i] * ys[k];
        for (var j = 0; j < 3; j++) { m[i][j] += x[i] * x[j]; }
      }
    });
    var det = function (a) {
      return a[0][0] * (a[1][1] * a[2][2] - a[1][2] * a[2][1]) - a[0][1] * (a[1][0] * a[2][2] - a[1][2] * a[2][0]) + a[0][2] * (a[1][0] * a[2][1] - a[1][1] * a[2][0]);
    };
    var d = det(m);
    if (Math.abs(d) < 1e-12) { return null; }
    var b = [0, 1, 2].map(function (c) { return det(m.map(function (row, i) { return row.map(function (x, j) { return j === c ? v[i] : x; }); })) / d; });
    var se = 0;
    xs.forEach(function (x, k) { var e = ys[k] - (b[0] * x[0] + b[1] * x[1] + b[2] * x[2]); se += e * e; });
    return { b: b, rms: Math.sqrt(se / Math.max(1, xs.length)) };
  }

  // Points du relevé → bandes (une par rang, d'un seul tenant), en latitude et longitude, pour les dessiner.
  function strips(cells, g) {
    var byRow = {}, out = [];
    cells.forEach(function (i) { var r = Math.floor(i / g.w); (byRow[r] = byRow[r] || []).push(i % g.w); });
    Object.keys(byRow).forEach(function (key) {
      var r = Number(key), cs = byRow[key].sort(function (a, b) { return a - b; }), start = cs[0];
      for (var k = 1; k <= cs.length; k++) {
        if (k < cs.length && cs[k] === cs[k - 1] + 1) { continue; }
        var x0 = g.X(start) - g.px / 2, x1 = g.X(cs[k - 1]) + g.px / 2, y0 = g.Y(r) - g.py / 2, y1 = g.Y(r) + g.py / 2;
        out.push([g.latlng([x0, y0]), g.latlng([x1, y0]), g.latlng([x1, y1]), g.latlng([x0, y1])]);
        if (k < cs.length) { start = cs[k]; }
      }
    });
    return out;
  }
  function centerOf(cells, g) {
    var x = 0, y = 0;
    cells.forEach(function (i) { x += g.X(i % g.w); y += g.Y(Math.floor(i / g.w)); });
    return g.latlng([x / Math.max(1, cells.length), y / Math.max(1, cells.length)]);
  }

  // Pans des modèles d'après le rectangle du bâtiment le long de l'axe de la pente (axis : vers le bas du pan a).
  // 2 pans : a (vers axis) et b ; appentis : a ; 4 pans : long pans a et b, croupes c (vers l'avant du faîtage)
  // et d ; toit plat : a. Chacun : { key, u (sens de la pente), compass, shape, center } ; center (où écrire son
  // numéro) : au tiers haut du pan, loin des lucarnes qui partent du bas.
  function modelFaces(outer, axis, latlng, croupe) {
    var along = [-axis[1], axis[0]];
    var proj = function (dir) { var v = outer.map(function (p) { return p[0] * dir[0] + p[1] * dir[1]; }); return [Math.min.apply(null, v), Math.max.apply(null, v)]; };
    var A = proj(axis), D = proj(along), am = (A[0] + A[1]) / 2, dm = (D[0] + D[1]) / 2;
    var pt = function (d, a) { return latlng([along[0] * d + axis[0] * a, along[1] * d + axis[1] * a]); };
    var face = function (key, u, poly, at) {
      var la = 0, lo = 0;
      poly.forEach(function (q) { la += q[0]; lo += q[1]; });
      return { key: key, u: u, compass: compass(u[0], u[1]), shape: [poly], center: at ? [round(at[0], 7), round(at[1], 7)] : [round(la / poly.length, 7), round(lo / poly.length, 7)] };
    };
    var minus = function (v) { return [-v[0], -v[1]]; };
    var r = Math.max(0, ((D[1] - D[0]) - (A[1] - A[0])) / 2);
    var highA = pt(dm, am + 0.3 * (A[1] - am)), highB = pt(dm, am - 0.3 * (am - A[0]));
    // 3 pans : croupe au bout D[1] si elle est tournée comme « along », sinon au bout D[0] ; le faîtage s'arrête à
    // une demi-largeur de ce bout.
    var hw = (A[1] - A[0]) / 2, atEnd = !croupe || croupe[0] * along[0] + croupe[1] * along[1] >= 0;
    var tip = atEnd ? D[1] - hw : D[0] + hw, gableEnd = atEnd ? D[0] : D[1], hipEnd = atEnd ? D[1] : D[0], rm = (gableEnd + tip) / 2;
    var hip3 = [
      face('a', axis, [pt(gableEnd, am), pt(tip, am), pt(hipEnd, A[1]), pt(gableEnd, A[1])], pt(rm, am + 0.3 * (A[1] - am))),
      face('b', minus(axis), [pt(gableEnd, A[0]), pt(hipEnd, A[0]), pt(tip, am), pt(gableEnd, am)], pt(rm, am - 0.3 * (am - A[0]))),
      face('c', atEnd ? along : minus(along), [pt(hipEnd, A[0]), pt(hipEnd, A[1]), pt(tip, am)])
    ];
    return {
      hip3: hip3,
      gable2: [face('a', axis, [pt(D[0], am), pt(D[1], am), pt(D[1], A[1]), pt(D[0], A[1])], highA), face('b', minus(axis), [pt(D[0], A[0]), pt(D[1], A[0]), pt(D[1], am), pt(D[0], am)], highB)],
      shed: [face('a', axis, [pt(D[0], A[0]), pt(D[1], A[0]), pt(D[1], A[1]), pt(D[0], A[1])], pt(dm, A[0] + 0.3 * (A[1] - A[0])))],
      hip4: [
        face('a', axis, [pt(D[0], A[1]), pt(D[1], A[1]), pt(dm + r, am), pt(dm - r, am)], highA),
        face('b', minus(axis), [pt(D[1], A[0]), pt(D[0], A[0]), pt(dm - r, am), pt(dm + r, am)], highB),
        face('c', along, [pt(D[1], A[0]), pt(D[1], A[1]), pt(dm + r, am)]),
        face('d', minus(along), [pt(D[0], A[1]), pt(D[0], A[0]), pt(dm - r, am)])
      ],
      flat: [{ key: 'a', u: [0, 0], compass: '', shape: [outer.map(latlng)], center: pt(dm, am) }],
      tower: [{ key: 'a', u: [0, 0], compass: '', shape: [outer.map(latlng)], center: pt(dm, am) }]
    };
  }

  // Pan où est chaque lucarne (clé de panList) : toit découpé, celui du relevé ; sinon le pan du modèle qui descend
  // dans le même sens.
  function dormerHosts(res, kind) {
    var list = panList(res, kind).filter(function (f) { return f.key.charAt(0) !== 't'; });
    return (res.dormers || []).map(function (dm) {
      if (kind === 'complex') { return 'p' + dm.pan; }
      var host = null, best = -2;
      list.forEach(function (f) { var v = f.u[0] * dm.u[0] + f.u[1] * dm.u[1]; if (v > best) { best = v; host = f.key; } });
      return host;
    });
  }

  // Pans à choisir pour la forme retenue, numérotés dans cet ordre : { key, name, compass, slope, u, shape, center }.
  function panList(res, kind) {
    var list = kind === 'complex'
      ? (res.pans || []).map(function (p, i) { return { key: 'p' + i, compass: p.compass, slope: p.slope, u: p.u, shape: p.shape || [], center: p.center || null }; })
      : ((res.faces || {})[kind] || []).map(function (f) { return { key: f.key, compass: f.compass, slope: null, u: f.u, shape: f.shape, center: f.center }; });
    var total = {}, seen = {};
    list.forEach(function (p) { total[p.compass] = (total[p.compass] || 0) + 1; });
    list.forEach(function (p) {
      seen[p.compass] = (seen[p.compass] || 0) + 1;
      p.name = kind === 'flat' ? 'toit plat' : (kind === 'tower' ? 'toit de la tour' : p.compass + (total[p.compass] > 1 ? ' (' + seen[p.compass] + ')' : ''));
    });
    if (kind !== 'tower') {
      (res.turrets || []).forEach(function (t, i) {
        list.push({ key: 't' + i, compass: 'tour ' + t.compass, name: 'tour ronde ' + t.compass, slope: t.slope, u: [0, 0], shape: t.shape, center: t.center });
      });
    }
    return list;
  }

  // Lucarnes et chiens-assis dans le relevé : bosses nettement au-dessus du plan de leur pan (35 cm et plus, avec
  // leur pourtour à 12 cm), de 0,9 à 25 m², avec une façade (devant, une marche d'au moins 40 cm) et un dessus lisse
  // qui rejoint le toit au fond (une cheminée a un mur derrière ou un dessus plat ; un arbre n'est pas lisse).
  // Sorte : pointue en travers, lucarne à 2 pans (à croupe si son premier rang monte) ; sinon dessus qui descend
  // vers le fond, chien-assis ; sinon rampante.
  // g : w, h, px, py, X, Y, xmin, ymax, z, latlng ; roof : points du toit ; pans : avec cells, u, slope, count.
  function dormersIn(g, roof, pans) {
    var w = g.w, h = g.h, n = w * h, z = g.z;
    var total = pans.reduce(function (s, p) { return s + p.count; }, 0) || 1;
    var xy = function (i) { return [g.X(i % w), g.Y(Math.floor(i / w))]; };
    // Plan de chaque grand pan, recalculé sans ce qui dépasse (lucarnes, cheminées), sur son plus grand morceau d'un
    // seul tenant : les joues des lucarnes, rattachées à un pan par leur seule orientation (celles d'une lucarne du
    // long pan, à la croupe), sont ailleurs sur le toit et fausseraient son plan.
    var mains = pans.map(function (p) {
      return p.count < total * 0.12 || p.cells.length < 20 ? [] : pieces(p.cells, w, h).sort(function (a, b) { return b.length - a.length; })[0];
    });
    var planes = pans.map(function (p, k) {
      var main = mains[k];
      if (main.length < 20) { return null; }
      // De plus en plus serré (1 m, 60 cm, 30 cm) : le plan suit la plus grande partie du pan.
      var cells = main, plane = null;
      [1, 0.6, 0.3, 0.3].forEach(function (limit) {
        var next = planeFit(cells.map(function (i) { var q = xy(i); return [q[0], q[1], z[i]]; }));
        if (!next) { return; }
        plane = next;
        var kept = main.filter(function (i) { var q = xy(i); return Math.abs(z[i] - (next.a * q[0] + next.b * q[1] + next.c)) < limit; });
        if (kept.length >= 12) { cells = kept; }
      });
      return plane;
    });
    if (!planes.some(Boolean)) { return []; }
    var level = function (k, x, y) { var pl = planes[k]; return pl.a * x + pl.b * y + pl.c; };
    var above = function (k, i) { var q = xy(i); return z[i] - level(k, q[0], q[1]); };
    // Territoire de chaque grand pan : ses points bien dans son plan, puis de proche en proche sur le toit.
    var isRoof = new Uint8Array(n), owner = new Int16Array(n).fill(-1), queue = [];
    roof.forEach(function (i) { isRoof[i] = 1; });
    pans.forEach(function (p, k) {
      if (!planes[k]) { return; }
      mains[k].forEach(function (i) { if (owner[i] === -1 && Math.abs(above(k, i)) < 0.25) { owner[i] = k; queue.push(i); } });
    });
    var grow = function (from, rr, cc) {
      var j = rr * w + cc;
      if (rr < 0 || cc < 0 || rr >= h || cc >= w || !isRoof[j] || owner[j] !== -1) { return; }
      owner[j] = owner[from];
      queue.push(j);
    };
    for (var q = 0; q < queue.length; q++) {
      var i0 = queue[q], r0 = Math.floor(i0 / w), c0 = i0 % w;
      grow(i0, r0 + 1, c0); grow(i0, r0 - 1, c0); grow(i0, r0, c0 + 1); grow(i0, r0, c0 - 1);
    }
    // Points nettement au-dessus de leur pan (35 cm), en morceaux d'un seul tenant (voisins directs et en biais),
    // avec à côté et derrière ceux qui dépassent encore un peu (12 cm) : le fond de la bosse, là où elle rejoint le
    // toit (pas devant : le bas d'un vrai pan est souvent un peu relevé, sa façade ne se verrait plus).
    var lift = function (i) { return owner[i] >= 0 && !isNaN(z[i]) ? above(owner[i], i) : 0; };
    var up = new Uint8Array(n), seen = new Uint8Array(n), found = [];
    roof.forEach(function (i) { if (lift(i) > 0.35) { up[i] = 1; } });
    roof.forEach(function (start) {
      if (!up[start] || seen[start]) { return; }
      var part = [start], stack = [start], rim = [];
      seen[start] = 1;
      while (stack.length) {
        var i = stack.pop(), r = Math.floor(i / w), c = i % w, down = pans[owner[i]].u;
        for (var dr = -1; dr <= 1; dr++) {
          for (var dc = -1; dc <= 1; dc++) {
            var rr = r + dr, cc = c + dc, j = rr * w + cc;
            if (rr < 0 || cc < 0 || rr >= h || cc >= w || seen[j] || !isRoof[j]) { continue; }
            if (up[j]) { seen[j] = 1; part.push(j); stack.push(j); }
            else if (lift(j) > 0.12 && dc * g.px * down[0] - dr * g.py * down[1] < 0.3 * g.px) { seen[j] = 1; rim.push(j); }
          }
        }
      }
      splitAcross(g, part, rim, pans, owner, lift, xy).forEach(function (gp) {
        var d = dormerOf(g, gp.part, gp.rim, pans, owner, above, level, xy, gp.cut);
        if (d) { found.push(d); }
      });
      rim.forEach(function (j) { seen[j] = 0; });
    });
    return found;
  }

  // Lucarnes serrées, que le relevé (le point le plus haut de chaque case de 50 cm) a soudées en une seule bosse :
  // en travers de la pente, le dessus redescend nettement entre deux lucarnes (30 cm au moins sous les faîtages
  // ou les dessus de part et d'autre) ; la bosse est coupée à ces creux. Sinon la bosse entière.
  function splitAcross(g, part, rim, pans, owner, lift, xy) {
    var votes = {};
    part.forEach(function (i) { votes[owner[i]] = (votes[owner[i]] || 0) + 1; });
    var k = Number(Object.keys(votes).sort(function (a, b) { return votes[b] - votes[a]; })[0]);
    var u = pans[k].u, t = [-u[1], u[0]], bin = g.px;
    var sOf = function (i) { var q = xy(i); return q[0] * t[0] + q[1] * t[1]; };
    var s0 = Math.min.apply(null, part.map(sOf));
    var bOf = function (i) { return Math.floor((sOf(i) - s0) / bin); };
    var top = [];
    part.forEach(function (i) { var b = bOf(i); top[b] = Math.max(top[b] === undefined ? -Infinity : top[b], lift(i)); });
    var nb = top.length;
    for (var b0 = 0; b0 < nb; b0++) { if (top[b0] === undefined) { top[b0] = 0; } }
    var cuts = [];
    for (var b = 1; b < nb - 1; b++) {
      var left = Math.max.apply(null, top.slice(Math.max(0, b - 3), b)), right = Math.max.apply(null, top.slice(b + 1, b + 4));
      if (top[b] <= top[b - 1] && top[b] <= top[b + 1] && top[b] <= Math.min(left, right) - 0.3) { cuts.push(b); }
    }
    if (!cuts.length) { return [{ part: part, rim: rim }]; }
    // Morceaux entre les creux (au moins 2 colonnes, soit une lucarne d'un mètre).
    var spans = [], from = 0;
    cuts.concat([nb]).forEach(function (c) { if (c - from >= 2) { spans.push([from, c - 1]); } from = c + 1; });
    if (spans.length < 2) { return [{ part: part, rim: rim }]; }
    return spans.map(function (sp) {
      return {
        cut: true,
        part: part.filter(function (i) { var b = bOf(i); return b >= sp[0] && b <= sp[1]; }),
        rim: rim.filter(function (i) { var b = bOf(i); return b >= sp[0] - 1 && b <= sp[1] + 1; })
      };
    });
  }

  // Une bosse du toit (core : ses points nettement au-dessus du pan, rim : son pourtour un peu au-dessus) :
  // lucarne (sorte, largeur, hauteur de façade, pente, profondeur au sol) ou null.
  function dormerOf(g, core, rim, pans, owner, above, level, xy, cut) {
    var w = g.w, cells = core.concat(rim), area = cells.length * g.px * g.py;
    if (area < 0.6 || area > 25) { return null; }
    var votes = {};
    cells.forEach(function (i) { votes[owner[i]] = (votes[owner[i]] || 0) + 1; });
    var k = Number(Object.keys(votes).sort(function (a, b) { return votes[b] - votes[a]; })[0]);
    // Posée sur un seul pan (pas à la rencontre de deux toits) ...
    if (votes[k] < cells.length * 0.7) { return null; }
    var host = pans[k], u = host.u, t = [-u[1], u[0]], tanA = Math.tan(host.slope * DEG), inside = {};
    // Pas de lucarne sur un toit de moins de 20° (pas la place d'une façade).
    if (host.slope < 20) { return null; }
    cells.forEach(function (i) { inside[i] = 1; });
    // ... et entourée de son pan : la plupart des points autour d'elle sont sur son plan (pas un bord de toit, une
    // véranda, un arbre).
    var around = 0, plain = 0, met = {};
    cells.forEach(function (i) {
      var r = Math.floor(i / w), c = i % w;
      for (var dr = -1; dr <= 1; dr++) {
        for (var dc = -1; dc <= 1; dc++) {
          var rr = r + dr, cc = c + dc, j = rr * w + cc;
          if (rr < 0 || cc < 0 || rr >= g.h || cc >= w || inside[j] || met[j]) { continue; }
          met[j] = 1;
          around++;
          if (owner[j] === k && !isNaN(g.z[j]) && Math.abs(above(k, j)) < 0.25) { plain++; }
        }
      }
    });
    if (plain < around * 0.5) { return null; }
    // Repère de la bosse : s en travers de la pente, v en remontant la pente.
    var pts = cells.map(function (i, n) {
      var p = xy(i);
      return { x: p[0], y: p[1], s: p[0] * t[0] + p[1] * t[1], v: -(p[0] * u[0] + p[1] * u[1]), z: g.z[i], r: above(k, i), core: n < core.length };
    });
    // Largeur : sur les points nettement au-dessus du pan ; longueur dans la pente : avec le pourtour.
    var smin = Infinity, smax = -Infinity, vmin = Infinity, vmax = -Infinity;
    pts.forEach(function (p) {
      if (p.core) { smin = Math.min(smin, p.s); smax = Math.max(smax, p.s); }
      vmin = Math.min(vmin, p.v); vmax = Math.max(vmax, p.v);
    });
    var width = smax - smin + g.px * 0.8, extentV = vmax - vmin + g.py;
    if (width < 0.8 || width > 6.5 || extentV < 0.8 || extentV > 9) { return null; }
    // Pas tout le pan dans sa pente (marche entre deux niveaux, toit voisin plus haut) ; au moins 60 cm de façade.
    if (host.depth > 0 && extentV > host.depth * 0.8) { return null; }
    if (Math.max.apply(null, pts.map(function (p) { return p.core ? p.r : 0; })) < 0.6) { return null; }
    // Le point voisin, d'un pas dans le sens (dx, dy), hors de la bosse.
    var next = function (p, dx, dy) {
      var c = Math.floor((p.x + dx * g.px - g.xmin) / g.px), r = Math.floor((g.ymax - (p.y + dy * g.py)) / g.py), j = r * w + c;
      return c < 0 || r < 0 || c >= w || r >= g.h || inside[j] || isNaN(g.z[j]) ? null : j;
    };
    // Façade : sur son premier mètre, la bosse dépasse d'au moins 40 cm le toit juste devant elle (le relevé adoucit
    // le bord : le premier rang n'est souvent qu'à moitié haut) ; au fond, elle rejoint le pan : son dernier rang
    // dépasse au plus de ce que le pan monte en un pas et demi (une cheminée a un mur derrière).
    // Une lucarne au ras du mur (de 3 m de large au plus) : le toit à deux pas devant elle (le relevé étale le haut de
    // sa façade sur la case juste devant).
    var before = [], backs = [], flush = width <= 3;
    pts.forEach(function (p) {
      var f = next(p, u[0], u[1]), f2 = flush ? next(p, 2 * u[0], 2 * u[1]) : null, b = next(p, -u[0], -u[1]);
      if (f !== null) { before.push(f2 !== null ? Math.min(above(k, f), above(k, f2)) : above(k, f)); }
      if (b !== null) { backs.push(p.r - above(k, b)); }
    });
    var front = pts.filter(function (p) { return p.core && p.v - vmin < 2 * g.py; }).map(function (p) { return p.r; });
    if (before.length < 2 || !front.length || quantile(front, 0.75) - quantile(before, 0.5) < 0.4) { return null; }
    if (backs.length >= 2 && quantile(backs, 0.5) > Math.max(0.6, 0.15 + 1.5 * g.py * tanA)) { return null; }
    // Dessus : z = z0 + gv·v + kx·|s − faîtage|, lisse ; le faîtage d'une lucarne à 2 pans n'est pas toujours au
    // milieu des points relevés (un point tous les 50 cm) : celui qui colle le mieux, de préférence au milieu.
    // Sur les points nettement au-dessus du pan (le pourtour d'un vrai toit n'est pas tout à fait plan).
    var onTop = pts.filter(function (p) { return p.core; });
    if (onTop.length < 4) { onTop = pts; }
    var mid = (smin + smax) / 2, fit = null, sc = mid;
    for (var step = 0; step <= 8; step++) {
      var at0 = smin + (smax - smin) * step / 8;
      var f0 = lsq3(onTop.map(function (p) { return [1, p.v - vmin, Math.abs(p.s - at0)]; }), onTop.map(function (p) { return p.z; }));
      if (f0 && (!fit || f0.rms + 0.02 * Math.abs(at0 - mid) < fit.rms + 0.02 * Math.abs(sc - mid))) { fit = f0; sc = at0; }
    }
    // Dessus lisse : une grande bosse (plus de 3 m de large) au dessus irrégulier est une autre partie du toit (aile,
    // niveau, terrasse), pas une lucarne.
    if (!fit || fit.rms > 0.35 || (width > 3 && fit.rms > 0.12)) { return null; }
    var gv = fit.b[1], kx = fit.b[2], type, tanB, ridgeZ = fit.b[0];
    // Morceau d'une bosse coupée, au dessus plus bas au milieu que sur ses côtés : le creux entre deux choses, pas le
    // toit d'une lucarne.
    if (cut && kx > 0.3) { return null; }
    // La bosse rejoint le pan au fond : elle monte moins vite que lui (sinon : un morceau de toit plus haut).
    if (tanA - gv < 0.25) { return null; }
    // Dessus presque plat (moins de 6°) et petit : une cheminée, un coffre, s'il est étroit (une rampante peu pentue
    // est large) ; large, voir aussi sa façade plus bas.
    var flatTop = kx > -0.35 && gv > -0.02 && gv < 0.1 && area < 3;
    if (flatTop && width < 1.4) { return null; }
    if (kx < -0.45 || (kx < -0.15 && gv > 0.25 && width <= 2.5)) {
      // 2 pans ; sa croupe devant (capucine) fait monter les premiers rangs (sur une petite lucarne, la croupe
      // occupe une bonne part du dessus : il paraît moins pointu en travers).
      type = gv > 0.25 || kx > -0.45 ? 'hip' : 'gable';
      tanB = Math.min(-kx, 3);
      if (type === 'hip') {
        // Toit à croupe : le dessus descend du faîtage, à la même pente, en travers et vers l'avant (sa croupe).
        var hipFit = null;
        for (var vr = vmin; vr <= vmin + width; vr += g.py / 2) {
          var hf0 = lsq3(onTop.map(function (p) { return [1, Math.max(Math.abs(p.s - sc), vr - p.v), 0]; }), onTop.map(function (p) { return p.z; }));
          if (hf0 && (!hipFit || hf0.rms < hipFit.rms)) { hipFit = hf0; }
        }
        if (hipFit && -hipFit.b[1] > 0.2) { tanB = Math.min(-hipFit.b[1], 3); ridgeZ = hipFit.b[0]; }
      }
    } else if (gv < -0.03) {
      type = 'reverse';
      tanB = Math.min(-gv, 1.5);
    } else {
      type = 'shed';
      tanB = Math.max(0.05, Math.min(gv, tanA * 0.9));
    }
    // Hauteur de la façade : le dessus de la bosse au premier rang (à son égout pour une lucarne à 2 pans), au-dessus
    // du pan au même endroit, ramenée au nu de la façade (un quart de point devant le premier rang).
    var at = [sc * t[0] - vmin * u[0], sc * t[1] - vmin * u[1]];
    var top = ridgeZ + (type === 'gable' || type === 'hip' ? -tanB * width / 2 : 0);
    var hf = top - level(k, at[0], at[1]) + g.py * 0.25 * Math.max(0, tanA - gv);
    // Une façade d'au moins 60 cm (une fenêtre y tient) ; large et basse : une marche du toit ; étroite et très haute
    // devant : une cheminée sur un toit raide ; toit de lucarne bien plus raide que le toit : pas une lucarne.
    if (!(hf >= 0.6) || (width > 3.5 && hf < 1) || (width < 1.6 && hf > 2)) { return null; }
    // Dessus plat, petit et haut devant (plus d'1,50 m) : une souche de cheminée sur la pente, pas une lucarne.
    if (flatTop && hf > 1.5) { return null; }
    if ((type === 'gable' || type === 'hip') && Math.atan(tanB) / DEG > host.slope + 30) { return null; }
    // Profondeur au sol, comme le modèle de lucarne : là où son égout (2 pans) ou son toit rejoint le pan.
    var run = type === 'gable' || type === 'hip' ? tanA : (type === 'shed' ? tanA - tanB : tanA + tanB);
    var depth = run > 0.05 ? hf / run : extentV;
    if (!(depth > 0.5 && depth < 10)) { depth = extentV; }
    if (depth > 5) { return null; }
    return {
      type: type, width: round(width, 1), depth: round(depth, 1), frontHeight: round(hf, 1), slope: Math.round(Math.atan(tanB) / DEG),
      host: host, u: u, compass: compass(u[0], u[1]), cells: cells
    };
  }

  // ---------- Lignes du métré ----------

  // choice : { kind, slope (°), overhang (m), wallHeight (m), roof: bool, walls: bool, pans: [clés] ou null (tous),
  // dormers: [n° des lucarnes] ou null (toutes) }. openings : toit retiré sous les lucarnes, surfaceRow = n° (à partir
  // de 0) de la ligne du pan parmi celles ajoutées.
  function rows(res, choice, Core) {
    var out = { surfaces: [], lengths: [], counts: {}, openings: [], problems: [] };
    var kind = choice.kind || res.kind;
    var slope = Core.number(choice.slope), tan = slope > 0 && slope < 85 ? Math.tan(slope * DEG) : 0;
    var wallWanted = Core.number(choice.wallHeight);
    var delta = wallWanted > 0 && res.wallHeight > 0 ? wallWanted - res.wallHeight : 0;
    var baseWall = function (e) { return res.wallHeight > 0 ? Math.max(0, e.height + delta) : (wallWanted > 0 ? wallWanted : 0); };
    var axis = res.axis || [0, 1];
    var dims = res.dims[kind] || res.dims.gable2 || { L: 0, W: 0 };
    var eaveH = wallWanted > 0 ? wallWanted : res.wallHeight;
    // Pans choisis (tous par défaut) ; rowOf : pan → n° de sa ligne parmi celles ajoutées.
    var all = panList(res, kind), rowOf = {};
    var list = all.filter(function (f) { return f.key.charAt(0) !== 't'; });
    var picked = function (key) { return !choice.pans || choice.pans.indexOf(key) !== -1; };
    var everything = list.every(function (f) { return picked(f.key); }), anyPan = list.some(function (f) { return picked(f.key); });

    if (choice.roof) {
      if ((kind === 'gable2' || kind === 'hip3' || kind === 'hip4' || kind === 'shed') && anyPan) {
        // Pas de débord contre un mur mitoyen : le modèle le met des deux côtés, on le retire de la cote.
        var d = Core.number(choice.overhang) > 0 ? Core.number(choice.overhang) : 0;
        var open = (kind === 'hip4' ? res.openRect : res.open) || { along: 1, across: 1 };
        var tL = Math.max(0.1, dims.L - 2 * d * (1 - open.along)), tW = Math.max(0.1, dims.W - 2 * d * (1 - open.across));
        // Appentis : le modèle ne met le débord qu'en bas (le haut est contre un mur).
        if (kind === 'shed') { tW = Math.max(0.1, tW + d); }
        var t = Core.roofTemplate({
          kind: kind, length: Core.input(tL), width: Core.input(tW), slope: choice.slope, slopeUnit: 'deg',
          overhang: choice.overhang, wallHeight: '',
          faces: everything ? null : list.map(function (f) { return { key: f.key, name: f.compass, on: picked(f.key) }; })
        });
        if (t.problems.length) { out.problems = t.problems; return out; }
        out.surfaces = t.surfaces;
        out.lengths = t.lengths;
        out.counts = t.counts;
        // Un seul pan, mais libre en haut (pas contre un mur) : un faîtage, pas un solin.
        if (kind === 'shed') {
          var high = [0, 0];
          res.edges.forEach(function (e) { if (e.out[0] * axis[0] + e.out[1] * axis[1] < -0.7) { high[0] += e.counted; high[1] += e.len; } });
          if (high[1] > 0 && high[0] > high[1] / 2) {
            out.lengths.forEach(function (row) { if (row.type === 'flashing') { row.type = 'ridge'; row.label = 'Haut de pente (sans mur au-dessus)'; } });
          }
        }
        // Lignes des pans : le modèle entier (pans de toiture ; 3 ou 4 pans : long pans puis croupe(s)), ou un pan
        // par ligne.
        if (everything) {
          list.forEach(function (f) { rowOf[f.key] = (kind === 'hip4' || kind === 'hip3') && (f.key === 'c' || f.key === 'd') ? 1 : 0; });
        } else {
          var nth = 0;
          ['a', 'b', 'c', 'd'].forEach(function (key) { if (list.some(function (f) { return f.key === key && picked(key); })) { rowOf[key] = nth++; } });
        }
        // Descentes : avec la hauteur des murs, une longueur chacune.
        if (out.counts.downpipes && eaveH > 0) {
          out.lengths.push({ type: 'downpipe', label: 'Descentes', length: Core.input(eaveH), count: out.counts.downpipes });
          delete out.counts.downpipes;
        }
      } else if (kind === 'tower') {
        // Tour ronde : le modèle de la tour (cône, égout cintré, épi, raccords si elle est engagée dans la maison).
        if (picked('a')) {
          var tw = Core.roofTemplate({
            kind: 'tower', length: Core.input(dims.L), slope: choice.slope, slopeUnit: 'deg', overhang: choice.overhang,
            wallHeight: '', towerPart: String(res.towerPart || 1)
          });
          if (tw.problems.length) { out.problems = tw.problems; return out; }
          out.surfaces = tw.surfaces;
          out.lengths = tw.lengths;
          out.counts = tw.counts;
          rowOf.a = 0;
          if (out.counts.downpipes && eaveH > 0) {
            out.lengths.push({ type: 'downpipe', label: 'Descentes', length: Core.input(eaveH), count: out.counts.downpipes });
            delete out.counts.downpipes;
          }
        }
      } else if (kind === 'flat') {
        if (picked('a')) {
          var L = dims.L > 0 ? dims.L : Math.sqrt(res.footprint);
          out.surfaces.push({ type: 'roof', shape: 'rect', label: 'Toit plat', a: Core.input(L), b: '', h: Core.input((res.projected || res.footprint) / L), h2: '', slope: '', slope_unit: 'deg', count: '1' });
          out.lengths.push({ type: 'other', label: 'Contour du toit plat (relevés, acrotères)', length: Core.input(res.openLength), count: '1' });
          rowOf.a = 0;
        }
      } else if (kind === 'complex') {
        if (!res.pans.length && !(res.turrets || []).length) { out.problems.push('Pans du toit non trouvés : choisissez une forme (2 pans, 4 pans…) et indiquez la pente.'); return out; }
        var seen = {};
        res.pans.forEach(function (p, i) {
          var label = 'Pan ' + p.compass;
          seen[label] = (seen[label] || 0) + 1;
          if (!picked('p' + i)) { return; }
          // Surface vue de dessus du pan (sa part du toit mesuré), en rectangle de même longueur de gouttière.
          var area = (res.projected || res.footprint) * p.share;
          rowOf['p' + i] = out.surfaces.length;
          out.surfaces.push({
            type: 'roof', shape: 'rect', label: label + (seen[label] > 1 ? ' (' + seen[label] + ')' : ''),
            a: Core.input(p.span), b: '', h: Core.input(area / p.span), h2: '', slope: Core.input(Math.round(p.slope)), slope_unit: 'deg', count: '1'
          });
        });
        // Égouts et rives : le mur sous un pan est son égout (le pan qui descend vers lui) ; un pignon, une rive
        // pour chacun des deux pans qui montent le long de lui.
        var takes = function (indexes) {
          if (everything) { return 1; }
          var found = indexes.filter(function (i) { return i !== -1; });
          return found.length ? found.filter(function (i) { return picked('p' + i); }).length / found.length : 0;
        };
        var eaves = 0, verges = 0;
        res.edges.forEach(function (e) {
          if (e.counted <= 0.4) { return; }
          var best = -1, bestD = 0.5, plus = -1, minus = -1, bp = 0.5, bm = 0.5;
          res.pans.forEach(function (p, i) {
            var o = p.u[0] * e.out[0] + p.u[1] * e.out[1], a = p.u[0] * e.dir[0] + p.u[1] * e.dir[1];
            if (o > bestD) { bestD = o; best = i; }
            if (a > bp) { bp = a; plus = i; }
            if (-a > bm) { bm = -a; minus = i; }
          });
          if (e.gableArea > 0) {
            var rise = 2 * e.gableArea / e.len;
            verges += 2 * Math.sqrt(e.len * e.len / 4 + rise * rise) * (e.counted / e.len) * takes([plus, minus]);
          } else { eaves += e.counted * takes([best]); }
        });
        if (eaves > 0.05) { out.lengths.push({ type: 'eaves', label: 'Égouts (murs sans pignon)', length: Core.input(eaves), count: '1' }); }
        if (verges > 0.05) { out.lengths.push({ type: 'verge', label: 'Rives (pignons)', length: Core.input(verges), count: '1' }); }
        // Faîtages, arêtiers et noues trouvés, s'ils touchent un pan choisi : une ligne chacun (les pièces de bout en dépendent).
        var lines = (res.lines || []).filter(function (l) { return everything || !l.pans || l.pans.some(function (i) { return picked('p' + i); }); });
        var names = { ridge: 'Faîtage', hip: 'Arêtier', valley: 'Noue' };
        var totals = { ridge: 0, hip: 0, valley: 0 }, rank = { ridge: 0, hip: 0, valley: 0 };
        lines.forEach(function (l) { totals[l.kind]++; });
        var ridgeEnds = 0, hipEnds = 0;
        lines.forEach(function (l) {
          rank[l.kind]++;
          out.lengths.push({ type: l.kind, label: names[l.kind] + (totals[l.kind] > 1 ? ' ' + rank[l.kind] : '') + ' (relevé)', length: Core.input(l.length), count: '1' });
          if (l.kind === 'ridge') { ridgeEnds += l.ends; }
          if (l.kind === 'hip') { hipEnds += l.ends; }
        });
        if (totals.ridge) { out.counts.ridge_ends = String(ridgeEnds); }
        if (totals.hip) { out.counts.hip_ends = String(hipEnds); }
      }
      // Toit plus bas contre un mur de la maison : un solin le long du mur (si ce toit bas est choisi).
      stepRows((res.steps || []).filter(function (st) { return everything || list.some(function (f) { return picked(f.key) && f.compass === st.compass; }); }), function (st, name) {
        out.lengths.push({ type: 'flashing', label: 'Solin contre le mur ' + name, length: Core.input(st.length), count: '1' });
      });
      // Lucarnes choisies (toutes par défaut), par le modèle de lucarne ; les mêmes ensemble, nommées comme sur la
      // photo (L1, L2…) ; le toit sous elles est retiré du pan où elles sont, s'il est ajouté aussi.
      var groups = [], hosts = dormerHosts(res, kind);
      (res.dormers || []).forEach(function (dm, i) {
        if (choice.dormers && choice.dormers.indexOf(i) === -1) { return; }
        var host = hosts[i], key = [dm.type, dm.width, dm.depth, dm.frontHeight, dm.slope, host].join('|');
        var same = groups.filter(function (gr) { return gr.key === key; })[0];
        if (same) { same.count++; same.names.push('L' + (i + 1)); } else { groups.push({ key: key, d: dm, host: host, count: 1, names: ['L' + (i + 1)] }); }
      });
      groups.forEach(function (gr) {
        var lt = Core.roofTemplate({
          kind: 'dormer', dormerType: gr.d.type, length: Core.input(gr.d.width), width: Core.input(gr.d.depth), slope: String(gr.d.slope),
          slopeUnit: 'deg', frontHeight: Core.input(gr.d.frontHeight), count: String(gr.count)
        });
        if (lt.problems.length) { return; }
        var names = gr.names.join(', '), named = function (row) { return Object.assign({}, row, { label: names + ' – ' + row.label }); };
        out.surfaces = out.surfaces.concat(lt.surfaces.map(named));
        out.lengths = out.lengths.concat(lt.lengths.map(named));
        if (rowOf[gr.host] !== undefined) {
          (lt.openings || []).forEach(function (o) {
            out.openings.push(Object.assign({}, o, { label: 'Sous ' + (gr.count > 1 ? 'les lucarnes ' : 'la lucarne ') + names + ' (toit retiré)', surfaceRow: rowOf[gr.host] }));
          });
        }
      });
      // Tours rondes du contour (choisies) : le modèle de la tour, sa pente à elle ; leurs pièces (épi, fonds de
      // gouttière, descentes) s'ajoutent à celles de la maison, qui restent (plus de pièce déduite).
      var turrets = (res.turrets || []).filter(function (t, i) { return picked('t' + i); });
      if (turrets.length) {
        var pieces = Core.countsOf(out.lengths, out.counts);
        (res.turrets || []).forEach(function (t, i) {
          if (!picked('t' + i)) { return; }
          var tt = Core.roofTemplate({
            kind: 'tower', length: Core.input(t.diameter), slope: String(t.slope), slopeUnit: 'deg', overhang: choice.overhang,
            wallHeight: '', towerPart: String(t.part)
          });
          if (tt.problems.length) { return; }
          var name = function (row) { return Object.assign({}, row, { label: 'Tour ' + t.compass + ' – ' + row.label }); };
          rowOf['t' + i] = out.surfaces.length;
          out.surfaces = out.surfaces.concat(tt.surfaces.map(name));
          out.lengths = out.lengths.concat(tt.lengths.map(name));
          pieces.hip_meets += 1;
          pieces.ends += Core.number(tt.counts.ends);
          var pipes = Core.number(tt.counts.downpipes);
          if (pipes > 0) {
            pieces.downpipes += pipes;
            var pipeH = t.wallHeight > 0 ? t.wallHeight : eaveH;
            if (pipeH > 0) { out.lengths.push(name({ type: 'downpipe', label: 'Descentes', length: Core.input(pipeH), count: String(pipes) })); }
          }
        });
        out.counts = {};
        Object.keys(pieces).forEach(function (key) { out.counts[key] = String(pieces[key]); });
      }
    }

    if (choice.walls && kind === 'tower') {
      // Tour ronde : son mur rond, sans la partie collée à la maison.
      if (!(eaveH > 0)) { out.problems.push('Indiquez la hauteur des murs pour les façades.'); return out; }
      var free = res.edges.reduce(function (sum, e) { return sum + (e.counted >= 0.4 ? e.counted : 0); }, 0);
      if (free > 0) {
        out.surfaces.push({ type: 'wall', shape: 'rect', label: 'Mur de la tour', a: Core.input(free), b: '', h: Core.input(eaveH), h2: '', slope: '', slope_unit: 'deg', count: '1' });
      }
    } else if (choice.walls) {
      if (!(eaveH > 0)) { out.problems.push('Indiquez la hauteur des murs pour les façades.'); return out; }
      var groups = [];
      res.edges.forEach(function (e) {
        if (e.counted < 0.4) { return; }
        var hgt = baseWall(e), top = 0;
        if (!(hgt > 0)) { return; }
        var along = Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]);   // côté dans le sens de la pente
        // Pignon dont un bout est caché par une tourelle : pointe d'égale surface pour sa partie visible.
        var gableTop = e.span && res.halfAcross > 0 ? 2 * tan * tentArea(e.span[0], e.span[1], res.halfAcross) / e.len : e.len / 2 * tan;
        if (kind === 'gable2' && along > 0.9) { top = gableTop; }
        // 3 pans : pignon au bout opposé à la croupe seulement.
        var croupe = res.croupe || [-axis[1], axis[0]];
        if (kind === 'hip3' && along > 0.9 && e.out[0] * croupe[0] + e.out[1] * croupe[1] < 0) { top = gableTop; }
        if (kind === 'shed' && along > 0.9) { top = e.len * tan; }
        if (kind === 'shed' && e.out[0] * axis[0] + e.out[1] * axis[1] < -0.9) { hgt += dims.W * tan; }
        if (kind === 'complex' && e.gableArea > 0) { top = 2 * e.gableArea / e.len; }
        var gable = top > 0.05;
        var label = (gable ? 'Pignon ' : 'Façade ') + e.compass;
        var same = groups.filter(function (g) { return g.label === label && Math.abs(g.h - hgt) < 0.05 && Math.abs(g.top - top) < 0.05; })[0];
        if (same) { same.a += e.counted; } else { groups.push({ label: label, gable: gable, a: e.counted, h: hgt, top: top }); }
      });
      var count = {};
      groups.forEach(function (g) { count[g.label] = (count[g.label] || 0) + 1; });
      var nth = {};
      groups.forEach(function (g) {
        nth[g.label] = (nth[g.label] || 0) + 1;
        out.surfaces.push({
          type: g.gable ? 'gable' : 'wall', shape: g.gable ? 'gable' : 'rect',
          label: g.label + (count[g.label] > 1 ? ' (' + nth[g.label] + ')' : ''),
          a: Core.input(g.a), b: '', h: Core.input(g.h), h2: g.gable ? Core.input(g.h + g.top) : '', slope: '', slope_unit: 'deg', count: '1'
        });
      });
      // Mur rond de chaque tourelle (hors de la maison), à sa hauteur à elle.
      (res.turrets || []).forEach(function (t) {
        var hw = t.wallHeight > 0 ? t.wallHeight : eaveH;
        var tw = Core.roofTemplate({ kind: 'tower', length: Core.input(t.diameter), slope: String(t.slope), slopeUnit: 'deg', overhang: '0', wallHeight: Core.input(hw), towerPart: String(t.part) });
        tw.surfaces.filter(function (row) { return row.type === 'wall'; }).forEach(function (row) {
          out.surfaces.push(Object.assign({}, row, { label: 'Tour ' + t.compass + ' – ' + row.label }));
        });
      });
      // Mur ou pignon de la maison qui dépasse au-dessus d'un toit plus bas (appentis, véranda, garage).
      stepRows(res.steps, function (st, name) {
        out.surfaces.push({
          type: st.gable ? 'gable' : 'wall', shape: st.gable ? 'gable' : 'rect',
          label: (st.gable ? 'Pignon ' : 'Mur ') + name + ' au-dessus du toit bas',
          a: Core.input(st.length), b: '', h: Core.input(st.h), h2: st.gable ? Core.input(st.h2) : '', slope: '', slope_unit: 'deg', count: '1'
        });
      });
    }
    return out;
  }

  // Murs au-dessus d'un toit plus bas, nommés par leur côté (« est », « est (2) »…).
  function stepRows(list, add) {
    var seen = {}, total = {};
    (list || []).forEach(function (st) { total[st.compass] = (total[st.compass] || 0) + 1; });
    (list || []).forEach(function (st) {
      seen[st.compass] = (seen[st.compass] || 0) + 1;
      add(st, st.compass + (total[st.compass] > 1 ? ' (' + seen[st.compass] + ')' : ''));
    });
  }

  return {
    KINDS: KINDS, buildingsUrl: buildingsUrl, gridUrl: gridUrl, grid: grid, buildings: buildings,
    pick: pick, frame: frame, analyse: analyse, rows: rows, panList: panList, dormerHosts: dormerHosts
  };
}));

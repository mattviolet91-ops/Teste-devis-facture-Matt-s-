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
  var LAYERS = {
    surface: 'IGNF_LIDAR-HD_MNS_ELEVATION.ELEVATIONGRIDCOVERAGE.LAMB93',
    ground: 'IGNF_LIDAR-HD_MNT_ELEVATION.ELEVATIONGRIDCOVERAGE.LAMB93'
  };
  var KINDS = {
    gable2: 'Toit à 2 pans', hip4: 'Toit à 4 pans (croupes)', shed: 'Toit à 1 pan (appentis)',
    flat: 'Toit plat', complex: 'Toit à plusieurs pans'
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

  // Nombre de pans : on ajoute un groupe tant qu'il explique nettement mieux les directions du toit.
  function clusters(vecs) {
    if (vecs.length < 12) { return null; }
    var best = kmeans(vecs, seeds(vecs, 1));
    for (var k = 2; k <= 6; k++) {
      var init = seeds(vecs, k);
      if (init.length < k) { break; }
      var next = kmeans(vecs, init);
      var spread = best.inertia / vecs.length;
      // Directions déjà bien expliquées (bruit du relevé ≈ 4 à 6°) : on s'arrête.
      if (spread < 0.012) { break; }
      if (next.inertia < best.inertia * 0.6) { best = next; } else { break; }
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
    var edges = outer.map(function (a, k) {
      var b = outer[(k + 1) % outer.length], len = dist(a, b);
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
      var sharedPart = shared / steps;
      return {
        a: a, len: len, dir: dir, out: out, compass: compass(out[0], out[1]),
        shared: round(len * sharedPart), counted: round(len * (1 - sharedPart)),
        ground: grounds.length ? quantile(grounds, 0.5) : ground, profile: profile, height: 0, gableArea: 0
      };
    });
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
    if (measured && steepN > measured * 0.2) {
      warnings.push('Végétation au-dessus du toit, ou toit très découpé : vérifiez la pente et les surfaces.');
    }

    // Pans principaux (les petites parties : cheminée, lucarne, châssis… sont rattachées au pan voisin).
    var pans = [];
    var km = vecs.length >= 12 && flatN < measured * 0.6 ? clusters(vecs) : null;
    if (km) {
      var cents = [];
      km.sizes.forEach(function (s, j) { if (s >= vecs.length * 0.06) { cents.push(km.cents[j]); } });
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

    // Forme du toit.
    var kind = 'complex';
    if (!pans.length || flatN >= measured * 0.6) {
      kind = 'flat';
    } else if (pans.length === 1) {
      kind = rectangularity >= 0.8 ? 'shed' : 'complex';
    } else if (pans.length === 2) {
      kind = pans[0].u[0] * pans[1].u[0] + pans[0].u[1] * pans[1].u[1] < -0.85 && rectangularity >= 0.8 ? 'gable2' : 'complex';
    } else if (pans.length === 4 && rectangularity >= 0.85) {
      // Deux paires de pans opposés, à angle droit : 4 pans (croupes).
      var opp = function (p, q) { return p.u[0] * q.u[0] + p.u[1] * q.u[1] < -0.85; };
      var perp = function (p, q) { return Math.abs(p.u[0] * q.u[0] + p.u[1] * q.u[1]) < 0.4; };
      var a0 = pans[0], partner = pans.slice(1).filter(function (p) { return opp(a0, p); })[0];
      var rest = pans.slice(1).filter(function (p) { return p !== partner; });
      if (partner && rest.length === 2 && opp(rest[0], rest[1]) && perp(a0, rest[0])) { kind = 'hip4'; }
    }

    // Pente retenue : moyenne des pans principaux (pondérée par leur taille).
    var totalCount = pans.reduce(function (s, p) { return s + p.count; }, 0);
    var slopeAll = totalCount ? pans.reduce(function (s, p) { return s + p.slope * p.count; }, 0) / totalCount : 0;
    if (kind === 'gable2' || kind === 'hip4') {
      var top2 = pans.slice(0, kind === 'gable2' ? 2 : 4);
      var tc = top2.reduce(function (s, p) { return s + p.count; }, 0);
      slopeAll = top2.reduce(function (s, p) { return s + p.slope * p.count; }, 0) / tc;
    }
    var tan = Math.tan(slopeAll * DEG);

    // Axe de la pente (vers le bas du pan principal) : sert aux 2 pans et à l'appentis. Les murs étant
    // plus précis que le relevé, on prend la direction des murs la plus proche (à 25° près).
    var axis = [-rect.dir[1], rect.dir[0]];
    if (pans.length && kind !== 'hip4') {
      axis = pans[0].u;
      if (kind === 'gable2') {
        var ax = pans[0].u[0] - pans[1].u[0], ay = pans[0].u[1] - pans[1].u[1], al = Math.sqrt(ax * ax + ay * ay) || 1;
        axis = [ax / al, ay / al];
      }
      [[-rect.dir[1], rect.dir[0]], rect.dir].forEach(function (c) {
        var d = c[0] * axis[0] + c[1] * axis[1];
        if (Math.abs(d) >= Math.cos(25 * DEG)) { axis = d < 0 ? [-c[0], -c[1]] : [c[0], c[1]]; }
      });
    }

    edges.forEach(function (e) {
      // Pignon : le toit monte le long de ce mur (surface au-dessus de l'égout, mesurée à 40 cm du mur).
      var zsEdge = e.profile.map(function (p) { return p.z; }).filter(function (z) { return !isNaN(z); });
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
    // vers l'extérieur, hauteurs lissées entre les points du relevé) et ce qui reste haut contre le mur.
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
      if (kind === 'flat' || kind === 'hip4') { return true; }
      if (kind === 'gable2') { return Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]) < 0.5; }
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
      e.overhang = found.length >= 2 ? round(quantile(found, 0.5), 2) : null;
      // Toit ou objet haut qui continue au-delà du mur : bâtiment collé (absent du cadastre) ou arbre.
      e.attached = tried >= 3 && tall >= tried * 0.6;
      if (!e.attached && inner.length >= 2) { e.eave = quantile(inner, 0.5); }
    });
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

    result.kind = kind;
    result.pans = pans.map(function (p) {
      return { slope: p.slope, compass: p.compass, share: round(p.count / Math.max(1, totalCount), 3), span: p.span, depth: p.depth, u: p.u };
    });
    result.slope = kind === 'flat' ? 0 : Math.round(slopeAll);
    result.overhang = round(overhang);
    result.wallHeight = round(quantile(edges.filter(function (e) { return e.counted > 0.4; }).map(function (e) { return e.height; }), 0.5) || 0, 2);
    result.ridgeHeight = round(high - ground, 2);
    result.roofArea = round(projected * factor, 1);
    result.projected = round(projected, 1);
    result.axis = axis;
    result.dims = dimsFor(outer, rect, axis, footprint);
    result.open = openness(edges, axis);
    result.openRect = openness(edges, [-rect.dir[1], rect.dir[0]]);
    var latlng = function (p) { return [round(fr.lat0 + p[1] / fr.kLat, 7), round(fr.lon0 + p[0] / fr.kLon, 7)]; };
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
    pans.forEach(function (p) { pieces(p.cells, w, h).forEach(function (cells) { parts.push({ cells: cells }); }); });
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
      lines.push({ kind: kind, p0: p0, dir: dir, raw: [t0, t1], t: [t0, t1], end: [null, null], tan: tanLine });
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
      out.push({ kind: l.kind, length: round(length, 2), ends: free, latlngs: [g.latlng(point(l, l.t[0])), g.latlng(point(l, l.t[1]))] });
    });
    var order = { ridge: 0, hip: 1, valley: 2 };
    return out.sort(function (l1, l2) { return order[l1.kind] - order[l2.kind] || l2.length - l1.length; });
  }

  // Dimensions pour les modèles de toiture : 4 pans selon le rectangle, 2 pans et appentis selon la pente
  // (L le long du faîtage ou de la gouttière, W dans le sens de la pente). Maison presque rectangulaire :
  // rectangle de même surface que le contour, pour ne pas compter les décrochements deux fois.
  function dimsFor(outer, rect, axis, footprint) {
    var along = extent(outer, -axis[1], axis[0]), across = extent(outer, axis[0], axis[1]);
    var fit = function (L, W) {
      var k = L * W > 0 && footprint / (L * W) >= 0.8 ? Math.sqrt(Math.min(1, footprint / (L * W))) : 1;
      return { L: round(L * k), W: round(W * k) };
    };
    return { hip4: fit(rect.L, rect.W), gable2: fit(along, across), shed: fit(along, across), flat: fit(rect.L, rect.W) };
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

  // ---------- Lignes du métré ----------

  // choice : { kind, slope (°), overhang (m), wallHeight (m), roof: bool, walls: bool }.
  function rows(res, choice, Core) {
    var out = { surfaces: [], lengths: [], counts: {}, problems: [] };
    var kind = choice.kind || res.kind;
    var slope = Core.number(choice.slope), tan = slope > 0 && slope < 85 ? Math.tan(slope * DEG) : 0;
    var wallWanted = Core.number(choice.wallHeight);
    var delta = wallWanted > 0 && res.wallHeight > 0 ? wallWanted - res.wallHeight : 0;
    var baseWall = function (e) { return res.wallHeight > 0 ? Math.max(0, e.height + delta) : (wallWanted > 0 ? wallWanted : 0); };
    var axis = res.axis || [0, 1];
    var dims = res.dims[kind] || res.dims.gable2 || { L: 0, W: 0 };
    var eaveH = wallWanted > 0 ? wallWanted : res.wallHeight;

    if (choice.roof) {
      if (kind === 'gable2' || kind === 'hip4' || kind === 'shed') {
        // Pas de débord contre un mur mitoyen : le modèle le met des deux côtés, on le retire de la cote.
        var d = Core.number(choice.overhang) > 0 ? Core.number(choice.overhang) : 0;
        var open = (kind === 'hip4' ? res.openRect : res.open) || { along: 1, across: 1 };
        var tL = Math.max(0.1, dims.L - 2 * d * (1 - open.along)), tW = Math.max(0.1, dims.W - 2 * d * (1 - open.across));
        var t = Core.roofTemplate({
          kind: kind, length: Core.input(tL), width: Core.input(tW), slope: choice.slope, slopeUnit: 'deg',
          overhang: choice.overhang, wallHeight: ''
        });
        if (t.problems.length) { out.problems = t.problems; return out; }
        out.surfaces = t.surfaces;
        out.lengths = t.lengths;
        out.counts = t.counts;
        // Descentes : avec la hauteur des murs, une longueur chacune.
        if (out.counts.downpipes && eaveH > 0) {
          out.lengths.push({ type: 'downpipe', label: 'Descentes', length: Core.input(eaveH), count: out.counts.downpipes });
          delete out.counts.downpipes;
        }
      } else if (kind === 'flat') {
        var L = dims.L > 0 ? dims.L : Math.sqrt(res.footprint);
        out.surfaces.push({ type: 'roof', shape: 'rect', label: 'Toit plat', a: Core.input(L), b: '', h: Core.input((res.projected || res.footprint) / L), h2: '', slope: '', slope_unit: 'deg', count: '1' });
        out.lengths.push({ type: 'other', label: 'Contour du toit plat (relevés, acrotères)', length: Core.input(res.openLength), count: '1' });
      } else {
        if (!res.pans.length) { out.problems.push('Pans du toit non trouvés : choisissez une forme (2 pans, 4 pans…) et indiquez la pente.'); return out; }
        var seen = {};
        res.pans.forEach(function (p) {
          var label = 'Pan ' + p.compass;
          seen[label] = (seen[label] || 0) + 1;
          // Surface vue de dessus du pan (sa part du toit mesuré), en rectangle de même longueur de gouttière.
          var area = (res.projected || res.footprint) * p.share;
          out.surfaces.push({
            type: 'roof', shape: 'rect', label: label + (seen[label] > 1 ? ' (' + seen[label] + ')' : ''),
            a: Core.input(p.span), b: '', h: Core.input(area / p.span), h2: '', slope: Core.input(Math.round(p.slope)), slope_unit: 'deg', count: '1'
          });
        });
        var eaves = 0, verges = 0;
        res.edges.forEach(function (e) {
          if (e.counted <= 0.4) { return; }
          if (e.gableArea > 0) {
            var rise = 2 * e.gableArea / e.len;
            verges += 2 * Math.sqrt(e.len * e.len / 4 + rise * rise) * (e.counted / e.len);
          } else { eaves += e.counted; }
        });
        if (eaves > 0) { out.lengths.push({ type: 'eaves', label: 'Égouts (murs sans pignon)', length: Core.input(eaves), count: '1' }); }
        if (verges > 0) { out.lengths.push({ type: 'verge', label: 'Rives (pignons)', length: Core.input(verges), count: '1' }); }
        // Faîtages, arêtiers et noues trouvés : une ligne chacun (les pièces de bout en dépendent).
        var names = { ridge: 'Faîtage', hip: 'Arêtier', valley: 'Noue' };
        var totals = { ridge: 0, hip: 0, valley: 0 }, rank = { ridge: 0, hip: 0, valley: 0 };
        (res.lines || []).forEach(function (l) { totals[l.kind]++; });
        var ridgeEnds = 0, hipEnds = 0;
        (res.lines || []).forEach(function (l) {
          rank[l.kind]++;
          out.lengths.push({ type: l.kind, label: names[l.kind] + (totals[l.kind] > 1 ? ' ' + rank[l.kind] : '') + ' (relevé)', length: Core.input(l.length), count: '1' });
          if (l.kind === 'ridge') { ridgeEnds += l.ends; }
          if (l.kind === 'hip') { hipEnds += l.ends; }
        });
        if (totals.ridge) { out.counts.ridge_ends = String(ridgeEnds); }
        if (totals.hip) { out.counts.hip_ends = String(hipEnds); }
      }
      // Toit plus bas contre un mur de la maison : un solin le long du mur.
      stepRows(res.steps, function (st, name) {
        out.lengths.push({ type: 'flashing', label: 'Solin contre le mur ' + name, length: Core.input(st.length), count: '1' });
      });
    }

    if (choice.walls) {
      if (!(eaveH > 0)) { out.problems.push('Indiquez la hauteur des murs pour les façades.'); return out; }
      var groups = [];
      res.edges.forEach(function (e) {
        if (e.counted < 0.4) { return; }
        var hgt = baseWall(e), top = 0;
        if (!(hgt > 0)) { return; }
        var along = Math.abs(e.dir[0] * axis[0] + e.dir[1] * axis[1]);   // côté dans le sens de la pente
        if (kind === 'gable2' && along > 0.9) { top = e.len / 2 * tan; }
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
    pick: pick, frame: frame, analyse: analyse, rows: rows
  };
}));

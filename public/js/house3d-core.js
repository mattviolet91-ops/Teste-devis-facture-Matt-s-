// Maison en 3D d'après les dimensions du métré (modèle de toiture ou mesure automatique) : murs,
// soubassement, pans de toiture, pignons, brisis, lucarnes, gouttières et descentes, fenêtres, volets
// et porte. Donne des faces planes (polygones) rangées par partie (toiture, façade, soubassement,
// menuiseries, zinguerie), les cotes à afficher et les surfaces de toiture, pour vérifier qu'elles
// sont celles du métré. Sans dépendance : utilisable dans la page (window.House3DCore) et dans Node (tests).
// Repère : x le long de la maison (0 à L), y en travers (0 à W, la façade avant en y = 0), z vers le haut.
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(); } else { root.House3DCore = factory(); }
}(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  var DEG = Math.PI / 180;
  var KINDS = { gable2: 'Toit à 2 pans', hip4: 'Toit à 4 pans', shed: 'Appentis', lshape: 'Toit en L', mansard: 'Toit à la Mansart', flat: 'Toit plat' };
  var BASE = 0.5;      // hauteur du soubassement (m)
  // Tailles courantes (largeur, hauteur en m) quand le métré ne les donne pas.
  var SIZES = { window: [1.0, 1.25], french: [1.2, 2.15], door: [0.95, 2.15], garage: [2.4, 2.0] };
  var GUTTER = 0.12;   // section des gouttières (m)
  var PIPE = 0.08;     // section des descentes (m)

  // ---------- Petits calculs ----------

  function num(v) {
    if (typeof v === 'number') { return isFinite(v) ? v : 0; }
    var x = parseFloat(String(v === undefined || v === null ? '' : v).replace(/\s/g, '').replace(',', '.'));
    return isFinite(x) ? x : 0;
  }
  function sub(a, b) { return [a[0] - b[0], a[1] - b[1], a[2] - b[2]]; }
  function add(a, b) { return [a[0] + b[0], a[1] + b[1], a[2] + b[2]]; }
  function scale(a, k) { return [a[0] * k, a[1] * k, a[2] * k]; }
  function dot(a, b) { return a[0] * b[0] + a[1] * b[1] + a[2] * b[2]; }
  function cross(a, b) { return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]]; }
  function len(a) { return Math.sqrt(dot(a, a)); }
  function unit(a) { var l = len(a); return l > 1e-12 ? scale(a, 1 / l) : [0, 0, 0]; }
  function round(x, d) { var f = Math.pow(10, d === undefined ? 2 : d); return Math.round(x * f) / f; }
  // « 12,50 m » à la française.
  function metres(x) { return round(x, 2).toFixed(2).replace('.', ',') + ' m'; }

  // Normale (méthode de Newell) et aire d'un polygone plan.
  function newell(pts) {
    var n = [0, 0, 0];
    for (var i = 0; i < pts.length; i++) {
      var a = pts[i], b = pts[(i + 1) % pts.length];
      n[0] += (a[1] - b[1]) * (a[2] + b[2]);
      n[1] += (a[2] - b[2]) * (a[0] + b[0]);
      n[2] += (a[0] - b[0]) * (a[1] + b[1]);
    }
    return n;
  }
  function area(pts) { return len(newell(pts)) / 2; }

  // Sommets en double (pignon d'une croupe sans faîtage, par exemple) retirés.
  function clean(pts) {
    var out = [];
    pts.forEach(function (p) {
      var last = out[out.length - 1];
      if (!last || len(sub(p, last)) > 1e-6) { out.push(p); }
    });
    while (out.length > 1 && len(sub(out[0], out[out.length - 1])) <= 1e-6) { out.pop(); }
    return out;
  }

  // Découpe en triangles d'un polygone plan, même creux (méthode des oreilles), dans son plan.
  function triangulate(pts, normal) {
    var n = pts.length;
    if (n < 3) { return []; }
    if (n === 3) { return [[0, 1, 2]]; }
    var ax = Math.abs(normal[0]), ay = Math.abs(normal[1]), az = Math.abs(normal[2]);
    var i0 = ax >= ay && ax >= az ? 1 : 0, i1 = ax >= ay && ax >= az ? 2 : (ay >= az ? 2 : 1);
    var sign = (ax >= ay && ax >= az ? normal[0] : (ay >= az ? -normal[1] : normal[2])) >= 0 ? 1 : -1;
    var p2 = pts.map(function (p) { return [p[i0], p[i1]]; });
    var idx = [];
    for (var k = 0; k < n; k++) { idx.push(k); }
    var tris = [], guard = 0;
    var crossZ = function (a, b, c) { return (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]); };
    var inside = function (p, a, b, c) {
      var d1 = crossZ(a, b, p) * sign, d2 = crossZ(b, c, p) * sign, d3 = crossZ(c, a, p) * sign;
      return d1 > 1e-12 && d2 > 1e-12 && d3 > 1e-12;
    };
    while (idx.length > 3 && guard++ < 1000) {
      var cut = false;
      for (var i = 0; i < idx.length; i++) {
        var ia = idx[(i + idx.length - 1) % idx.length], ib = idx[i], ic = idx[(i + 1) % idx.length];
        var a = p2[ia], b = p2[ib], c = p2[ic];
        if (crossZ(a, b, c) * sign <= 1e-12) { continue; }
        var ear = true;
        for (var j = 0; j < idx.length && ear; j++) {
          var q = idx[j];
          if (q !== ia && q !== ib && q !== ic && inside(p2[q], a, b, c)) { ear = false; }
        }
        if (!ear) { continue; }
        tris.push([ia, ib, ic]);
        idx.splice(i, 1);
        cut = true;
        break;
      }
      if (!cut) { break; }
    }
    if (idx.length === 3) { tris.push([idx[0], idx[1], idx[2]]); }
    return tris;
  }

  // ---------- Construction ----------

  function Builder() {
    this.faces = [];
    this.cotes = [];
    this.roofArea = 0;
  }
  // part : toiture, facade, soubassement, menuiseries, zinguerie, vitre, existant, sol.
  // out : vers l'extérieur de la face (l'ordre des sommets est retourné au besoin).
  // tex : motif ('tiles' : rangs de tuiles, 'slats' : lames de volet, 'garage' : rainures).
  Builder.prototype.face = function (part, pts, out, tex, axes) {
    pts = clean(pts);
    if (pts.length < 3) { return null; }
    var n = newell(pts);
    if (len(n) < 1e-9) { return null; }
    if (out && dot(n, out) < 0) { pts = pts.slice().reverse(); n = scale(n, -1); }
    var normal = unit(n);
    var f = { part: part, pts: pts, normal: normal, tex: tex || null, tris: triangulate(pts, normal) };
    if (axes) {
      // Motif posé sur la face : u le long de l'égout, v dans le sens de la pente (en mètres).
      f.uv = pts.map(function (p) { var d = sub(p, axes.o); return [dot(d, axes.u), dot(d, axes.v)]; });
    }
    this.faces.push(f);
    if (part === 'toiture' && tex === 'tiles') { this.roofArea += area(pts); }
    return f;
  };
  // Pan de toiture : motif de tuiles orienté par son égout (de a vers b) et sa pente.
  Builder.prototype.pan = function (pts, eaveA, eaveB) {
    var u = unit(sub(eaveB, eaveA)), n = unit(newell(pts));
    if (n[2] < 0) { n = scale(n, -1); }
    var v = unit(cross(n, u));
    // v vers le bas de la pente.
    if (v[2] > 0) { v = scale(v, -1); }
    return this.face('toiture', pts, [0, 0, 1], 'tiles', { o: eaveA, u: u, v: v });
  };
  // Pavé (gouttière, descente, cheminée…) : 6 faces.
  Builder.prototype.box = function (part, min, max) {
    var x0 = min[0], y0 = min[1], z0 = min[2], x1 = max[0], y1 = max[1], z1 = max[2];
    this.face(part, [[x0, y0, z1], [x1, y0, z1], [x1, y1, z1], [x0, y1, z1]], [0, 0, 1]);
    this.face(part, [[x0, y0, z0], [x1, y0, z0], [x1, y1, z0], [x0, y1, z0]], [0, 0, -1]);
    this.face(part, [[x0, y0, z0], [x1, y0, z0], [x1, y0, z1], [x0, y0, z1]], [0, -1, 0]);
    this.face(part, [[x0, y1, z0], [x1, y1, z0], [x1, y1, z1], [x0, y1, z1]], [0, 1, 0]);
    this.face(part, [[x0, y0, z0], [x0, y1, z0], [x0, y1, z1], [x0, y0, z1]], [-1, 0, 0]);
    this.face(part, [[x1, y0, z0], [x1, y1, z0], [x1, y1, z1], [x1, y0, z1]], [1, 0, 0]);
  };
  // Rectangle posé devant un mur : origine o, direction du mur u (horizontale), normale vers l'extérieur n.
  Builder.prototype.onWall = function (part, o, u, n, a, b, w, h, gap, tex) {
    var z = [0, 0, 1], k = gap || 0.02;
    var p = function (s, t) { return add(add(add(o, scale(u, s)), scale(z, t)), scale(n, k)); };
    return this.face(part, [p(a, b), p(a + w, b), p(a + w, b + h), p(a, b + h)], n, tex, tex ? { o: p(a, b), u: u, v: [0, 0, -1] } : null);
  };
  // Cote : segment a → b, texte posé à « at » (0 à 1) le long du segment.
  Builder.prototype.cote = function (a, b, text, kind, at) { this.cotes.push({ a: a, b: b, text: text, kind: kind || 'length', at: at === undefined ? 0.5 : at }); };

  // Gouttière le long d'un égout (a → b, à la hauteur z), côté extérieur n (horizontal).
  function gutter(B, a, b, n) {
    var u = unit(sub(b, a)), side = scale(n, GUTTER), lo = -GUTTER;
    var p0 = add(a, scale(n, 0.02)), p1 = add(b, scale(n, 0.02));
    var c = [p0, p1, add(p1, side), add(p0, side)];
    var down = function (p) { return [p[0], p[1], p[2] + lo]; };
    B.face('zinguerie', [down(c[0]), down(c[1]), c[1], c[0]], scale(n, -1));
    B.face('zinguerie', [down(c[3]), down(c[2]), c[2], c[3]], n);
    B.face('zinguerie', [down(c[0]), down(c[1]), down(c[2]), down(c[3])], [0, 0, -1]);
    return u;
  }
  // Descente : du dessous de la gouttière au sol, le long du mur (point p au pied du mur, n vers l'extérieur).
  function downpipe(B, p, n, top) {
    var c = add(p, scale(n, 0.06 + PIPE / 2)), h = PIPE / 2;
    B.box('zinguerie', [c[0] - h, c[1] - h, 0.15], [c[0] + h, c[1] + h, top]);
  }

  // Ouvertures d'un mur : porte au milieu, fenêtres réparties, à l'étage au-dessus des fenêtres du bas.
  function openings(B, wall, list, hw) {
    var o = wall.o, u = wall.u, n = wall.n, Lw = wall.length;
    if (Lw < 1.2 || !list.length) { return; }
    var floors = hw >= 4.8 ? 2 : 1, floorH = hw / floors;
    var ground = [], upper = [];
    list.forEach(function (it) {
      for (var c = 0; c < Math.max(1, Math.round(it.count || 1)); c++) {
        if (it.type === 'window' && floors === 2 && upper.length < ground.filter(function (g) { return g.type === 'window'; }).length + 1) { upper.push(it); } else { ground.push(it); }
      }
    });
    // Porte d'entrée au milieu de la façade.
    ground.sort(function (a, b) { return (a.type === 'door' ? 0 : 1) - (b.type === 'door' ? 0 : 1); });
    var place = function (items, base) {
      if (!items.length) { return; }
      var door = items[0].type === 'door' ? items.shift() : null;
      var order = items.slice();
      if (door) { order.splice(Math.floor(order.length / 2), 0, door); }
      var step = Lw / order.length;
      order.forEach(function (it, i) {
        var w = Math.min(it.w, step * 0.62), h = Math.min(it.h, floorH - 0.35), mid = step * (i + 0.5);
        var sill = it.type === 'window' ? Math.min(base + 0.95, base + floorH - h - 0.25) : base;
        var a = mid - w / 2;
        if (it.type === 'garage') {
          B.onWall('menuiseries', o, u, n, a, sill, w, h, 0.03, 'garage');
          return;
        }
        // Encadrement, vitre, petits bois ; volets battants de chaque côté des fenêtres.
        B.onWall('menuiseries', o, u, n, a, sill, w, h, 0.03);
        if (it.type === 'door') {
          B.onWall('menuiseries', o, u, n, a + 0.08, sill, w - 0.16, h - 0.08, 0.045, 'door');
          B.onWall('vitre', o, u, n, a + w * 0.3, sill + h * 0.62, w * 0.4, h * 0.26, 0.05);
          return;
        }
        B.onWall('vitre', o, u, n, a + 0.07, sill + 0.07, w - 0.14, h - 0.14, 0.045);
        B.onWall('menuiseries', o, u, n, a + w / 2 - 0.03, sill + 0.07, 0.06, h - 0.14, 0.055);
        if ((it.type === 'window' || it.type === 'french') && step > w * 1.9) {
          B.onWall('menuiseries', o, u, n, a - w / 2 - 0.02, sill, w / 2, h, 0.06, 'slats');
          B.onWall('menuiseries', o, u, n, a + w + 0.02, sill, w / 2, h, 0.06, 'slats');
        }
      });
    };
    place(ground, 0);
    if (floors === 2) { place(upper, floorH); }
  }

  // Ouvertures par défaut quand le métré n'en dit rien : une porte et des fenêtres types.
  function defaultOpenings(hw, kind) {
    var floors = hw >= 4.8 ? 2 : 1;
    var win = { type: 'window', w: 1.0, h: 1.25, count: 1 };
    var front = [{ type: 'door', w: 0.95, h: 2.15, count: 1 }, { type: 'window', w: 1.0, h: 1.25, count: 2 }];
    if (floors === 2) { front.push({ type: 'window', w: 1.0, h: 1.25, count: 3 }); }
    return {
      front: front,
      back: kind === 'shed' ? [] : [{ type: 'window', w: 1.0, h: 1.25, count: floors === 2 ? 4 : 2 }],
      left: [win], right: [win]
    };
  }

  // Soubassement : bande au pied d'un mur.
  function base(B, wall) {
    B.onWall('soubassement', wall.o, wall.u, wall.n, -0.015, 0, wall.length + 0.03, BASE, 0.015);
  }

  // Mur vertical : rectangle (ou profil de pignon) le long de o → o + u·length, vers l'extérieur n.
  function wallFace(B, o, u, n, profile) {
    var pts = profile.map(function (p) { return [o[0] + u[0] * p[0], o[1] + u[1] * p[0], p[1]]; });
    return B.face('facade', pts, n);
  }

  /**
   * Maison d'après ses dimensions.
   * house : kind (gable2, hip4, shed, lshape, mansard, flat), length, width, overhang, wallHeight,
   * slope, slopeUnit (deg, pct ou rise), wingLength, wingWidth, brisisSlope, brisisHeight,
   * dormers {count, width, frontHeight, slope}, openings {front, back, left, right : [{type, w, h, count}]}, chimneys.
   */
  function build(house) {
    var h = house || {}, kind = KINDS[h.kind] ? h.kind : 'gable2', problems = [], notes = [];
    var L = num(h.length), W = num(h.width), d = Math.max(0, Math.min(1.2, num(h.overhang)));
    var hw = num(h.wallHeight);
    if (kind === 'hip4' && W > L) { var sw = L; L = W; W = sw; }
    if (!(L > 0) || !(W > 0)) { problems.push('Indiquez la longueur et la largeur de la maison.'); }
    if (!(hw > 0)) { hw = 3; notes.push('Hauteur des murs supposée : 3 m (non indiquée dans le métré).'); }
    var slope = num(h.slope), unitName = h.slopeUnit || 'deg';
    var run = kind === 'shed' ? W : W / 2;
    var a = unitName === 'rise' ? (run > 0 ? Math.atan(slope / run) : 0) : (unitName === 'pct' ? Math.atan(slope / 100) : slope * DEG);
    if (kind !== 'flat' && (!(a > 0) || a >= 85 * DEG)) { problems.push('Indiquez la pente du toit.'); }
    var L2w = num(h.wingLength), W2w = num(h.wingWidth);
    if (kind === 'lshape' && (!(L2w > 0) || !(W2w > 0))) { problems.push('Indiquez la longueur et la largeur de l\'aile.'); }
    var bAngle = num(h.brisisSlope) * DEG, hb = num(h.brisisHeight);
    if (kind === 'mansard' && (!(bAngle > 0) || bAngle >= 85 * DEG || !(hb > 0))) { problems.push('Indiquez la pente et la hauteur du brisis.'); }
    if (problems.length) { return { faces: [], cotes: [], problems: problems, notes: notes, roofArea: 0, kind: kind }; }

    var B = new Builder(), tan = Math.tan(a);
    var ze = hw - d * tan, zr = hw + W / 2 * tan;
    var walls = [], eaves = [], ridge = zr;
    var front = { o: [0, 0, 0], u: [1, 0, 0], n: [0, -1, 0], length: L, name: 'front' };
    var back = { o: [L, W, 0], u: [-1, 0, 0], n: [0, 1, 0], length: L, name: 'back' };
    var left = { o: [0, W, 0], u: [0, -1, 0], n: [-1, 0, 0], length: W, name: 'left' };
    var right = { o: [L, 0, 0], u: [0, 1, 0], n: [1, 0, 0], length: W, name: 'right' };

    if (kind === 'gable2' || kind === 'lshape') {
      if (kind === 'lshape' && W2w > W) { W2w = W; notes.push('Aile plus large que le corps principal : dessinée de la même largeur.'); }
      var wingW = kind === 'lshape' ? W2w : 0, xw = L - wingW, xc = L - wingW / 2;
      // Pan avant (plein), pan arrière (creusé par l'aile en L).
      B.pan([[-d, -d, ze], [L + d, -d, ze], [L + d, W / 2, zr], [-d, W / 2, zr]], [-d, -d, ze], [L + d, -d, ze]);
      var backPan = [[L + d, W + d, ze], [-d, W + d, ze], [-d, W / 2, zr], [L + d, W / 2, zr]];
      if (kind === 'lshape') {
        var yj = W - wingW / 2;
        backPan = [[L + d, W / 2, zr], [L + d, W + d, ze], [xc, yj, hw + (W - yj) * tan], [xw - d, W + d, ze], [-d, W + d, ze], [-d, W / 2, zr]];
      }
      B.pan(backPan, [L + d, W + d, ze], [-d, W + d, ze]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [xw, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [xw, 0], [xw, hw], [0, hw]]);
      // Pignons : x = 0 et x = L.
      [[0, -1], [L, 1]].forEach(function (g) {
        B.face('facade', [[g[0], 0, 0], [g[0], W, 0], [g[0], W, hw], [g[0], W / 2, zr], [g[0], 0, hw]], [g[1], 0, 0]);
      });
      eaves.push({ a: [-d, -d, ze], b: [L + d, -d, ze], n: [0, -1, 0], off: d, pipes: 2 });
      walls.push(front, left, right);
      if (kind === 'lshape') {
        var zrw = hw + wingW / 2 * tan, yE = W + L2w + d;
        ridge = Math.max(zr, zrw);
        B.pan([[xw - d, yE, ze], [xw - d, W + d, ze], [xc, W - wingW / 2, zrw], [xc, yE, zrw]], [xw - d, W + d, ze], [xw - d, yE, ze]);
        B.pan([[L + d, W + d, ze], [L + d, yE, ze], [xc, yE, zrw], [xc, W - wingW / 2, zrw]], [L + d, yE, ze], [L + d, W + d, ze]);
        // Murs de l'aile et son pignon.
        B.face('facade', [[xw, W, 0], [xw, W + L2w, 0], [xw, W + L2w, hw], [xw, W, hw]], [-1, 0, 0]);
        B.face('facade', [[L, W, 0], [L, W + L2w, 0], [L, W + L2w, hw], [L, W, hw]], [1, 0, 0]);
        B.face('facade', [[xw, W + L2w, 0], [L, W + L2w, 0], [L, W + L2w, hw], [xc, W + L2w, zrw], [xw, W + L2w, hw]], [0, 1, 0]);
        var backMain = { o: [xw, W, 0], u: [-1, 0, 0], n: [0, 1, 0], length: xw, name: 'back' };
        walls.push(backMain,
          { o: [xw, W + L2w, 0], u: [0, -1, 0], n: [-1, 0, 0], length: L2w, name: 'wing-left' },
          { o: [L, W, 0], u: [0, 1, 0], n: [1, 0, 0], length: L2w, name: 'wing-right' },
          { o: [L, W + L2w, 0], u: [-1, 0, 0], n: [0, 1, 0], length: wingW, name: 'wing-end' });
        eaves.push({ a: [xw - d, W + d, ze], b: [-d, W + d, ze], n: [0, 1, 0], off: d, pipes: 1 },
          { a: [xw - d, W + d, ze], b: [xw - d, yE, ze], n: [-1, 0, 0], off: d, pipes: 1 },
          { a: [L + d, W + d, ze], b: [L + d, yE, ze], n: [1, 0, 0], off: d, pipes: 1 });
        B.cote([xw, W + L2w + 0.8, 0.02], [L, W + L2w + 0.8, 0.02], 'Aile ' + metres(wingW), 'length');
        B.cote([L + 0.8, W, 0.02], [L + 0.8, W + L2w, 0.02], metres(L2w), 'length');
      } else {
        walls.push(back);
        eaves.push({ a: [L + d, W + d, ze], b: [-d, W + d, ze], n: [0, 1, 0], off: d, pipes: 2 });
      }
      B.cote([-d - 0.5, W / 2, 0], [-d - 0.5, W / 2, zr], 'Faîtage ' + metres(zr), 'height', 0.82);
    } else if (kind === 'hip4') {
      var xa = W / 2, xb = L - W / 2;
      B.pan([[-d, -d, ze], [L + d, -d, ze], [xb, W / 2, zr], [xa, W / 2, zr]], [-d, -d, ze], [L + d, -d, ze]);
      B.pan([[L + d, W + d, ze], [-d, W + d, ze], [xa, W / 2, zr], [xb, W / 2, zr]], [L + d, W + d, ze], [-d, W + d, ze]);
      B.pan([[-d, W + d, ze], [-d, -d, ze], [xa, W / 2, zr]], [-d, W + d, ze], [-d, -d, ze]);
      B.pan([[L + d, -d, ze], [L + d, W + d, ze], [xb, W / 2, zr]], [L + d, -d, ze], [L + d, W + d, ze]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [L, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      B.face('facade', [[0, 0, 0], [0, W, 0], [0, W, hw], [0, 0, hw]], [-1, 0, 0]);
      B.face('facade', [[L, 0, 0], [L, W, 0], [L, W, hw], [L, 0, hw]], [1, 0, 0]);
      walls.push(front, back, left, right);
      // Gouttière tout autour ; les descentes sur les long pans (comme le métré).
      eaves.push({ a: [-d, -d, ze], b: [L + d, -d, ze], n: [0, -1, 0], off: d, pipes: 2 }, { a: [L + d, W + d, ze], b: [-d, W + d, ze], n: [0, 1, 0], off: d, pipes: 2 },
        { a: [-d, W + d, ze], b: [-d, -d, ze], n: [-1, 0, 0], off: d, pipes: 0 }, { a: [L + d, -d, ze], b: [L + d, W + d, ze], n: [1, 0, 0], off: d, pipes: 0 });
      B.cote([-d - 0.5, W / 2, 0], [-d - 0.5, W / 2, zr], 'Faîtage ' + metres(zr), 'height', 0.82);
    } else if (kind === 'shed') {
      // Appentis contre un mur existant (côté y = W) : le toit descend vers la façade basse (y = 0).
      var zh = hw + W * tan;
      ridge = zh;
      B.pan([[-d, -d, ze], [L + d, -d, ze], [L + d, W, zh], [-d, W, zh]], [-d, -d, ze], [L + d, -d, ze]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      B.face('facade', [[0, 0, 0], [0, W, 0], [0, W, zh], [0, 0, hw]], [-1, 0, 0]);
      B.face('facade', [[L, 0, 0], [L, W, 0], [L, W, zh], [L, 0, hw]], [1, 0, 0]);
      // Le mur existant, derrière (teinte neutre).
      B.box('existant', [-d - 0.6, W, 0], [L + d + 0.6, W + 0.3, zh + 1.2]);
      walls.push(front, left, right);
      eaves.push({ a: [-d, -d, ze], b: [L + d, -d, ze], n: [0, -1, 0], off: d, pipes: 2 });
      B.cote([-d - 0.5, W, 0], [-d - 0.5, W, zh], 'Haut de pente ' + metres(zh), 'height', 0.82);
    } else if (kind === 'mansard') {
      // Brisis raide au pied, terrasson en haut ; débord seulement en rive (le brisis part du haut des murs).
      var rb = hb / Math.tan(bAngle);
      if (rb >= W / 2) { rb = W / 2 * 0.8; notes.push('Brisis trop large pour la maison : dessiné moins profond.'); }
      var zb = hw + hb, zt = zb + (W / 2 - rb) * tan;
      ridge = zt;
      B.pan([[-d, 0, hw], [L + d, 0, hw], [L + d, rb, zb], [-d, rb, zb]], [-d, 0, hw], [L + d, 0, hw]);
      B.pan([[-d, rb, zb], [L + d, rb, zb], [L + d, W / 2, zt], [-d, W / 2, zt]], [-d, rb, zb], [L + d, rb, zb]);
      B.pan([[L + d, W, hw], [-d, W, hw], [-d, W - rb, zb], [L + d, W - rb, zb]], [L + d, W, hw], [-d, W, hw]);
      B.pan([[L + d, W - rb, zb], [-d, W - rb, zb], [-d, W / 2, zt], [L + d, W / 2, zt]], [L + d, W - rb, zb], [-d, W - rb, zb]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [L, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      [[0, -1], [L, 1]].forEach(function (g) {
        B.face('facade', [[g[0], 0, 0], [g[0], W, 0], [g[0], W, hw], [g[0], W - rb, zb], [g[0], W / 2, zt], [g[0], rb, zb], [g[0], 0, hw]], [g[1], 0, 0]);
      });
      walls.push(front, back, left, right);
      eaves.push({ a: [-d, -0.02, hw], b: [L + d, -0.02, hw], n: [0, -1, 0], off: 0.02, pipes: 2 }, { a: [L + d, W + 0.02, hw], b: [-d, W + 0.02, hw], n: [0, 1, 0], off: 0.02, pipes: 2 });
      B.cote([-d - 0.5, rb, hw], [-d - 0.5, rb, zb], 'Brisis ' + metres(hb), 'height', 0.45);
      B.cote([-d - 0.5, W / 2, 0], [-d - 0.5, W / 2, zt], 'Faîtage ' + metres(zt), 'height', 0.9);
    } else {
      // Toit plat : dalle et acrotère.
      ridge = hw + 0.4;
      B.face('toiture', [[0, 0, hw], [L, 0, hw], [L, W, hw], [0, W, hw]], [0, 0, 1], 'flat', { o: [0, 0, hw], u: [1, 0, 0], v: [0, -1, 0] });
      B.roofArea = L * W;
      var t = 0.25, z1 = hw + 0.4;
      B.box('facade', [-t, -t, hw], [L + t, 0, z1]);
      B.box('facade', [-t, W, hw], [L + t, W + t, z1]);
      B.box('facade', [-t, 0, hw], [0, W, z1]);
      B.box('facade', [L, 0, hw], [L + t, W, z1]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [L, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      B.face('facade', [[0, 0, 0], [0, W, 0], [0, W, hw], [0, 0, hw]], [-1, 0, 0]);
      B.face('facade', [[L, 0, 0], [L, W, 0], [L, W, hw], [L, 0, hw]], [1, 0, 0]);
      walls.push(front, back, left, right);
    }

    // Lucarnes sur le pan avant (2 pans, 4 pans, toit en L).
    var dm = h.dormers || null, nd = dm ? Math.max(0, Math.min(6, Math.round(num(dm.count)))) : 0;
    if (nd && (kind === 'gable2' || kind === 'hip4' || kind === 'lshape')) {
      var wd = num(dm.width) || 1.2, hf = num(dm.frontHeight) || 1.2, dsv = num(dm.slope) || 40;
      var ds = dm.slopeUnit === 'pct' ? Math.atan(dsv / 100) : (dm.slopeUnit === 'rise' ? Math.atan(dsv / (wd / 2)) : dsv * DEG);
      if (!(ds > 0) || ds >= 80 * DEG) { ds = 40 * DEG; }
      var start = kind === 'hip4' ? W / 2 + 0.3 : 0.3, end = kind === 'hip4' ? L - W / 2 - 0.3 : L - 0.3;
      var span = end - start, yf = Math.min(0.7, W / 6);
      wd = Math.min(wd, span / nd - 0.4);
      if (wd > 0.4) {
        for (var k = 0; k < nd; k++) {
          var cx = start + span * (k + 0.5) / nd, x0 = cx - wd / 2, x1 = cx + wd / 2;
          var zf = hw + yf * tan, zde = zf + hf, zdr = zde + wd / 2 * Math.tan(ds);
          if (zdr > zr - 0.15) { zdr = zr - 0.15; zde = Math.min(zde, zdr - 0.1); }
          var yb = (zde - hw) / tan, yrb = (zdr - hw) / tan, yo = yf - 0.15;
          B.pan([[x0 - 0.1, yo, zde - 0.1 * Math.tan(ds)], [x0, yb, zde], [cx, yrb, zdr], [cx, yo, zdr]], [x0 - 0.1, yo, zde - 0.1 * Math.tan(ds)], [x0, yb, zde]);
          B.pan([[x1 + 0.1, yo, zde - 0.1 * Math.tan(ds)], [cx, yo, zdr], [cx, yrb, zdr], [x1, yb, zde]], [x1 + 0.1, yo, zde - 0.1 * Math.tan(ds)], [x1, yb, zde]);
          B.face('facade', [[x0, yf, zf], [x1, yf, zf], [x1, yf, zde], [cx, yf, zdr], [x0, yf, zde]], [0, -1, 0]);
          B.face('facade', [[x0, yf, zf], [x0, yf, zde], [x0, yb, zde]], [-1, 0, 0]);
          B.face('facade', [[x1, yf, zf], [x1, yf, zde], [x1, yb, zde]], [1, 0, 0]);
          var ww = wd * 0.56, wh = Math.min(hf * 0.72, 1.2), wz = zf + (zde - zf - wh) * 0.6;
          var dwall = { o: [x0, yf, 0], u: [1, 0, 0], n: [0, -1, 0] };
          B.onWall('menuiseries', dwall.o, dwall.u, dwall.n, (wd - ww) / 2, wz, ww, wh, 0.03);
          B.onWall('vitre', dwall.o, dwall.u, dwall.n, (wd - ww) / 2 + 0.06, wz + 0.06, ww - 0.12, wh - 0.12, 0.045);
        }
      }
    } else if (nd) {
      notes.push('Lucarnes non dessinées sur ce modèle de toit.');
    }

    // Cheminées : sur le pan arrière, près du faîtage.
    var nc = Math.max(0, Math.min(3, Math.round(num(h.chimneys))));
    for (var c = 0; c < nc && kind !== 'flat' && kind !== 'mansard'; c++) {
      var chx = L * (c + 1) / (nc + 1), chy = kind === 'shed' ? W * 0.7 : W / 2 + 0.55;
      var roofAt = kind === 'shed' ? hw + chy * tan : hw + (W - chy) * tan;
      B.box('facade', [chx - 0.3, chy - 0.25, roofAt - 0.3], [chx + 0.3, chy + 0.25, Math.max(ridge, roofAt) + 0.7]);
      B.box('zinguerie', [chx - 0.34, chy - 0.29, Math.max(ridge, roofAt) + 0.7], [chx + 0.34, chy + 0.29, Math.max(ridge, roofAt) + 0.78]);
    }

    // Soubassement, ouvertures, gouttières et descentes.
    var given = h.openings && typeof h.openings === 'object' ? h.openings : null;
    var plan = given || defaultOpenings(hw, kind);
    walls.forEach(function (w) {
      base(B, w);
      var list = (plan[w.name] || []).map(function (it) {
        var type = it.type || 'window', size = SIZES[type] || SIZES.window;
        return { type: type, w: num(it.w) || size[0], h: num(it.h) || size[1], count: num(it.count) || 1 };
      });
      openings(B, w, list, hw);
    });
    eaves.forEach(function (e) {
      gutter(B, e.a, e.b, e.n);
      if (!e.pipes) { return; }
      // Descentes au bout de l'égout (aux deux bouts s'il en faut 2 et qu'il fait 8 m ou plus), le long du mur.
      var lenE = len(sub(e.b, e.a)), u0 = unit(sub(e.b, e.a));
      var ends = e.pipes === 2 && lenE >= 8 ? [[e.a, 1], [e.b, -1]] : [[e.b, -1]];
      ends.forEach(function (end) {
        var p = end[0], foot = add(p, scale(u0, end[1] * (d + 0.25)));
        var wallFoot = [foot[0] - e.n[0] * (e.off + 0.02), foot[1] - e.n[1] * (e.off + 0.02), 0];
        downpipe(B, wallFoot, e.n, p[2] - GUTTER);
        // Coude : de la gouttière au mur.
        var g = add(foot, scale(e.n, 0.06 + PIPE / 2)), wp = add(wallFoot, scale(e.n, 0.06 + PIPE / 2));
        B.box('zinguerie', [Math.min(g[0], wp[0]) - PIPE / 2, Math.min(g[1], wp[1]) - PIPE / 2, p[2] - GUTTER - 0.25],
          [Math.max(g[0], wp[0]) + PIPE / 2, Math.max(g[1], wp[1]) + PIPE / 2, p[2] - GUTTER - 0.15]);
      });
    });

    // Cotes : longueur, largeur, hauteur des murs, pente.
    B.cote([0, -1.1, 0.02], [L, -1.1, 0.02], metres(L), 'length');
    B.cote([-1.1, 0, 0.02], [-1.1, W, 0.02], metres(W), 'length');
    B.cote([L + 0.6, -0.6, 0], [L + 0.6, -0.6, hw], 'Murs ' + metres(hw), 'height');
    if (kind !== 'flat') {
      var deg = Math.round(a / DEG);
      var py = kind === 'mansard' ? (rb + W / 2) / 2 : W / 4;
      var pz = kind === 'shed' ? hw + py * tan : (kind === 'mansard' ? ridge - (W / 2 - py) * tan : hw + py * tan);
      var px = kind === 'hip4' ? L / 2 : (kind === 'lshape' ? (L - W2w) * 0.45 : L * 0.42);
      B.cote([px, py, pz], [px, py, pz], 'Pente ' + deg + '°', 'label');
    }

    var bounds = { min: [Infinity, Infinity, 0], max: [-Infinity, -Infinity, -Infinity] };
    B.faces.forEach(function (f) {
      f.pts.forEach(function (p) {
        for (var i = 0; i < 3; i++) { bounds.min[i] = Math.min(bounds.min[i], p[i]); bounds.max[i] = Math.max(bounds.max[i], p[i]); }
      });
    });
    // Emprise au sol (pour l'ombre douce) : corps principal, et l'aile.
    var footprint = [[0, 0, L, W]];
    if (kind === 'lshape') { footprint.push([L - W2w, W, L, W + L2w]); }
    if (kind === 'shed') { footprint.push([-d - 0.6, W, L + d + 0.6, W + 0.3]); }

    return {
      kind: kind, label: KINDS[kind], faces: B.faces, cotes: B.cotes, bounds: bounds, footprint: footprint,
      roofArea: round(B.roofArea, 2), ridge: round(ridge, 2), wallHeight: hw, problems: [], notes: notes
    };
  }

  /**
   * Portes, fenêtres et cheminées du métré, réparties sur les murs de la maison 3D.
   * rows : lignes « Ouvertures » du métré ({kind, label, w, h, count, surface}) ou ({type, a, b, count, surface}).
   * surfaces : lignes « Surfaces » du métré ({type, label}), pour savoir de quel mur l'ouverture est déduite.
   */
  function openingsFrom(rows, surfaces) {
    var plan = { front: [], back: [], left: [], right: [] }, chimneys = 0, n = 0, sides = 0;
    var total = function (list) { return list.reduce(function (s, it) { return s + it.count; }, 0); };
    (rows || []).forEach(function (r) {
      var kind = String(r.kind || r.type || ''), count = Math.max(1, Math.round(num(r.count) || 1));
      if (kind === 'chimney') { chimneys += count; return; }
      if (kind === 'roof_window' || kind === 'vent') { return; }
      var label = String(r.label || '').toLowerCase();
      var type = ['window', 'door', 'french', 'garage'].indexOf(kind) !== -1 ? kind
        : (/garage/.test(label) ? 'garage' : (/porte.?fen/.test(label) ? 'french' : (/porte/.test(label) ? 'door' : 'window')));
      // Cotes en cm (ex. 120) : lues en mètres.
      var w = num(r.w !== undefined ? r.w : r.a), h = num(r.h !== undefined ? r.h : r.b);
      if (w > 10) { w = w / 100; }
      if (h > 10) { h = h / 100; }
      var item = { type: type, w: w, h: h, count: count };
      var ref = r.surface, where = '';
      if (surfaces && /^\d+$/.test(String(ref || ''))) {
        var s = surfaces[Number(ref) - 1] || {};
        where = String(s.type || '') + ' ' + String(s.label || '');
      } else {
        where = String(ref || '');
      }
      where = where.toLowerCase();
      var side = /gable|pignon|croupe|c[ôo]t[ée]|jou/.test(where) ? (sides++ % 2 ? 'right' : 'left')
        : (type === 'door' || type === 'garage' ? 'front' : (total(plan.front) <= total(plan.back) ? 'front' : 'back'));
      plan[side].push(item);
      n++;
    });
    return { openings: n ? plan : null, chimneys: chimneys };
  }

  return { build: build, openingsFrom: openingsFrom, kinds: KINDS, area: area, triangulate: triangulate, metres: metres };
}));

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
  var KINDS = { gable2: 'Toit à 2 pans', hip3: 'Toit à 3 pans', hip4: 'Toit à 4 pans', shed: 'Appentis', lshape: 'Toit en L', mansard: 'Toit à la Mansart', flat: 'Toit plat' };
  var BASE = 0.5;      // hauteur du soubassement (m)
  // Tailles courantes (largeur, hauteur en m) quand le métré ne les donne pas.
  var SIZES = { window: [1.0, 1.25], french: [1.2, 2.15], door: [0.95, 2.15], garage: [2.4, 2.0] };
  var GUTTER = 0.12;   // section des gouttières (m)
  var PIPE = 0.08;     // section des descentes (m)
  var STEP = 0.15;     // marche devant les portes (m)
  var PARAPET = 0.22;  // épaisseur de l'acrotère d'un toit plat (m)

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
    this.pans = [];      // pans du toit principal : contour, égout (a, b), axes (u le long de l'égout, v vers le bas), normale
    this.dormers = [];   // lucarnes, fenêtres de toit, cheminées et sorties de toit dessinées
    this.windows = [];
    this.stacks = [];
    this.vents = [];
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
    if (part === 'toiture' && tex === 'tiles' && this.counting !== false) { this.roofArea += area(pts); }
    return f;
  };
  // Pan de toiture : motif de tuiles orienté par son égout (de a vers b) et sa pente.
  Builder.prototype.pan = function (pts, eaveA, eaveB) {
    var u = unit(sub(eaveB, eaveA)), n = unit(newell(pts));
    if (n[2] < 0) { n = scale(n, -1); }
    var v = unit(cross(n, u));
    // v vers le bas de la pente.
    if (v[2] > 0) { v = scale(v, -1); }
    if (this.counting !== false) { this.pans.push({ pts: clean(pts), a: eaveA, b: eaveB, u: u, v: v, n: n }); }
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

  // Place des ouvertures d'un mur : porte au milieu, fenêtres réparties, à l'étage au-dessus des fenêtres du bas.
  // Rend [{type, a (depuis le début du mur), z (bas), w, h, shutters}].
  function placeOpenings(wall, list, hw) {
    var Lw = wall.length, placed = [];
    if (Lw < 1.2 || !list.length) { return placed; }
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
        var w = Math.min(it.w, step * 0.62), h = Math.min(it.h, floorH - 0.35), mid = step * (i + 0.5), z = base;
        if (it.type === 'window') { z = Math.min(base + 0.95, base + floorH - h - 0.25); }
        // Porte et porte-fenêtre : une marche au-dessus du sol, s'il y a la place.
        if ((it.type === 'door' || it.type === 'french') && !base) { z = Math.max(0, Math.min(STEP, floorH - h - 0.2)); }
        placed.push({ type: it.type, a: mid - w / 2, z: z, w: w, h: h, shutters: (it.type === 'window' || it.type === 'french') && step > w * 2 + 0.3 });
      });
    };
    place(ground, 0);
    if (floors === 2) { place(upper, floorH); }
    return placed;
  }

  // Dessin simple des ouvertures (le dessin détaillé est dans house3d-mesh.js).
  function drawOpenings(B, wall, placed) {
    var o = wall.o, u = wall.u, n = wall.n;
    placed.forEach(function (it) {
      var a = it.a, z = it.z, w = it.w, h = it.h;
      if (it.type === 'garage') { B.onWall('menuiseries', o, u, n, a, z, w, h, 0.03, 'garage'); return; }
      // Encadrement, vitre ; volets battants de chaque côté des fenêtres.
      B.onWall('menuiseries', o, u, n, a, z, w, h, 0.03);
      if (it.type === 'door') {
        B.onWall('menuiseries', o, u, n, a + 0.08, z, w - 0.16, h - 0.08, 0.045, 'door');
        B.onWall('vitre', o, u, n, a + w * 0.3, z + h * 0.62, w * 0.4, h * 0.26, 0.05);
        return;
      }
      B.onWall('vitre', o, u, n, a + 0.07, z + 0.07, w - 0.14, h - 0.14, 0.045);
      if (it.shutters) {
        B.onWall('menuiseries', o, u, n, a - w / 2 - 0.02, z, w / 2, h, 0.06, 'slats');
        B.onWall('menuiseries', o, u, n, a + w + 0.02, z, w / 2, h, 0.06, 'slats');
      }
    });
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
      left: [win], right: [win],
      // Aile d'un toit en L.
      'wing-left': [win], 'wing-end': [win]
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

  // ---------- Lucarnes ----------

  var DORMERS = { gable: 'À 2 pans (jacobine)', hip: 'À croupe (capucine)', shed: 'Rampante (1 pan)', reverse: 'Chien-assis (pente inversée)' };
  var DORMER_SLOPE = { gable: 40, hip: 40, shed: 15, reverse: 10 };   // pente par défaut (°)

  /**
   * Lucarnes de la maison : groupes {type, side, count, width, frontHeight, slope, slopeUnit, depth}
   * (l'ancien format, un seul groupe, est accepté) ; 4 groupes au plus, pente rendue en degrés.
   * type : gable (2 pans), hip (croupe), shed (rampante), reverse (chien-assis) ; side : front ou back.
   */
  function dormerGroups(list) {
    if (!list || typeof list !== 'object') { return []; }
    if (!Array.isArray(list)) { list = [list]; }
    return list.filter(function (g) { return g && typeof g === 'object'; }).slice(0, 4).map(function (g) {
      var type = DORMERS[g.type] ? g.type : 'gable', width = num(g.width), depth = num(g.depth), slope = num(g.slope);
      if (g.slopeUnit === 'pct') { slope = Math.atan(slope / 100) / DEG; }
      if (g.slopeUnit === 'rise') {
        var run = type === 'shed' || type === 'reverse' ? depth : width / 2;
        slope = run > 0 ? Math.atan(slope / run) / DEG : 0;
      }
      return {
        type: type, side: g.side === 'back' ? 'back' : 'front', count: Math.max(1, Math.min(6, Math.round(num(g.count)) || 1)),
        width: width, frontHeight: num(g.frontHeight), depth: depth, slope: slope > 0 && slope < 85 ? round(slope, 1) : 0, slopeUnit: 'deg'
      };
    });
  }

  /**
   * Lucarnes d'un métré fait avec le modèle « Lucarne ou chien-assis » (anciens métrés sans maison gardée) :
   * retrouvées par leurs lignes « Façade de lucarne… » / « Façade de chien-assis » (largeur, hauteur, nombre)
   * et la pente de leur toit.
   */
  function dormersFrom(rows) {
    var list = [];
    rows = rows || [];
    rows.forEach(function (r, i) {
      var m = String(r.label || '').match(/^Façade de (lucarne|chien-assis)(.*)$/i);
      if (!m || list.length >= 4) { return; }
      var rest = m[2].toLowerCase();
      var type = /chien/i.test(m[1]) ? 'reverse' : (/croupe/.test(rest) ? 'hip' : (/rampante/.test(rest) ? 'shed' : 'gable'));
      var width = num(r.a), hf = num(r.h), top = num(r.h2), slope = 0;
      if (type === 'gable' && top > hf && width > 0) { slope = Math.atan((top - hf) / (width / 2)) / DEG; }
      for (var k = i - 1; !slope && k >= Math.max(0, i - 3); k--) {
        var roof = rows[k] || {};
        if (/^(Toit|Croupe) de (lucarne|chien-assis)/i.test(String(roof.label || '')) && num(roof.slope) > 0) {
          slope = roof.slope_unit === 'pct' ? Math.atan(num(roof.slope) / 100) / DEG : num(roof.slope);
        }
      }
      list.push({ type: type, side: 'front', count: Math.max(1, Math.round(num(r.count)) || 1), width: width, frontHeight: hf, slope: round(slope, 1), slopeUnit: 'deg' });
    });
    return list;
  }

  // Pan de toit pour les lucarnes : u le long de la façade, v au sol depuis le mur vers le faîtage, z la hauteur.
  // Le pan arrière est le pan avant tourné d'un demi-tour. c : kind, L, W, d, hw, tan, rb, hb, xw.
  function roofSide(c, side) {
    var back = side === 'back';
    var s = {
      at: function (u, v, z) { return back ? [c.L - u, c.W - v, z] : [u, v, z]; },
      dir: back ? [-1, 0, 0] : [1, 0, 0], out: back ? [0, 1, 0] : [0, -1, 0],
      top: c.kind === 'shed' ? c.W : c.W / 2,
      front: c.kind === 'mansard' ? 0.1 - Math.min(c.d, 0.2) : Math.min(0.7, c.W / 6),   // façade de la lucarne en retrait du mur
      from: 0.3, to: c.L - 0.3, breaks: [], back: back
    };
    if (c.kind === 'mansard') {
      // Brisis raide, du bord de la corniche (v = -d) à la ligne de bris (vk), puis terrasson : les lucarnes du brisis
      // peuvent monter dans le terrasson.
      var tb = c.hb / c.rb, zb = c.hw + c.hb, vk = c.rb - c.d;
      s.z = function (v) { return v <= vk ? c.hw + (v + c.d) * tb : zb + (v - vk) * c.tan; };
      s.v = function (z) { return z <= zb ? (z - c.hw) / tb - c.d : vk + (z - zb) / c.tan; };
      s.breaks = vk > 0.05 ? [vk] : [];
    } else {
      s.z = function (v) { return c.hw + v * c.tan; };
      s.v = function (z) { return (z - c.hw) / c.tan; };
    }
    // Toit en L : l'aile est au fond, à droite (x de xw à L) ; pas de lucarne dans sa noue.
    if (c.kind === 'lshape' && back) { s.from = c.L - c.xw + c.d + 0.3; }
    return s;
  }

  // Hauteurs et profondeurs d'une lucarne de largeur wd (sans sa place le long du pan) ; null si elle ne tient pas.
  function dormerShape(s, g, wd, note) {
    var zTop = s.z(s.top), vf = s.front, zf = s.z(vf);
    var zde = Math.min(zf + (g.frontHeight > 0 ? g.frontHeight : 1.2), zTop - 0.25);
    if (zde - zf < 0.3) { return null; }
    var tb = Math.tan((g.slope > 0 ? g.slope : DORMER_SLOPE[g.type]) * DEG);
    var sh = { type: g.type, vf: vf, zf: zf, zde: zde, tb: tb };
    if (g.type === 'gable' || g.type === 'hip') {
      // Égouts horizontaux : ils rejoignent le toit en vb ; le faîtage, plus haut, en vrb.
      sh.zdr = Math.min(zde + wd / 2 * tb, zTop - 0.15);
      // Faîtage abaissé sous celui du toit : la lucarne prend la pente qui y mène (ses pans restent plans).
      sh.tb = (sh.zdr - zde) / (wd / 2);
      sh.vb = s.v(zde);
      sh.vrb = s.v(sh.zdr);
      sh.deep = sh.vrb;
      return sh;
    }
    // Un pan (rampante : monte vers le fond ; chien-assis : descend vers le fond) : il rejoint le toit en vb.
    var sign = g.type === 'shed' ? 1 : -1;
    var meet = function (t) {
      var gap = function (v) { return s.z(v) - (zde + sign * (v - vf) * t); };
      var prev = vf;
      for (var i = 1; i <= 80; i++) {
        var v = vf + (s.top - vf) * i / 80;
        if (gap(v) >= 0) {
          var lo = prev, hi = v;
          for (var k = 0; k < 40; k++) { var mid = (lo + hi) / 2; if (gap(mid) >= 0) { hi = mid; } else { lo = mid; } }
          return hi;
        }
        prev = v;
      }
      return null;
    };
    var vb = meet(tb);
    if (vb === null && g.type === 'shed') {
      // Rampante qui ne rejoint pas le toit avant le faîtage : moins pentue (la moitié de la pente du toit, ou ce
      // qu'il faut pour le rejoindre sous le faîtage), et plus basse s'il le faut.
      var vEnd = s.top - 0.3;
      tb = (zTop - zf) / (s.top - vf) / 2;
      vb = meet(tb);
      if (vb === null) {
        tb = (s.z(vEnd) - zde) / (vEnd - vf);
        if (tb < 0.05) {
          tb = 0.05;
          zde = s.z(vEnd) - tb * (vEnd - vf);
          if (zde - zf < 0.3) { return null; }
          sh.zde = zde;
        }
        vb = meet(tb);
      }
      note('Lucarne rampante : sa pente doit être plus faible que celle du toit ; dessinée à ' + Math.round(Math.atan(tb) / DEG) + '°.');
    }
    if (vb === null) { return null; }
    sh.tb = tb;
    sh.vb = vb;
    sh.zJ = zde + sign * (vb - vf) * tb;
    sh.deep = vb;
    return sh;
  }

  // Faces d'une lucarne centrée en cu, de largeur wd : façade (avec sa fenêtre), jouées, toit.
  function drawDormer(B, s, sh, cu, wd) {
    B.dormers.push({ side: s, shape: sh, at: cu, width: wd });
    var P = s.at, o = 0.1, of = 0.15, u0 = cu - wd / 2, u1 = cu + wd / 2;
    var vf = sh.vf, zf = sh.zf, zde = sh.zde, tb = sh.tb, twoPans = sh.type === 'gable' || sh.type === 'hip';
    var between = function (a, b) { return s.breaks.filter(function (v) { return v > a + 1e-6 && v < b - 1e-6; }); };
    // Jouées : sous le toit de la lucarne, jusqu'au toit (avec le pli du brisis d'une mansarde).
    var backTop = twoPans ? zde : sh.zJ;
    [[u0, scale(s.dir, -1)], [u1, s.dir]].forEach(function (j) {
      var pts = [P(j[0], vf, zf), P(j[0], vf, zde), P(j[0], sh.vb, backTop)];
      between(vf, sh.vb).reverse().forEach(function (v) { pts.push(P(j[0], v, s.z(v))); });
      B.face('facade', pts, j[1]);
    });
    if (twoPans) {
      var zdr = sh.zdr, ze = zde - o * tb, vo = sh.type === 'gable' ? vf - of : vf - o;
      // Noues : du bout des égouts au bout du faîtage, pliées au brisis s'il y en a un.
      var kinks = function (left) {
        return between(sh.vb, sh.vrb).map(function (v) {
          var zk = s.z(v), du = (zk - zde) / tb;
          return P(left ? u0 + du : u1 - du, v, zk);
        });
      };
      var va = sh.type === 'gable' ? vo : Math.min(vf + wd / 2, sh.vrb);   // début du faîtage (croupe devant)
      B.pan([P(u0 - o, vo, ze), P(u0, sh.vb, zde)].concat(kinks(true), [P(cu, sh.vrb, zdr), P(cu, va, zdr)]), P(u0 - o, vo, ze), P(u0, sh.vb, zde));
      B.pan([P(u1 + o, vo, ze), P(cu, va, zdr), P(cu, sh.vrb, zdr)].concat(kinks(false).reverse(), [P(u1, sh.vb, zde)]), P(u1 + o, vo, ze), P(u1, sh.vb, zde));
      if (sh.type === 'hip') {
        B.pan([P(u0 - o, vo, ze), P(u1 + o, vo, ze), P(cu, va, zdr)], P(u0 - o, vo, ze), P(u1 + o, vo, ze));
        B.face('facade', [P(u0, vf, zf), P(u1, vf, zf), P(u1, vf, zde), P(u0, vf, zde)], s.out);
      } else {
        B.face('facade', [P(u0, vf, zf), P(u1, vf, zf), P(u1, vf, zde), P(cu, vf, zdr), P(u0, vf, zde)], s.out);
      }
    } else {
      // Un pan : avancée devant la façade ; égout devant (rampante) ou au fond, contre le toit (chien-assis).
      var vo1 = vf - of, zfront = zde - (sh.type === 'shed' ? 1 : -1) * of * tb;
      var a = P(u0 - o, vo1, zfront), b = P(u1 + o, vo1, zfront), c = P(u1 + o, sh.vb, sh.zJ), e = P(u0 - o, sh.vb, sh.zJ);
      if (sh.type === 'shed') { B.pan([a, b, c, e], a, b); } else { B.pan([a, b, c, e], e, c); }
      B.face('facade', [P(u0, vf, zf), P(u1, vf, zf), P(u1, vf, zde), P(u0, vf, zde)], s.out);
    }
    // Fenêtre de la lucarne.
    var hf = zde - zf, ww = wd * 0.56, wh = Math.min(hf * 0.72, 1.2), wz = zf + (hf - wh) * 0.6, base0 = P(u0, vf, 0);
    B.onWall('menuiseries', base0, s.dir, s.out, (wd - ww) / 2, wz, ww, wh, 0.03);
    B.onWall('vitre', base0, s.dir, s.out, (wd - ww) / 2 + 0.06, wz + 0.06, ww - 0.12, wh - 0.12, 0.045);
  }

  // Lucarnes réparties sur leur pan, à intervalles réguliers ; rend le nombre dessiné. taken : place prise par pan.
  function dormers(B, c, groups, notes, taken) {
    var note = function (text) { if (notes.indexOf(text) === -1) { notes.push(text); } };
    if (!groups.length) { return 0; }
    if (c.kind === 'flat') { note('Pas de lucarne sur un toit plat.'); return 0; }
    var drawn = 0;
    ['front', 'back'].forEach(function (side) {
      var list = [];
      groups.forEach(function (g) {
        // Appentis : un seul pan, à l'avant.
        if ((c.kind === 'shed' ? 'front' : g.side) !== side) { return; }
        for (var k = 0; k < g.count; k++) { list.push(g); }
      });
      if (!list.length) { return; }
      var s = roofSide(c, side), widthOf = function (g) { return g.width > 0 ? g.width : 1.2; };
      var hipFrom = c.kind === 'hip4' || (c.kind === 'hip3' && s.back), hipTo = c.kind === 'hip4' || (c.kind === 'hip3' && !s.back);
      if (hipFrom || hipTo) {
        // 4 pans : le pan rétrécit en montant (arêtiers, à 45° vu de dessus) ; chaque lucarne reste dans le pan, à 25 cm
        // des arêtiers : les coins du fond de ses jouées et le bout de son faîtage (au milieu). 3 pans : un seul arêtier
        // par pan, côté croupe (x = L : à droite du pan avant, à gauche du pan arrière). Toutes à leur largeur si elles
        // tiennent (30 cm entre elles) ; sinon un peu plus étroites (60 cm au moins) ; sinon moins de lucarnes.
        var layout = function (count, f) {
          var ws = list.slice(0, count).map(function (g) { return Math.max(Math.min(widthOf(g), 0.6), widthOf(g) * f); });
          var shapes = ws.map(function (w, i) { return dormerShape(s, list[i], w, function () {}); });
          var reach = 0, wmax = 0, need = 0;
          ws.forEach(function (w, i) {
            if (!shapes[i]) { return; }
            wmax = Math.max(wmax, w);
            // (lucarne à un pan : son toit dépasse de 10 cm les jouées, jusqu'au fond)
            var side0 = w / 2 + (shapes[i].type === 'gable' || shapes[i].type === 'hip' ? 0 : 0.1);
            reach = Math.max(reach, Math.max(shapes[i].vb + side0, shapes[i].deep) + 0.25);
            if (i) { need += (ws[i - 1] + w) / 2 + 0.3; }
          });
          var lo = Math.max(s.from + ws[0] / 2 + 0.2, hipFrom ? reach : 0), hi = Math.min(s.to - ws[ws.length - 1] / 2 - 0.2, hipTo ? c.L - reach : c.L);
          return wmax > 0 && hi - lo >= need - 1e-9 ? { ws: ws, lo: lo, hi: hi, need: need, narrower: f < 1 } : null;
        };
        var plan = null;
        for (var n = list.length; n > 0 && !plan; n--) {
          for (var f = 1; f > 0.15 && !plan; f -= 0.05) {
            plan = layout(n, f);
            var least = list.slice(0, n).every(function (g) { return widthOf(g) * f <= Math.min(widthOf(g), 0.6) + 1e-9; });
            if (!plan && least) { break; }
          }
        }
        var count = plan ? plan.ws.length : 0, sideName = side === 'back' ? 'arrière' : 'avant';
        if (count < list.length) {
          note('Pan ' + sideName + ' : ' + count + ' lucarne' + (count > 1 ? 's' : '') + ' dessinée' + (count > 1 ? 's' : '') + ' sur ' + list.length + ' (pas assez de place entre les arêtiers).');
        } else if (plan && plan.narrower) {
          note('Pan ' + sideName + ' : lucarnes dessinées un peu plus étroites, pour tenir entre les arêtiers.');
        }
        if (!count) { return; }
        // Réparties régulièrement dans la place libre : la place en trop va pour moitié entre elles, pour moitié aux bouts.
        var spare = (plan.hi - plan.lo - plan.need) / count, spots = [plan.lo + spare / 2];
        for (var i = 1; i < count; i++) { spots.push(spots[i - 1] + (plan.ws[i - 1] + plan.ws[i]) / 2 + 0.3 + spare); }
        plan.ws.forEach(function (w, i) {
          var shape = dormerShape(s, list[i], w, note);
          if (!shape) { note('Lucarne trop haute pour ce toit : non dessinée.'); return; }
          drawDormer(B, s, shape, spots[i], w);
          taken[side].push([spots[i] - w / 2 - 0.2, spots[i] + w / 2 + 0.2, shape.vf - 0.3, shape.deep + 0.2]);
          drawn++;
        });
        return;
      }
      var span = s.to - s.from, fit = Math.max(0, Math.min(list.length, Math.floor(span / 0.9)));
      if (fit < list.length) {
        note('Pan ' + (side === 'back' ? 'arrière' : 'avant') + ' : ' + fit + ' lucarne' + (fit > 1 ? 's' : '') + ' dessinée' + (fit > 1 ? 's' : '') + ' sur ' + list.length + ' (pas assez de place).');
      }
      var slot = fit ? span / fit : 0;
      for (var k = 0; k < fit; k++) {
        var wd = Math.min(widthOf(list[k]), slot - 0.4), sh = dormerShape(s, list[k], wd, note);
        if (!sh) { note('Lucarne trop haute pour ce toit : non dessinée.'); continue; }
        var cu = s.from + slot * (k + 0.5);
        drawDormer(B, s, sh, cu, wd);
        taken[side].push([cu - wd / 2 - 0.2, cu + wd / 2 + 0.2, sh.vf - 0.3, sh.deep + 0.2]);
        drawn++;
      }
    });
    return drawn;
  }

  // ---------- Fenêtres de toit, sorties de toit, cheminées ----------

  // Pente du pan en v (mansarde : brisis ou terrasson) et morceaux plans du pan [début, fin].
  function planes(s) { return s.breaks.length ? [[s.breaks[0], s.top], [0, s.breaks[0]]] : [[0, s.top]]; }
  function slopeAt(s, v) { return (s.z(v + 0.01) - s.z(v - 0.01)) / 0.02; }

  // Place libre sur un pan pour un rectangle de w (le long du pan) sur h (dans la pente), d'abord vers u0 et à
  // mi-hauteur : hors des lucarnes et des cheminées, entre les arêtiers (4 pans), dans un seul morceau plan.
  function freeSpot(s, c, w, h, prefer, taken) {
    var hits = function (b) {
      return taken.some(function (t) { return b[0] < t[1] && b[1] > t[0] && b[2] < t[3] && b[3] > t[2]; });
    };
    var result = null;
    planes(s).some(function (seg) {
      var mid = (seg[0] + seg[1]) / 2, t = slopeAt(s, mid), dv = h / Math.sqrt(1 + t * t);
      return [0.5, 0.35, 0.65, 0.25, 0.75].some(function (f) {
        var v0 = seg[0] + (seg[1] - seg[0]) * f - dv / 2, v1 = v0 + dv;
        if (v0 < seg[0] + 0.25 || v1 > seg[1] - 0.25) { return false; }
        var from = s.from, to = s.to;
        if (c.kind === 'hip4' || (c.kind === 'hip3' && s.back)) { from = Math.max(from, v1 + 0.25); }
        if (c.kind === 'hip4' || (c.kind === 'hip3' && !s.back)) { to = Math.min(to, c.L - v1 - 0.25); }
        if (to - from < w) { return false; }
        // Du point voulu vers les bords, par pas de 25 cm.
        for (var step = 0; step < 200; step++) {
          var off = (step % 2 ? -1 : 1) * Math.ceil(step / 2) * 0.25, u0 = Math.min(Math.max(prefer + off - w / 2, from), to - w);
          if (Math.abs(off) > c.L) { break; }
          var box = [u0 - 0.15, u0 + w + 0.15, v0 - 0.15, v1 + 0.15];
          if (!hits(box)) { result = { u0: u0, v0: v0, v1: v1, t: t, box: box }; return true; }
        }
        return false;
      });
    });
    return result;
  }

  // Rectangle posé sur le pan (u0 à u1, v0 à v1), soulevé de k le long de sa normale.
  function onPan(B, s, part, t, u0, u1, v0, v1, k) {
    var sn = t / Math.sqrt(1 + t * t), cs = 1 / Math.sqrt(1 + t * t);
    var p = function (u, v) { return s.at(u, v - k * sn, s.z(v) + k * cs); };
    var o = s.at(0, 0, 0), n = s.at(0, -sn, cs);
    B.face(part, [p(u0, v0), p(u1, v0), p(u1, v1), p(u0, v1)], [n[0] - o[0], n[1] - o[1], n[2] - o[2]]);
  }

  // Fenêtres de toit du métré (w × h, nombre), à tour de rôle sur le pan avant et arrière ; rend le nombre dessiné.
  function roofWindows(B, c, items, notes, taken) {
    if (!items.length || c.kind === 'flat') { return 0; }
    var list = [];
    items.forEach(function (it) { for (var k = 0; k < it.count && list.length < 12; k++) { list.push(it); } });
    var sides = c.kind === 'shed' ? ['front'] : ['front', 'back'], drawn = 0;
    var perSide = { front: 0, back: 0 }, nOf = { front: 0, back: 0 };
    list.forEach(function (it, i) { nOf[sides[i % sides.length]]++; });
    list.forEach(function (it, i) {
      var side = sides[i % sides.length], s = roofSide(c, side);
      var w = Math.min(Math.max(it.w, 0.4), 2), h = Math.min(Math.max(it.h, 0.4), 2.5);
      var prefer = s.from + (s.to - s.from) * (perSide[side] + 0.5) / nOf[side];
      perSide[side]++;
      var spot = freeSpot(s, c, w, h, prefer, taken[side]);
      if (!spot) { return; }
      var u0 = spot.u0, u1 = u0 + w;
      // Raccord d'étanchéité (zinguerie), cadre (menuiseries), vitre.
      onPan(B, s, 'zinguerie', spot.t, u0 - 0.06, u1 + 0.06, spot.v0 - 0.06, spot.v1 + 0.06, 0.02);
      onPan(B, s, 'menuiseries', spot.t, u0, u1, spot.v0, spot.v1, 0.05);
      onPan(B, s, 'vitre', spot.t, u0 + 0.06, u1 - 0.06, spot.v0 + 0.06, spot.v1 - 0.06, 0.07);
      B.windows.push({ side: s, t: spot.t, u0: u0, u1: u1, v0: spot.v0, v1: spot.v1 });
      taken[side].push(spot.box);
      drawn++;
    });
    if (drawn < list.length) { notes.push('Fenêtres de toit : ' + drawn + ' dessinée' + (drawn > 1 ? 's' : '') + ' sur ' + list.length + ' (pas assez de place sur le toit).'); }
    return drawn;
  }

  // Cheminées : sur le pan arrière (appentis : sur son pan), près du faîtage ; rend le nombre dessiné.
  function chimneys(B, c, n, ridge, taken) {
    if (c.kind === 'flat') { return 0; }
    var side = c.kind === 'shed' ? 'front' : 'back', s = roofSide(c, side);
    for (var i = 0; i < n; i++) {
      var u = c.L * (i + 1) / (n + 1), v = c.kind === 'shed' ? c.W * 0.7 : s.top - 0.55, at = s.z(v), m = s.at(u, v, 0);
      var top = Math.max(ridge, at) + 0.7;
      B.box('facade', [m[0] - 0.3, m[1] - 0.25, at - 0.3], [m[0] + 0.3, m[1] + 0.25, top]);
      B.box('zinguerie', [m[0] - 0.34, m[1] - 0.29, top], [m[0] + 0.34, m[1] + 0.29, top + 0.08]);
      B.stacks.push({ side: s, u: u, v: v, top: top });
      taken[side].push([u - 0.5, u + 0.5, v - 0.45, v + 0.45]);
    }
    return n;
  }

  // Sorties de toit (ventilation) : un petit tuyau sur le pan arrière, sous le faîtage.
  function vents(B, c, n, taken) {
    if (c.kind === 'flat' || !n) { return 0; }
    var side = c.kind === 'shed' ? 'front' : 'back', s = roofSide(c, side), drawn = 0;
    for (var i = 0; i < n; i++) {
      var spot = freeSpot(s, c, 0.16, 0.16, s.from + (s.to - s.from) * (i + 0.5) / n, taken[side]);
      if (!spot) { continue; }
      var u = spot.u0 + 0.08, v = (spot.v0 + spot.v1) / 2, at = s.z(v), m = s.at(u, v, 0);
      B.box('zinguerie', [m[0] - 0.07, m[1] - 0.07, at - 0.1], [m[0] + 0.07, m[1] + 0.07, at + 0.45]);
      B.box('zinguerie', [m[0] - 0.1, m[1] - 0.1, at + 0.45], [m[0] + 0.1, m[1] + 0.1, at + 0.5]);
      B.vents.push({ side: s, u: u, v: v });
      taken[side].push(spot.box);
      drawn++;
    }
    return drawn;
  }

  /**
   * Maison d'après ses dimensions.
   * house : kind (gable2, hip3, hip4, shed, lshape, mansard, flat), length, width, overhang, wallHeight,
   * slope, slopeUnit (deg, pct ou rise), wingLength, wingWidth, brisisSlope, brisisHeight,
   * dormers [{type, side, count, width, frontHeight, slope, slopeUnit}] (voir dormerGroups),
   * openings {front, back, left, right : [{type, w, h, count}]}, chimneys, roofWindows [{w, h, count}], vents.
   */
  function build(house) {
    var h = house || {}, kind = KINDS[h.kind] ? h.kind : 'gable2', problems = [], notes = [];
    var L = num(h.length), W = num(h.width), d = Math.max(0, Math.min(1.2, num(h.overhang)));
    var hw = num(h.wallHeight);
    if ((kind === 'hip4' || kind === 'hip3') && W > L) { var sw = L; L = W; W = sw; }
    if (!(L > 0) || !(W > 0)) { problems.push('Indiquez la longueur et la largeur de la maison.'); }
    if (!(hw > 0)) { hw = 3; notes.push('Hauteur des murs supposée : 3 m (non indiquée dans le métré).'); }
    var slope = num(h.slope), unitName = h.slopeUnit || 'deg';
    var run = kind === 'shed' ? W : W / 2, rise = slope;
    var bAngle = num(h.brisisSlope) * DEG, hb = num(h.brisisHeight), rb = bAngle > 0 && hb > 0 ? hb / Math.tan(bAngle) : 0;
    if (kind === 'mansard') {
      // Le brisis part du bord du débord (corniche), à la hauteur des murs, comme au métré.
      if (rb >= W / 2 + d && W > 0) { rb = (W / 2 + d) * 0.8; notes.push('Brisis trop large pour la maison : dessiné moins profond.'); }
      // Hauteur du faîtage au-dessus des murs, brisis compris.
      run = W / 2 + d - rb;
      rise = slope - hb;
    }
    var a = unitName === 'rise' ? (run > 0 ? Math.atan(rise / run) : 0) : (unitName === 'pct' ? Math.atan(slope / 100) : slope * DEG);
    if (kind !== 'flat' && (!(a > 0) || a >= 85 * DEG)) { problems.push('Indiquez la pente du toit.'); }
    var L2w = num(h.wingLength), W2w = num(h.wingWidth);
    if (kind === 'lshape' && (!(L2w > 0) || !(W2w > 0))) { problems.push('Indiquez la longueur et la largeur de l\'aile.'); }
    if (kind === 'mansard' && (!(bAngle > 0) || bAngle >= 85 * DEG || !(hb > 0))) { problems.push('Indiquez la pente et la hauteur du brisis.'); }
    if (problems.length) { return { faces: [], cotes: [], problems: problems, notes: notes, roofArea: 0, kind: kind }; }

    var B = new Builder(), tan = Math.tan(a);
    var ze = hw - d * tan, zr = hw + W / 2 * tan;
    var walls = [], eaves = [], ridge = zr, top = null, existing = null, xw = 0;
    var front = { o: [0, 0, 0], u: [1, 0, 0], n: [0, -1, 0], length: L, name: 'front' };
    var back = { o: [L, W, 0], u: [-1, 0, 0], n: [0, 1, 0], length: L, name: 'back' };
    var left = { o: [0, W, 0], u: [0, -1, 0], n: [-1, 0, 0], length: W, name: 'left' };
    var right = { o: [L, 0, 0], u: [0, 1, 0], n: [1, 0, 0], length: W, name: 'right' };

    if (kind === 'gable2' || kind === 'lshape') {
      if (kind === 'lshape' && W2w > W) { W2w = W; notes.push('Aile plus large que le corps principal : dessinée de la même largeur.'); }
      var wingW = kind === 'lshape' ? W2w : 0, xc = L - wingW / 2;
      xw = L - wingW;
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
      left.gable = right.gable = [[0, hw], [W / 2, zr], [W, hw]];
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
          { o: [L, W + L2w, 0], u: [-1, 0, 0], n: [0, 1, 0], length: wingW, name: 'wing-end', gable: [[0, hw], [wingW / 2, zrw], [wingW, hw]] });
        eaves.push({ a: [xw - d, W + d, ze], b: [-d, W + d, ze], n: [0, 1, 0], off: d, pipes: 1 },
          { a: [xw - d, W + d, ze], b: [xw - d, yE, ze], n: [-1, 0, 0], off: d, pipes: 1 },
          { a: [L + d, W + d, ze], b: [L + d, yE, ze], n: [1, 0, 0], off: d, pipes: 1 });
        B.cote([xw, W + L2w + 0.8, 0.02], [L, W + L2w + 0.8, 0.02], 'Aile ' + metres(wingW), 'length');
        B.cote([xw - 0.9, W, 0.02], [xw - 0.9, W + L2w, 0.02], metres(L2w), 'length', 0.6);
      } else {
        walls.push(back);
        eaves.push({ a: [L + d, W + d, ze], b: [-d, W + d, ze], n: [0, 1, 0], off: d, pipes: 2 });
      }
      B.cote([-d - 0.5, W / 2, 0], [-d - 0.5, W / 2, zr], 'Faîtage ' + metres(zr), 'height', 0.82);
    } else if (kind === 'hip3') {
      // 3 pans : pignon en x = 0, croupe en x = L ; le faîtage va du pignon aux arêtiers.
      var xh = L - W / 2;
      B.pan([[-d, -d, ze], [L + d, -d, ze], [xh, W / 2, zr], [-d, W / 2, zr]], [-d, -d, ze], [L + d, -d, ze]);
      B.pan([[L + d, W + d, ze], [-d, W + d, ze], [-d, W / 2, zr], [xh, W / 2, zr]], [L + d, W + d, ze], [-d, W + d, ze]);
      B.pan([[L + d, -d, ze], [L + d, W + d, ze], [xh, W / 2, zr]], [L + d, -d, ze], [L + d, W + d, ze]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [L, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      B.face('facade', [[0, 0, 0], [0, W, 0], [0, W, hw], [0, W / 2, zr], [0, 0, hw]], [-1, 0, 0]);
      B.face('facade', [[L, 0, 0], [L, W, 0], [L, W, hw], [L, 0, hw]], [1, 0, 0]);
      left.gable = [[0, hw], [W / 2, zr], [W, hw]];
      walls.push(front, back, left, right);
      // Gouttière des long pans et de la croupe ; les descentes sur les long pans (comme le métré).
      eaves.push({ a: [-d, -d, ze], b: [L + d, -d, ze], n: [0, -1, 0], off: d, pipes: 2 }, { a: [L + d, W + d, ze], b: [-d, W + d, ze], n: [0, 1, 0], off: d, pipes: 2 },
        { a: [L + d, -d, ze], b: [L + d, W + d, ze], n: [1, 0, 0], off: d, pipes: 0 });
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
      existing = { min: [-d - 0.6, W, 0], max: [L + d + 0.6, W + 0.3, zh + 1.2] };
      B.box('existant', existing.min, existing.max);
      left.gable = [[0, hw], [0, zh], [W, hw]];
      right.gable = [[0, hw], [W, zh], [W, hw]];
      walls.push(front, left, right);
      eaves.push({ a: [-d, -d, ze], b: [L + d, -d, ze], n: [0, -1, 0], off: d, pipes: 2 });
      B.cote([-d - 0.5, W, 0], [-d - 0.5, W, zh], 'Haut de pente ' + metres(zh), 'height', 0.82);
    } else if (kind === 'mansard') {
      // Brisis raide, du bord de la corniche à la ligne de bris ; terrasson au-dessus.
      var tb = hb / rb, yb = rb - d, zb = hw + hb, zt = zb + (W / 2 - yb) * tan;
      ridge = zt;
      B.pan([[-d, -d, hw], [L + d, -d, hw], [L + d, yb, zb], [-d, yb, zb]], [-d, -d, hw], [L + d, -d, hw]);
      B.pan([[-d, yb, zb], [L + d, yb, zb], [L + d, W / 2, zt], [-d, W / 2, zt]], [-d, yb, zb], [L + d, yb, zb]);
      B.pan([[L + d, W + d, hw], [-d, W + d, hw], [-d, W - yb, zb], [L + d, W - yb, zb]], [L + d, W + d, hw], [-d, W + d, hw]);
      B.pan([[L + d, W - yb, zb], [-d, W - yb, zb], [-d, W / 2, zt], [L + d, W / 2, zt]], [L + d, W - yb, zb], [-d, W - yb, zb]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [L, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      if (d > 0.005) {
        // Dessous de la corniche.
        B.face('facade', [[-d, -d, hw], [L + d, -d, hw], [L + d, 0, hw], [-d, 0, hw]], [0, 0, -1]);
        B.face('facade', [[-d, W, hw], [L + d, W, hw], [L + d, W + d, hw], [-d, W + d, hw]], [0, 0, -1]);
      }
      // Pignons : ils suivent le toit.
      top = yb > 0.005 ? [[0, hw + d * tb], [yb, zb], [W / 2, zt], [W - yb, zb], [W, hw + d * tb]] : [[0, zb - yb * tan], [W / 2, zt], [W, zb - yb * tan]];
      [[0, -1], [L, 1]].forEach(function (g) {
        B.face('facade', [[g[0], 0, 0], [g[0], W, 0]].concat(top.slice().reverse().map(function (p) { return [g[0], p[0], p[1]]; })), [g[1], 0, 0]);
      });
      left.gable = right.gable = top;
      walls.push(front, back, left, right);
      eaves.push({ a: [-d, -d, hw], b: [L + d, -d, hw], n: [0, -1, 0], off: d, pipes: 2 }, { a: [L + d, W + d, hw], b: [-d, W + d, hw], n: [0, 1, 0], off: d, pipes: 2 });
      B.cote([-d - 0.5, yb, hw], [-d - 0.5, yb, zb], 'Brisis ' + metres(hb), 'height', 0.45);
      B.cote([-d - 0.5, W / 2, 0], [-d - 0.5, W / 2, zt], 'Faîtage ' + metres(zt), 'height', 0.9);
    } else {
      // Toit plat : dalle et acrotère.
      ridge = hw + 0.4;
      B.face('toiture', [[0, 0, hw], [L, 0, hw], [L, W, hw], [0, W, hw]], [0, 0, 1], 'flat', { o: [0, 0, hw], u: [1, 0, 0], v: [0, -1, 0] });
      B.roofArea = L * W;
      var t = PARAPET, z1 = hw + 0.4;
      B.box('facade', [0, 0, hw], [L, t, z1]);
      B.box('facade', [0, W - t, hw], [L, W, z1]);
      B.box('facade', [0, t, hw], [t, W - t, z1]);
      B.box('facade', [L - t, t, hw], [L, W - t, z1]);
      wallFace(B, [0, 0, 0], [1, 0, 0], [0, -1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      wallFace(B, [L, W, 0], [-1, 0, 0], [0, 1, 0], [[0, 0], [L, 0], [L, hw], [0, hw]]);
      B.face('facade', [[0, 0, 0], [0, W, 0], [0, W, hw], [0, 0, hw]], [-1, 0, 0]);
      B.face('facade', [[L, 0, 0], [L, W, 0], [L, W, hw], [L, 0, hw]], [1, 0, 0]);
      walls.push(front, back, left, right);
    }

    // Lucarnes (2 pans, croupe, rampante, chien-assis), sur le pan avant ou arrière ; hors surface du toit.
    var roofCtx = { kind: kind, L: L, W: W, d: d, hw: hw, tan: tan, rb: rb, hb: hb, xw: xw }, taken = { front: [], back: [] };
    B.counting = false;
    var nChimneys = chimneys(B, roofCtx, Math.max(0, Math.min(3, Math.round(num(h.chimneys)))), ridge, taken);
    var nDormers = dormers(B, roofCtx, dormerGroups(h.dormers), notes, taken);
    // Fenêtres de toit et sorties de toit du métré, là où il reste de la place.
    var windowList = (Array.isArray(h.roofWindows) ? h.roofWindows : []).map(function (it) {
      return { w: num(it.w) || 0.78, h: num(it.h) || 0.98, count: Math.max(1, Math.round(num(it.count)) || 1) };
    });
    var nWindows = roofWindows(B, roofCtx, windowList, notes, taken);
    var nVents = vents(B, roofCtx, Math.max(0, Math.min(6, Math.round(num(h.vents)))), taken);
    B.counting = true;

    // Soubassement, ouvertures, gouttières et descentes.
    var given = h.openings && typeof h.openings === 'object' ? h.openings : null;
    var plan = given || defaultOpenings(hw, kind);
    walls.forEach(function (w) {
      base(B, w);
      var list = (plan[w.name] || []).map(function (it) {
        var type = it.type || 'window', size = SIZES[type] || SIZES.window;
        return { type: type, w: num(it.w) || size[0], h: num(it.h) || size[1], count: num(it.count) || 1 };
      });
      w.openings = placeOpenings(w, list, hw);
      drawOpenings(B, w, w.openings);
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

    // Cotes : longueur, largeur, hauteur des murs, pente (toit en L : du côté de l'aile, comme il est montré au départ).
    B.cote([0, -1.1, 0.02], [L, -1.1, 0.02], metres(L), 'length');
    B.cote([-1.1, 0, 0.02], [-1.1, W, 0.02], metres(W), 'length');
    var ym = kind === 'lshape' ? W + L2w + 0.6 : -0.6;
    B.cote([L + 0.6, ym, 0], [L + 0.6, ym, hw], 'Murs ' + metres(hw), 'height');
    if (kind !== 'flat') {
      var deg = Math.round(a / DEG);
      var py = kind === 'mansard' ? (rb - d + W / 2) / 2 : W / 4;
      var pz = kind === 'mansard' ? ridge - (W / 2 - py) * tan : hw + py * tan;
      var px = kind === 'hip4' ? L / 2 : (kind === 'hip3' ? L * 0.38 : (kind === 'lshape' ? (L - W2w) * 0.45 : L * (nWindows ? 0.2 : 0.42)));
      if (kind === 'lshape') { py = W * 0.75; }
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
      roofArea: round(B.roofArea, 2), ridge: round(ridge, 2), wallHeight: hw, dormers: nDormers, roofWindows: nWindows, vents: nVents,
      chimneys: nChimneys, problems: [], notes: notes,
      // Pour le dessin détaillé (house3d-mesh.js).
      model: {
        kind: kind, L: L, W: W, d: d, hw: hw, angle: a, tan: tan, ridge: ridge, base: BASE, step: STEP, parapet: PARAPET,
        brisis: kind === 'mansard' ? { run: rb, height: hb } : null, wing: kind === 'lshape' ? { x: xw, length: L2w, width: W2w } : null,
        pans: B.pans, walls: walls, eaves: eaves, existing: existing, dormers: B.dormers, windows: B.windows, stacks: B.stacks, vents: B.vents
      }
    };
  }

  /**
   * Portes, fenêtres et cheminées du métré, réparties sur les murs de la maison 3D.
   * rows : lignes « Ouvertures » du métré ({kind, label, w, h, count, surface}) ou ({type, a, b, count, surface}).
   * surfaces : lignes « Surfaces » du métré ({type, label}), pour savoir de quel mur l'ouverture est déduite.
   */
  function openingsFrom(rows, surfaces) {
    var plan = { front: [], back: [], left: [], right: [] }, chimneys = 0, vents = 0, roofWindows = [], n = 0, sides = 0;
    var total = function (list) { return list.reduce(function (s, it) { return s + it.count; }, 0); };
    (rows || []).forEach(function (r) {
      var kind = String(r.kind || r.type || ''), count = Math.max(1, Math.round(num(r.count) || 1));
      if (kind === 'chimney') { chimneys += count; return; }
      if (kind === 'vent') { vents += count; return; }
      // Cotes en cm (ex. 120) : lues en mètres.
      var w = num(r.w !== undefined ? r.w : r.a), h = num(r.h !== undefined ? r.h : r.b);
      if (w > 10) { w = w / 100; }
      if (h > 10) { h = h / 100; }
      if (kind === 'roof_window') { roofWindows.push({ w: w || 0.78, h: h || 0.98, count: count }); return; }
      var label = String(r.label || '').toLowerCase();
      // Déduite d'un pan de toit (dessous d'une lucarne…) ou d'une lucarne (déjà dessinée avec sa fenêtre) : pas une fenêtre de mur.
      var ref = r.surface, target = surfaces && /^\d+$/.test(String(ref || '')) ? (surfaces[Number(ref) - 1] || {}) : null;
      if (/lucarne|chien-assis/.test(label) || (target && (target.type === 'roof' || /lucarne|chien-assis/i.test(String(target.label || ''))))) { return; }
      var type = ['window', 'door', 'french', 'garage'].indexOf(kind) !== -1 ? kind
        : (/garage/.test(label) ? 'garage' : (/porte.?fen/.test(label) ? 'french' : (/porte/.test(label) ? 'door' : 'window')));
      var item = { type: type, w: w, h: h, count: count };
      var where = '';
      if (target) {
        where = String(target.type || '') + ' ' + String(target.label || '');
      } else {
        where = String(ref || '');
      }
      where = where.toLowerCase();
      var side = /gable|pignon|croupe|c[ôo]t[ée]|jou/.test(where) ? (sides++ % 2 ? 'right' : 'left')
        : (type === 'door' || type === 'garage' ? 'front' : (total(plan.front) <= total(plan.back) ? 'front' : 'back'));
      plan[side].push(item);
      n++;
    });
    return { openings: n ? plan : null, chimneys: chimneys, roofWindows: roofWindows, vents: vents };
  }

  return {
    build: build, openingsFrom: openingsFrom, dormerGroups: dormerGroups, dormersFrom: dormersFrom, dormerTypes: DORMERS,
    kinds: KINDS, area: area, triangulate: triangulate, metres: metres,
    math: { sub: sub, add: add, scale: scale, dot: dot, cross: cross, len: len, unit: unit, newell: newell, clean: clean }
  };
}));

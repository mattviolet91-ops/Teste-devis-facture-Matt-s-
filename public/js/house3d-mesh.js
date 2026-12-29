// Dessin détaillé de la maison 3D, à partir du modèle de house3d-core.js : les mêmes pans et les mêmes murs, avec ce
// qui se voit sur une vraie maison : rang d'égout, faîtières, arêtiers, tuiles de rive, noues, bandeaux et dessous de
// toit, gouttières demi-rondes et leurs crochets, descentes rondes, fenêtres encastrées, appuis, volets, souches…
// Rien d'ici ne compte dans les surfaces du métré. Sans dépendance : page (window.House3DMesh) et Node (essais).
// Rend des triangles prêts pour la carte graphique, 36 octets par sommet : position (3 réels), motif (3 réels : le
// long de l'égout, vers le bas de la pente, profondeur), normale et axe du motif (4 octets signés chacun), puis
// partie (couleur), matière, numéro de pièce et couture (4 octets).
(function (root, factory) {
  if (typeof module === 'object' && module.exports) { module.exports = factory(require('./house3d-core.js')); } else { root.House3DMesh = factory(root.House3DCore); }
}(typeof self !== 'undefined' ? self : this, function (Core) {
  'use strict';

  var V = Core.math, sub = V.sub, add = V.add, scale = V.scale, dot = V.dot, cross = V.cross, len = V.len, unit = V.unit;
  var UP = [0, 0, 1], WORDS = 9;

  // Parties : les 8 premières se colorient (house3d.js) ; les suivantes ont une teinte fixe, sauf « bande » : le zinc posé
  // sur le toit, de la teinte de la zinguerie.
  var PARTS = ['toiture', 'facade', 'soubassement', 'menuiseries', 'zinguerie', 'vitre', 'existant', 'sol', 'sombre', 'terre', 'pierre', 'gravier', 'dalle', 'bande'];
  // Matières : le dessin de la surface dans l'afficheur.
  var TEX = { plain: 0, tiles: 1, slats: 2, garage: 3, door: 4, flat: 5, plaster: 6, metal: 7, glass: 8, clay: 9, boards: 10, stone: 11, lawn: 12, gravel: 13, paving: 14, edge: 15 };
  // Relief de chaque couverture : épaisseur (m), pas des pièces le long de la rive (m), famille des faîtières et des rives.
  var RELIEF = {
    mecanique: { depth: 0.04, step: 0.30, family: 'tuile' },
    plate: { depth: 0.02, step: 0.21, family: 'tuile' },
    canal: { depth: 0.085, step: 0.35, family: 'tuile' },
    ardoise: { depth: 0.01, step: 0.24, family: 'ardoise' },
    bac_acier: { depth: 0.042, step: 2, family: 'metal' },
    zinc: { depth: 0.03, step: 2, family: 'zinc' },
    shingle: { depth: 0.008, step: 0.143, family: 'shingle' }
  };
  var FRAME = 0.13;      // épaisseur du toit sous la couverture : chevrons et voliges (m)
  var GUTTER = 0.075;    // rayon des gouttières demi-rondes (m)
  var PIPE = 0.045;      // rayon des descentes (m)
  var REVEAL = 0.17;     // profondeur des fenêtres dans le mur (m)

  function mat(part, tex) { return { p: PARTS.indexOf(part), t: TEX[tex || 'plain'], s: 0 }; }
  var M = {
    tiles: mat('toiture', 'tiles'), clay: mat('toiture', 'clay'), cover: mat('toiture', 'metal'), cut: mat('toiture', 'edge'), flat: mat('toiture', 'flat'),
    wall: mat('facade', 'plaster'), base: mat('soubassement', 'plaster'), old: mat('existant', 'plaster'),
    paint: mat('menuiseries', 'plain'), slats: mat('menuiseries', 'slats'), garage: mat('menuiseries', 'garage'), door: mat('menuiseries', 'door'), boards: mat('menuiseries', 'boards'),
    zinc: mat('zinguerie', 'metal'), strip: mat('bande', 'metal'), glass: mat('vitre', 'glass'), dark: mat('sombre', 'plain'), darkMetal: mat('sombre', 'metal'), pot: mat('terre', 'clay'),
    stone: mat('pierre', 'stone'), lawn: mat('sol', 'lawn'), gravel: mat('gravier', 'gravel'), paving: mat('dalle', 'paving')
  };

  // ---------- Triangles ----------

  function Mesh(size) { this.n = 0; this.grow(size || 3072); }
  Mesh.prototype.grow = function (size) {
    var buffer = new ArrayBuffer(size * WORDS * 4), f = new Float32Array(buffer);
    if (this.f) { f.set(this.f.subarray(0, this.n * WORDS)); }
    this.size = size;
    this.f = f;
    this.i = new Int8Array(buffer);
    this.b = new Uint8Array(buffer);
  };
  function byte(x) { return Math.max(-127, Math.min(127, Math.round(x * 127))); }
  Mesh.prototype.vertex = function (m, p, uv, n, t) {
    if (this.n === this.size) { this.grow(this.size * 2); }
    var k = this.n * WORDS, j = k * 4, f = this.f, i = this.i, b = this.b;
    f[k] = p[0]; f[k + 1] = p[1]; f[k + 2] = p[2];
    f[k + 3] = uv[0]; f[k + 4] = uv[1]; f[k + 5] = uv[2] || 0;
    i[j + 24] = byte(n[0]); i[j + 25] = byte(n[1]); i[j + 26] = byte(n[2]); i[j + 27] = 0;
    i[j + 28] = byte(t[0]); i[j + 29] = byte(t[1]); i[j + 30] = byte(t[2]); i[j + 31] = t[3] < 0 ? -127 : 127;
    b[j + 32] = m.p; b[j + 33] = m.t; b[j + 34] = this.seed || 0; b[j + 35] = 0;
    this.n++;
  };
  var ORIGIN = [0, 0];
  // Axe du motif pour une surface sans motif orienté.
  function anyAxis(n) {
    var t = Math.abs(n[2]) > 0.9 ? [1, 0, 0] : unit(cross(UP, n));
    return [t[0], t[1], t[2], 1];
  }
  // Axe u du motif, et le sens de son axe v (vers le bas de la pente, ou du mur).
  function axis(n, u, v) { return [u[0], u[1], u[2], dot(cross(n, u), v) >= 0 ? 1 : -1]; }
  Mesh.prototype.tri = function (m, a, b, c, n, uv, t) {
    var N = typeof n[0] === 'number' ? [n, n, n] : n, u = uv || [ORIGIN, ORIGIN, ORIGIN], x = t || anyAxis(N[0]);
    this.vertex(m, a, u[0], N[0], x);
    this.vertex(m, b, u[1], N[1], x);
    this.vertex(m, c, u[2], N[2], x);
  };
  // Quadrilatère a b c d ; n : une normale, ou une par sommet.
  Mesh.prototype.quad = function (m, a, b, c, d, n, uv, t) {
    var N = typeof n[0] === 'number' ? [n, n, n, n] : n, u = uv || [ORIGIN, ORIGIN, ORIGIN, ORIGIN], x = t || anyAxis(N[0]);
    this.vertex(m, a, u[0], N[0], x); this.vertex(m, b, u[1], N[1], x); this.vertex(m, c, u[2], N[2], x);
    this.vertex(m, a, u[0], N[0], x); this.vertex(m, c, u[2], N[2], x); this.vertex(m, d, u[3], N[3], x);
  };
  // Polygone plan ; axes {o, u, v} : le motif, en mètres.
  Mesh.prototype.poly = function (m, pts, n, axes) {
    pts = V.clean(pts);
    if (pts.length < 3) { return; }
    var self = this, t = axes ? axis(n, axes.u, axes.v) : anyAxis(n);
    var uv = pts.map(function (p) { if (!axes) { return ORIGIN; } var d = sub(p, axes.o); return [dot(d, axes.u), dot(d, axes.v)]; });
    Core.triangulate(pts, unit(V.newell(pts))).forEach(function (k) {
      self.tri(m, pts[k[0]], pts[k[1]], pts[k[2]], n, [uv[k[0]], uv[k[1]], uv[k[2]]], t);
    });
  };
  // Pavé : coin o, trois arêtes x, y, z ; skip : faces cachées parmi x0 x1 y0 y1 z0 z1.
  Mesh.prototype.box = function (m, o, x, y, z, skip) {
    skip = skip || '';
    var p = function (i, j, k) { return add(add(add(o, scale(x, i)), scale(y, j)), scale(z, k)); };
    var ux = unit(x), uy = unit(y), uz = unit(z), lx = len(x), ly = len(y), lz = len(z), self = this;
    var face = function (name, a, b, c, d, n, w, h, u, v) {
      if (skip.indexOf(name) === -1) { self.quad(m, a, b, c, d, n, [[0, 0], [w, 0], [w, h], [0, h]], axis(n, u, v)); }
    };
    face('x0', p(0, 0, 0), p(0, 1, 0), p(0, 1, 1), p(0, 0, 1), scale(ux, -1), ly, lz, uy, uz);
    face('x1', p(1, 0, 0), p(1, 1, 0), p(1, 1, 1), p(1, 0, 1), ux, ly, lz, uy, uz);
    face('y0', p(0, 0, 0), p(1, 0, 0), p(1, 0, 1), p(0, 0, 1), scale(uy, -1), lx, lz, ux, uz);
    face('y1', p(0, 1, 0), p(1, 1, 0), p(1, 1, 1), p(0, 1, 1), uy, lx, lz, ux, uz);
    face('z0', p(0, 0, 0), p(1, 0, 0), p(1, 1, 0), p(0, 1, 0), scale(uz, -1), lx, ly, ux, uy);
    face('z1', p(0, 0, 1), p(1, 0, 1), p(1, 1, 1), p(0, 1, 1), uz, lx, ly, ux, uy);
  };
  // Surface tendue entre deux lignes de points A et B ; centre(s) : pour orienter les normales vers l'extérieur ;
  // smooth : normales douces (tuyaux, faîtières), sinon une par facette.
  Mesh.prototype.loft = function (m, A, B, ca, cb, smooth) {
    var along = len(sub(B[0], A[0])), run = 0;
    for (var i = 0; i + 1 < A.length; i++) {
      var w = len(sub(A[i + 1], A[i])), n;
      if (w < 1e-6) { continue; }
      if (smooth) {
        n = [unit(sub(A[i], ca)), unit(sub(B[i], cb)), unit(sub(B[i + 1], cb)), unit(sub(A[i + 1], ca))];
      } else {
        n = unit(cross(sub(B[i], A[i]), sub(A[i + 1], A[i])));
        if (dot(n, sub(scale(add(A[i], A[i + 1]), 0.5), ca)) < 0) { n = scale(n, -1); }
      }
      this.quad(m, A[i], B[i], B[i + 1], A[i + 1], n, [[0, run], [along, run], [along, run + w], [0, run + w]]);
      run += w;
    }
  };
  // Tube le long d'un chemin, coudé d'équerre à chaque point.
  Mesh.prototype.tube = function (m, path, r, sides) {
    var rings = [], n = path.length, side = null;
    path.forEach(function (p, i) {
      var d0 = unit(sub(p, path[Math.max(0, i - 1)])), d1 = unit(sub(path[Math.min(n - 1, i + 1)], p));
      if (i === 0) { d0 = d1; }
      if (i === n - 1) { d1 = d0; }
      var d = unit(add(d0, d1)), k = 1 / Math.max(0.5, dot(d, d0));
      if (!side) { side = Math.abs(d[2]) > 0.9 ? [1, 0, 0] : UP; }
      var x = unit(sub(side, scale(d, dot(side, d)))), y = cross(d, x), bend = unit(sub(d1, d0)), ring = [];
      side = x;
      for (var j = 0; j <= sides; j++) {
        var a = j / sides * Math.PI * 2, q = add(scale(x, Math.cos(a) * r), scale(y, Math.sin(a) * r));
        // Étiré dans le plan du coude, pour garder son diamètre.
        q = add(q, scale(bend, dot(q, bend) * (k - 1)));
        ring.push(add(p, q));
      }
      rings.push(ring);
    });
    for (var i = 0; i + 1 < n; i++) { this.loft(m, rings[i], rings[i + 1], path[i], path[i + 1], true); }
  };
  // Éventail fermant un bout (gouttière, faîtière).
  Mesh.prototype.fan = function (m, ring, n) { for (var i = 1; i + 1 < ring.length; i++) { this.tri(m, ring[0], ring[i], ring[i + 1], n); } };

  // Chemin aux angles arrondis (rayon r, quelques points par coude).
  function rounded(path, r) {
    var out = [path[0]];
    for (var i = 1; i + 1 < path.length; i++) {
      var p = path[i], a = sub(path[i - 1], p), b = sub(path[i + 1], p), k = Math.min(r, len(a) / 2, len(b) / 2);
      var s = add(p, scale(unit(a), k)), e = add(p, scale(unit(b), k));
      [0, 0.33, 0.67, 1].forEach(function (t) {
        out.push(add(add(scale(s, (1 - t) * (1 - t)), scale(p, 2 * t * (1 - t))), scale(e, t * t)));
      });
    }
    out.push(path[path.length - 1]);
    return out;
  }

  // ---------- Pans du toit ----------

  function near(a, b) { return len(sub(a, b)) < 0.002; }
  // Vers l'intérieur du pan, d'équerre avec son côté k.
  function inward(p, k) {
    var e = unit(sub(p.pts[(k + 1) % p.pts.length], p.pts[k]));
    return scale(unit(cross(p.n, e)), dot(V.newell(p.pts), p.n) >= 0 ? 1 : -1);
  }
  // Contour rentré de off[k] le long de chaque côté k.
  function inset(p, off) {
    var n = p.pts.length;
    return p.pts.map(function (P, k) {
      var j = (k + n - 1) % n, e0 = unit(sub(P, p.pts[j])), i0 = inward(p, j), i1 = inward(p, k), den = dot(e0, i1);
      if (Math.abs(den) < 0.02) { return add(P, scale(i1, off[k])); }
      return add(P, add(scale(e0, (off[k] - off[j] * dot(i0, i1)) / den), scale(i0, off[j])));
    });
  }

  /**
   * Côtés de chaque pan : égout, rive, faîtage, arêtier, noue, bris (mansarde), haut (contre un mur), raccord (sur un
   * autre toit : lucarnes). Un côté commun à deux pans n'est rendu qu'une fois, avec les deux pans.
   */
  function edges(pans, onRoof) {
    var list = [];
    pans.forEach(function (p, i) {
      p.types = p.pts.map(function (a, k) {
        var b = p.pts[(k + 1) % p.pts.length], e = unit(sub(b, a)), level = Math.abs(e[2]) < 0.004, twin = null, l = 0;
        if (len(sub(b, a)) < 0.004) { return 'point'; }
        pans.forEach(function (q, j) {
          if (j === i || twin) { return; }
          q.pts.forEach(function (c, h) {
            var d = q.pts[(h + 1) % q.pts.length];
            if (!twin && ((near(a, c) && near(b, d)) || (near(a, d) && near(b, c)))) { twin = q; l = h; }
          });
        });
        var type;
        if (twin) {
          var ridge = dot(p.n, inward(twin, l)) < 0;
          type = !ridge ? 'noue' : (!level ? 'aretier' : (p.n[0] * twin.n[0] + p.n[1] * twin.n[1] > 0 ? 'bris' : 'faitage'));
        } else if (onRoof && onRoof(a) && onRoof(b)) {
          type = 'raccord';
        } else {
          type = !level ? 'rive' : (Math.abs(dot(sub(a, p.a), p.v)) < 0.01 ? 'egout' : 'haut');
        }
        if (!twin || pans.indexOf(twin) > i) {
          // Du bas vers le haut.
          var up = b[2] >= a[2];
          list.push({ type: type, a: up ? a : b, b: up ? b : a, pan: p, k: k, other: twin, l: l });
        }
        return type;
      });
    });
    return list;
  }

  // Coupe d'une faîtière : la direction commune e, le haut w (bissectrice des pans), le côté s, la pente des pans.
  function capFrame(a, b, n1, n2) {
    var e = unit(sub(b, a)), w = unit(add(n1, n2)), s = cross(e, w);
    return { e: e, w: w, s: s, fall: Math.acos(Math.max(-1, Math.min(1, dot(n1, w)))) };
  }
  // Faîtières ou arêtiers demi-ronds en terre cuite, posés l'un sur l'autre, du bas vers le haut.
  function capTiles(mesh, a, b, n1, n2, r, relief) {
    var F = capFrame(a, b, n1, n2), L = len(sub(b, a)), count = Math.max(1, Math.round(L / 0.36)), p = L / count;
    var c = r * 0.3 + relief * 0.3, sin = Math.sin(F.fall), cos = Math.cos(F.fall);
    var ring = function (t, R) {
      // Jusqu'aux pans, de chaque côté.
      var s = c * sin + Math.sqrt(Math.max(0, R * R - c * c * cos * cos)), end = Math.atan2(s * cos, c - s * sin);
      var o = add(add(a, scale(F.e, t)), scale(F.w, -c)), pts = [];
      for (var i = 0; i <= 10; i++) {
        var f = -end + 2 * end * i / 10;
        pts.push(add(o, add(scale(F.s, Math.sin(f) * R), scale(F.w, Math.cos(f) * R))));
      }
      return { o: o, pts: pts };
    };
    for (var k = 0; k < count; k++) {
      mesh.seed = (k * 67 + 31) % 256;
      var A = ring(k * p, r + 0.012), B = ring((k + 1) * p + (k + 1 < count ? 0.02 : 0), r - 0.004), I = ring(k * p, r - 0.006);
      mesh.loft(M.clay, A.pts, B.pts, A.o, B.o, true);
      // Le nez, tourné vers le bas.
      for (var i = 0; i < 10; i++) { mesh.quad(M.cut, A.pts[i], A.pts[i + 1], I.pts[i + 1], I.pts[i], scale(F.e, -1)); }
      if (k === 0) { mesh.fan(M.cut, I.pts, scale(F.e, -1)); }
      if (k + 1 === count) { mesh.fan(M.cut, B.pts, F.e); }
    }
    mesh.seed = 0;
  }
  // Faîtière continue en tôle ou en zinc : deux ailes sur les pans, et un boudin ou un tasseau au sommet.
  function capSheet(mesh, m, a, b, n1, n2, wing, lift, bead, square) {
    // De chaque côté, le long de son pan : s part vers le pan 1 ou vers l'autre.
    var F = capFrame(a, b, n1, n2), s1 = scale(F.s, dot(n1, F.s) < 0 ? -1 : 1), s2 = scale(s1, -1);
    var t1 = unit(sub(s1, scale(n1, dot(s1, n1)))), t2 = unit(sub(s2, scale(n2, dot(s2, n2))));
    var at = function (o, t, n, k, h) { return add(o, add(scale(t, k), scale(n, h))); };
    [[t1, n1], [t2, n2]].forEach(function (g) {
      var A = [at(a, g[0], g[1], 0, lift), at(a, g[0], g[1], wing, lift), at(a, g[0], g[1], wing, 0)];
      var B = [at(b, g[0], g[1], 0, lift), at(b, g[0], g[1], wing, lift), at(b, g[0], g[1], wing, 0)];
      mesh.loft(m, A, B, sub(a, UP), sub(b, UP));
    });
    if (square) {
      // Tasseau de faîtage couvert de zinc.
      var P = function (o, i, j) { return add(o, add(scale(F.s, i), scale(F.w, j))); };
      var sec = [[-square / 2, 0], [-square / 2 * 0.8, square + lift], [square / 2 * 0.8, square + lift], [square / 2, 0]];
      mesh.loft(m, sec.map(function (q) { return P(a, q[0], q[1]); }), sec.map(function (q) { return P(b, q[0], q[1]); }), a, b);
      mesh.fan(m, sec.map(function (q) { return P(a, q[0], q[1]); }), scale(F.e, -1));
      mesh.fan(m, sec.map(function (q) { return P(b, q[0], q[1]); }), F.e);
    } else if (bead) {
      mesh.tube(m, [add(a, scale(F.w, lift + bead * 0.5)), add(b, scale(F.w, lift + bead * 0.5))], bead, 8);
    }
  }

  // Tuiles de rive : une aile sur le toit, une retombée sur le côté, l'une sur l'autre comme les rangs.
  function vergeTiles(mesh, a, b, g, n, step) {
    var L = len(sub(b, a)), e = unit(sub(b, a)), count = Math.max(1, Math.round(L / step)), p = L / count;
    var profile = [[-0.125, 0.002], [-0.115, 0.018], [0.01, 0.022], [0.024, 0.01], [0.028, -0.115]];
    var ring = function (t, k) {
      var o = add(a, scale(e, t));
      return profile.map(function (q) { return add(o, add(scale(g, q[0] + (q[0] > 0 ? k : 0)), scale(n, q[1] + (q[1] > 0 ? k : 0)))); });
    };
    for (var k = 0; k < count; k++) {
      mesh.seed = (k * 91 + 17) % 256;
      var A = ring(k * p - (k ? 0.012 : 0), 0.016), B = ring((k + 1) * p, 0), I = ring(k * p - (k ? 0.012 : 0), 0);
      var c = add(a, add(scale(g, -0.06), scale(n, -0.08)));
      mesh.loft(M.clay, A, B, add(c, scale(e, k * p)), add(c, scale(e, (k + 1) * p)));
      for (var i = 1; i < 4; i++) { mesh.quad(M.cut, A[i], A[i + 1], I[i + 1], I[i], scale(e, -1)); }
    }
    mesh.seed = 0;
  }
  // Bande de rive en métal, d'un seul tenant.
  function vergeSheet(mesh, m, a, b, g, n, top, drop) {
    var profile = [[-top, 0.002], [-top + 0.01, 0.012], [0.008, 0.014], [0.012, 0.01], [0.012, -drop], [0.02, -drop - 0.008]];
    var ring = function (o) { return profile.map(function (q) { return add(o, add(scale(g, q[0]), scale(n, q[1]))); }); };
    var c = add(scale(g, -0.05), scale(n, -0.05));
    mesh.loft(m, ring(a), ring(b), add(a, c), add(b, c));
  }

  /**
   * Toit complet : couverture et son épaisseur à l'égout, dessous, bandeaux, planches de rive, faîtières, arêtiers,
   * noues. o : {name (couverture), frame (épaisseur sous la couverture), under(point) (le même point, sous le toit),
   * small (lucarne), onRoof(point), roofNormal(point)}.
   */
  function roof(out, pans, o) {
    var R = RELIEF[o.name], H = R.depth, G = out.gros, F = out.fin, list = edges(pans, o.onRoof);
    var back = 0.02 + H * 0.6;
    pans.forEach(function (p) {
      var axes = { o: p.a, u: p.u, v: p.v }, t = axis(p.n, p.u, p.v);
      var top = inset(p, p.types.map(function (x) { return x === 'noue' ? 0.09 : 0; }));
      out.toit.poly(M.tiles, top, p.n, axes);
      // Dessous du toit et bandeaux, un peu en retrait du premier rang.
      var inner = inset(p, p.types.map(function (x) { return x === 'egout' ? back : (x === 'haut' && o.small ? 0.02 : 0); }));
      var low = inner.map(function (q) { return o.under(q, p); });
      G.poly(M.boards, low, scale(p.n, -1), { o: p.a, u: p.u, v: p.v });
      p.pts.forEach(function (a, k) {
        var j = (k + 1) % p.pts.length, b = p.pts[j], type = p.types[k], drop = scale(p.n, -H);
        if (type === 'egout') {
          // Bout des tuiles du premier rang : le relief continue sur cette bande.
          var ua = dot(sub(a, p.a), p.u), ub = dot(sub(b, p.a), p.u);
          out.toit.quad(M.tiles, a, b, add(b, drop), add(a, drop), p.n, [[ua, 0, 0], [ub, 0, 0], [ub, 0, H], [ua, 0, H]], t);
          board(G, add(inner[k], drop), add(inner[j], drop), low[j], low[k], scale(p.v, 1));
        } else if (type === 'rive' || (type === 'haut' && o.small)) {
          var g = scale(inward(p, k), -1);
          var o1 = scale(g, 0.004);
          board(G, add(inner[k], o1), add(inner[j], o1), add(low[j], [o1[0], o1[1], -0.02]), add(low[k], [o1[0], o1[1], -0.02]), g);
        } else if (type === 'noue') {
          // Tuiles coupées le long de la noue.
          F.quad(M.cut, top[k], top[j], add(top[j], drop), add(top[k], drop), scale(inward(p, k), 1));
        }
      });
    });
    list.forEach(function (e) {
      var p = e.pan, L = len(sub(e.b, e.a)), dir = unit(sub(e.b, e.a));
      if (L < 0.05) { return; }
      if (e.type === 'rive' || (e.type === 'haut' && o.small)) {
        var g = scale(inward(p, e.k), -1);
        if (R.family === 'tuile' && e.type === 'rive' && !o.small) { vergeTiles(F, e.a, e.b, g, p.n, R.step); return; }
        vergeSheet(F, R.family === 'metal' || R.family === 'zinc' ? M.cover : M.strip, e.a, e.b, g, p.n, R.family === 'metal' ? 0.12 : 0.05, R.family === 'metal' ? 0.13 : 0.06);
      } else if (e.type === 'faitage' || e.type === 'aretier') {
        // Un peu au-delà de la rive ; l'arrière d'une lucarne s'arrête au grand toit.
        var over = o.small ? 0.03 : 0.04, a = near(e.a, o.backEnd || [1e9, 0, 0]) ? e.a : sub(e.a, scale(dir, over));
        var b = near(e.b, o.backEnd || [1e9, 0, 0]) ? e.b : add(e.b, scale(dir, e.type === 'faitage' ? over : 0.02));
        if (R.family === 'tuile') { capTiles(F, a, b, p.n, e.other.n, o.small ? 0.085 : 0.115, H); }
        else if (R.family === 'ardoise') { capSheet(F, M.strip, a, b, p.n, e.other.n, o.small ? 0.045 : 0.11, 0.006, o.small ? 0.014 : 0.026); }
        else if (R.family === 'metal') { capSheet(F, M.cover, a, b, p.n, e.other.n, o.small ? 0.1 : 0.2, 0.012, 0.012); }
        else if (R.family === 'zinc') { capSheet(F, M.cover, a, b, p.n, e.other.n, 0.05, 0.004, 0, 0.045); }
        else { capSheet(F, M.clay, a, b, p.n, e.other.n, o.small ? 0.09 : 0.15, 0.012, 0); }
      } else if (e.type === 'bris') {
        // Ligne de bris d'une mansarde : une moulure en zinc.
        capSheet(F, M.strip, sub(e.a, scale(dir, 0.02)), add(e.b, scale(dir, 0.02)), p.n, e.other.n, 0.09, 0.006, 0.035);
      } else if (e.type === 'noue') {
        // Noue en zinc, au fond, entre les tuiles coupées.
        var low = sub(e.a, scale(dir, 0.05)), deep = [0, 0, -H / Math.max(0.2, p.n[2]) - 0.004];
        [[p, e.k], [e.other, e.l]].forEach(function (s) {
          var side = add(scale(inward(s[0], s[1]), 0.2), scale(s[0].n, -H - 0.004));
          G.quad(M.strip, add(low, deep), add(e.b, deep), add(e.b, side), add(low, side), s[0].n);
        });
      } else if (e.type === 'haut') {
        // Contre le mur : un solin, une aile sur le toit et un relevé.
        var n = scale(inward(p, e.k), 1), wing = scale(n, 0.15), rise = [0, 0, 0.13];
        var out1 = unit([n[0], n[1], 0]);
        F.quad(M.strip, add(e.a, scale(p.n, 0.01)), add(e.b, scale(p.n, 0.01)), add(add(e.b, wing), scale(p.n, 0.01)), add(add(e.a, wing), scale(p.n, 0.01)), p.n);
        F.quad(M.zinc, add(e.a, scale(out1, 0.012)), add(e.b, scale(out1, 0.012)), add(add(e.b, scale(out1, 0.012)), rise), add(add(e.a, scale(out1, 0.012)), rise), out1);
        F.tube(M.zinc, [add(add(e.a, scale(out1, 0.012)), rise), add(add(e.b, scale(out1, 0.012)), rise)], 0.012, 6);
      }
    });
    return list;
  }
  // Planche entre deux arêtes (a → b en haut, c ← d en bas), tournée vers « out ».
  function board(mesh, a, b, c, d, outward) {
    var n = unit(cross(sub(b, a), sub(d, a)));
    if (dot(n, outward) < 0) { n = scale(n, -1); }
    var u = unit(sub(b, a)), w = len(sub(b, a)), h = len(sub(d, a));
    mesh.quad(M.paint, a, b, c, d, n, [[0, 0], [w, 0], [w, h], [0, h]], axis(n, u, unit(sub(d, a))));
  }

  // ---------- Gouttières et descentes ----------

  function gutters(out, model, H) {
    var G = out.gros, F = out.fin, r = GUTTER, steep = model.kind === 'mansard';
    var slope = steep ? Math.atan(model.brisis.height / model.brisis.run) : model.angle, c = Math.cos(slope), mid = r + (model.d < 0.05 ? 0.005 : -0.03);
    model.eaves.forEach(function (e, i) {
      var u = unit(sub(e.b, e.a)), n = e.n, z = -c * H - 0.012, L = len(sub(e.b, e.a));
      // Aux angles, les gouttières se rejoignent en onglet : sortant (1), rentrant (-1), ou un fond (0).
      var turn = function (p, dir) {
        var k = 0;
        model.eaves.forEach(function (f, j) { if (j !== i && (near(p, f.a) || near(p, f.b))) { k = dot(f.n, dir) > 0 ? 1 : -1; } });
        return k;
      };
      var ta = turn(e.a, scale(u, -1)), tb = turn(e.b, u);
      var at = function (p, dir, t, q) { return add(add(add(p, scale(n, q[0])), scale(dir, t ? t * q[0] : 0.02)), [0, 0, q[1]]); };
      var sec = [], i2;
      for (i2 = 0; i2 <= 9; i2++) { var f = Math.PI * (1 + i2 / 9); sec.push([mid + Math.cos(f) * r, z + Math.sin(f) * r - (i2 / 9) * 0.004]); }
      var A = sec.map(function (q) { return at(e.a, scale(u, -1), ta, q); }), B = sec.map(function (q) { return at(e.b, u, tb, q); });
      var ca = at(e.a, scale(u, -1), ta, [mid, z]), cb = at(e.b, u, tb, [mid, z]);
      G.loft(M.zinc, A, B, ca, cb, true);
      if (!ta) { F.fan(M.zinc, A, scale(u, -1)); }
      if (!tb) { F.fan(M.zinc, B, u); }
      // Bande d'égout : du dessous des tuiles au dos de la gouttière.
      var deep = steep ? 0.02 : 0.1, under = [-deep, -H * c + (deep - H * Math.sin(slope)) * Math.tan(slope)];
      G.quad(M.zinc, A[0], B[0], at(e.b, u, tb, under), at(e.a, scale(u, -1), ta, under), unit(add(n, UP)));
      // Ourlet du bord avant.
      F.tube(M.zinc, [A[9], B[9]], 0.009, 6);
      // Crochets, tous les 60 cm environ.
      var count = Math.max(1, Math.round(L / 0.6));
      for (var k = 0; k < count; k++) {
        var o = add(e.a, scale(u, L * (k + 0.5) / count)), ring = [], ring2 = [];
        for (i2 = 2; i2 <= 10; i2++) {
          var g = Math.PI * (1 + i2 / 10), q = add(add(o, scale(n, mid + Math.cos(g) * (r + 0.003))), [0, 0, z + Math.sin(g) * (r + 0.003)]);
          ring.push(add(q, scale(u, -0.012)));
          ring2.push(add(q, scale(u, 0.012)));
        }
        var center = add(add(o, scale(n, mid)), [0, 0, z]);
        F.loft(M.zinc, ring, ring2, center, center, true);
      }
      if (!e.pipes) { return; }
      // Descentes au bout de l'égout (aux deux bouts s'il en faut 2 et qu'il fait 8 m ou plus), le long du mur.
      var ends = e.pipes === 2 && L >= 8 ? [[e.a, 1], [e.b, -1]] : [[e.b, -1]];
      ends.forEach(function (end) {
        var foot = add(end[0], scale(u, end[1] * (model.d + 0.25))), wall = add(foot, scale(n, -e.off));
        var top = add(add(foot, scale(n, mid)), [0, 0, z - r + 0.01]), gap = PIPE + 0.045, away = e.off + mid - gap;
        var path = [top, add(top, [0, 0, -0.07])];
        if (away > 0.03) { path.push([wall[0] + n[0] * gap, wall[1] + n[1] * gap, top[2] - 0.07 - away * 0.75 - 0.03]); }
        path.push([wall[0] + n[0] * gap, wall[1] + n[1] * gap, 0.14], [wall[0] + n[0] * (gap + 0.09), wall[1] + n[1] * (gap + 0.09), 0.04]);
        G.tube(M.zinc, rounded(path, 0.08), PIPE, 10);
        // Colliers.
        var high = path[path.length - 3][2] - 0.12;
        for (var h = 0.45; h < high; h += Math.max(0.9, (high - 0.45) / Math.max(1, Math.round((high - 0.45) / 1.6)))) {
          var x = [wall[0] + n[0] * gap, wall[1] + n[1] * gap, h];
          F.tube(M.zinc, [x, add(x, [0, 0, 0.03])], PIPE + 0.006, 10);
          F.box(M.zinc, add(sub(x, scale(u, 0.01)), scale(n, -gap)), scale(u, 0.02), scale(n, gap - PIPE), [0, 0, 0.025]);
        }
      });
    });
  }

  // ---------- Murs, portes et fenêtres ----------

  // Point d'un mur : s le long du mur, hauteur z, k vers l'extérieur.
  function on(w, s, z, k) { return [w.o[0] + w.u[0] * s + w.n[0] * k, w.o[1] + w.u[1] * s + w.n[1] * k, z]; }
  function sorted(list) {
    return list.sort(function (a, b) { return a - b; }).filter(function (x, i, l) { return !i || x - l[i - 1] > 0.0005; });
  }
  // Mur percé de ses ouvertures, de z0 à z1, avancé de k : une case entre chaque arête, sans raccord en T.
  function pierced(mesh, m, w, s0, s1, z0, z1, k, holes) {
    var xs = [s0, s1], zs = [z0, z1], t = axis(w.n, w.u, [0, 0, -1]);
    holes.forEach(function (h) {
      [h.a, h.a + h.w].forEach(function (x) { if (x > s0 && x < s1) { xs.push(x); } });
      [h.z, h.z + h.h].forEach(function (x) { if (x > z0 && x < z1) { zs.push(x); } });
    });
    xs = sorted(xs);
    zs = sorted(zs);
    for (var i = 0; i + 1 < xs.length; i++) {
      for (var j = 0; j + 1 < zs.length; j++) {
        var x = (xs[i] + xs[i + 1]) / 2, y = (zs[j] + zs[j + 1]) / 2;
        if (holes.some(function (h) { return x > h.a && x < h.a + h.w && y > h.z && y < h.z + h.h; })) { continue; }
        mesh.quad(m, on(w, xs[i], zs[j], k), on(w, xs[i + 1], zs[j], k), on(w, xs[i + 1], zs[j + 1], k), on(w, xs[i], zs[j + 1], k), w.n,
          [[xs[i], -zs[j]], [xs[i + 1], -zs[j]], [xs[i + 1], -zs[j + 1]], [xs[i], -zs[j + 1]]], t);
      }
    }
    return xs;
  }
  // Pavé posé sur un mur, sans sa face arrière : de s0 à s1, de z0 à z1, de k0 à k1 vers l'extérieur.
  function slab(mesh, m, w, s0, s1, z0, z1, k0, k1) {
    var t = axis(w.n, w.u, [0, 0, -1]), W = s1 - s0, h = z1 - z0;
    mesh.quad(m, on(w, s0, z0, k1), on(w, s1, z0, k1), on(w, s1, z1, k1), on(w, s0, z1, k1), w.n, [[0, 0], [W, 0], [W, -h], [0, -h]], t);
    mesh.quad(m, on(w, s0, z1, k0), on(w, s1, z1, k0), on(w, s1, z1, k1), on(w, s0, z1, k1), UP);
    mesh.quad(m, on(w, s0, z0, k0), on(w, s1, z0, k0), on(w, s1, z0, k1), on(w, s0, z0, k1), [0, 0, -1]);
    mesh.quad(m, on(w, s0, z0, k0), on(w, s0, z1, k0), on(w, s0, z1, k1), on(w, s0, z0, k1), scale(w.u, -1));
    mesh.quad(m, on(w, s1, z0, k0), on(w, s1, z1, k0), on(w, s1, z1, k1), on(w, s1, z0, k1), w.u);
  }
  // Cadre de menuiserie : quatre montants de largeur b.
  function ring(mesh, m, w, s0, s1, z0, z1, b, k0, k1) {
    slab(mesh, m, w, s0, s0 + b, z0, z1, k0, k1);
    slab(mesh, m, w, s1 - b, s1, z0, z1, k0, k1);
    slab(mesh, m, w, s0 + b, s1 - b, z0, z0 + b, k0, k1);
    slab(mesh, m, w, s0 + b, s1 - b, z1 - b, z1, k0, k1);
  }
  function pane(mesh, w, s0, s1, z0, z1, k, u0, u1) {
    mesh.quad(M.glass, on(w, s0, z0, k), on(w, s1, z0, k), on(w, s1, z1, k), on(w, s0, z1, k), w.n, [[u0, 1], [u1, 1], [u1, 0], [u0, 0]], axis(w.n, w.u, [0, 0, -1]));
  }
  // Tableaux : les quatre côtés du trou, jusqu'à la menuiserie.
  function reveals(mesh, m, w, it, depth, k) {
    var s0 = it.a, s1 = it.a + it.w, z0 = it.z, z1 = it.z + it.h;
    mesh.quad(m, on(w, s0, z0, k), on(w, s0, z1, k), on(w, s0, z1, -depth), on(w, s0, z0, -depth), w.u);
    mesh.quad(m, on(w, s1, z0, k), on(w, s1, z1, k), on(w, s1, z1, -depth), on(w, s1, z0, -depth), scale(w.u, -1));
    mesh.quad(m, on(w, s0, z1, k), on(w, s1, z1, k), on(w, s1, z1, -depth), on(w, s0, z1, -depth), [0, 0, -1]);
    mesh.quad(m, on(w, s0, z0, k), on(w, s1, z0, k), on(w, s1, z0, -depth), on(w, s0, z0, -depth), UP);
  }
  // Fenêtre : dormant, un ou deux vantaux, vitres.
  function sashes(out, w, it, depth) {
    var s0 = it.a, s1 = it.a + it.w, z0 = it.z, z1 = it.z + it.h, G = out.gros, F = out.fin, b = 0.045;
    ring(F, M.paint, w, s0, s1, z0, z1, b, -depth - 0.03, -depth + 0.02);
    var two = it.w > 0.75, mid = (s0 + s1) / 2, parts = two ? [[s0 + b, mid], [mid, s1 - b]] : [[s0 + b, s1 - b]];
    parts.forEach(function (q, i) {
      ring(F, M.paint, w, q[0], q[1], z0 + b, z1 - b, 0.05, -depth - 0.02, -depth + 0.035);
      pane(G, w, q[0] + 0.05, q[1] - 0.05, z0 + b + 0.05, z1 - b - 0.05, -depth + 0.01, i / parts.length, (i + 1) / parts.length);
    });
    if (two) { slab(F, M.paint, w, mid - 0.018, mid + 0.018, z0 + b, z1 - b, -depth, -depth + 0.048); }
  }

  function opening(out, w, it) {
    var G = out.gros, F = out.fin, s0 = it.a, s1 = it.a + it.w, z0 = it.z, z1 = it.z + it.h;
    if (it.type === 'garage') {
      reveals(G, M.wall, w, it, 0.14, 0);
      G.quad(M.garage, on(w, s0, z0, -0.12), on(w, s1, z0, -0.12), on(w, s1, z1, -0.12), on(w, s0, z1, -0.12), w.n, [[0, 0], [it.w, 0], [it.w, -it.h], [0, -it.h]], axis(w.n, w.u, [0, 0, -1]));
      slab(F, M.darkMetal, w, (s0 + s1) / 2 - 0.09, (s0 + s1) / 2 + 0.09, z0 + 0.86, z0 + 0.89, -0.12, -0.09);
      return;
    }
    if (it.type === 'door') {
      reveals(G, M.wall, w, it, 0.14, 0);
      ring(F, M.paint, w, s0, s1, z0, z1, 0.055, -0.16, -0.09);
      var a = s0 + 0.055, b = s1 - 0.055, top = z1 - 0.055, gz0 = z0 + it.h * 0.62, gz1 = z0 + it.h * 0.88, ga = s0 + it.w * 0.29, gb = s1 - it.w * 0.29;
      G.quad(M.door, on(w, a, z0, -0.12), on(w, b, z0, -0.12), on(w, b, top, -0.12), on(w, a, top, -0.12), w.n, [[0, 0], [1, 0], [1, 1], [0, 1]], axis(w.n, w.u, [0, 0, -1]));
      ring(F, M.paint, w, ga - 0.035, gb + 0.035, gz0 - 0.035, gz1 + 0.035, 0.035, -0.12, -0.1);
      pane(G, w, ga, gb, gz0, gz1, -0.112, 0.3, 0.7);
      // Poignée et seuil.
      slab(F, M.zinc, w, b - 0.085, b - 0.05, z0 + 0.95, z0 + 1.17, -0.12, -0.1);
      slab(F, M.zinc, w, b - 0.17, b - 0.055, z0 + 1.055, z0 + 1.08, -0.1, -0.06);
      slab(F, M.stone, w, s0, s1, z0 - 0.03, z0 + 0.012, -0.14, 0.03);
      return;
    }
    // Fenêtre ou porte-fenêtre.
    reveals(G, M.wall, w, it, REVEAL + 0.02, 0);
    sashes(out, w, it, REVEAL);
    if (it.type === 'french') { slab(F, M.stone, w, s0, s1, z0 - 0.03, z0 + 0.012, -REVEAL, 0.03); }
    else {
      // Appui : une dalle un peu plus large, avec son rejet d'eau.
      slab(F, M.stone, w, s0 - 0.05, s1 + 0.05, z0 - 0.055, z0 + 0.008, -0.01, 0.055);
      F.quad(M.stone, on(w, s0, z0 + 0.008, 0), on(w, s1, z0 + 0.008, 0), on(w, s1, z0 + 0.03, -REVEAL), on(w, s0, z0 + 0.03, -REVEAL), UP);
    }
    if (it.shutters) {
      // Volets battants ouverts : un cadre et ses lames.
      [[s0 - it.w / 2 - 0.02, s0 - 0.02], [s1 + 0.02, s1 + it.w / 2 + 0.02]].forEach(function (q) {
        var a0 = q[0], a1 = q[1], zz = z0 + 0.012, zt = z1 - 0.005, mid = zz + (zt - zz) * 0.48, x = 0.062;
        slab(G, M.paint, w, a0, a1, zz, zt, 0.02, 0.042);
        ring(F, M.paint, w, a0, a1, zz, zt, x, 0.042, 0.056);
        slab(F, M.paint, w, a0 + x, a1 - x, mid - 0.04, mid + 0.04, 0.042, 0.056);
        [[zz + x, mid - 0.04], [mid + 0.04, zt - x]].forEach(function (y) {
          F.quad(M.slats, on(w, a0 + x, y[0], 0.046), on(w, a1 - x, y[0], 0.046), on(w, a1 - x, y[1], 0.046), on(w, a0 + x, y[1], 0.046), w.n,
            [[0, 0], [a1 - a0, 0], [a1 - a0, y[0] - y[1]], [0, y[0] - y[1]]], axis(w.n, w.u, [0, 0, -1]));
        });
        // Arrêt de volet.
        slab(F, M.dark, w, (a0 + a1) / 2 - 0.012, (a0 + a1) / 2 + 0.012, zz - 0.045, zz + 0.01, 0, 0.066);
      });
    }
  }

  function walls(out, model, cut) {
    var G = out.gros, F = out.fin, hw = model.hw, high = model.base;
    model.walls.forEach(function (w) {
      var holes = w.openings || [];
      var top = hw - cut, xs = pierced(G, M.wall, w, 0, w.length, 0, top, 0, holes);
      if (w.gable) {
        // Pignon au-dessus : sa base reprend les arêtes du mur ; son haut suit le toit.
        var pts = xs.map(function (s) { return on(w, s, top, 0); });
        w.gable.slice().reverse().forEach(function (q) { if (q[1] - cut > top + 0.005) { pts.push(on(w, q[0], q[1] - cut, 0)); } });
        G.poly(M.wall, pts, w.n, { o: w.o, u: w.u, v: [0, 0, -1] });
      }
      // Soubassement : une bande de 2 cm, interrompue aux portes.
      var low = holes.filter(function (h) { return h.z < high; }).map(function (h) { return { a: h.a, w: h.w, z: -1, h: h.z + h.h + 1 }; });
      var stops = pierced(G, M.base, w, -0.02, w.length + 0.02, 0, high, 0.02, low);
      for (var i = 0; i + 1 < stops.length; i++) {
        var x = (stops[i] + stops[i + 1]) / 2;
        if (low.some(function (h) { return x > h.a && x < h.a + h.w; })) { continue; }
        F.quad(M.base, on(w, stops[i], high, 0.02), on(w, stops[i + 1], high, 0.02), on(w, stops[i + 1], high + 0.012, 0), on(w, stops[i], high + 0.012, 0), unit(add(w.n, UP)));
      }
      low.forEach(function (h) {
        F.quad(M.base, on(w, h.a, 0, 0), on(w, h.a, high, 0), on(w, h.a, high, 0.02), on(w, h.a, 0, 0.02), w.u);
        F.quad(M.base, on(w, h.a + h.w, 0, 0), on(w, h.a + h.w, high, 0), on(w, h.a + h.w, high, 0.02), on(w, h.a + h.w, 0, 0.02), scale(w.u, -1));
      });
      holes.forEach(function (it) { opening(out, w, it); });
    });
  }

  // ---------- Ce qui est posé sur le toit ----------

  // Point d'un pan : u le long de la façade, v au sol vers le faîtage, k au-dessus de la couverture (selon la normale).
  function onSide(s, u, v, k) {
    var t = (s.z(v + 0.01) - s.z(v - 0.01)) / 0.02, c = 1 / Math.sqrt(1 + t * t);
    return s.at(u, v - (k || 0) * t * c, s.z(v) + (k || 0) * c);
  }
  function sideNormal(s, v) {
    var t = (s.z(v + 0.01) - s.z(v - 0.01)) / 0.02, c = 1 / Math.sqrt(1 + t * t);
    return sub(s.at(0, -t * c, c), s.at(0, 0, 0));
  }

  function chimney(out, st, ridge) {
    var s = st.side, G = out.gros, F = out.fin, hx = 0.34, hy = 0.26, at = s.at(st.u, st.v, 0), low = s.z(st.v - hy) - 0.1;
    var x = [1, 0, 0], y = [0, 1, 0], top = Math.max(ridge + 0.42, s.z(st.v) + 0.9);
    var o = function (dx, dy, z) { return [at[0] - dx, at[1] - dy, z]; };
    G.box(M.wall, o(hx, hy, low), scale(x, 2 * hx), scale(y, 2 * hy), [0, 0, top - low], 'z0');
    // Couronnement : deux dalles, puis les mitrons.
    G.box(M.stone, o(hx + 0.035, hy + 0.035, top), scale(x, 2 * hx + 0.07), scale(y, 2 * hy + 0.07), [0, 0, 0.055]);
    G.box(M.stone, o(hx + 0.065, hy + 0.065, top + 0.055), scale(x, 2 * hx + 0.13), scale(y, 2 * hy + 0.13), [0, 0, 0.065]);
    [-0.16, 0.16].forEach(function (dx, i) {
      F.seed = 90 + i * 60;
      var c = [at[0] + dx, at[1], top + 0.12], ringAt = function (z, r) {
        var pts = [];
        for (var k = 0; k <= 14; k++) { var f = k / 14 * Math.PI * 2; pts.push([c[0] + Math.cos(f) * r, c[1] + Math.sin(f) * r, c[2] + z]); }
        return pts;
      };
      var mid = function (z) { return [c[0], c[1], c[2] + z]; };
      F.loft(M.pot, ringAt(0, 0.125), ringAt(0.05, 0.12), mid(0), mid(0.05), true);
      F.loft(M.pot, ringAt(0.05, 0.12), ringAt(0.27, 0.092), mid(0.05), mid(0.27), true);
      F.loft(M.pot, ringAt(0.27, 0.105), ringAt(0.33, 0.105), mid(0.27), mid(0.33), true);
      F.loft(M.pot, ringAt(0.33, 0.105), ringAt(0.33, 0.08), mid(0), mid(0));
      F.fan(M.dark, ringAt(0.31, 0.082), UP);
    });
    F.seed = 0;
    // Abergement : un relevé de zinc au pied, et une aile sur la couverture.
    var k = 0.012, h = 0.13;
    var corner = function (du, dv, up) { var p = s.at(st.u + du, st.v + dv, 0); return [p[0], p[1], s.z(st.v + dv) + up]; };
    var q = [[-hx - k, -hy - k], [hx + k, -hy - k], [hx + k, hy + k], [-hx - k, hy + k]];
    q.forEach(function (a, i) {
      var b = q[(i + 1) % 4], n = unit(sub(s.at(st.u + (a[0] + b[0]) / 2, st.v + (a[1] + b[1]) / 2, 0), s.at(st.u, st.v, 0)));
      n = Math.abs(n[0]) > Math.abs(n[1]) ? [n[0] > 0 ? 1 : -1, 0, 0] : [0, n[1] > 0 ? 1 : -1, 0];
      F.quad(M.zinc, corner(a[0], a[1], -0.02), corner(b[0], b[1], -0.02), corner(b[0], b[1], h), corner(a[0], a[1], h), n);
      var far = function (c) { return [c[0] * (1 + 0.1 / Math.abs(c[0])), c[1] * (1 + 0.1 / Math.abs(c[1]))]; };
      var fa = far(a), fb = far(b);
      F.quad(M.strip, corner(a[0], a[1], 0.012), corner(b[0], b[1], 0.012), corner(fb[0], fb[1], 0.008), corner(fa[0], fa[1], 0.008), sideNormal(s, st.v));
    });
  }

  function roofWindow(out, w) {
    var s = w.side, F = out.fin, G = out.gros, n = sideNormal(s, (w.v0 + w.v1) / 2), P = function (u, v, k) { return onSide(s, u, v, k); };
    var u = sub(s.at(1, 0, 0), s.at(0, 0, 0)), c = 1 / Math.sqrt(1 + w.t * w.t), b = 0.075, bv = b * c, h = 0.075;
    var frame = function (m, u0, u1, v0, v1, k0, k1) {
      var a = [P(u0, v0, k1), P(u1, v0, k1), P(u1, v1, k1), P(u0, v1, k1)], d = [P(u0, v0, k0), P(u1, v0, k0), P(u1, v1, k0), P(u0, v1, k0)];
      F.quad(m, a[0], a[1], a[2], a[3], n);
      var down = unit(sub(a[0], a[3]));
      [[0, 1, down], [1, 2, u], [2, 3, scale(down, -1)], [3, 0, scale(u, -1)]].forEach(function (q) { F.quad(m, a[q[0]], a[q[1]], d[q[1]], d[q[0]], q[2]); });
    };
    // Raccord d'étanchéité, cadre, vitre.
    F.quad(M.darkMetal, P(w.u0 - 0.1, w.v0 - 0.14 * c, 0.006), P(w.u1 + 0.1, w.v0 - 0.14 * c, 0.006), P(w.u1 + 0.1, w.v1 + 0.1 * c, 0.006), P(w.u0 - 0.1, w.v1 + 0.1 * c, 0.006), n);
    frame(M.darkMetal, w.u0, w.u0 + b, w.v0, w.v1, 0, h);
    frame(M.darkMetal, w.u1 - b, w.u1, w.v0, w.v1, 0, h);
    frame(M.darkMetal, w.u0 + b, w.u1 - b, w.v0, w.v0 + bv, 0, h);
    frame(M.darkMetal, w.u0 + b, w.u1 - b, w.v1 - bv * 1.4, w.v1, 0, h);
    G.quad(M.glass, P(w.u0 + b, w.v0 + bv, 0.05), P(w.u1 - b, w.v0 + bv, 0.05), P(w.u1 - b, w.v1 - bv, 0.05), P(w.u0 + b, w.v1 - bv, 0.05), n,
      [[2, 1], [3, 1], [3, 0], [2, 0]], [u[0], u[1], u[2], 1]);
  }

  function vent(out, v, name) {
    var s = v.side, F = out.fin, m = RELIEF[name].family === 'tuile' ? M.clay : M.zinc, p = s.at(v.u, v.v, s.z(v.v));
    F.seed = 140;
    F.tube(m, [add(p, [0, 0, -0.05]), add(p, [0, 0, 0.34])], 0.065, 12);
    F.tube(m, [add(p, [0, 0, -0.03]), add(p, [0, 0, 0.07])], 0.095, 12);
    F.tube(m, [add(p, [0, 0, 0.37]), add(p, [0, 0, 0.41])], 0.105, 12);
    F.fan(m, circle(add(p, [0, 0, 0.41]), 0.105, 12), UP);
    F.fan(m, circle(add(p, [0, 0, 0.37]), 0.105, 12), [0, 0, -1]);
    F.fan(M.dark, circle(add(p, [0, 0, 0.34]), 0.065, 12), UP);
    F.seed = 0;
  }
  function circle(c, r, n) {
    var pts = [];
    for (var k = 0; k < n; k++) { var f = k / n * Math.PI * 2; pts.push([c[0] + Math.cos(f) * r, c[1] + Math.sin(f) * r, c[2]]); }
    return pts;
  }

  // Lucarne : façade percée, jouées, son toit complet, et le zinc qui la raccorde au grand toit.
  function dormer(out, d, name) {
    var s = d.side, sh = d.shape, P = s.at, G = out.gros, F = out.fin, u0 = d.at - d.width / 2, u1 = d.at + d.width / 2, wd = d.width, cu = d.at;
    var two = sh.type === 'gable' || sh.type === 'hip', vf = sh.vf, zf = sh.zf, zde = sh.zde, tb = sh.tb, o = 0.1, of = 0.15;
    var between = function (a, b) { return s.breaks.filter(function (v) { return v > a + 1e-6 && v < b - 1e-6; }); };
    var pan = function (pts, a, b) {
      var u = unit(sub(b, a)), n = unit(V.newell(pts));
      if (n[2] < 0) { n = scale(n, -1); }
      var v = unit(cross(n, u));
      if (v[2] > 0) { v = scale(v, -1); }
      return { pts: V.clean(pts), a: a, b: b, u: u, v: v, n: n };
    };
    var pans = [], backEnd = [1e9, 0, 0];
    if (two) {
      var zdr = sh.zdr, ze = zde - o * tb, vo = sh.type === 'gable' ? vf - of : vf - o, va = sh.type === 'gable' ? vo : Math.min(vf + wd / 2, sh.vrb);
      var kinks = function (left) { return between(sh.vb, sh.vrb).map(function (v) { var zk = s.z(v), du = (zk - zde) / tb; return P(left ? u0 + du : u1 - du, v, zk); }); };
      backEnd = P(cu, sh.vrb, zdr);
      pans.push(pan([P(u0 - o, vo, ze), P(u0, sh.vb, zde)].concat(kinks(true), [backEnd, P(cu, va, zdr)]), P(u0 - o, vo, ze), P(u0 - o, sh.vb, ze)));
      pans.push(pan([P(u1 + o, vo, ze), P(cu, va, zdr), backEnd].concat(kinks(false).reverse(), [P(u1, sh.vb, zde)]), P(u1 + o, vo, ze), P(u1 + o, sh.vb, ze)));
      if (sh.type === 'hip') { pans.push(pan([P(u0 - o, vo, ze), P(u1 + o, vo, ze), P(cu, va, zdr)], P(u0 - o, vo, ze), P(u1 + o, vo, ze))); }
    } else {
      var vo1 = vf - of, zfront = zde - (sh.type === 'shed' ? 1 : -1) * of * tb;
      var a = P(u0 - o, vo1, zfront), b = P(u1 + o, vo1, zfront), c = P(u1 + o, sh.vb, sh.zJ), e = P(u0 - o, sh.vb, sh.zJ);
      pans.push(pan([a, b, c, e], sh.type === 'shed' ? a : e, sh.type === 'shed' ? b : c));
    }
    // v (au sol) d'un point, pour savoir s'il est sur le grand toit.
    var zero = P(0, 0, 0), ny = sub(P(0, 1, 0), zero);
    var onRoof = function (p) { var v = dot(sub(p, zero), ny); return v > vf + 0.05 && Math.abs(p[2] - s.z(v)) < 0.03; };
    var list = roof(out, pans, {
      name: name, small: true, onRoof: onRoof, backEnd: backEnd,
      under: function (p, q) { return [p[0], p[1], p[2] - 0.075 / Math.max(0.3, q.n[2])]; }
    });
    // Façade et sa fenêtre.
    var w = { o: P(u0, vf, 0), u: s.dir, n: s.out, length: wd }, hf = zde - zf;
    var ww = Math.min(wd * 0.62, 1.1), wh = Math.min(hf * 0.76, 1.25), it = { a: (wd - ww) / 2, z: zf + (hf - wh) * 0.45, w: ww, h: wh, type: 'window' };
    pierced(G, M.wall, w, 0, wd, zf - 0.1, zde, 0, [it]);
    if (sh.type === 'gable') { G.poly(M.wall, [on(w, 0, zde, 0), on(w, wd, zde, 0), on(w, wd / 2, sh.zdr, 0)], w.n); }
    reveals(G, M.wall, w, it, 0.1, 0);
    sashes(out, w, it, 0.08);
    slab(F, M.zinc, w, it.a - 0.04, it.a + ww + 0.04, it.z - 0.035, it.z + 0.008, -0.01, 0.045);
    // Au sol, 13 cm mesurés le long de la pente (presque rien sur un brisis de mansarde).
    var fall = (s.z(vf) - s.z(vf - 0.02)) / 0.02, foot = 0.13 / Math.sqrt(1 + fall * fall);
    // Jouées, jusqu'au grand toit.
    var backTop = two ? zde : sh.zJ;
    [[u0, scale(s.dir, -1), -1], [u1, s.dir, 1]].forEach(function (j) {
      var pts = [P(j[0], vf, zf), P(j[0], vf, zde), P(j[0], sh.vb, backTop)];
      between(vf, sh.vb).reverse().forEach(function (v) { pts.push(P(j[0], v, s.z(v))); });
      G.poly(M.wall, pts, j[1]);
      // Solin le long de la jouée : une aile sur le toit, un relevé sur la jouée.
      var stops = [vf - foot * 0.6].concat(between(vf, sh.vb), [sh.vb]);
      for (var i = 0; i + 1 < stops.length; i++) {
        var n = sideNormal(s, (stops[i] + stops[i + 1]) / 2), x0 = j[0], x1 = j[0] + j[2] * 0.07;
        F.quad(M.strip, onSide(s, x0, stops[i], 0.012), onSide(s, x0, stops[i + 1], 0.012), onSide(s, x1, stops[i + 1], 0.006), onSide(s, x1, stops[i], 0.006), n);
        var y0 = j[0] + j[2] * 0.008, lift = function (v) { var p = onSide(s, y0, v, 0); return [p[0], p[1], p[2] + 0.09]; };
        F.quad(M.zinc, onSide(s, y0, Math.max(vf, stops[i]), 0), onSide(s, y0, stops[i + 1], 0), lift(stops[i + 1]), lift(Math.max(vf, stops[i])), j[1]);
      }
    });
    // Bavette devant la façade.
    F.quad(M.strip, onSide(s, u0 - 0.07, vf, 0.012), onSide(s, u1 + 0.07, vf, 0.012), onSide(s, u1 + 0.07, vf - foot, 0.006), onSide(s, u0 - 0.07, vf - foot, 0.006), sideNormal(s, vf - foot / 2));
    slab(F, M.zinc, w, 0, wd, zf - 0.03, zf + 0.07, 0, 0.01);
    // Noues et raccord du toit de la lucarne sur le grand toit.
    list.forEach(function (e) {
      if (e.type !== 'raccord') { return; }
      var va2 = dot(sub(e.a, zero), ny), vb2 = dot(sub(e.b, zero), ny), n = sideNormal(s, (va2 + vb2) / 2), dir = unit(sub(e.b, e.a));
      var side = unit(cross(n, dir)), away = scale(inward(e.pan, e.k), -1);
      if (dot(side, away) < 0) { side = scale(side, -1); }
      var l = scale(n, 0.012);
      F.quad(M.strip, add(e.a, l), add(e.b, l), add(add(e.b, scale(side, 0.07)), scale(n, 0.006)), add(add(e.a, scale(side, 0.07)), scale(n, 0.006)), n);
    });
  }

  // ---------- Le reste ----------

  // Corniche d'une mansarde, sous le bord du brisis : une dalle et une moulure.
  function cornice(out, model) {
    var G = out.gros, L = model.L, W = model.W, d = model.d, hw = model.hw;
    [[0, -1], [W, 1]].forEach(function (q) {
      var y = q[0], n = q[1], x0 = -d, x1 = L + d;
      if (d > 0.08) { G.box(M.wall, [x0, y, hw - 0.13], [x1 - x0, 0, 0], [0, n * (d - 0.05), 0], [0, 0, 0.125], 'y0'); }
      var k = Math.max(0.035, d * 0.55);
      G.box(M.wall, [-0.02, y, hw - 0.24], [L + 0.04, 0, 0], [0, n * k, 0], [0, 0, 0.11], 'y0');
    });
  }

  function flatRoof(out, model) {
    var G = out.gros, F = out.fin, L = model.L, W = model.W, t = model.parapet, hw = model.hw, z = hw + 0.4;
    G.poly(M.flat, [[0, 0, hw], [L, 0, hw], [L, W, hw], [0, W, hw]], UP, { o: [0, 0, hw], u: [1, 0, 0], v: [0, 1, 0] });
    // Acrotère, avec sa couvertine en métal.
    model.walls.forEach(function (w) {
      G.quad(M.wall, on(w, 0, hw, 0), on(w, w.length, hw, 0), on(w, w.length, z, 0), on(w, 0, z, 0), w.n);
      G.quad(M.wall, on(w, t, hw, -t), on(w, w.length - t, hw, -t), on(w, w.length - t, z, -t), on(w, t, z, -t), scale(w.n, -1));
      var a = 0.035, sec = [[a, -0.05], [a, 0.03], [-t - a, 0.012], [-t - a, -0.05]];
      var at = function (s, side) { return sec.map(function (q) { return on(w, s + side * q[0], z + q[1], q[0]); }); };
      F.loft(M.zinc, at(0, -1), at(w.length, 1), on(w, 0, z - 0.3, -t / 2), on(w, w.length, z - 0.3, -t / 2));
    });
    // Évacuation des eaux : une boîte et une descente par long mur arrière.
    model.walls.forEach(function (w) {
      if (w.name !== 'back') { return; }
      [0.35, w.length - 0.35].forEach(function (s) {
        F.box(M.zinc, on(w, s - 0.11, hw - 0.28, 0.002), scale(w.u, 0.22), scale(w.n, 0.15), [0, 0, 0.22]);
        G.tube(M.zinc, rounded([on(w, s, hw - 0.28, 0.09), on(w, s, 0.14, 0.09), on(w, s, 0.04, 0.18)], 0.08), PIPE, 10);
      });
    });
  }

  // Contour au sol de la maison, sens direct.
  function outline(model) {
    var L = model.L, W = model.W, g = model.wing;
    return g ? [[0, 0], [L, 0], [L, W + g.length], [g.x, W + g.length], [g.x, W], [0, W]] : [[0, 0], [L, 0], [L, W], [0, W]];
  }
  // Sol : pelouse, bande de gravier et sa bordure autour des murs, marches et allées devant les portes.
  function ground(out, model) {
    var S = out.sol, F = out.fin, G = out.gros, r = 0.55, pts = outline(model), n = pts.length;
    var grown = function (k) {
      return pts.map(function (p, i) {
        var a = pts[(i + n - 1) % n], b = pts[(i + 1) % n], e0 = unit([p[0] - a[0], p[1] - a[1], 0]), e1 = unit([b[0] - p[0], b[1] - p[1], 0]);
        // Vers l'extérieur : à droite de chaque côté.
        return [p[0] + (e0[1] + e1[1]) * k, p[1] - (e0[0] + e1[0]) * k, 0];
      });
    };
    var c = [model.L / 2, (model.W + (model.wing ? model.wing.length : 0)) / 2], R = 400;
    S.quad(M.lawn, [c[0] - R, c[1] - R, 0], [c[0] + R, c[1] - R, 0], [c[0] + R, c[1] + R, 0], [c[0] - R, c[1] + R, 0], UP);
    var ringOut = grown(r), ringIn = grown(-0.05), up = function (p, z) { return [p[0], p[1], z]; };
    var kerb = grown(r + 0.06);
    pts.forEach(function (p, i) {
      var j = (i + 1) % n;
      if (model.existing && i === 2) { return; }
      S.quad(M.gravel, up(ringIn[i], 0.012), up(ringIn[j], 0.012), up(ringOut[j], 0.012), up(ringOut[i], 0.012), UP);
      // Bordure en béton.
      var e = unit(sub(ringOut[j], ringOut[i])), out2 = [e[1], -e[0], 0], z = 0.035;
      F.quad(M.stone, up(ringOut[i], z), up(ringOut[j], z), up(kerb[j], z), up(kerb[i], z), UP);
      F.quad(M.stone, up(kerb[i], 0), up(kerb[j], 0), up(kerb[j], z), up(kerb[i], z), out2);
      F.quad(M.stone, up(ringOut[i], 0), up(ringOut[j], 0), up(ringOut[j], z), up(ringOut[i], z), scale(out2, -1));
    });
    model.walls.forEach(function (w) {
      (w.openings || []).forEach(function (it) {
        var s0, s1, t = [w.u[0], w.u[1], 0, 1], slabAt = function (m, a, b, k0, k1, z) {
          S.quad(m, on(w, a, z, k0), on(w, b, z, k0), on(w, b, z, k1), on(w, a, z, k1), UP, [[a, k0], [b, k0], [b, k1], [a, k1]], t);
        };
        if (it.type === 'door' || (it.type === 'french' && it.z > 0.05 && it.z < 0.5)) {
          var wide = it.type === 'door' ? 0.35 : 0.15, deep = it.type === 'door' ? 0.75 : 0.45;
          s0 = it.a - wide;
          s1 = it.a + it.w + wide;
          if (it.z > 0.05) {
            G.box(M.stone, on(w, s0, 0, 0.018), scale(w.u, s1 - s0), scale(w.n, deep), [0, 0, it.z - 0.03], 'z0');
            G.box(M.stone, on(w, s0 - 0.02, it.z - 0.03, 0.018), scale(w.u, s1 - s0 + 0.04), scale(w.n, deep + 0.025), [0, 0, 0.03]);
          }
          if (it.type === 'door') { slabAt(M.paving, s0 + 0.1, s1 - 0.1, deep, 80, 0.02); }
        }
        if (it.type === 'garage') { slabAt(M.paving, it.a - 0.15, it.a + it.w + 0.15, 0, 80, 0.04); }
      });
    });
  }

  /**
   * Maillage de la maison (résultat de House3DCore.build) avec sa couverture : gros (volumes), fin (détails) et sol,
   * chacun { f (octets, 9 mots par sommet), n (sommets) } ; depth : épaisseur du relief de la couverture.
   */
  function build(house, covering) {
    var model = house.model, name = RELIEF[covering] ? covering : 'mecanique', H = RELIEF[name].depth;
    // toit : la couverture en relief ; gros : les volumes ; fin : les détails ; sol : le terrain.
    var out = { toit: new Mesh(768), gros: new Mesh(12288), fin: new Mesh(49152), sol: new Mesh(768) };
    if (!model) { return null; }
    if (model.kind === 'flat') { walls(out, model, 0); flatRoof(out, model); } else {
      var a = model.angle, drop = FRAME / Math.cos(a), under = function (p) { return [p[0], p[1], p[2] - drop]; };
      if (model.kind === 'mansard') {
        // Brisis raide : le dessous suit les deux pentes ; à l'égout, il s'arrête sur la corniche.
        var b = Math.atan(model.brisis.height / model.brisis.run), zb = model.hw + model.brisis.height, half = model.W / 2;
        var n1 = [-Math.sin(b), Math.cos(b)], n2 = [-Math.sin(a), Math.cos(a)], k = FRAME / (1 + n1[0] * n2[0] + n1[1] * n2[1]);
        under = function (p, q) {
          var front = p[1] < half, v = front ? p[1] : model.W - p[1], y = v, z = p[2];
          if (Math.abs(z - zb) < 0.01) { y = v - k * (n1[0] + n2[0]); z -= k * (n1[1] + n2[1]); }
          else if (q.n[2] < n2[1] - 0.05) { y = v + FRAME / Math.sin(b); }
          else { z -= drop; }
          return [p[0], front ? y : model.W - y, z];
        };
        cornice(out, model);
      }
      // Le haut des murs s'arrête dans l'épaisseur du toit.
      walls(out, model, model.kind === 'mansard' ? 0.02 : drop * (model.d < 0.03 ? 0.98 : 0.85));
      roof(out, model.pans, { name: name, under: under });
      gutters(out, model, H);
    }
    if (model.existing) {
      var e = model.existing;
      out.gros.box(M.old, e.min, [e.max[0] - e.min[0], 0, 0], [0, e.max[1] - e.min[1], 0], [0, 0, e.max[2] - e.min[2]], 'z0');
      out.fin.box(M.stone, [e.min[0] - 0.03, e.min[1] - 0.03, e.max[2]], [e.max[0] - e.min[0] + 0.06, 0, 0], [0, e.max[1] - e.min[1] + 0.06, 0], [0, 0, 0.05]);
    }
    model.stacks.forEach(function (s) { chimney(out, s, model.ridge); });
    model.windows.forEach(function (w) { roofWindow(out, w); });
    model.vents.forEach(function (v) { vent(out, v, name); });
    model.dormers.forEach(function (x) { dormer(out, x, name); });
    ground(out, model);
    return { toit: out.toit, gros: out.gros, fin: out.fin, sol: out.sol, depth: H, covering: name };
  }

  return { build: build, parts: PARTS, tex: TEX, relief: RELIEF, words: WORDS };
}));

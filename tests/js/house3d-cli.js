// Maison 3D par house3d-core.js : lit { houses, openings, dormerRows, dormerGroups } en JSON sur l'entrée standard et
// écrit pour chaque maison un résumé vérifiable (surfaces, faces par partie, découpe en triangles, lucarnes) et, si une
// couverture est donnée (covering), celui du dessin détaillé de house3d-mesh.js.
// Utilisé par tests/Feature/House3DTest.php.
'use strict';
const path = require('path');
const Core = require(path.join(__dirname, '..', '..', 'public', 'js', 'house3d-core.js'));
const Mesh = require(path.join(__dirname, '..', '..', 'public', 'js', 'house3d-mesh.js'));

function triArea(a, b, c) {
  const u = [b[0] - a[0], b[1] - a[1], b[2] - a[2]], v = [c[0] - a[0], c[1] - a[1], c[2] - a[2]];
  const x = u[1] * v[2] - u[2] * v[1], y = u[2] * v[0] - u[0] * v[2], z = u[0] * v[1] - u[1] * v[0];
  return Math.sqrt(x * x + y * y + z * z) / 2;
}

// Dessin détaillé : nombres valides, normales de longueur 1, rien loin de la maison, et la surface du dessus du toit.
function detail(r, covering) {
  const g = Mesh.build(r, covering), W = Mesh.words, tiles = Mesh.tex.tiles, seen = {};
  let bad = 0, away = 0, top = 0;
  ['toit', 'gros', 'fin', 'sol'].forEach((k) => {
    const m = g[k], at = (v) => [m.f[v * W], m.f[v * W + 1], m.f[v * W + 2]];
    for (let v = 0; v < m.n; v++) {
      const p = at(v), n = [24, 25, 26].map((c) => m.i[v * W * 4 + c] / 127);
      if (!p.every(Number.isFinite) || Math.abs(Math.hypot(n[0], n[1], n[2]) - 1) > 0.03) { bad++; }
      if (k !== 'sol' && p.some((x, c) => x < r.bounds.min[c] - 1.4 || x > r.bounds.max[c] + 1.4)) { away++; }
      seen[Mesh.parts[m.b[v * W * 4 + 32]]] = true;
    }
    for (let v = 0; v < m.n; v += 3) {
      const flat = [0, 1, 2].every((i) => m.b[(v + i) * W * 4 + 33] === tiles && m.f[(v + i) * W + 5] === 0);
      if (flat) { top += triArea(at(v), at(v + 1), at(v + 2)); }
    }
  });
  return { covering: g.covering, triangles: (g.toit.n + g.gros.n + g.fin.n + g.sol.n) / 3, bad, away, top: Math.round(top * 100) / 100, parts: Object.keys(seen) };
}

let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => { input += chunk; });
process.stdin.on('end', () => {
  const { houses, openings, dormerRows, dormerGroups } = JSON.parse(input);
  const out = {
    houses: (houses || []).map((h) => {
      const r = Core.build(h);
      const parts = {};
      let bad = 0, cut = 0;
      r.faces.forEach((f) => {
        parts[f.part] = (parts[f.part] || 0) + 1;
        const finite = f.pts.every((p) => p.every((x) => Number.isFinite(x)));
        const nlen = Math.hypot(f.normal[0], f.normal[1], f.normal[2]);
        if (!finite || f.pts.length < 3 || Math.abs(nlen - 1) > 1e-6) { bad++; }
        // Les triangles couvrent tout le polygone, sans trou ni recouvrement.
        const sum = f.tris.reduce((s, t) => s + triArea(f.pts[t[0]], f.pts[t[1]], f.pts[t[2]]), 0);
        if (Math.abs(sum - Core.area(f.pts)) > 1e-6 * Math.max(1, sum) || f.tris.length !== f.pts.length - 2) { cut++; }
      });
      // Les pans de toiture regardent vers le ciel, les murs vers l'extérieur.
      const upward = r.faces.filter((f) => f.part === 'toiture').every((f) => f.normal[2] > 0);
      // 4 pans (3 pans : croupe en x = L) : distance des toits de lucarne (petits pans) aux arêtiers, vue de dessus ; les
      // arêtiers partent à 45° des coins des murs.
      let hipGap = null;
      const L = Number(h.length), W = Number(h.width);
      if ((r.kind === 'hip4' || r.kind === 'hip3') && L >= W) {
        r.faces.filter((f) => f.part === 'toiture' && Core.area(f.pts) < 6).forEach((f) => f.pts.forEach(([x, y]) => {
          const v = y < W / 2 ? y : W - y, gap = r.kind === 'hip4' ? Math.min(x - v, L - x - v) : L - x - v;
          hipGap = hipGap === null ? gap : Math.min(hipGap, gap);
        }));
      }
      return {
        kind: r.kind, roofArea: r.roofArea, ridge: r.ridge, wallHeight: r.wallHeight, problems: r.problems, notes: r.notes, dormers: r.dormers || 0, roofWindows: r.roofWindows || 0, vents: r.vents || 0, chimneys: r.chimneys || 0,
        parts, faces: r.faces.length, bad, cut, upward, cotes: r.cotes.map((c) => c.text), bounds: r.bounds || null,
        hipGap: hipGap === null ? null : Math.round(hipGap * 100) / 100,
        detail: h.covering && !r.problems.length ? detail(r, h.covering) : null,
      };
    }),
    openings: (openings || []).map((rows) => Core.openingsFrom(rows)),
    dormersFrom: (dormerRows || []).map((rows) => Core.dormersFrom(rows)),
    dormerGroups: (dormerGroups || []).map((list) => Core.dormerGroups(list)),
  };
  process.stdout.write(JSON.stringify(out));
});

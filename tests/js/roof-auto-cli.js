// Mesure automatique (public/js/roof-auto.js) sur des toits simulés : lit { scenarios, config } en JSON
// sur l'entrée standard, fabrique pour chaque toit le contour (BD TOPO) et le relevé laser (hauteurs du
// toit et du sol, tous les 50 cm, avec un peu de bruit), puis écrit l'analyse et les lignes du métré.
// Utilisé par tests/Feature/MeasurementAutoTest.php.
'use strict';
const path = require('path');
const Auto = require(path.join(__dirname, '..', '..', 'public', 'js', 'roof-auto.js'));
const Core = require(path.join(__dirname, '..', '..', 'public', 'js', 'measure-core.js'));

const LAT = 48.7, LON = 2.25, DEG = Math.PI / 180;
const kLat = 6371008.8 * DEG, kLon = kLat * Math.cos(LAT * DEG);
const toLatLon = ([x, y]) => [LAT + y / kLat, LON + x / kLon];
const toXY = (lat, lon) => [(lon - LON) * kLon, (lat - LAT) * kLat];

// Lucarne d'un toit à 2 ou 4 pans : { type (gable, hip, shed, reverse), x (milieu, le long du faîtage), side (-1 :
// pan côté y < 0, 1 : côté y > 0), wd (largeur), hf (hauteur de façade), slope, front (retrait depuis le mur, 0,7 m ;
// 0 : dans l'alignement du mur, le débord s'arrête devant elle) } ; sur la croupe d'un toit à 4 pans : end (-1 : bout
// côté x < 0, 1 : côté x > 0) et y (milieu, le long de la croupe) à la place de side et x.
// Hauteur de son dessus en (x, y), ou null hors de la lucarne.
function dormerHeight(t, dm, x, y) {
  if (dm.end) { return dormerHeight(Object.assign({}, t, { W: t.L }), Object.assign({}, dm, { end: 0, side: dm.end, x: dm.y || 0 }), y, x); }
  const tanA = Math.tan(t.slope * DEG), tb = Math.tan(dm.slope * DEG), side = dm.side || -1, front = dm.front === undefined ? 0.7 : dm.front;
  const yf = side * (t.W / 2 - front), q = side < 0 ? y - yf : yf - y;
  if (q < 0 || side * y < 0 || Math.abs(x - dm.x) > dm.wd / 2) { return null; }
  const zde = t.wall + front * tanA + dm.hf, gable = zde + (dm.wd / 2 - Math.abs(x - dm.x)) * tb;
  if (dm.type === 'gable') { return gable; }
  if (dm.type === 'hip') { return Math.min(gable, zde + q * tb); }
  if (dm.type === 'shed') { return zde + q * tb; }
  return zde - q * tb;
}

// Hauteur d'un toit au-dessus du sol en (x, y) (repère du bâtiment : x le long du faîtage), null hors toit.
// chimneys : [{ x, y, w (le long du faîtage), d, top (hauteur du dessus au-dessus du sol) }].
// Devant une lucarne dans l'alignement du mur (front 0) : pas de débord, le toit s'arrête au mur.
function cutByDormer(t, dm, x, y) {
  if (dm.front !== 0) { return false; }
  if (dm.end) { return cutByDormer(Object.assign({}, t, { W: t.L }), Object.assign({}, dm, { end: 0, side: dm.end, x: dm.y || 0 }), y, x); }
  const side = dm.side || -1;
  return Math.abs(x - dm.x) <= dm.wd / 2 && side * y > t.W / 2;
}

function roofHeight(t, x, y) {
  let z = mainHeight(t, x, y);
  if (z === null || (t.dormers || []).some((dm) => cutByDormer(t, dm, x, y))) { return null; }
  (t.dormers || []).forEach((dm) => { const zd = dormerHeight(t, dm, x, y); if (zd !== null && zd > z) { z = zd; } });
  (t.chimneys || []).forEach((c) => { if (Math.abs(x - c.x) <= c.w / 2 && Math.abs(y - c.y) <= c.d / 2 && c.top > z) { z = c.top; } });
  return z;
}

function mainHeight(t, x, y) {
  const tan = Math.tan((t.slope || 0) * DEG), d = t.overhang || 0, L = t.L, W = t.W;
  if (t.kind === 'cone') { const r = Math.sqrt(x * x + y * y); return r <= t.R + d ? t.wall + (t.R - r) * tan : null; }   // tour ronde (rayon R au mur)
  if (t.kind === 'flat') { return Math.abs(x) <= L / 2 && Math.abs(y) <= W / 2 ? t.wall : null; }
  if (Math.abs(x) > L / 2 + d || Math.abs(y) > W / 2 + d) { return null; }
  // coyau : { run, rise } : le bas du pan se relève (jusqu'à rise mètres au bord, sur run mètres), comme souvent.
  if (t.kind === 'gable2') { const e = W / 2 + d - Math.abs(y); return t.wall + (W / 2 - Math.abs(y)) * tan + (t.coyau && e < t.coyau.run ? t.coyau.rise * (1 - e / t.coyau.run) : 0); }
  if (t.kind === 'hip4') { return t.wall + Math.min(W / 2 - Math.abs(y), L / 2 - Math.abs(x)) * tan; }
  if (t.kind === 'halfhip') { return t.wall + Math.min(W / 2 - Math.abs(y), L / 2 - x) * tan; }   // pignon à l'ouest, croupe à l'est
  if (t.kind === 'shed') { return t.wall + (W / 2 - y) * tan; }   // haut du pan côté y = -W/2 (contre la maison)
  return null;
}

function heightAt(s, X, Y) {
  let best = null;
  (s.roofs || []).forEach((t) => {
    const c = Math.cos(-(t.angle || 0) * DEG), sn = Math.sin(-(t.angle || 0) * DEG);
    const dx = X - (t.cx || 0), dy = Y - (t.cy || 0);
    const z = roofHeight(t, dx * c - dy * sn, dx * sn + dy * c);
    if (z !== null && (best === null || z > best)) { best = z; }
  });
  return best;
}

// Hauteur du toit le plus haut à moins de 40 cm de (x, y), ou null.
const RING = Array.from({ length: 48 }, (_, k) => { const r = 0.4 * (1 - (k % 4) / 4), a = Math.floor(k / 4) * 30 * DEG; return [r * Math.cos(a), r * Math.sin(a)]; });
function around(s, X, Y) {
  let best = null;
  RING.forEach(([dx, dy]) => { const z = heightAt(s, X + dx, Y + dy); if (z !== null && (best === null || z > best)) { best = z; } });
  return best;
}

let seed = 12345;
const noise = (amp) => { seed = (seed * 1103515245 + 12345) % 2147483648; return (seed / 2147483648 - 0.5) * 2 * amp; };

function run(s, config) {
  const ring = s.polygon.map(toLatLon);
  const building = { id: 'b', rings: [ring.concat([ring[0]])], props: s.props || {} };
  const others = (s.neighbours || []).map((p, i) => ({ id: 'n' + i, rings: [p.map(toLatLon)], props: {} }));
  const all = [building].concat(others);
  const fr = Auto.frame(building, all);
  const ground = (X, Y) => (s.ground || 100) + (s.groundSlope ? s.groundSlope[0] * X + s.groundSlope[1] * Y : 0);
  let mns = null, mnt = null;
  if (s.lidar !== false) {
    mns = new Float32Array(fr.w * fr.h);
    mnt = new Float32Array(fr.w * fr.h);
    for (let r = 0; r < fr.h; r++) {
      for (let c = 0; c < fr.w; c++) {
        const x = fr.xmin + (c + 0.5) * fr.px, y = fr.ymax - (r + 0.5) * fr.py;
        const [X, Y] = toXY(fr.lat0 + y / fr.kLat, fr.lon0 + x / fr.kLon);
        // Toit horizontal, posé sur le sol au milieu du bâtiment ; le terrain peut être en pente. sampling « max » :
        // le plus haut de 3 × 3 points dans la case (comme un vrai relevé, les bords verticaux y sont adoucis).
        const g = ground(X, Y);
        let z = heightAt(s, X, Y);
        // Le vrai relevé voit le bord du toit environ 40 cm trop loin (étalonné sur les points laser bruts de l'IGN).
        if (z === null) { z = around(s, X, Y); }
        if (s.sampling === 'max') {
          for (let k = 0; k < 9; k++) {
            const [Xk, Yk] = toXY(fr.lat0 + (y + ((k % 3) - 1) * fr.py / 3) / fr.kLat, fr.lon0 + (x + (Math.floor(k / 3) - 1) * fr.px / 3) / fr.kLon);
            const zk = heightAt(s, Xk, Yk);
            if (zk !== null && (z === null || zk > z)) { z = zk; }
          }
        }
        mnt[r * fr.w + c] = g;
        mns[r * fr.w + c] = (z === null ? g : ground(0, 0) + z) + noise(s.noise === undefined ? 0.03 : s.noise);
      }
    }
  }
  const res = Auto.analyse(fr, mns, mnt);
  const choice = Object.assign({ kind: res.kind, slope: res.slope === null ? '' : String(res.slope), overhang: res.overhang === null ? '' : Core.input(res.overhang), wallHeight: '', roof: true, walls: true }, s.choice || {});
  // Pans et lucarnes choisis par leur orientation (leur ordre dépend du relevé).
  if (choice.panCompass) { choice.pans = Auto.panList(res, choice.kind).filter((p) => choice.panCompass.includes(p.compass)).map((p) => p.key); }
  if (choice.dormerCompass) { choice.dormers = (res.dormers || []).map((d, i) => (d.compass === choice.dormerCompass ? i : -1)).filter((i) => i >= 0); }
  const rows = Auto.rows(res, choice, Core);
  // Comme le métré : le toit sous les lucarnes est retiré du pan (n° de sa ligne parmi celles ajoutées).
  const openings = rows.openings.map((o) => Object.assign({}, o, { surface: String(o.surfaceRow + 1) }));
  const calc = rows.problems.length ? null : Core.calculate({ surfaces: rows.surfaces, openings, lengths: rows.lengths, counts: rows.counts }, config);
  return {
    name: s.name, kind: res.kind, lidar: res.lidar, slope: res.slope, overhang: res.overhang, wallHeight: res.wallHeight, ridgeHeight: res.ridgeHeight,
    footprint: res.footprint, roofArea: res.roofArea, sharedLength: res.sharedLength, dims: res.dims, pans: res.pans.map((p) => p.slope), warnings: res.warnings,
    lines: res.lines || [], towerPart: res.towerPart || null,
    turrets: (res.turrets || []).map((t) => ({ diameter: t.diameter, part: t.part, slope: t.slope, wallHeight: t.wallHeight, compass: t.compass })),
    dormers: (res.dormers || []).map((d) => ({
      type: d.type, width: d.width, depth: d.depth, frontHeight: d.frontHeight, slope: d.slope, side: d.side, compass: d.compass, pan: d.pan, shapes: d.shape.length,
      at: d.center ? toXY(d.center[0], d.center[1]).map((v) => Math.round(v * 100) / 100) : null,
    })),
    panList: Auto.panList(res, choice.kind).map((p) => ({ key: p.key, name: p.name, shapes: p.shape.length, center: !!p.center })),
    rows: { surfaces: rows.surfaces, lengths: rows.lengths, counts: rows.counts, openings: rows.openings, problems: rows.problems },
    calc: calc && { by_surface: calc.by_surface, by_length: calc.by_length, problems: calc.problems },
  };
}

// Choix du bâtiment touché sur la carte (et ordre des coordonnées du GeoJSON).
function picks(p) {
  const feature = (poly, id) => ({ type: 'Feature', id, properties: { id }, geometry: { type: 'MultiPolygon', coordinates: [[poly.map(toLatLon).map(([la, lo]) => [lo, la]).concat([[toLatLon(poly[0])[1], toLatLon(poly[0])[0]]])]] } });
  const json = { features: p.buildings.map((poly, i) => feature(poly, 'b' + i)) };
  return p.points.map(([x, y]) => {
    const [la, lo] = toLatLon([x, y]);
    const list = Auto.buildings(json, la, lo);
    const b = Auto.pick(list, la, lo);
    return b ? b.props.id : null;
  });
}

let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => { input += chunk; });
process.stdin.on('end', () => {
  const { scenarios, config, pick } = JSON.parse(input);
  process.stdout.write(JSON.stringify({
    results: (scenarios || []).map((s) => run(s, config)),
    picks: pick ? picks(pick) : [],
    urls: {
      buildings: Auto.buildingsUrl('https://data.geopf.fr/wfs/ows', LAT, LON, 30),
      grid: Auto.gridUrl('https://data.geopf.fr/wms-r/wms', 'surface', { south: 48.1, west: 2.1, north: 48.2, east: 2.2, w: 40, h: 30 }),
    },
  }));
});

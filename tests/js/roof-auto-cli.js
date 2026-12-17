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

// Rectangle L × W centré en (cx, cy), côté L tourné de « angle » degrés depuis l'est.
function rectangle(L, W, angle, cx = 0, cy = 0) {
  const c = Math.cos(angle * DEG), s = Math.sin(angle * DEG);
  return [[-L / 2, -W / 2], [L / 2, -W / 2], [L / 2, W / 2], [-L / 2, W / 2]].map(([x, y]) => [cx + x * c - y * s, cy + x * s + y * c]);
}

// Hauteur d'un toit au-dessus du sol en (x, y) (repère du bâtiment : x le long du faîtage), null hors toit.
function roofHeight(t, x, y) {
  const tan = Math.tan((t.slope || 0) * DEG), d = t.overhang || 0, L = t.L, W = t.W;
  if (t.kind === 'flat') { return Math.abs(x) <= L / 2 && Math.abs(y) <= W / 2 ? t.wall : null; }
  if (Math.abs(x) > L / 2 + d || Math.abs(y) > W / 2 + d) { return null; }
  if (t.kind === 'gable2') { return t.wall + (W / 2 - Math.abs(y)) * tan; }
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
        // Toit horizontal, posé sur le sol au milieu du bâtiment ; le terrain peut être en pente.
        const g = ground(X, Y), z = heightAt(s, X, Y);
        mnt[r * fr.w + c] = g;
        mns[r * fr.w + c] = (z === null ? g : ground(0, 0) + z) + noise(0.03);
      }
    }
  }
  const res = Auto.analyse(fr, mns, mnt);
  const choice = Object.assign({ kind: res.kind, slope: res.slope === null ? '' : String(res.slope), overhang: res.overhang === null ? '' : Core.input(res.overhang), wallHeight: '', roof: true, walls: true }, s.choice || {});
  const rows = Auto.rows(res, choice, Core);
  const calc = rows.problems.length ? null : Core.calculate({ surfaces: rows.surfaces, lengths: rows.lengths, counts: rows.counts }, config);
  return {
    name: s.name, kind: res.kind, lidar: res.lidar, slope: res.slope, overhang: res.overhang, wallHeight: res.wallHeight, ridgeHeight: res.ridgeHeight,
    footprint: res.footprint, roofArea: res.roofArea, sharedLength: res.sharedLength, dims: res.dims, pans: res.pans.map((p) => p.slope), warnings: res.warnings,
    lines: res.lines || [],
    rows: { surfaces: rows.surfaces, lengths: rows.lengths, counts: rows.counts, problems: rows.problems },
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

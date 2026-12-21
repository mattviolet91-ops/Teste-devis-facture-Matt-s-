// Simulation de couleur sur une photo du client : toiture, façade, menuiseries…
// La zone est choisie à la baguette magique (pixels voisins de même teinte) et
// retouchée au pinceau ou à la gomme. La couleur remplace la teinte en gardant
// les ombres et le relief de la photo. Tout se passe dans le téléphone ; l'image
// finale est enregistrée comme nouvelle photo, avec « Simulation non contractuelle ».
(function () {
  'use strict';

  var root = document.querySelector('[data-sim]');
  if (!root) { return; }

  var MAX = 1600;          // côté le plus long de l'image de travail (px)
  var UNDO_MAX = 12;
  var ZOOMS = [1, 1.5, 2, 3, 4];
  var HIGHLIGHT = [60, 189, 232]; // zone sélectionnée sans couleur : bleu de la marque
  // Tolérance de départ de la baguette selon la zone : les tuiles ont beaucoup de relief,
  // une façade ou une gouttière sont plus unies et touchent des zones proches (encadrements, ciel).
  var TOLERANCE = { toiture: 24, facade: 12, soubassement: 12, menuiseries: 16, zinguerie: 18, autre: 16 };

  var canvas = root.querySelector('[data-sim-canvas]');
  var ctx = canvas.getContext('2d', { willReadFrequently: true });
  var stage = root.querySelector('[data-sim-stage]');
  var loading = root.querySelector('[data-sim-loading]');
  var hint = root.querySelector('[data-sim-hint]');
  var tokenInput = root.querySelector('input[name="_token"]');
  var token = tokenInput ? tokenInput.value : '';
  var colorsUrl = root.getAttribute('data-colors');

  var zoneButtons = Array.prototype.slice.call(root.querySelectorAll('[data-zone]'));
  var zoneLabels = zoneButtons.map(function (b) { return b.textContent.trim(); });
  var ZONES = zoneButtons.length;
  var tolerances = zoneButtons.map(function (b) { return TOLERANCE[b.getAttribute('data-zone')] || 16; });
  var toleranceInput = root.querySelector('[data-sim-tolerance]');

  var state = { zone: 0, tool: 'wand', size: 32, relief: 1, zoom: 0, before: false };
  var ready = false, saving = false, dirty = false;
  var mode = 'photo';
  function is3d() { return mode === '3d'; }
  function zoneKey(z) { return zoneButtons[z].getAttribute('data-zone'); }
  var W = 0, H = 0, N = 0;
  function imageW() { return W; }
  function imageH() { return H; }
  var orig, out;            // ImageData : photo d'origine et image affichée
  var Lq, A, B;             // clarté L* (×2,55) et teintes a*, b* de chaque pixel
  var Ls, As, Bs;           // les mêmes adoucies (moyenne 5 × 5) : la baguette ignore le grain de la photo
  var owner, alpha;         // zone de chaque pixel (0 = aucune, sinon index + 1) et couverture 0..255
  var colors = [], means = [], luts = [], counts = [];
  var undo = [], pending = null;
  var scratch = null, stack = null; // tableaux de travail de la baguette, réutilisés

  // ---------- Couleurs : sRGB <-> L*a*b* ----------

  var toLinear = new Float32Array(256);
  for (var li = 0; li < 256; li++) {
    var cl = li / 255;
    toLinear[li] = cl <= 0.04045 ? cl / 12.92 : Math.pow((cl + 0.055) / 1.055, 2.4);
  }
  function fLab(t) { return t > 0.008856 ? Math.cbrt(t) : 7.787 * t + 16 / 116; }
  function rgbToLab(r, g, b) {
    var R = toLinear[r], G = toLinear[g], Bl = toLinear[b];
    var fx = fLab((R * 0.4124 + G * 0.3576 + Bl * 0.1805) / 0.95047);
    var fy = fLab(R * 0.2126 + G * 0.7152 + Bl * 0.0722);
    var fz = fLab((R * 0.0193 + G * 0.1192 + Bl * 0.9505) / 1.08883);
    return [116 * fy - 16, 500 * (fx - fy), 200 * (fy - fz)];
  }
  function invLab(t) { var t3 = t * t * t; return t3 > 0.008856 ? t3 : (t - 16 / 116) / 7.787; }
  function gamma(c) {
    c = c <= 0.0031308 ? 12.92 * c : 1.055 * Math.pow(Math.max(0, c), 1 / 2.4) - 0.055;
    return Math.max(0, Math.min(255, Math.round(c * 255)));
  }
  function labToRgb(L, a, b) {
    var fy = (L + 16) / 116, fx = fy + a / 500, fz = fy - b / 200;
    var x = invLab(fx) * 0.95047, y = invLab(fy), z = invLab(fz) * 1.08883;
    return [
      gamma(x * 3.2406 - y * 1.5372 - z * 0.4986),
      gamma(-x * 0.9689 + y * 1.8758 + z * 0.0415),
      gamma(x * 0.0557 - y * 0.2040 + z * 1.0570),
    ];
  }
  function hexToRgb(hex) {
    var n = parseInt(String(hex).replace('#', ''), 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
  }

  // Couleur de la zone pour chaque clarté d'origine : la moyenne de la zone prend la
  // couleur choisie, les ombres et reflets gardent leur écart (réglable : « Relief »).
  function buildLut(z) {
    var c = colors[z];
    if (!c) { luts[z] = null; return; }
    var lut = luts[z] || new Uint8ClampedArray(768);
    var mean = means[z] == null ? c.L : means[z];
    var span = Math.max(4, Math.min(c.L, 100 - c.L));
    for (var i = 0; i < 256; i++) {
      var L = c.L + (i / 2.55 - mean) * state.relief;
      L = L < 0 ? 0 : (L > 100 ? 100 : L);
      // Ombres profondes et reflets : la teinte s'atténue, comme sur un vrai toit.
      var k = Math.min(1, Math.sqrt(Math.min(L, 100 - L) / span));
      var rgb = labToRgb(L, c.a * k, c.b * k);
      lut[i * 3] = rgb[0]; lut[i * 3 + 1] = rgb[1]; lut[i * 3 + 2] = rgb[2];
    }
    luts[z] = lut;
  }

  // ---------- Image ----------

  function analyse() {
    var d = orig.data;
    Lq = new Uint8Array(N); A = new Int8Array(N); B = new Int8Array(N);
    for (var p = 0, i = 0; p < N; p++, i += 4) {
      var R = toLinear[d[i]], G = toLinear[d[i + 1]], Bl = toLinear[d[i + 2]];
      var fx = fLab((R * 0.4124 + G * 0.3576 + Bl * 0.1805) / 0.95047);
      var fy = fLab(R * 0.2126 + G * 0.7152 + Bl * 0.0722);
      var fz = fLab((R * 0.0193 + G * 0.1192 + Bl * 0.9505) / 1.08883);
      Lq[p] = Math.round((116 * fy - 16) * 2.55);
      A[p] = Math.max(-128, Math.min(127, Math.round(500 * (fx - fy))));
      B[p] = Math.max(-128, Math.min(127, Math.round(200 * (fy - fz))));
    }
    Ls = blur(Lq, Uint8Array); As = blur(A, Int8Array); Bs = blur(B, Int8Array);
  }

  // Moyenne 5 × 5 (deux passages, en ligne puis en colonne).
  function blur(src, Type) {
    var tmp = new Float32Array(N), dst = new Type(N), r = 2, k = 2 * r + 1, x, y, s, row;
    for (y = 0; y < H; y++) {
      row = y * W; s = 0;
      for (x = -r; x <= r; x++) { s += src[row + Math.min(W - 1, Math.max(0, x))]; }
      for (x = 0; x < W; x++) {
        tmp[row + x] = s / k;
        s += src[row + Math.min(W - 1, x + r + 1)] - src[row + Math.max(0, x - r)];
      }
    }
    for (x = 0; x < W; x++) {
      s = 0;
      for (y = -r; y <= r; y++) { s += tmp[Math.min(H - 1, Math.max(0, y)) * W + x]; }
      for (y = 0; y < H; y++) {
        dst[y * W + x] = Math.round(s / k);
        s += tmp[Math.min(H - 1, y + r + 1) * W + x] - tmp[Math.max(0, y - r) * W + x];
      }
    }
    return dst;
  }

  function render(x0, y0, x1, y1) {
    if (!ready) { return; }
    if (state.before) { ctx.putImageData(orig, 0, 0); return; }
    var o = orig.data, d = out.data;
    for (var y = y0; y < y1; y++) {
      var p = y * W + x0, i = p * 4;
      for (var x = x0; x < x1; x++, p++, i += 4) {
        var own = owner[p], cover = alpha[p];
        if (!own || !cover) { d[i] = o[i]; d[i + 1] = o[i + 1]; d[i + 2] = o[i + 2]; continue; }
        var a = cover / 255, lut = luts[own - 1], r, g, b;
        if (lut) {
          var j = Lq[p] * 3;
          r = lut[j]; g = lut[j + 1]; b = lut[j + 2];
        } else {
          a *= 0.45; r = HIGHLIGHT[0]; g = HIGHLIGHT[1]; b = HIGHLIGHT[2];
        }
        d[i] = o[i] + (r - o[i]) * a;
        d[i + 1] = o[i + 1] + (g - o[i + 1]) * a;
        d[i + 2] = o[i + 2] + (b - o[i + 2]) * a;
      }
    }
    ctx.putImageData(out, 0, 0, x0, y0, x1 - x0, y1 - y0);
  }
  var frame = 0;
  function renderAll() {
    if (frame) { return; }
    frame = window.requestAnimationFrame(function () { frame = 0; render(0, 0, W, H); });
  }

  // Clarté moyenne et nombre de pixels de chaque zone (après chaque retouche).
  function updateZones() {
    var sum = new Float64Array(ZONES), weight = new Float64Array(ZONES);
    for (var p = 0; p < N; p++) {
      var o = owner[p];
      if (o) { var a = alpha[p]; sum[o - 1] += Lq[p] * a; weight[o - 1] += a; }
    }
    for (var z = 0; z < ZONES; z++) {
      counts[z] = weight[z] / 255;
      means[z] = weight[z] ? sum[z] / weight[z] / 2.55 : null;
      buildLut(z);
    }
  }

  // ---------- Retouches (avec « Annuler ») ----------

  function begin() {
    pending = { owner: owner.slice(), alpha: alpha.slice(), box: [W, H, 0, 0] };
  }
  function grow(x0, y0, x1, y1) {
    var b = pending.box;
    if (x0 < b[0]) { b[0] = x0; } if (y0 < b[1]) { b[1] = y0; }
    if (x1 > b[2]) { b[2] = x1; } if (y1 > b[3]) { b[3] = y1; }
  }
  function commit() {
    if (!pending) { return; }
    var b = pending.box, w = b[2] - b[0], h = b[3] - b[1];
    if (w > 0 && h > 0) {
      // Seul le rectangle touché est gardé pour revenir en arrière.
      var so = new Uint8Array(w * h), sa = new Uint8Array(w * h);
      for (var y = 0; y < h; y++) {
        var from = (b[1] + y) * W + b[0];
        so.set(pending.owner.subarray(from, from + w), y * w);
        sa.set(pending.alpha.subarray(from, from + w), y * w);
      }
      undo.push({ box: b, owner: so, alpha: sa });
      if (undo.length > UNDO_MAX) { undo.shift(); }
      dirty = true;
    }
    pending = null;
    updateZones();
    renderAll();
    refresh();
  }
  function undoLast() {
    var u = undo.pop();
    if (!u) { return; }
    var b = u.box, w = b[2] - b[0], h = b[3] - b[1];
    for (var y = 0; y < h; y++) {
      owner.set(u.owner.subarray(y * w, y * w + w), (b[1] + y) * W + b[0]);
      alpha.set(u.alpha.subarray(y * w, y * w + w), (b[1] + y) * W + b[0]);
    }
    updateZones();
    renderAll();
    refresh();
  }

  // Le pixel passe dans la zone z avec la couverture c (0..255) ; un bord adouci
  // ne prend pas le pixel plein d'une autre zone.
  function paint(p, c, zi) {
    if (owner[p] === zi) { if (c > alpha[p]) { alpha[p] = c; } } else if (c >= alpha[p]) { owner[p] = zi; alpha[p] = c; }
  }

  // ---------- Baguette magique ----------

  // Surface de même teinte autour du pixel touché : marquée 1 dans `scratch`, avec son cadre.
  // refuse(q) : pixels que la surface ne peut pas prendre ; strict : tolérance réduite, sans
  // suivre les ombres progressives (gomme : ne retirer que la partie touchée).
  function grab(sx, sy, refuse, strict) {
    var seed = sy * W + sx;
    // Teinte de départ : celle sous le doigt (adoucie, donc moyenne des pixels voisins).
    var sL = Ls[seed] / 2.55, sA = As[seed], sB = Bs[seed];
    // Teinte vive (tuiles rouges, volets verts) : les ombres comptent peu, la teinte décide.
    // Teinte neutre (gris, blanc, beige) : la clarté décide, sinon la gouttière grise prendrait la façade.
    var weight = 0.5 + 0.5 * Math.max(0, 1 - Math.sqrt(sA * sA + sB * sB) / 30);
    var tol = tolerances[state.zone] * (strict ? 0.6 : 1), tol2 = tol * tol;
    // Ombre progressive (sous l'avant-toit, dégradé de lumière) : acceptée plus loin de la teinte
    // de départ si elle change doucement (sur 3 pixels) ; un vrai bord (encadrement, ciel) l'arrête.
    var far2 = strict ? tol2 : 4 * tol2, slope2 = tol2 / 4;
    if (!scratch) { scratch = new Uint8Array(N); stack = new Int32Array(N); } else { scratch.fill(0); }
    var mark = scratch, sp = 0;
    var x0 = sx, y0 = sy, x1 = sx, y1 = sy, total = 0;
    mark[seed] = 1; stack[sp++] = seed;
    while (sp) {
      var p = stack[--sp], x = p % W, y = (p - x) / W;
      total++;
      if (x < x0) { x0 = x; } if (x > x1) { x1 = x; } if (y < y0) { y0 = y; } if (y > y1) { y1 = y; }
      for (var k = 0; k < 4; k++) {
        var nx = k === 0 ? x - 1 : (k === 1 ? x + 1 : x), ny = k === 2 ? y - 1 : (k === 3 ? y + 1 : y);
        if (nx < 0 || ny < 0 || nx >= W || ny >= H) { continue; }
        var nq = ny * W + nx;
        if (mark[nq] || refuse(nq)) { continue; }
        var dL = (Ls[nq] / 2.55 - sL) * weight, da = As[nq] - sA, db = Bs[nq] - sB, d2 = dL * dL + da * da + db * db;
        var ok = d2 <= tol2;
        if (!ok && d2 <= far2) {
          var bx = 3 * x - 2 * nx, by = 3 * y - 2 * ny; // 3 pixels en arrière dans le sens de la progression
          if (bx < 0 || by < 0 || bx >= W || by >= H) { bx = x; by = y; }
          var bq = by * W + bx, gL = (Ls[nq] - Ls[bq]) / 2.55 * weight, ga = As[nq] - As[bq], gb = Bs[nq] - Bs[bq];
          ok = gL * gL + ga * ga + gb * gb <= slope2;
        }
        if (ok) { mark[nq] = 1; stack[sp++] = nq; }
      }
    }
    x1++; y1++;
    fillHoles(mark, x0, y0, x1, y1, Math.max(64, Math.round(N * 0.0004)));
    return { x0: x0, y0: y0, x1: x1, y1: y1, total: total };
  }

  // Baguette : la surface touchée passe dans la zone choisie.
  function wand(px, py) {
    var sx = Math.floor(px), sy = Math.floor(py);
    if (sx < 0 || sy < 0 || sx >= W || sy >= H) { return 0; }
    var zi = state.zone + 1, seed = sy * W + sx;
    // La baguette ne déborde pas sur une autre zone déjà faite… sauf celle que l'on vient de toucher
    // (toucher un volet pris par la façade le fait passer dans « Menuiseries »).
    var taken = alpha[seed] >= 128 ? owner[seed] : 0;
    var blocked = function (q) { var o = owner[q]; return o !== 0 && o !== zi && o !== taken && alpha[q] >= 128; };
    var box = grab(sx, sy, blocked, false), mark = scratch;

    // Application, avec un bord adouci d'un pixel autour de la surface.
    var bx0 = Math.max(0, box.x0 - 1), by0 = Math.max(0, box.y0 - 1), bx1 = Math.min(W, box.x1 + 1), by1 = Math.min(H, box.y1 + 1);
    begin();
    for (var yy = by0; yy < by1; yy++) {
      for (var xx = bx0; xx < bx1; xx++) {
        var pp = yy * W + xx;
        if (blocked(pp)) { continue; }
        if (mark[pp] === 1) { paint(pp, 255, zi); continue; }
        var around = 0;
        for (var ay = -1; ay <= 1; ay++) {
          for (var ax = -1; ax <= 1; ax++) {
            var ex = xx + ax, ey = yy + ay;
            if ((ax || ay) && ex >= 0 && ey >= 0 && ex < W && ey < H && mark[ey * W + ex] === 1) { around++; }
          }
        }
        if (around) { paint(pp, Math.round(around * 22), zi); }
      }
    }
    grow(bx0, by0, bx1, by1);
    commit();
    return box.total;
  }

  // Gomme touchée sans frotter : retire d'un coup la partie de même teinte de la zone
  // (l'allée prise avec la façade, un encadrement…). Le geste en cours est déjà commencé (begin).
  function wandErase(px, py) {
    var sx = Math.floor(px), sy = Math.floor(py);
    if (sx < 0 || sy < 0 || sx >= W || sy >= H) { return 0; }
    var zi = state.zone + 1;
    if (owner[sy * W + sx] !== zi) { return 0; }
    var box = grab(sx, sy, function (q) { return owner[q] !== zi; }, true), mark = scratch;
    for (var y = box.y0; y < box.y1; y++) {
      for (var x = box.x0; x < box.x1; x++) {
        var p = y * W + x;
        if (mark[p] === 1 && owner[p] === zi) { owner[p] = 0; alpha[p] = 0; }
      }
    }
    grow(box.x0, box.y0, box.x1, box.y1);
    return box.total;
  }

  // Petits trous dans la surface (mousse, joints, reflets) : comblés pour un rendu uniforme.
  function fillHoles(mark, x0, y0, x1, y1, limit) {
    var queue = stack;
    for (var y = y0; y < y1; y++) {
      for (var x = x0; x < x1; x++) {
        var p = y * W + x;
        if (mark[p]) { continue; }
        var head = 0, tail = 0, edge = false;
        mark[p] = 2; queue[tail++] = p;
        while (head < tail) {
          var q = queue[head++], qx = q % W, qy = (q - qx) / W;
          if (qx === x0 || qy === y0 || qx === x1 - 1 || qy === y1 - 1) { edge = true; }
          if (qx > x0 && !mark[q - 1]) { mark[q - 1] = 2; queue[tail++] = q - 1; }
          if (qx < x1 - 1 && !mark[q + 1]) { mark[q + 1] = 2; queue[tail++] = q + 1; }
          if (qy > y0 && !mark[q - W]) { mark[q - W] = 2; queue[tail++] = q - W; }
          if (qy < y1 - 1 && !mark[q + W]) { mark[q + W] = 2; queue[tail++] = q + W; }
        }
        if (!edge && tail <= limit) {
          for (var i = 0; i < tail; i++) { mark[queue[i]] = 1; }
        }
      }
    }
  }

  // ---------- Pinceau et gomme ----------

  function stamp(cx, cy, r, erase) {
    var x0 = Math.max(0, Math.floor(cx - r - 1)), x1 = Math.min(W, Math.ceil(cx + r + 1));
    var y0 = Math.max(0, Math.floor(cy - r - 1)), y1 = Math.min(H, Math.ceil(cy + r + 1));
    if (x1 <= x0 || y1 <= y0) { return; }
    var zi = state.zone + 1, soft = Math.max(1.5, r * 0.2);
    for (var y = y0; y < y1; y++) {
      for (var x = x0; x < x1; x++) {
        var dx = x + 0.5 - cx, dy = y + 0.5 - cy, d = Math.sqrt(dx * dx + dy * dy);
        if (d >= r) { continue; }
        var c = d <= r - soft ? 255 : Math.round(255 * (r - d) / soft), p = y * W + x;
        if (erase) {
          if (owner[p] === zi) {
            if (255 - c < alpha[p]) { alpha[p] = 255 - c; }
            if (!alpha[p]) { owner[p] = 0; }
          }
        } else {
          paint(p, c, zi);
        }
      }
    }
    grow(x0, y0, x1, y1);
    if (!touched) { touched = [x0, y0, x1, y1]; } else {
      if (x0 < touched[0]) { touched[0] = x0; } if (y0 < touched[1]) { touched[1] = y0; }
      if (x1 > touched[2]) { touched[2] = x1; } if (y1 > touched[3]) { touched[3] = y1; }
    }
  }
  // Affiche la partie retouchée depuis le dernier affichage.
  var touched = null;
  function flush() {
    if (touched) { render(touched[0], touched[1], touched[2], touched[3]); touched = null; }
  }
  function brushRadius() {
    var rect = canvas.getBoundingClientRect();
    return Math.max(2, (state.size / 2) * W / Math.max(1, rect.width));
  }

  // ---------- Écran : zoom, outils, nuancier ----------

  function baseWidth() {
    var avail = stage.clientWidth - 2;
    // Au téléphone, la photo laisse voir les zones et le nuancier en dessous.
    var maxH = Math.max(240, window.innerHeight * (window.innerWidth < 1024 ? 0.56 : 0.72));
    return Math.max(120, Math.min(avail, maxH * W / H));
  }
  function applyZoom() {
    if (!ready) { return; }
    var cw = canvas.clientWidth || 1, ch = canvas.clientHeight || 1;
    var cx = (stage.scrollLeft + stage.clientWidth / 2) / cw, cy = (stage.scrollTop + stage.clientHeight / 2) / ch;
    canvas.style.width = Math.round(baseWidth() * ZOOMS[state.zoom]) + 'px';
    stage.scrollLeft = cx * canvas.clientWidth - stage.clientWidth / 2;
    stage.scrollTop = cy * canvas.clientHeight - stage.clientHeight / 2;
    root.querySelector('[data-sim-zoom-label]').textContent = Math.round(ZOOMS[state.zoom] * 100) + ' %';
  }

  function zoneName(z) { return zoneLabels[z].toLowerCase(); }
  function colorLabel(c) { return (c.ref ? c.ref + ' ' : '') + c.name; }
  function say(text) { hint.textContent = text; }

  function refresh() {
    toleranceInput.value = tolerances[state.zone];
    zoneButtons.forEach(function (b, z) {
      var on = z === state.zone, dot = b.querySelector('[data-zone-dot]');
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      dot.style.background = colors[z] ? colors[z].hex : '';
      dot.classList.toggle('is-set', !!colors[z]);
    });
    var c = colors[state.zone];
    root.querySelector('[data-sim-current]').textContent = zoneLabels[state.zone] + ' : ' + (c ? colorLabel(c) : 'choisissez une couleur');
    var chip = root.querySelector('[data-sim-current-chip]');
    chip.style.background = c ? c.hex : '';
    chip.classList.toggle('is-empty', !c);
    root.querySelectorAll('.sim-swatch').forEach(function (s) {
      s.classList.toggle('is-active', !!c && s.getAttribute('data-hex').toUpperCase() === c.hex && s.getAttribute('data-name') === c.name);
    });
    root.querySelector('[data-sim-undo]').disabled = !undo.length;
    root.querySelector('[data-sim-clear]').disabled = !counts[state.zone];
    root.querySelector('[data-sim-before]').disabled = !ready;
    var none = !(is3d() ? root.sim3d && root.sim3d.ready() : ready) || saving || !used().length;
    root.querySelector('[data-sim-save]').disabled = none;
    root.querySelector('[data-sim-share]').disabled = none;
    root.querySelector('[data-sim-download]').disabled = none;
  }

  // Zones colorées pour la légende : « Toiture : RAL 7016 Gris anthracite ».
  function used() {
    var list = [];
    // Maison 3D : chaque partie colorée (toute la partie change d'un coup).
    if (is3d()) {
      for (var p = 0; p < ZONES; p++) {
        if (!colors[p] || zoneKey(p) === 'autre') { continue; }
        // Toiture : avec la couverture montrée (ardoises, bac acier…).
        var cover = zoneKey(p) === 'toiture' && root.sim3d && root.sim3d.covering ? root.sim3d.covering() : '';
        list.push(zoneLabels[p] + ' : ' + colorLabel(colors[p]) + (cover ? ' (' + cover.toLowerCase() + ')' : ''));
      }
      return list;
    }
    for (var z = 0; z < ZONES; z++) {
      if (colors[z] && counts[z] > 0) { list.push(zoneLabels[z] + ' : ' + colorLabel(colors[z])); }
    }
    return list;
  }

  function guide() {
    if (is3d()) {
      say(colors[state.zone] ? 'Tournez la maison d\'un doigt pour la voir sous tous les angles ; choisissez une autre partie (façade, menuiseries…) et sa teinte.'
        : 'Choisissez la teinte Unikalo de la partie « ' + zoneLabels[state.zone] + ' » : toute la ' + zoneName(state.zone) + ' change d\'un coup.');
      return;
    }
    if (!ready) { return; }
    if (state.before) { say('Photo d\'origine. Touchez « Voir l\'après » pour revenir à la simulation.'); return; }
    var zone = zoneName(state.zone), c = colors[state.zone], has = counts[state.zone] > 0;
    switch (state.tool) {
      case 'brush': say('Peignez au doigt les parties de la ' + zone + ' qui manquent. Zoomez pour les détails.'); break;
      case 'erase': say('Touchez une partie en trop pour la retirer d\'un coup, ou frottez pour gommer (zone « ' + zoneLabels[state.zone] + ' » seulement).'); break;
      case 'move': say('Faites glisser la photo pour vous déplacer quand elle est zoomée.'); break;
      default:
        if (!c && !has) { say('Choisissez une couleur pour la zone « ' + zoneLabels[state.zone] + ' », puis touchez-la sur la photo.'); } else if (!has) { say('Touchez la ' + zone + ' sur la photo : la baguette prend toute la surface de même teinte.'); } else if (!c) { say('Zone sélectionnée (en bleu) : choisissez maintenant sa couleur dans le nuancier.'); } else { say('Trop large ? « Annuler » et baissez la tolérance, ou touchez le surplus avec la gomme. Il manque un morceau ? Touchez-le aussi.'); }
    }
  }

  function setColor(c) {
    var rgb = hexToRgb(c.hex), lab = rgbToLab(rgb[0], rgb[1], rgb[2]);
    colors[state.zone] = { hex: c.hex.toUpperCase(), name: c.name, ref: c.ref || '', L: lab[0], a: lab[1], b: lab[2] };
    root.dispatchEvent(new CustomEvent('sim:color', { detail: { zone: zoneKey(state.zone), hex: colors[state.zone].hex } }));
    buildLut(state.zone);
    if (counts[state.zone]) { dirty = true; }
    renderAll();
    refresh();
    guide();
  }

  function showTab(key) {
    root.querySelectorAll('[data-sim-tab]').forEach(function (t) {
      var on = t.getAttribute('data-sim-tab') === key;
      t.classList.toggle('is-active', on);
      t.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    root.querySelectorAll('[data-sim-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-sim-panel') !== key; });
  }

  function setTool(tool) {
    state.tool = tool;
    root.querySelectorAll('[data-tool]').forEach(function (b) {
      var on = b.getAttribute('data-tool') === tool;
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    root.querySelectorAll('[data-sim-for]').forEach(function (el) { el.hidden = el.getAttribute('data-sim-for').split(' ').indexOf(tool) === -1; });
    stage.classList.toggle('is-move', tool === 'move');
    guide();
  }

  function setBefore(on) {
    state.before = on;
    var b = root.querySelector('[data-sim-before]');
    b.setAttribute('aria-pressed', on ? 'true' : 'false');
    b.classList.toggle('is-active', on);
    b.querySelector('span').textContent = on ? 'Voir l\'après' : 'Voir l\'avant';
    render(0, 0, W, H);
    guide();
  }

  zoneButtons.forEach(function (b, z) {
    b.addEventListener('click', function () {
      clearSearch();
      state.zone = z;
      var c = colors[z];
      // Le nuancier de la zone (ou celui de sa couleur déjà choisie).
      var tab = b.getAttribute('data-group');
      if (c) {
        var match = root.querySelector('.sim-swatch[data-hex="' + c.hex + '"]');
        var panel = match && match.closest('[data-sim-panel]');
        if (panel) { tab = panel.getAttribute('data-sim-panel'); }
      }
      showTab(tab);
      refresh();
      guide();
    });
  });
  root.querySelectorAll('[data-sim-tab]').forEach(function (t) {
    t.addEventListener('click', function () { clearSearch(); showTab(t.getAttribute('data-sim-tab')); });
  });

  // ---------- Recherche dans le nuancier : référence (7016) ou mot du nom (anthracite) ----------

  var searchInput = root.querySelector('[data-sim-search]');
  var searchPanel = root.querySelector('[data-sim-panel="search"]');
  var noMatch = root.querySelector('[data-sim-no-match]');
  var tabBeforeSearch = null;
  function plain(text) { return String(text || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function currentTab() {
    var open = root.querySelector('[data-sim-panel]:not([hidden])');
    return open ? open.getAttribute('data-sim-panel') : 'mine';
  }
  function dropResults() {
    Array.prototype.slice.call(searchPanel.querySelectorAll('.sim-swatch')).forEach(function (sw) { sw.remove(); });
  }
  function clearSearch() {
    if (!searchInput.value && tabBeforeSearch === null) { return; }
    searchInput.value = '';
    dropResults();
    noMatch.hidden = true;
    tabBeforeSearch = null;
  }
  searchInput.addEventListener('input', function () {
    var terms = plain(searchInput.value).replace(/\bral\b/g, ' ').split(/[\s,;]+/).filter(Boolean);
    dropResults();
    if (!terms.length) {
      noMatch.hidden = true;
      if (tabBeforeSearch !== null) { showTab(tabBeforeSearch); tabBeforeSearch = null; }
      return;
    }
    if (tabBeforeSearch === null) { tabBeforeSearch = currentTab(); }
    var seen = {}, found = 0;
    root.querySelectorAll('[data-sim-panel] .sim-swatch').forEach(function (sw) {
      if (searchPanel.contains(sw)) { return; }
      var key = sw.getAttribute('data-hex') + '|' + sw.getAttribute('data-name');
      var hay = plain(sw.getAttribute('data-ref') + ' ' + sw.getAttribute('data-name'));
      if (seen[key] || !terms.every(function (t) { return hay.indexOf(t) !== -1; })) { return; }
      seen[key] = true;
      // 60 teintes au plus : au-delà, le mot est trop vague.
      if (++found <= 60) { searchPanel.insertBefore(sw.cloneNode(true), noMatch); }
    });
    noMatch.hidden = found > 0;
    showTab('search');
    refresh();
  });
  root.addEventListener('click', function (e) {
    var s = e.target.closest('.sim-swatch');
    if (s && root.contains(s)) {
      setColor({ hex: s.getAttribute('data-hex'), name: s.getAttribute('data-name'), ref: s.getAttribute('data-ref') });
    }
  });
  root.querySelectorAll('[data-tool]').forEach(function (b) {
    b.addEventListener('click', function () { setTool(b.getAttribute('data-tool')); });
  });
  root.querySelector('[data-sim-undo]').addEventListener('click', undoLast);
  root.querySelector('[data-sim-clear]').addEventListener('click', function () {
    var zi = state.zone + 1;
    begin();
    var x0 = W, y0 = H, x1 = 0, y1 = 0;
    for (var p = 0; p < N; p++) {
      if (owner[p] === zi) {
        owner[p] = 0; alpha[p] = 0;
        var x = p % W, y = (p - x) / W;
        if (x < x0) { x0 = x; } if (x >= x1) { x1 = x + 1; } if (y < y0) { y0 = y; } if (y >= y1) { y1 = y + 1; }
      }
    }
    if (x1 > x0) { grow(x0, y0, x1, y1); }
    commit();
    guide();
  });
  root.querySelector('[data-sim-before]').addEventListener('click', function () { setBefore(!state.before); });
  toleranceInput.addEventListener('input', function () { tolerances[state.zone] = +toleranceInput.value; });
  root.querySelector('[data-sim-size]').addEventListener('input', function (e) { state.size = +e.target.value; });
  root.querySelector('[data-sim-relief]').addEventListener('input', function (e) {
    state.relief = +e.target.value / 100;
    for (var z = 0; z < ZONES; z++) { buildLut(z); }
    renderAll();
  });
  root.querySelectorAll('[data-sim-zoom]').forEach(function (b) {
    b.addEventListener('click', function () {
      state.zoom = Math.max(0, Math.min(ZOOMS.length - 1, state.zoom + (+b.getAttribute('data-sim-zoom'))));
      applyZoom();
    });
  });
  window.addEventListener('resize', applyZoom);
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z' && !/input|textarea/i.test(e.target.tagName)) { e.preventDefault(); undoLast(); }
  });

  // ---------- Doigt / souris sur la photo ----------

  var tap = null, stroke = null, pan = null;
  function point(e) {
    var rect = canvas.getBoundingClientRect();
    return { x: (e.clientX - rect.left) * W / rect.width, y: (e.clientY - rect.top) * H / rect.height };
  }
  canvas.addEventListener('pointerdown', function (e) {
    if (!ready || stroke || tap) { return; }
    if (state.before) { setBefore(false); return; }
    if (state.tool === 'move') {
      // Au doigt, le navigateur fait défiler ; à la souris, on fait glisser.
      if (e.pointerType === 'mouse') { pan = { x: e.clientX, y: e.clientY, l: stage.scrollLeft, t: stage.scrollTop }; canvas.setPointerCapture(e.pointerId); }
      return;
    }
    e.preventDefault();
    canvas.setPointerCapture(e.pointerId);
    var pt = point(e);
    if (state.tool === 'wand') { tap = { id: e.pointerId, x: e.clientX, y: e.clientY, pt: pt }; return; }
    var erase = state.tool === 'erase', r = brushRadius();
    if (!erase && means[state.zone] == null && colors[state.zone]) {
      // Première touche : la clarté sous le pinceau sert de référence en attendant.
      var s = 0, n = 0, step = Math.max(1, Math.floor(r / 6));
      for (var y = Math.max(0, Math.floor(pt.y - r)); y < Math.min(H, pt.y + r); y += step) {
        for (var x = Math.max(0, Math.floor(pt.x - r)); x < Math.min(W, pt.x + r); x += step) { s += Lq[y * W + x]; n++; }
      }
      if (n) { means[state.zone] = s / n / 2.55; buildLut(state.zone); }
    }
    begin();
    stroke = { id: e.pointerId, last: pt, erase: erase, r: r, start: pt, cx: e.clientX, cy: e.clientY, moved: false };
    stamp(pt.x, pt.y, r, erase);
    flush();
  });
  canvas.addEventListener('pointermove', function (e) {
    if (pan) {
      stage.scrollLeft = pan.l - (e.clientX - pan.x);
      stage.scrollTop = pan.t - (e.clientY - pan.y);
      return;
    }
    if (!stroke || e.pointerId !== stroke.id) { return; }
    if (Math.abs(e.clientX - stroke.cx) + Math.abs(e.clientY - stroke.cy) > 8) { stroke.moved = true; }
    var pt = point(e), dx = pt.x - stroke.last.x, dy = pt.y - stroke.last.y;
    var dist = Math.sqrt(dx * dx + dy * dy), step = Math.max(1, stroke.r * 0.3);
    if (dist < step) { return; }
    for (var t = step; t <= dist; t += step) {
      stamp(stroke.last.x + dx * t / dist, stroke.last.y + dy * t / dist, stroke.r, stroke.erase);
    }
    stroke.last = { x: stroke.last.x + dx * Math.floor(dist / step) * step / dist, y: stroke.last.y + dy * Math.floor(dist / step) * step / dist };
    flush();
  });
  function release(e, cancelled) {
    if (pan) { pan = null; return; }
    if (tap && e.pointerId === tap.id) {
      var moved = Math.abs(e.clientX - tap.x) + Math.abs(e.clientY - tap.y);
      var at = tap.pt;
      tap = null;
      if (!cancelled && moved < 12) {
        hint.textContent = 'Sélection…';
        // Laisse l'écran afficher « Sélection… » avant le calcul.
        window.setTimeout(function () {
          var total = wand(at.x, at.y);
          guide();
          if (total && total < N * 0.0005) { say('Très petite surface prise : montez la tolérance, ou touchez un endroit plus uni.'); }
          if (total > N * 0.85) { say('Presque toute la photo a été prise : « Annuler » et baissez la tolérance.'); }
        }, 16);
      }
      return;
    }
    if (stroke && e.pointerId === stroke.id) {
      var s = stroke;
      stroke = null;
      if (s.erase && !s.moved && !cancelled) {
        // Simple toucher avec la gomme : la partie de même teinte est retirée de la zone.
        owner.set(pending.owner);
        alpha.set(pending.alpha);
        var removed = wandErase(s.start.x, s.start.y);
        commit();
        say(removed ? 'Partie retirée de la zone « ' + zoneLabels[state.zone] + ' ». « Annuler » pour la remettre.' : 'Touchez une partie colorée de la zone « ' + zoneLabels[state.zone] + ' » pour la retirer, ou frottez pour gommer.');
        return;
      }
      commit();
      guide();
    }
  }
  canvas.addEventListener('pointerup', function (e) { release(e, false); });
  canvas.addEventListener('pointercancel', function (e) { release(e, true); });

  // ---------- Mes couleurs (nuancier de l'équipe) ----------

  var mine = [];
  try { mine = JSON.parse(root.getAttribute('data-mine') || '[]') || []; } catch (err) { mine = []; }
  var mineBox = root.querySelector('[data-sim-mine]');
  var mineEmpty = root.querySelector('[data-sim-mine-empty]');
  var addForm = root.querySelector('[data-sim-add]');
  var free = root.querySelector('[data-sim-free]');

  function swatch(c) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'sim-swatch';
    b.setAttribute('data-hex', c.hex);
    b.setAttribute('data-name', c.name);
    b.setAttribute('data-ref', c.ref || '');
    b.title = colorLabel(c);
    var chip = document.createElement('span');
    chip.className = 'sim-chip';
    chip.style.background = c.hex;
    b.appendChild(chip);
    if (c.ref) {
      var ref = document.createElement('span');
      ref.className = 'sim-ref';
      ref.textContent = c.ref;
      b.appendChild(ref);
    }
    var name = document.createElement('span');
    name.className = 'sim-name';
    name.textContent = c.name;
    b.appendChild(name);
    return b;
  }
  function renderMine() {
    mineBox.textContent = '';
    mine.forEach(function (c, i) {
      var item = document.createElement('div');
      item.className = 'sim-mine-item';
      item.appendChild(swatch(c));
      var del = document.createElement('button');
      del.type = 'button';
      del.className = 'sim-del';
      del.title = 'Retirer « ' + c.name + ' » de mes couleurs';
      del.setAttribute('aria-label', del.title);
      del.textContent = '×';
      del.addEventListener('click', function () {
        if (!window.confirm('Retirer « ' + c.name + ' » de « Mes couleurs » pour toute l\'équipe ?')) { return; }
        fetch(colorsUrl + '/' + i + '?nom=' + encodeURIComponent(c.name), { method: 'DELETE', headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' }, credentials: 'same-origin' })
          .then(function (r) { if (!r.ok) { throw new Error(); } return r.json(); })
          .then(function (json) { mine = json.colors || []; renderMine(); refresh(); })
          .catch(function () { window.alert('La couleur n\'a pas pu être retirée (la liste a peut-être changé). Rechargez la page et réessayez.'); });
      });
      item.appendChild(del);
      mineBox.appendChild(item);
    });
    mineEmpty.hidden = mine.length > 0;
  }
  free.addEventListener('input', function () {
    setColor({ hex: free.value, name: 'Couleur libre ' + free.value.toUpperCase(), ref: '' });
  });
  addForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var data = new FormData(addForm);
    data.append('_token', token);
    var button = addForm.querySelector('button[type=submit]');
    button.disabled = true;
    fetch(colorsUrl, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) {
        return r.json().then(function (json) {
          if (!r.ok) { throw new Error(json.message || 'Couleur refusée.'); }
          return json;
        }, function () { throw new Error('La couleur n\'a pas pu être ajoutée.'); });
      })
      .then(function (json) {
        mine = json.colors || [];
        renderMine();
        var name = String(data.get('name') || '').trim(), ref = String(data.get('ref') || '').trim();
        setColor({ hex: String(data.get('hex')), name: name, ref: ref });
        addForm.querySelector('[name=name]').value = '';
        addForm.querySelector('[name=ref]').value = '';
      })
      .catch(function (err) { window.alert(err.message); })
      .then(function () { button.disabled = false; });
  });
  renderMine();

  // ---------- Couleur prise sur une photo de la carte de teintes ----------
  // Le blanc de la carte, touché d'abord, sert de référence : la lumière (jaune, bleutée, sombre)
  // est corrigée canal par canal avant de lire la teinte.

  var PAPER = 0.9; // blanc d'une carte de teintes (valeur linéaire visée)
  var pickDialog = root.querySelector('[data-sim-pick-dialog]');
  var pickFile = root.querySelector('[data-sim-pick-file]');
  var pickCanvas = pickDialog.querySelector('[data-sim-pick-canvas]');
  var pickCtx = pickCanvas.getContext('2d', { willReadFrequently: true });
  var pickStep = pickDialog.querySelector('[data-sim-pick-step]');
  var pickChip = pickDialog.querySelector('[data-sim-pick-chip]');
  var pickHex = pickDialog.querySelector('[data-sim-pick-hex]');
  var pickUse = pickDialog.querySelector('[data-sim-pick-use]');
  var pickSkip = pickDialog.querySelector('[data-sim-pick-skip]');
  var pickWhite = null, pickColor = null;

  function pickReset() {
    pickWhite = null;
    pickColor = null;
    pickStep.textContent = '1. Touchez le blanc de la carte (à côté de la teinte).';
    pickChip.style.background = '';
    pickChip.classList.add('is-empty');
    pickHex.textContent = 'Couleur : —';
    pickUse.disabled = true;
    pickSkip.hidden = false;
  }
  // Moyenne (en lumière linéaire) d'un petit carré autour du point touché : le grain de la photo s'efface.
  function pickSample(x, y) {
    var r = Math.max(2, Math.round(Math.min(pickCanvas.width, pickCanvas.height) / 150));
    var x0 = Math.max(0, x - r), y0 = Math.max(0, y - r);
    var w = Math.min(pickCanvas.width, x + r + 1) - x0, h = Math.min(pickCanvas.height, y + r + 1) - y0;
    var d = pickCtx.getImageData(x0, y0, Math.max(1, w), Math.max(1, h)).data, sum = [0, 0, 0], n = 0;
    for (var i = 0; i < d.length; i += 4) { sum[0] += toLinear[d[i]]; sum[1] += toLinear[d[i + 1]]; sum[2] += toLinear[d[i + 2]]; n++; }
    return [sum[0] / n, sum[1] / n, sum[2] / n];
  }
  function pickHexOf(lin) {
    return '#' + lin.map(function (c) { var v = gamma(c); return (v < 16 ? '0' : '') + v.toString(16); }).join('').toUpperCase();
  }
  function pickSecond(text) {
    pickStep.textContent = text;
    pickSkip.hidden = true;
  }
  pickCanvas.addEventListener('click', function (e) {
    var rect = pickCanvas.getBoundingClientRect();
    var x = Math.round((e.clientX - rect.left) * pickCanvas.width / rect.width);
    var y = Math.round((e.clientY - rect.top) * pickCanvas.height / rect.height);
    var lin = pickSample(x, y);
    if (!pickWhite) {
      if (Math.max(lin[0], lin[1], lin[2]) < 0.08) { pickStep.textContent = 'C\'est trop sombre pour du blanc : touchez le blanc de la carte.'; return; }
      pickWhite = lin;
      pickSecond('2. Touchez maintenant la teinte.');
      return;
    }
    pickColor = pickHexOf(lin.map(function (c, k) {
      var gain = Math.max(0.6, Math.min(2.5, PAPER / Math.max(0.001, pickWhite[k])));
      return Math.min(1, c * gain);
    }));
    pickChip.style.background = pickColor;
    pickChip.classList.remove('is-empty');
    pickHex.textContent = 'Couleur : ' + pickColor;
    pickUse.disabled = false;
    pickSecond('Touchez une autre partie de la teinte pour changer, ou « Utiliser cette couleur ».');
  });
  root.querySelector('[data-sim-pick]').addEventListener('click', function () { pickFile.value = ''; pickFile.click(); });
  pickFile.addEventListener('change', function () {
    var file = pickFile.files && pickFile.files[0];
    if (!file) { return; }
    var url = URL.createObjectURL(file), img = new Image();
    img.onload = function () {
      var k = Math.min(1, 1200 / Math.max(img.naturalWidth, img.naturalHeight));
      pickCanvas.width = Math.max(1, Math.round(img.naturalWidth * k));
      pickCanvas.height = Math.max(1, Math.round(img.naturalHeight * k));
      pickCtx.drawImage(img, 0, 0, pickCanvas.width, pickCanvas.height);
      URL.revokeObjectURL(url);
      pickReset();
      if (pickDialog.showModal) { pickDialog.showModal(); } else { pickDialog.setAttribute('open', ''); }
    };
    img.onerror = function () { URL.revokeObjectURL(url); window.alert('Cette image ne peut pas être lue. Essayez une photo JPEG ou PNG.'); };
    img.src = url;
  });
  pickSkip.addEventListener('click', function () {
    pickWhite = [PAPER, PAPER, PAPER];
    pickSecond('2. Touchez la teinte (sans correction de la lumière).');
  });
  pickDialog.querySelector('[data-sim-pick-again]').addEventListener('click', pickReset);
  pickDialog.querySelector('[data-sim-pick-cancel]').addEventListener('click', function () { pickDialog.close(); });
  pickUse.addEventListener('click', function () {
    if (!pickColor) { return; }
    free.value = pickColor.toLowerCase();
    free.dispatchEvent(new Event('input', { bubbles: true }));
    pickDialog.close();
    addForm.querySelector('[name=ref]').focus();
  });

  // ---------- Sur une photo, ou sur la maison en 3D (voir house3d-sim.js) ----------
  function setMode(m) {
    mode = m === '3d' && root.querySelector('[data-sim-3d]') ? '3d' : 'photo';
    root.classList.toggle('is-3d', is3d());
    root.querySelectorAll('[data-sim-mode]').forEach(function (b) {
      var on = b.getAttribute('data-sim-mode') === mode;
      b.classList.toggle('is-active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    root.querySelectorAll('[data-sim-photo-only]').forEach(function (el) { el.hidden = is3d(); });
    root.querySelectorAll('[data-sim-3d-only]').forEach(function (el) { el.hidden = !is3d(); });
    // « Autre » n'est pas une partie de la maison 3D.
    zoneButtons.forEach(function (b, z) { if (zoneKey(z) === 'autre') { b.hidden = is3d(); } });
    if (is3d() && zoneKey(state.zone) === 'autre') { zoneButtons[0].click(); }
    root.dispatchEvent(new CustomEvent('sim:mode', { detail: { mode: mode } }));
    // Les teintes déjà choisies passent sur la maison.
    if (is3d()) {
      for (var z = 0; z < ZONES; z++) {
        if (colors[z]) { root.dispatchEvent(new CustomEvent('sim:color', { detail: { zone: zoneKey(z), hex: colors[z].hex } })); }
      }
    }
    refresh();
    guide();
  }
  root.querySelectorAll('[data-sim-mode]').forEach(function (b) {
    b.addEventListener('click', function () { setMode(b.getAttribute('data-sim-mode')); });
  });
  root.addEventListener('sim:3d-ready', function () { refresh(); guide(); });

  // ---------- Enregistrement ----------

  function fit(c2, text, max) {
    if (c2.measureText(text).width <= max) { return text; }
    while (text.length > 1 && c2.measureText(text + '…').width > max) { text = text.slice(0, -1); }
    return text + '…';
  }
  // Photo simulée + bandeau sous la photo (rien n'est caché) : couleurs choisies et mention.
  function finalImage(list, src) {
    var W = src ? src.width : imageW(), H = src ? src.height : imageH();
    var size = Math.max(14, Math.round(W / 64)), pad = Math.round(size * 0.7), gap = Math.round(size * 0.45);
    var c = document.createElement('canvas'), x = c.getContext('2d');
    var font = '600 ' + size + 'px system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
    x.font = font;
    var mention = 'Simulation non contractuelle', text = list.join(' · ');
    var lines = [];
    if (x.measureText(text).width + x.measureText(mention).width + pad * 3 <= W) {
      lines.push([text, mention]);
    } else {
      // Une zone après l'autre, sur autant de lignes qu'il faut (4 au plus), puis la mention.
      list.forEach(function (item) {
        var last = lines[lines.length - 1];
        if (last && x.measureText(last[0] + ' · ' + item).width <= W - 2 * pad) { last[0] += ' · ' + item; } else { lines.push([item, '']); }
      });
      lines = lines.slice(0, 4).map(function (l) { return [fit(x, l[0], W - 2 * pad), '']; });
      lines.push(['', mention]);
    }
    var band = lines.length * size + (lines.length - 1) * gap + 2 * pad;
    c.width = W; c.height = H + band;
    if (src) { x.drawImage(src, 0, 0); } else { x.putImageData(out, 0, 0); }
    x.fillStyle = '#1F2A33';
    x.fillRect(0, H, W, band);
    x.font = font;
    x.textBaseline = 'middle';
    lines.forEach(function (l, i) {
      var y = H + pad + i * (size + gap) + size / 2;
      if (l[0]) { x.textAlign = 'left'; x.fillStyle = '#FFFFFF'; x.fillText(l[0], pad, y); }
      if (l[1]) { x.textAlign = l[0] ? 'right' : 'left'; x.fillStyle = '#C9D3DA'; x.fillText(l[1], l[0] ? W - pad : pad, y); }
    });
    return c;
  }

  var form = root.querySelector('[data-sim-save-form]');
  var saveButton = root.querySelector('[data-sim-save]');
  var shareButton = root.querySelector('[data-sim-share]');
  var downloadButton = root.querySelector('[data-sim-download]');
  var errorBox = root.querySelector('[data-sim-error]');
  // 'server' : photo déjà chez le client ; 'file' : photo prise ou choisie sur la page.
  var source = null;

  function showError(text) {
    errorBox.textContent = text || '';
    errorBox.hidden = !text;
    if (text && errorBox.scrollIntoView) { errorBox.scrollIntoView({ block: 'nearest' }); }
  }
  function toBlob(url) {
    var bin = atob(url.split(',')[1]), bytes = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) { bytes[i] = bin.charCodeAt(i); }
    return new Blob([bytes], { type: 'image/jpeg' });
  }
  // Image finale tout de suite (le partage doit partir dans le geste de l'utilisateur).
  function finalBlob(list) {
    if (is3d()) { return toBlob(finalImage(list, root.sim3d.snapshot()).toDataURL('image/jpeg', 0.9)); }
    if (state.before) { setBefore(false); }
    render(0, 0, W, H);
    return toBlob(finalImage(list).toDataURL('image/jpeg', 0.9));
  }
  // Photo d'origine, sans couleur, à la taille de travail.
  function originalBlob() {
    var c = document.createElement('canvas');
    c.width = W; c.height = H;
    c.getContext('2d').putImageData(orig, 0, 0);
    return toBlob(c.toDataURL('image/jpeg', 0.9));
  }
  function caption(list) { return ((is3d() ? 'Maison 3D — ' : 'Simulation — ') + list.join(' · ')).slice(0, 250); }
  function fileName() { return (is3d() ? 'maison-3d-couleurs-' : 'simulation-couleur-') + new Date().toISOString().slice(0, 10) + '.jpg'; }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var list = used();
    if (!list.length || saving) { return; }
    showError('');
    var data, url;
    if (source === 'server' && !is3d()) {
      // Photo du client : la simulation la rejoint (et le PDF du devis, s'il y en a un).
      url = root.getAttribute('data-save');
      data = new FormData();
      var quote = form.querySelector('[name=quote_id]');
      if (quote) { data.append('quote_id', quote.value); }
    } else {
      url = root.getAttribute('data-save-new');
      data = new FormData(form);
      if (data.get('new_client')) {
        if (!String(data.get('last_name') || '').trim()) { showError('Le nom du nouveau client est obligatoire.'); return; }
      } else if (!data.get('client_id')) {
        showError('Choisissez le client, ou cochez « Nouveau client ».');
        return;
      }
      if (is3d()) {
        // Maison 3D : pas de photo d'origine ; l'image ne va pas dans le PDF d'un devis.
        data.append('mode', '3d');
        data.delete('quote_id');
      } else {
        data.append('original', originalBlob(), 'photo-origine.jpg');
      }
    }
    data.append('_token', token);
    data.append('image', finalBlob(list), 'simulation.jpg');
    data.append('caption', caption(list));
    saving = true;
    var label = saveButton.innerHTML;
    saveButton.textContent = 'Enregistrement…';
    refresh();
    var failed = 'La simulation n\'a pas pu être enregistrée. Vérifiez la connexion et réessayez.';
    fetch(url, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (json) {
          if (!r.ok || !json.url) {
            var errors = json.errors ? Object.keys(json.errors).map(function (k) { return json.errors[k][0]; }) : [];
            throw new Error(errors[0] || (r.status === 422 && json.message) || failed);
          }
          return json;
        });
      })
      .then(function (json) { dirty = false; window.location.href = json.url; })
      .catch(function (err) {
        saving = false;
        saveButton.innerHTML = label;
        refresh();
        showError(err.message || failed);
      });
  });

  // Partager (WhatsApp, SMS, email…) depuis le téléphone, sans rien enregistrer.
  var canShare = false;
  try {
    canShare = !!(navigator.share && navigator.canShare && navigator.canShare({ files: [new File([new Blob(['x'], { type: 'image/jpeg' })], 'essai.jpg', { type: 'image/jpeg' })] }));
  } catch (err) { canShare = false; }
  shareButton.hidden = !canShare;
  shareButton.addEventListener('click', function () {
    var list = used();
    if (!list.length) { return; }
    var file = new File([finalBlob(list)], fileName(), { type: 'image/jpeg' });
    navigator.share({ files: [file], title: 'Simulation de couleur', text: 'Simulation non contractuelle — ' + list.join(' · ') })
      .catch(function () { /* partage annulé */ });
  });
  downloadButton.addEventListener('click', function () {
    var list = used();
    if (!list.length) { return; }
    var link = document.createElement('a');
    link.href = URL.createObjectURL(finalBlob(list));
    link.download = fileName();
    document.body.appendChild(link);
    link.click();
    window.setTimeout(function () { URL.revokeObjectURL(link.href); link.remove(); }, 2000);
  });

  // ---------- Client (simulation directe sans client connu) ----------

  var clientBox = root.querySelector('[data-sim-client]');
  if (clientBox) {
    var clientSelect = clientBox.querySelector('[data-sim-client-select]');
    var siteSelect = clientBox.querySelector('[data-sim-worksite]');
    var newToggle = clientBox.querySelector('[data-sim-new-client]');
    var newBox = clientBox.querySelector('[data-sim-new]');
    var existing = clientBox.querySelector('[data-sim-existing]');
    var sites = {};
    try { sites = JSON.parse(clientBox.querySelector('[data-sim-worksites]').textContent || '{}') || {}; } catch (err) { sites = {}; }

    // Chantiers du client choisi (le seul est choisi d'office).
    var fillSites = function () {
      var list = sites[clientSelect.value] || [];
      siteSelect.textContent = '';
      var none = document.createElement('option');
      none.value = '';
      none.textContent = 'Sans chantier';
      siteSelect.appendChild(none);
      list.forEach(function (site) {
        var option = document.createElement('option');
        option.value = site.id;
        option.textContent = site.label;
        siteSelect.appendChild(option);
      });
      if (list.length === 1) { siteSelect.value = String(list[0].id); }
      siteSelect.hidden = !list.length;
    };
    clientSelect.addEventListener('change', function () { fillSites(); showError(''); });
    newToggle.addEventListener('change', function () {
      var on = newToggle.checked;
      newBox.hidden = !on;
      existing.hidden = on;
      clientSelect.disabled = on;
      siteSelect.disabled = on;
      showError('');
      if (on) { newBox.querySelector('[name=last_name]').focus(); }
    });

    // Recherche : chaque mot doit se retrouver dans le nom, le téléphone, l'email ou la ville.
    var search = clientBox.querySelector('[data-client-search]');
    var results = clientBox.querySelector('[data-client-results]');
    var normalize = function (text) { return String(text).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); };
    search.addEventListener('input', function () {
      var terms = normalize(search.value.replace(/[\s.]/g, function (c) { return c === '.' ? '' : ' '; })).split(/\s+/).filter(Boolean);
      results.textContent = '';
      if (!terms.length) { results.hidden = true; return; }
      var matches = Array.prototype.filter.call(clientSelect.options, function (option) {
        var haystack = option.getAttribute('data-search') || '';
        return option.value && terms.every(function (t) { return haystack.indexOf(t) !== -1; });
      }).slice(0, 8);
      if (!matches.length) {
        var nothing = document.createElement('p');
        nothing.className = 'small muted';
        nothing.textContent = 'Aucun client trouvé : cochez « Nouveau client » ci-dessous.';
        results.appendChild(nothing);
      }
      matches.forEach(function (option) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'client-search-item';
        button.textContent = option.textContent;
        button.addEventListener('click', function () {
          clientSelect.value = option.value;
          clientSelect.dispatchEvent(new Event('change'));
          search.value = '';
          results.hidden = true;
        });
        results.appendChild(button);
      });
      results.hidden = false;
    });
  }

  window.addEventListener('beforeunload', function (e) {
    if (dirty && !saving) { e.preventDefault(); e.returnValue = ''; }
  });

  // ---------- Chargement de la photo ----------

  var fileInput = root.querySelector('[data-sim-file]');

  function load(src, from, done) {
    var img = new Image();
    img.onload = function () {
      var ratio = Math.min(1, MAX / Math.max(img.naturalWidth, img.naturalHeight));
      W = Math.max(1, Math.round(img.naturalWidth * ratio));
      H = Math.max(1, Math.round(img.naturalHeight * ratio));
      N = W * H;
      canvas.width = W;
      canvas.height = H;
      ctx.drawImage(img, 0, 0, W, H);
      orig = ctx.getImageData(0, 0, W, H);
      out = ctx.createImageData(W, H);
      out.data.set(orig.data);
      analyse();
      owner = new Uint8Array(N);
      alpha = new Uint8Array(N);
      scratch = null; stack = null; undo = []; pending = null;
      // Les couleurs choisies restent (même maison prise sous un autre angle) ; les zones repartent de zéro.
      for (var z = 0; z < ZONES; z++) { means[z] = null; counts[z] = 0; buildLut(z); }
      source = from;
      dirty = false;
      ready = true;
      canvas.hidden = false;
      loading.hidden = true;
      // « Voir l'avant », zoom et « Autre photo » : seulement avec une photo.
      root.querySelectorAll('[data-sim-with-photo]').forEach(function (el) { el.hidden = false; });
      if (state.before) { setBefore(false); }
      applyZoom();
      render(0, 0, W, H);
      refresh();
      guide();
      root.setAttribute('data-sim-ready', '1');
      if (done) { done(); }
    };
    img.onerror = function () {
      say('La photo n\'a pas pu être ouverte : choisissez-en une autre (format JPEG).');
      if (done) { done(); }
    };
    img.src = src;
  }

  fileInput.addEventListener('change', function () {
    var file = fileInput.files && fileInput.files[0];
    fileInput.value = ''; // permet de reprendre la même photo
    if (!file) { return; }
    if (ready && dirty && !window.confirm('Changer de photo ? Les couleurs posées sur celle-ci seront perdues.')) { return; }
    var url = URL.createObjectURL(file);
    say('Chargement de la photo…');
    load(url, 'file', function () { URL.revokeObjectURL(url); });
  });
  if (root.getAttribute('data-src')) {
    load(root.getAttribute('data-src'), 'server', null);
  }
  refresh();
  if (root.getAttribute('data-mode') === '3d') { setMode('3d'); }
})();

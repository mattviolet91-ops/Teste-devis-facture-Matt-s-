// Afficheur de la maison en 3D (WebGL, sans bibliothèque) : la maison de house3d-core.js, éclairée,
// avec le motif des tuiles, une ombre douce au sol et les cotes. Tourner : un doigt ; zoomer : deux
// doigts ou la molette ; double toucher : vue de départ. Tout se passe dans le téléphone.
// window.House3D.create(canvas, { onError }) → { setHouse, setColor, setCovering, covering, colors, setCotes, snapshot, reset, resize }.
// window.House3D.dormerFields(bloc) → { fill, read } : les lucarnes de « Dimensions de la maison ».
(function () {
  'use strict';

  var Core = window.House3DCore;
  var PARTS = ['toiture', 'facade', 'soubassement', 'menuiseries', 'zinguerie', 'vitre', 'existant', 'sol'];
  var TEX = { tiles: 1, slats: 2, garage: 3, door: 4, flat: 5 };
  // Couvertures : motif du toit (n° dans le dessin) et teinte de départ, avant tout choix de couleur.
  var COVERINGS = {
    mecanique: { id: 0, label: 'Tuiles mécaniques', color: '#8F4E35' },
    plate: { id: 1, label: 'Tuiles plates', color: '#7A4530' },
    canal: { id: 2, label: 'Tuiles canal', color: '#B8683F' },
    ardoise: { id: 3, label: 'Ardoises', color: '#3C434B' },
    bac_acier: { id: 4, label: 'Bac acier', color: '#4F5458' },
    zinc: { id: 5, label: 'Zinc (joint debout)', color: '#8D9497' },
    shingle: { id: 6, label: 'Bardeaux (shingle)', color: '#4B4B49' }
  };
  // Teintes de départ, avant tout choix : RAL 8004, 1015, 7032, 9016, 9007.
  var DEFAULTS = { toiture: '#8F4E35', facade: '#E6D2B5', soubassement: '#B5B0A1', menuiseries: '#F7FBF5', zinguerie: '#8F8F8C', vitre: '#3A4A57', existant: '#C9C7C0', sol: '#A7B48E' };
  // Ciel : du bleu en haut au blanc bleuté de l'horizon, où le sol se fond (mêmes teintes dans la page : .h3d-view).
  var SKY_TOP = '#B9D3EA', SKY_BOTTOM = '#EAF0F4';

  var VERTEX = [
    'attribute vec3 aPos; attribute vec3 aNormal; attribute vec2 aUv; attribute float aPart; attribute float aTex;',
    'uniform mat4 uMvp; uniform vec3 uColors[8];',
    'varying vec3 vNormal; varying vec2 vUv; varying vec3 vColor; varying float vTex; varying vec3 vPos;',
    'void main() {',
    '  vNormal = aNormal; vUv = aUv; vTex = aTex; vPos = aPos;',
    '  vColor = uColors[int(aPart + 0.5)];',
    '  gl_Position = uMvp * vec4(aPos, 1.0);',
    '}'
  ].join('\n');

  var FRAGMENT = [
    'precision mediump float;',
    'varying vec3 vNormal; varying vec2 vUv; varying vec3 vColor; varying float vTex; varying vec3 vPos;',
    'uniform vec3 uLight; uniform vec4 uFoot0; uniform vec4 uFoot1; uniform vec4 uFoot2; uniform vec3 uFog; uniform vec4 uCenter; uniform float uRoof;',
    'float hash(vec2 p) { return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453); }',
    'float box(vec2 p, vec4 b) { vec2 c = (b.xy + b.zw) * 0.5; vec2 h = abs(b.zw - b.xy) * 0.5; vec2 d = abs(p - c) - h; return length(max(d, 0.0)) + min(max(d.x, d.y), 0.0); }',
    'void main() {',
    '  vec3 n = normalize(vNormal);',
    '  float under = gl_FrontFacing ? 0.0 : 1.0;',
    '  if (under > 0.5) { n = -n; }',
    '  vec3 col = vColor;',
    '  float k = 1.0;',
    '  if (vTex > 0.5 && vTex < 1.5) {',
    // Couverture (uRoof), en mètres : le long de l'égout (vUv.x) et en remontant la pente (-vUv.y).
    '    float up = -vUv.y; float along = vUv.x;',
    '    if (uRoof < 0.5) {',
    // Tuiles mécaniques : rangs de 30 cm (ombre sous chaque rang), joints décalés, teinte qui varie un peu.
    '      float s = up / 0.30; float r = floor(s); float f = fract(s);',
    '      float u = along / 0.21 + mod(r, 2.0) * 0.5; float c = fract(u);',
    '      k = 1.0 - 0.26 * smoothstep(0.78, 0.98, f) + 0.07 * (1.0 - smoothstep(0.0, 0.07, f));',
    '      k *= 1.0 - 0.14 * (1.0 - smoothstep(0.0, 0.05, c));',
    '      k *= 0.94 + 0.12 * hash(vec2(floor(u), r));',
    '    } else if (uRoof < 1.5) {',
    // Tuiles plates : petits rangs de 10,5 cm, 16,5 cm de large, teinte nuancée.
    '      float s = up / 0.105; float r = floor(s); float f = fract(s);',
    '      float u = along / 0.165 + mod(r, 2.0) * 0.5; float c = fract(u);',
    '      k = 1.0 - 0.2 * smoothstep(0.82, 0.98, f);',
    '      k *= 1.0 - 0.16 * (1.0 - smoothstep(0.0, 0.06, c));',
    '      k *= 0.86 + 0.24 * hash(vec2(floor(u), r));',
    '    } else if (uRoof < 2.5) {',
    // Tuiles canal : tuiles courbes de 21 cm (creux et bosses), rangs de 35 cm.
    '      float s = up / 0.35; float r = floor(s); float f = fract(s);',
    '      float u = along / 0.21; float c = fract(u);',
    '      k = 0.8 + 0.28 * (0.5 + 0.5 * cos(6.2832 * c));',
    '      k *= 1.0 - 0.2 * smoothstep(0.85, 0.99, f);',
    '      k *= 0.9 + 0.16 * hash(vec2(floor(u), r));',
    '    } else if (uRoof < 3.5) {',
    // Ardoises : rangs de 12 cm, 22 cm de large, joints fins et décalés.
    '      float s = up / 0.12; float r = floor(s); float f = fract(s);',
    '      float u = along / 0.22 + mod(r, 2.0) * 0.5; float c = fract(u);',
    '      k = 1.0 - 0.18 * smoothstep(0.86, 0.99, f);',
    '      k *= 1.0 - 0.22 * (1.0 - smoothstep(0.0, 0.035, c));',
    '      k *= 0.93 + 0.1 * hash(vec2(floor(u), r));',
    '    } else if (uRoof < 4.5) {',
    // Bac acier : une nervure tous les 25 cm, dans le sens de la pente (un côté au soleil, l'autre à l'ombre).
    '      float c = fract(along / 0.25);',
    '      k = 1.0 + 0.12 * smoothstep(0.0, 0.03, c) * (1.0 - smoothstep(0.05, 0.08, c)) - 0.14 * smoothstep(0.08, 0.1, c) * (1.0 - smoothstep(0.12, 0.15, c));',
    '    } else if (uRoof < 5.5) {',
    // Zinc à joint debout : un joint tous les 53 cm, bacs de teinte très légèrement différente.
    '      float u = along / 0.53; float c = fract(u);',
    '      k = 1.0 + 0.14 * (1.0 - smoothstep(0.0, 0.015, c)) - 0.1 * smoothstep(0.015, 0.025, c) * (1.0 - smoothstep(0.025, 0.05, c));',
    '      k *= 0.97 + 0.05 * hash(vec2(floor(u), 0.0));',
    '    } else {',
    // Bardeaux : rangs de 14 cm, languettes de 33 cm décalées d'un tiers.
    '      float s = up / 0.143; float r = floor(s); float f = fract(s);',
    '      float u = along / 0.333 + mod(r, 3.0) / 3.0; float c = fract(u);',
    '      k = 1.0 - 0.22 * smoothstep(0.8, 0.98, f);',
    '      k *= 1.0 - 0.18 * (1.0 - smoothstep(0.0, 0.03, c));',
    '      k *= 0.9 + 0.18 * hash(vec2(floor(u), r));',
    '    }',
    '  } else if (vTex > 1.5 && vTex < 2.5) {',
    '    k = 1.0 - 0.18 * smoothstep(0.75, 0.95, fract(-vUv.y / 0.075));',
    '  } else if (vTex > 2.5 && vTex < 3.5) {',
    '    k = 1.0 - 0.2 * smoothstep(0.88, 0.98, fract(-vUv.y / 0.5));',
    '  } else if (vTex > 3.5 && vTex < 4.5) {',
    '    float px = fract(vUv.x / 0.39); float py = fract(-vUv.y / 0.66);',
    '    k = 1.0 - 0.12 * (1.0 - smoothstep(0.0, 0.06, min(px, py)));',
    '  } else if (vTex > 4.5) {',
    '    k = 0.93 + 0.1 * hash(floor(vUv * 18.0));',
    '  }',
    '  col *= k;',
    '  float sun = max(dot(n, uLight), 0.0);',
    '  float light = 0.5 + 0.12 * n.z + 0.55 * sun;',
    '  col *= light;',
    '  if (under > 0.5) { col *= 0.62; }',
    '  if (vTex < -0.5) {',
    // Sol : ombre douce au pied de la maison, puis le sol se fond dans le ciel au loin.
    '    float dmin = min(box(vPos.xy, uFoot0), min(box(vPos.xy, uFoot1), box(vPos.xy, uFoot2)));',
    '    col = vColor * (0.92 - 0.42 * exp(-max(dmin, 0.0) / 0.8));',
    '    float far = smoothstep(uCenter.w * 1.2, uCenter.w * 6.0, length(vPos.xy - uCenter.xy));',
    '    col = mix(col, uFog, far);',
    '  }',
    '  gl_FragColor = vec4(col, 1.0);',
    '}'
  ].join('\n');

  // ---------- Matrices 4 × 4 (colonnes) ----------

  function perspective(fov, aspect, near, far) {
    var f = 1 / Math.tan(fov / 2), nf = 1 / (near - far);
    return [f / aspect, 0, 0, 0, 0, f, 0, 0, 0, 0, (far + near) * nf, -1, 0, 0, 2 * far * near * nf, 0];
  }
  function lookAt(eye, target, up) {
    var z = norm([eye[0] - target[0], eye[1] - target[1], eye[2] - target[2]]);
    var x = norm(cross(up, z)), y = cross(z, x);
    return [x[0], y[0], z[0], 0, x[1], y[1], z[1], 0, x[2], y[2], z[2], 0,
      -dot(x, eye), -dot(y, eye), -dot(z, eye), 1];
  }
  function multiply(a, b) {
    var o = new Array(16);
    for (var c = 0; c < 4; c++) {
      for (var r = 0; r < 4; r++) {
        o[c * 4 + r] = a[r] * b[c * 4] + a[4 + r] * b[c * 4 + 1] + a[8 + r] * b[c * 4 + 2] + a[12 + r] * b[c * 4 + 3];
      }
    }
    return o;
  }
  function transform(m, p) {
    var x = p[0], y = p[1], z = p[2];
    return [m[0] * x + m[4] * y + m[8] * z + m[12], m[1] * x + m[5] * y + m[9] * z + m[13], m[2] * x + m[6] * y + m[10] * z + m[14], m[3] * x + m[7] * y + m[11] * z + m[15]];
  }
  function dot(a, b) { return a[0] * b[0] + a[1] * b[1] + a[2] * b[2]; }
  function cross(a, b) { return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]]; }
  function norm(a) { var l = Math.sqrt(dot(a, a)) || 1; return [a[0] / l, a[1] / l, a[2] / l]; }
  function rgb(hex) {
    var n = parseInt(String(hex || '#808080').replace('#', ''), 16);
    return [((n >> 16) & 255) / 255, ((n >> 8) & 255) / 255, (n & 255) / 255];
  }

  function compile(gl, type, source) {
    var s = gl.createShader(type);
    gl.shaderSource(s, source);
    gl.compileShader(s);
    if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) { throw new Error(gl.getShaderInfoLog(s) || 'shader'); }
    return s;
  }

  function create(canvas, opts) {
    opts = opts || {};
    var gl = null;
    try { gl = canvas.getContext('webgl', { antialias: true, preserveDrawingBuffer: true, alpha: true, premultipliedAlpha: false }) || canvas.getContext('experimental-webgl'); } catch (e) { gl = null; }
    if (!gl) {
      if (opts.onError) { opts.onError('La 3D n\'est pas disponible sur cet appareil (WebGL désactivé).'); }
      return null;
    }
    var program = gl.createProgram();
    gl.attachShader(program, compile(gl, gl.VERTEX_SHADER, VERTEX));
    gl.attachShader(program, compile(gl, gl.FRAGMENT_SHADER, FRAGMENT));
    gl.linkProgram(program);
    if (!gl.getProgramParameter(program, gl.LINK_STATUS)) {
      if (opts.onError) { opts.onError('La 3D n\'a pas pu démarrer sur cet appareil.'); }
      return null;
    }
    gl.useProgram(program);
    var loc = {
      pos: gl.getAttribLocation(program, 'aPos'), normal: gl.getAttribLocation(program, 'aNormal'), uv: gl.getAttribLocation(program, 'aUv'),
      part: gl.getAttribLocation(program, 'aPart'), tex: gl.getAttribLocation(program, 'aTex'),
      mvp: gl.getUniformLocation(program, 'uMvp'), colors: gl.getUniformLocation(program, 'uColors'), light: gl.getUniformLocation(program, 'uLight'),
      foot: [gl.getUniformLocation(program, 'uFoot0'), gl.getUniformLocation(program, 'uFoot1'), gl.getUniformLocation(program, 'uFoot2')],
      fog: gl.getUniformLocation(program, 'uFog'), center: gl.getUniformLocation(program, 'uCenter'),
      roof: gl.getUniformLocation(program, 'uRoof')
    };
    var buffer = gl.createBuffer(), count = 0;
    var colors = {};
    Object.keys(DEFAULTS).forEach(function (k) { colors[k] = DEFAULTS[k]; });
    // Couverture montrée ; la teinte du toit suit la couverture tant qu'aucune couleur n'a été choisie.
    var covering = 'mecanique', roofChosen = false;
    var house = null, showCotes = true, frame = 0;
    var view = { yaw: -125 * Math.PI / 180, pitch: 22 * Math.PI / 180, dist: 20, zoom: 1, target: [0, 0, 0], radius: 10 };
    var overlay = opts.overlay || null, octx = overlay ? overlay.getContext('2d') : null;
    var mvp = null;

    function upload(result) {
      var data = [];
      var push = function (p, n, uv, part, tex) { data.push(p[0], p[1], p[2], n[0], n[1], n[2], uv[0], uv[1], part, tex); };
      result.faces.forEach(function (f) {
        var part = PARTS.indexOf(f.part), tex = f.tex ? (TEX[f.tex] || 0) : 0;
        if (part < 0) { part = 1; }
        f.tris.forEach(function (t) {
          for (var i = 0; i < 3; i++) { push(f.pts[t[i]], f.normal, f.uv ? f.uv[t[i]] : [0, 0], part, tex); }
        });
      });
      // Sol : un grand carré sous la maison.
      var b = result.bounds, cx = (b.min[0] + b.max[0]) / 2, cy = (b.min[1] + b.max[1]) / 2;
      var r = Math.max(b.max[0] - b.min[0], b.max[1] - b.min[1]) * 40 + 200, gi = PARTS.indexOf('sol');
      var g = [[cx - r, cy - r, -0.005], [cx + r, cy - r, -0.005], [cx + r, cy + r, -0.005], [cx - r, cy + r, -0.005]];
      [[0, 1, 2], [0, 2, 3]].forEach(function (t) { t.forEach(function (i) { push(g[i], [0, 0, 1], [0, 0], gi, -1); }); });
      gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
      gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(data), gl.STATIC_DRAW);
      count = data.length / 10;
    }

    function fit() {
      var b = house.bounds;
      view.target = [(b.min[0] + b.max[0]) / 2, (b.min[1] + b.max[1]) / 2, (b.max[2] - b.min[2]) * 0.38];
      var dx = b.max[0] - b.min[0], dy = b.max[1] - b.min[1], dz = b.max[2] - b.min[2];
      view.radius = Math.sqrt(dx * dx + dy * dy + dz * dz) / 2 + 1.2;
      var aspect = Math.max(0.5, canvas.width / Math.max(1, canvas.height));
      var fov = 40 * Math.PI / 180, fit = Math.max(1, 1.15 / aspect);
      view.dist = view.radius / Math.sin(fov / 2) * fit * 0.95;
    }

    function draw() {
      frame = 0;
      if (!house) { return; }
      var w = canvas.width, h = canvas.height;
      gl.viewport(0, 0, w, h);
      gl.clearColor(0, 0, 0, 0);
      gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);
      gl.enable(gl.DEPTH_TEST);
      gl.disable(gl.CULL_FACE);
      var d = view.dist * view.zoom, t = view.target;
      var eye = [t[0] + d * Math.cos(view.pitch) * Math.cos(view.yaw), t[1] + d * Math.cos(view.pitch) * Math.sin(view.yaw), t[2] + d * Math.sin(view.pitch)];
      var proj = perspective(40 * Math.PI / 180, w / Math.max(1, h), Math.max(0.3, d / 25), d * 40 + 1500);
      view.eye = eye;
      mvp = multiply(proj, lookAt(eye, t, [0, 0, 1]));
      gl.uniformMatrix4fv(loc.mvp, false, new Float32Array(mvp));
      var flat = [];
      PARTS.forEach(function (p) { flat.push.apply(flat, rgb(colors[p])); });
      gl.uniform3fv(loc.colors, new Float32Array(flat));
      gl.uniform1f(loc.roof, COVERINGS[covering].id);
      // Soleil : devant à gauche, assez haut (la façade avant est éclairée).
      gl.uniform3fv(loc.light, new Float32Array(norm([-0.45, -0.75, 0.85])));
      var fp = house.footprint || [];
      for (var i = 0; i < 3; i++) {
        var f = fp[i] || [1e5, 1e5, 1e5 + 1, 1e5 + 1];
        gl.uniform4f(loc.foot[i], f[0], f[1], f[2], f[3]);
      }
      var fog = rgb(SKY_BOTTOM);
      gl.uniform3f(loc.fog, fog[0], fog[1], fog[2]);
      gl.uniform4f(loc.center, t[0], t[1], 0, view.radius);
      gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
      var stride = 40;
      gl.enableVertexAttribArray(loc.pos); gl.vertexAttribPointer(loc.pos, 3, gl.FLOAT, false, stride, 0);
      gl.enableVertexAttribArray(loc.normal); gl.vertexAttribPointer(loc.normal, 3, gl.FLOAT, false, stride, 12);
      gl.enableVertexAttribArray(loc.uv); gl.vertexAttribPointer(loc.uv, 2, gl.FLOAT, false, stride, 24);
      gl.enableVertexAttribArray(loc.part); gl.vertexAttribPointer(loc.part, 1, gl.FLOAT, false, stride, 32);
      gl.enableVertexAttribArray(loc.tex); gl.vertexAttribPointer(loc.tex, 1, gl.FLOAT, false, stride, 36);
      gl.drawArrays(gl.TRIANGLES, 0, count);
      drawCotes();
    }
    function redraw() { if (!frame) { frame = window.requestAnimationFrame(draw); } }

    // Point 3D → pixel de l'écran (null s'il est derrière la caméra).
    function project(p) {
      var c = transform(mvp, p);
      if (c[3] <= 0.01) { return null; }
      return [(c[0] / c[3] + 1) / 2 * canvas.width, (1 - c[1] / c[3]) / 2 * canvas.height];
    }

    function label(ctx, text, x, y, px) {
      ctx.font = '600 ' + px + 'px system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
      var w = ctx.measureText(text).width + px * 0.9, h = px * 1.6;
      ctx.fillStyle = 'rgba(255, 255, 255, 0.92)';
      ctx.strokeStyle = 'rgba(31, 42, 51, 0.35)';
      ctx.lineWidth = 1;
      var r = h / 2, x0 = x - w / 2, y0 = y - h / 2;
      ctx.beginPath();
      ctx.moveTo(x0 + r, y0); ctx.lineTo(x0 + w - r, y0); ctx.arc(x0 + w - r, y0 + r, r, -Math.PI / 2, Math.PI / 2);
      ctx.lineTo(x0 + r, y0 + h); ctx.arc(x0 + r, y0 + r, r, Math.PI / 2, Math.PI * 1.5); ctx.closePath();
      ctx.fill(); ctx.stroke();
      ctx.fillStyle = '#1F2A33';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(text, x, y + px * 0.05);
    }

    function cotesOn(ctx, scale) {
      if (!showCotes || !house || !mvp) { return; }
      var px = Math.round(12 * scale);
      var e = view.eye, t = view.target, far = Math.hypot(e[0] - t[0], e[1] - t[1], e[2] - t[2]) + view.radius * 0.3;
      house.cotes.forEach(function (c) {
        var a = project(c.a), b = project(c.b);
        if (!a || !b) { return; }
        // Derrière la maison : la cote passerait sur le toit ; elle revient en tournant la maison.
        var m = [(c.a[0] + c.b[0]) / 2, (c.a[1] + c.b[1]) / 2, (c.a[2] + c.b[2]) / 2];
        if (e && Math.hypot(e[0] - m[0], e[1] - m[1], e[2] - m[2]) > far) { return; }
        if (c.kind !== 'label') {
          ctx.lineWidth = Math.max(1.5, 2 * scale);
          ctx.strokeStyle = 'rgba(31, 42, 51, 0.85)';
          ctx.beginPath(); ctx.moveTo(a[0], a[1]); ctx.lineTo(b[0], b[1]); ctx.stroke();
          // Petits traits aux deux bouts.
          var dx = b[0] - a[0], dy = b[1] - a[1], l = Math.sqrt(dx * dx + dy * dy) || 1, nx = -dy / l * 6 * scale, ny = dx / l * 6 * scale;
          [a, b].forEach(function (p) { ctx.beginPath(); ctx.moveTo(p[0] - nx, p[1] - ny); ctx.lineTo(p[0] + nx, p[1] + ny); ctx.stroke(); });
          if (l < 24 * scale) { return; }
        }
        var at = c.at === undefined ? 0.5 : c.at;
        label(ctx, c.text, a[0] + (b[0] - a[0]) * at, a[1] + (b[1] - a[1]) * at, px);
      });
    }

    function drawCotes() {
      if (!octx) { return; }
      if (overlay.width !== canvas.width || overlay.height !== canvas.height) { overlay.width = canvas.width; overlay.height = canvas.height; }
      octx.clearRect(0, 0, overlay.width, overlay.height);
      cotesOn(octx, Math.max(1, canvas.width / Math.max(1, canvas.clientWidth || canvas.width)));
    }

    function resize() {
      var ratio = Math.min(window.devicePixelRatio || 1, 2);
      var w = Math.max(1, Math.round((canvas.clientWidth || 600) * ratio)), h = Math.max(1, Math.round((canvas.clientHeight || 400) * ratio));
      if (canvas.width !== w || canvas.height !== h) { canvas.width = w; canvas.height = h; }
      redraw();
    }

    // ---------- Doigts et souris ----------
    var pointers = {}, pinch = null, lastTap = 0;
    canvas.addEventListener('pointerdown', function (e) {
      canvas.setPointerCapture && canvas.setPointerCapture(e.pointerId);
      pointers[e.pointerId] = [e.clientX, e.clientY];
      var ids = Object.keys(pointers);
      if (ids.length === 2) {
        var p = pointers[ids[0]], q = pointers[ids[1]];
        pinch = { d: Math.hypot(p[0] - q[0], p[1] - q[1]), zoom: view.zoom };
      }
      var now = Date.now();
      if (ids.length === 1 && now - lastTap < 300) { reset(); }
      lastTap = now;
    });
    canvas.addEventListener('pointermove', function (e) {
      var prev = pointers[e.pointerId];
      if (!prev) { return; }
      var ids = Object.keys(pointers);
      if (ids.length === 1) {
        view.yaw -= (e.clientX - prev[0]) * 0.009;
        view.pitch = Math.max(4 * Math.PI / 180, Math.min(82 * Math.PI / 180, view.pitch + (e.clientY - prev[1]) * 0.007));
        redraw();
      }
      pointers[e.pointerId] = [e.clientX, e.clientY];
      if (ids.length === 2 && pinch) {
        var p = pointers[ids[0]], q = pointers[ids[1]], d = Math.hypot(p[0] - q[0], p[1] - q[1]);
        view.zoom = Math.max(0.35, Math.min(2.5, pinch.zoom * pinch.d / Math.max(10, d)));
        redraw();
      }
    });
    var up = function (e) { delete pointers[e.pointerId]; if (Object.keys(pointers).length < 2) { pinch = null; } };
    canvas.addEventListener('pointerup', up);
    canvas.addEventListener('pointercancel', up);
    canvas.addEventListener('wheel', function (e) {
      e.preventDefault();
      view.zoom = Math.max(0.35, Math.min(2.5, view.zoom * (e.deltaY > 0 ? 1.1 : 0.9)));
      redraw();
    }, { passive: false });
    window.addEventListener('resize', resize);

    function reset() {
      view.yaw = -125 * Math.PI / 180;
      view.pitch = 22 * Math.PI / 180;
      view.zoom = 1;
      if (house) { fit(); }
      redraw();
    }

    return {
      setHouse: function (params) {
        var result = Core.build(params);
        if (result.problems.length) { return result; }
        house = result;
        upload(result);
        resize();
        fit();
        redraw();
        return result;
      },
      setColor: function (zone, hex) {
        if (colors[zone] === undefined) { return; }
        if (zone === 'toiture') { roofChosen = !!hex; }
        colors[zone] = hex || (zone === 'toiture' ? COVERINGS[covering].color : DEFAULTS[zone]);
        redraw();
      },
      // Couverture (mecanique, plate, canal, ardoise, bac_acier, zinc, shingle) : motif du toit, et sa teinte si
      // aucune couleur de toiture n'a été choisie.
      setCovering: function (name) {
        covering = COVERINGS[name] ? name : 'mecanique';
        if (!roofChosen) { colors.toiture = COVERINGS[covering].color; }
        redraw();
      },
      covering: function () { return covering; },
      colors: function () { var c = {}; Object.keys(colors).forEach(function (k) { c[k] = colors[k]; }); return c; },
      setCotes: function (on) { showCotes = !!on; redraw(); },
      // Image de la vue (ciel, maison, cotes si elles sont affichées), pour l'enregistrer ou la partager.
      snapshot: function () {
        if (frame) { window.cancelAnimationFrame(frame); }
        draw();
        var c = document.createElement('canvas'), x = c.getContext('2d');
        c.width = canvas.width; c.height = canvas.height;
        var sky = x.createLinearGradient(0, 0, 0, c.height);
        sky.addColorStop(0, SKY_TOP); sky.addColorStop(0.55, SKY_BOTTOM); sky.addColorStop(1, SKY_BOTTOM);
        x.fillStyle = sky; x.fillRect(0, 0, c.width, c.height);
        x.drawImage(canvas, 0, 0);
        if (overlay) { x.drawImage(overlay, 0, 0); }
        return c;
      },
      reset: reset,
      resize: resize,
      parts: PARTS.slice(0, 5)
    };
  }

  // Lucarnes de « Dimensions de la maison » (métré et simulation) : jusqu'à 4 groupes ajoutés, réglés ou retirés.
  // box : le bloc [data-h3d-dormers] ; fill(groupes) les affiche, read() les rend (pente en degrés).
  var DORMER_SLOPES = { gable: 40, hip: 40, shed: 15, reverse: 10 };
  function dormerFields(box) {
    var list = box ? box.querySelector('[data-h3d-dormer-list]') : null;
    var tpl = box ? box.querySelector('[data-h3d-dormer-template]') : null;
    if (!list || !tpl || !tpl.content) { return { fill: function () {}, read: function () { return []; } }; }
    var add = box.querySelector('[data-h3d-dormer-add]'), none = box.querySelector('[data-h3d-dormer-none]'), seq = 0;
    var fr = function (x) { return x ? String(Math.round(x * 100) / 100).replace('.', ',') : ''; };
    var number = function (v) { var x = parseFloat(String(v || '').replace(/\s/g, '').replace(',', '.')); return isFinite(x) ? x : 0; };
    function sync() {
      if (add) { add.hidden = list.children.length >= 4; }
      if (none) { none.hidden = list.children.length > 0; }
    }
    function row(g) {
      var node = tpl.content.firstElementChild.cloneNode(true);
      seq++;
      node.querySelectorAll('[data-h3d-dormer-field]').forEach(function (el) {
        var key = el.getAttribute('data-h3d-dormer-field'), label = el.parentNode.querySelector('label'), v = g[key];
        el.id = 'h3d-dormer-' + seq + '-' + key;
        if (label) { label.htmlFor = el.id; }
        el.value = el.tagName === 'SELECT' ? (v || el.options[0].value) : (typeof v === 'number' ? fr(v) : String(v || ''));
      });
      // Autre sorte : sa pente courante, si la pente n'a pas été changée à la main.
      var type = node.querySelector('[data-h3d-dormer-field="type"]'), slope = node.querySelector('[data-h3d-dormer-field="slope"]');
      var was = type.value;
      type.addEventListener('change', function () {
        if (number(slope.value) === DORMER_SLOPES[was]) { slope.value = fr(DORMER_SLOPES[type.value]); }
        was = type.value;
      });
      node.querySelector('[data-h3d-dormer-remove]').addEventListener('click', function () { node.remove(); sync(); });
      list.appendChild(node);
      sync();
      return node;
    }
    if (add) {
      add.addEventListener('click', function () {
        row({ type: 'gable', side: 'front', count: 1, width: 1.2, frontHeight: 1.2, slope: 40 }).querySelector('select').focus();
      });
    }
    return {
      fill: function (groups) {
        list.textContent = '';
        Core.dormerGroups(groups).forEach(function (g) { row(g); });
        sync();
      },
      read: function () {
        return Array.prototype.map.call(list.children, function (node) {
          var g = { slopeUnit: 'deg' };
          node.querySelectorAll('[data-h3d-dormer-field]').forEach(function (el) {
            var key = el.getAttribute('data-h3d-dormer-field');
            g[key] = el.tagName === 'SELECT' ? el.value : number(el.value);
          });
          g.count = Math.max(1, Math.min(6, Math.round(g.count) || 1));
          return g;
        });
      }
    };
  }

  window.House3D = { create: create, defaults: DEFAULTS, coverings: COVERINGS, dormerFields: dormerFields };
}());

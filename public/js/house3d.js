// Afficheur de la maison en 3D (WebGL, sans bibliothèque) : la maison de house3d-core.js, dessinée par house3d-mesh.js,
// au soleil : ombres portées, lumière du ciel, tuiles en relief, vitres et zinc qui reflètent le dehors. Pendant qu'on
// la tourne, l'image reste fluide ; dès qu'elle s'arrête, elle s'affine en une seconde (bords nets, ombres douces).
// Tourner : un doigt ; zoomer : deux doigts ou la molette ; double toucher : vue de départ. Tout se passe dans le téléphone.
// window.House3D.create(canvas, { onError, overlay }) → { setHouse, setColor, setCovering, covering, colors, setCotes, snapshot, reset, resize, look }.
// Pour les essais : old (dessin des téléphones anciens), patient (ne s'allège pas sur un appareil lent), onSettle (image affinée).
// window.House3D.dormerFields(bloc) → { fill, read } : les lucarnes de « Dimensions de la maison ».
(function () {
  'use strict';

  var Core = window.House3DCore, Mesh = window.House3DMesh;
  var PARTS = Mesh.parts, DEG = Math.PI / 180;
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
  var DEFAULTS = { toiture: '#8F4E35', facade: '#E6D2B5', soubassement: '#B5B0A1', menuiseries: '#F7FBF5', zinguerie: '#8F8F8C', vitre: '#3A4A57', existant: '#C9C7C0', sol: '#8FA06C' };
  // Teintes fixes : ferrures, terre cuite, béton et pierre, gravier, dalles.
  var FIXED = { sombre: '#33373B', terre: '#A85F3E', pierre: '#C9C4B8', gravier: '#C6BCA8', dalle: '#BDB6A8' };
  // Horizon clair, où le sol se perd, et haut du ciel.
  var HAZE = '#E4ECF1', SKY = '#8FB6DC';

  // Soleil : devant à droite, assez haut (la façade avant est éclairée, le pignon de gauche à l'ombre).
  var SUN = norm([0.55, -0.62, 0.72]);
  // Lumières réglées pour qu'une façade au soleil ait exactement la teinte choisie : soleil un peu chaud, ciel bleuté,
  // et ce que renvoie la pelouse.
  var SUN_E = [1.12, 1.07, 0.99], SKY_E = [0.50, 0.55, 0.70], GROUND_E = [0.24, 0.25, 0.18];
  (function () {
    for (var i = 0; i < 3; i++) {
      var k = 1.08 / (SUN_E[i] * -SUN[1] + 0.5 * SKY_E[i] + 0.5 * GROUND_E[i]);
      SUN_E[i] *= k; SKY_E[i] *= k; GROUND_E[i] *= k;
    }
  }());
  var FOV = 30 * DEG, START = { yaw: -125 * DEG, pitch: 20 * DEG }, TOTAL = 40, FINE = 2;
  // Part de lumière que laissent les creux et les ombres de chaque couverture (mesurée), pour rendre la teinte choisie.
  var SHADE = { mecanique: 0.93, plate: 1, canal: 0.85, ardoise: 1.03, bac_acier: 0.98, zinc: 1, shingle: 1 };

  // ---------- Dessin des surfaces (GLSL ES 3, retouché pour WebGL 1 dans « shader ») ----------

  // Bruits, couvertures en relief, lumière du soleil et du ciel : communs à tout le dessin.
  var COMMON = `
    float hash1(vec2 p) { vec3 q = fract(vec3(p.xyx) * 0.1031); q += dot(q, q.yzx + 33.33); return fract((q.x + q.y) * q.z); }
    vec2 hash2(vec2 p) { vec3 q = fract(vec3(p.xyx) * vec3(0.1031, 0.1030, 0.0973)); q += dot(q, q.yzx + 33.33); return fract((q.xx + q.yz) * q.zy); }
    float noise(vec2 p) {
      vec2 i = floor(p), f = p - i;
      f = f * f * (3.0 - 2.0 * f);
      return mix(mix(hash1(i), hash1(i + vec2(1.0, 0.0)), f.x), mix(hash1(i + vec2(0.0, 1.0)), hash1(i + vec2(1.0, 1.0)), f.x), f.y);
    }
    float fbm(vec2 p) { return 0.5 * noise(p) + 0.3 * noise(p * 2.1 + 7.3) + 0.2 * noise(p * 4.3 + 1.7); }
    // Fond de l'image, du bas (0) au haut (1) : brume claire, puis bleu du ciel.
    vec3 backdrop(float y, vec3 haze, vec3 top) { return mix(haze, top, smoothstep(0.55, 1.12, y)); }
  `;

  // Hauteur de la couverture (m, de -uDepth à 0) au point p : le long de l'égout, puis en remontant la pente.
  var COVER = `
    float gJoint;   // netteté des joints fins (0 à 1)
    float cover(vec2 p) {
      if (uCover < 0.5) {
        // Tuiles mécaniques : rangs de 30 cm, 21 cm de large, à joints croisés ; emboîtement et nervure centrale.
        float s = p.y / 0.30, r = floor(s), f = s - r, c = fract(p.x / 0.21 + mod(r, 2.0) * 0.5);
        float side = abs(fract(c + 0.5) - 0.5);
        float h = -0.013 - 0.023 * f;
        h += 0.012 * (1.0 - smoothstep(0.045, 0.125, side)) + 0.007 * (1.0 - smoothstep(0.03, 0.09, abs(c - 0.5)));
        h -= 0.012 * gJoint * (1.0 - smoothstep(0.0, 0.016, abs(c - 0.105)));
        h += 0.004 * (1.0 - smoothstep(0.0, 0.10, f));
        return h;
      }
      if (uCover < 1.5) {
        // Tuiles plates : rangs de 10,5 cm, 16,5 cm de large ; chacune un peu bombée, posée un peu différemment.
        float s = p.y / 0.105, r = floor(s), f = s - r, u = p.x / 0.165 + mod(r, 2.0) * 0.5, c = fract(u);
        vec2 k = hash2(vec2(floor(u), r));
        float h = -0.002 - 0.011 * f - 0.0035 * k.x * (1.0 - f) - 0.0025 * pow(abs(2.0 * c - 1.0), 2.0) + 0.003 * (k.y - 0.5) * (c - 0.5);
        return h - 0.007 * gJoint * (1.0 - smoothstep(0.006, 0.022, min(c, 1.0 - c)));
      }
      if (uCover < 2.5) {
        // Tuiles canal : couvrantes bombées, un peu coniques, sur les courantes creuses ; rangs de 35 cm.
        float s = p.y / 0.35, f = fract(s), x = (fract(p.x / 0.21) - 0.5) * 0.21, w = 0.105 - abs(x);
        float rr = mix(0.079, 0.066, f), g = fract(s + 0.45);
        float top = abs(x) < rr ? sqrt(rr * rr - x * x) - 0.079 - 0.006 * f : -1.0;
        float low = -0.083 + (0.098 - sqrt(max(0.0, 0.0096 - w * w))) + 0.012 * (1.0 - g);
        return max(max(top, low), -0.085);
      }
      if (uCover < 3.5) {
        // Ardoises : rangs de 12 cm, 22 cm de large, joints fins.
        float s = p.y / 0.12, r = floor(s), f = s - r, u = p.x / 0.22 + mod(r, 2.0) * 0.5, c = fract(u);
        vec2 k = hash2(vec2(floor(u), r) + 3.0);
        float h = -0.0005 - 0.0052 * f - 0.0018 * k.x * (1.0 - f) + 0.002 * (k.y - 0.5) * (c - 0.5);
        return h - 0.003 * gJoint * (1.0 - smoothstep(0.004, 0.013, min(c, 1.0 - c)));
      }
      if (uCover < 4.5) {
        // Bac acier : une nervure de 4 cm tous les 25 cm, deux petits plis entre elles.
        float x = (fract(p.x / 0.25) - 0.5) * 0.25, y = abs(abs(x) - 0.125);
        return -0.041 + 0.04 * (1.0 - smoothstep(0.011, 0.029, y)) + 0.0035 * (1.0 - smoothstep(0.004, 0.012, abs(abs(x) - 0.032)));
      }
      if (uCover < 5.5) {
        // Zinc à joint debout : un joint de 25 mm tous les 53 cm ; la feuille ondule très légèrement.
        float u = p.x / 0.53, x = (fract(u) - 0.5) * 0.53, k = hash1(vec2(floor(u), 2.0));
        float wave = 0.0007 * sin(p.y * (3.1 + k * 2.0) + k * 9.0) * cos(x * 11.0) + 0.0004 * sin(p.y * 9.0 + x * 7.0 + k * 20.0);
        return -0.027 + wave + 0.025 * (1.0 - smoothstep(0.004, 0.009, 0.265 - abs(x)));
      }
      // Bardeaux : rangs de 14 cm, languettes de 33 cm décalées d'un tiers.
      float s = p.y / 0.143, r = floor(s), f = s - r, u = p.x / 0.333 + mod(r, 3.0) / 3.0, c = fract(u);
      return -0.0005 - 0.0045 * f - 0.0025 * gJoint * (1.0 - smoothstep(0.008, 0.016, min(c, 1.0 - c))) + 0.0006 * noise(p * 400.0);
    }
    // Teinte d'une pièce de couverture (1 en moyenne).
    vec3 coverTint(vec2 p) {
      vec2 id; float force; vec3 shift = vec3(0.05, 0.0, -0.05);
      if (uCover < 0.5) { float r = floor(p.y / 0.30); id = vec2(floor(p.x / 0.21 + mod(r, 2.0) * 0.5), r); force = 0.15; }
      else if (uCover < 1.5) { float r = floor(p.y / 0.105); id = vec2(floor(p.x / 0.165 + mod(r, 2.0) * 0.5), r); force = 0.32; shift *= 1.7; }
      else if (uCover < 2.5) { id = vec2(floor(p.x / 0.105), floor(p.y / 0.35 + mod(floor(p.x / 0.105), 2.0) * 0.45)); force = 0.26; shift *= 1.7; }
      else if (uCover < 3.5) { float r = floor(p.y / 0.12); id = vec2(floor(p.x / 0.22 + mod(r, 2.0) * 0.5), r); force = 0.17; shift = vec3(-0.02, 0.0, 0.03); }
      else if (uCover < 4.5) { return vec3(1.0); }
      else if (uCover < 5.5) { id = vec2(floor(p.x / 0.53), 0.0); force = 0.05; shift = vec3(0.0); }
      else { float r = floor(p.y / 0.143); id = vec2(floor(p.x / 0.333 + mod(r, 3.0) / 3.0), r); force = 0.2; shift = vec3(0.0); }
      vec2 k = hash2(id + 11.0);
      return (1.0 + force * (k.x - 0.5)) * (1.0 + shift * (k.y - 0.5) * 2.0);
    }
    // Marche d'un rang à l'autre (m).
    float coverStep() {
      return uCover < 0.5 ? 0.023 : (uCover < 1.5 ? 0.011 : (uCover < 2.5 ? 0.03 : (uCover < 3.5 ? 0.005 : (uCover < 4.5 ? 0.04 : (uCover < 5.5 ? 0.025 : 0.0045)))));
    }
    // Finesse du motif (m), pour l'effacer avant qu'il ne scintille au loin.
    float coverSize() {
      return uCover < 0.5 ? 0.21 : (uCover < 1.5 ? 0.105 : (uCover < 2.5 ? 0.21 : (uCover < 3.5 ? 0.12 : (uCover < 4.5 ? 0.25 : (uCover < 5.5 ? 0.3 : 0.143)))));
    }
  `;

  // Lumière → couleur de l'écran.
  var ENCODE = `
    vec3 encode(vec3 c) {
      // Les tons très clairs s'adoucissent au lieu de brûler, sans changer de teinte.
      float m = max(c.r, max(c.g, c.b));
      if (m > 0.86) { c *= (1.0 - 0.14 * exp(-(m - 0.86) / 0.14)) / m; }
      return mix(c * 12.92, 1.055 * pow(max(c, 0.0), vec3(1.0 / 2.4)) - 0.055, step(0.0031308, c));
    }
  `;

  var VERTEX = `
    in vec3 aPos; in vec3 aUv; in vec4 aNormal; in vec4 aAxis; in vec4 aMeta;
    uniform mat4 uMvp; uniform vec3 uColors[14];
    out vec3 vPos; out vec3 vUv; out vec3 vNormal; out vec4 vAxis; out vec3 vColor; out vec2 vKind;
    void main() {
      vPos = aPos; vUv = aUv; vNormal = aNormal.xyz; vAxis = aAxis; vKind = aMeta.yz;
      vColor = uColors[int(aMeta.x + 0.5)];
      gl_Position = uMvp * vec4(aPos, 1.0);
    }
  `;

  var FRAGMENT = `
    in vec3 vPos; in vec3 vUv; in vec3 vNormal; in vec4 vAxis; in vec3 vColor; in vec2 vKind;
    uniform vec3 uEye; uniform vec3 uSun; uniform vec3 uSunE; uniform vec3 uSkyE; uniform vec3 uGroundE; uniform vec3 uHaze; uniform vec3 uTop;
    uniform float uCover; uniform float uDepth; uniform float uSharp; uniform float uEncode;
    uniform vec4 uScene;
    #ifdef MAPS
    uniform SHADOW uSunMap; uniform SHADOW uSkyMap; uniform mat4 uSunM; uniform vec2 uSunSoft;
    uniform vec4 uSkyX[16]; uniform vec4 uSkyY[16]; uniform vec4 uSkyZ[16]; uniform vec3 uSkyD[16]; uniform int uSkyN; uniform float uSkyGrid;
    #endif
    #ifndef MAPS
    uniform vec4 uFoot[3];
    #endif
    OUTPUT
    ${COMMON}
    ${COVER}

    #ifdef MAPS
    // Part de soleil au point p (n : la vraie face) ; hors de la carte, tout est au soleil.
    float sunlight(vec3 p, vec3 n) {
      vec3 q = (uSunM * vec4(p + n * 0.02 + uSun * 0.012, 1.0)).xyz;
      if (min(q.x, q.y) < 0.002 || max(q.x, q.y) > 0.998) { return 1.0; }
      if (uSunSoft.x <= 0.0) { return TAP(uSunMap, q); }
      float s = 0.0;
      for (int i = 0; i < 8; i++) {
        float a = float(i) * 2.39996 + 0.7, d = sqrt((float(i) + 0.5) / 8.0) * uSunSoft.x;
        s += TAP(uSunMap, vec3(q.xy + vec2(cos(a), sin(a)) * d, q.z));
      }
      return s / 8.0;
    }
    // Lumière du ciel (x) et du sol (y) encore visibles depuis p : 1 en terrain dégagé.
    vec2 openness(vec3 p, vec3 n, vec3 face) {
      vec4 q = vec4(p + face * uSunSoft.y, 1.0);
      vec2 seen = vec2(0.0), all = vec2(1e-4);
      for (int i = 0; i < 16; i++) {
        if (i >= uSkyN) { break; }
        vec3 d = uSkyD[i];
        float c = dot(n, d);
        if (c <= 0.0) { continue; }
        vec2 t = vec2(dot(uSkyX[i], q), dot(uSkyY[i], q));
        float open = 1.0;
        if (min(t.x, t.y) > 0.01 && max(t.x, t.y) < 0.99) {
          vec2 cell = vec2(mod(float(i), uSkyGrid), floor(float(i) / uSkyGrid + 0.001));
          open = TAP(uSkyMap, vec3((t + cell) / uSkyGrid, dot(uSkyZ[i], q)));
        }
        vec2 side = d.z > 0.0 ? vec2(c, 0.0) : vec2(0.0, c);
        all += side;
        seen += side * open;
      }
      return vec2(seen.x / all.x, seen.y / all.y);
    }
    #endif

    // Ce que reflètent les vitres et le métal : ciel, horizon boisé, pelouse.
    vec3 around(vec3 d, float blur) {
      float up = max(d.z, 0.0);
      vec3 sky = mix(vec3(0.92, 0.97, 1.02), vec3(0.30, 0.50, 0.82), pow(up, 0.55));
      float trees = 0.10 + 0.05 * noise(vec2(atan(d.y, d.x) * 9.0, 2.0)) + 0.03 * noise(vec2(atan(d.y, d.x) * 31.0, 5.0));
      sky = mix(vec3(0.13, 0.17, 0.10), sky, smoothstep(trees - 0.02 - blur, trees + 0.02 + blur, d.z));
      return mix(vec3(0.20, 0.25, 0.13), sky, smoothstep(-0.05 - blur, 0.01 + blur, d.z));
    }
    ${ENCODE}
    void write(vec3 c) { fragColor = vec4(uEncode > 0.5 ? encode(c) + (hash1(gl_FragCoord.xy) - 0.5) / 255.0 : c, 1.0); }

    void main() {
      // Taille d'un point de l'écran sur la surface (m) ; une tôle vue par derrière est retournée.
      vec3 px = dFdx(vPos), py = dFdy(vPos), N = normalize(vNormal), V = normalize(uEye - vPos);
      if (dot(N, cross(px, py)) < 0.0) { N = -N; }
      vec3 n = N, col = vColor;
      int tex = int(vKind.x + 0.5);
      float ao = 1.0, lit = 1.0, gloss = 0.0, mirror = 0.0, rough = 0.5, sheen = 0.0;
      float foot = max(length(px), length(py)) / uSharp;
      // Position sur la face, en mètres.
      vec2 w = abs(N.x) > 0.6 ? vPos.yz : (abs(N.y) > 0.6 ? vPos.xz : vPos.xy);

      if (tex == 1) {
        // Couverture : le regard descend dans le relief jusqu'à la toucher.
        vec3 T = normalize(vAxis.xyz), U = -cross(N, T) * sign(vAxis.w);
        vec3 v = vec3(dot(V, T), dot(V, U), max(dot(V, N), 0.04));
        vec2 p = vec2(vUv.x, -vUv.y), go = -v.xy / v.z;
        float start = vUv.z, d = start, show = 1.0 - smoothstep(0.30, 0.85, foot / coverSize());
        go *= min(1.0, 5.0 / max(length(go), 0.001));
        // Joints et ombres plus fins qu'un point de l'écran scintillent quand la maison tourne : ils s'effacent (l'image
        // affinée les garde).
        float fine = uSharp > 1.5 ? 1.0 : smoothstep(0.3, 1.2, coverStep() / foot);
        gJoint = uSharp > 1.5 ? 1.0 : 1.0 - smoothstep(0.7, 1.8, foot / 0.0065);
        bool nose = start > 0.0004 && -cover(p + vec2(0.0, 0.0004)) <= start;
        if (!nose && show > 0.0) {
          float gap = (uDepth - start) / 14.0, prev = start;
          for (int i = 0; i < 14; i++) {
            d = start + gap * (float(i) + 1.0);
            if (-cover(p + go * (d - start)) <= d) { break; }
            prev = d;
          }
          for (int i = 0; i < 5; i++) {
            float m = 0.5 * (prev + d);
            if (-cover(p + go * (m - start)) <= m) { d = m; } else { prev = m; }
          }
          p += go * (d - start);
          // Au bord de l'égout, le regard passe entre les tuiles.
          if (p.y < -0.001) { discard; }
        }
        float h = -d, e = clamp(foot * 0.6, 0.0012, 0.03);
        float hx1 = cover(p + vec2(e, 0.0)), hx0 = cover(p - vec2(e, 0.0)), hy1 = cover(p + vec2(0.0, e)), hy0 = cover(p - vec2(0.0, e));
        vec3 k = normalize(vec3(hx0 - hx1, hy0 - hy1, 2.0 * e));
        if (nose) { k = vec3(0.0, -0.96, 0.28); h = -start; }
        k = normalize(mix(vec3(0.0, 0.0, 1.0), k, show));
        n = normalize(T * k.x + U * k.y + N * k.z);
        // Creux moins éclairés par le ciel, ombre portée d'une tuile sur l'autre.
        float r = 0.012 + uDepth * 0.35, deep = 0.0;
        deep += max(0.0, cover(p + vec2(r, 0.0)) - h) + max(0.0, cover(p - vec2(r, 0.0)) - h) + max(0.0, cover(p + vec2(0.0, r)) - h) + max(0.0, cover(p - vec2(0.0, r)) - h);
        ao = mix(0.93, max(0.3, 1.0 / (1.0 + deep / r * (uCover > 1.5 && uCover < 2.5 ? 0.55 : 1.1))), show);
        vec3 s = vec3(dot(uSun, T), dot(uSun, U), dot(uSun, N));
        if (s.z > 0.02 && show * fine > 0.0) {
          float dark = 0.0;
          vec2 to = s.xy / s.z;
          for (int i = 1; i <= 7; i++) {
            float t = (0.0 - h) * float(i) / 7.0 + 0.0006;
            dark = max(dark, (cover(p + to * t) - (h + t)) / (0.0016 + 0.05 * t));
          }
          lit = 1.0 - clamp(dark, 0.0, 1.0) * show * fine;
        }
        vec3 tint = mix(vec3(1.0), coverTint(p + vec2(0.0, nose ? 0.004 : 0.0005)), 1.0 - smoothstep(0.7, 1.6, foot / coverSize()));
        // Patine : de grandes taches très douces, un peu plus sombre en bas de pente.
        tint *= 0.955 + 0.09 * fbm(p * vec2(0.9, 0.5) + 3.0);
        if (uCover < 2.5) { tint *= mix(1.0, 0.9 + 0.2 * noise(p * 60.0), show * 0.8 * (1.0 - smoothstep(0.004, 0.02, foot))); rough = 0.75; gloss = 0.012; }
        else if (uCover < 3.5) { rough = 0.5; gloss = 0.014; sheen = 0.5; }
        else if (uCover < 5.5) { rough = 0.42; gloss = 0.05; mirror = uCover > 4.5 ? 0.30 : 0.18; }
        else { tint *= 0.82 + 0.36 * noise(p * 260.0); }
        col *= tint;
      } else if (tex == 6) {
        // Enduit : grain fin, nuances très douces, pied de mur un peu plus sombre.
        float grain = 1.0 - smoothstep(0.004, 0.02, foot);
        col *= 0.975 + 0.05 * fbm(w * 0.8) + 0.05 * (fbm(w * 55.0) - 0.5) * grain;
        n = normalize(n + 0.10 * grain * (vec3(noise(w * 90.0), noise(w * 90.0 + 31.0), noise(w * 90.0 + 67.0)) - 0.5));
      } else if (tex == 2) {
        // Lames de volet : inclinées, une ombre sous chacune.
        float s = -vUv.y / 0.052, f = fract(s), show = 1.0 - smoothstep(0.25, 0.8, foot / 0.052);
        n = normalize(N + vec3(0.0, 0.0, mix(0.12, 0.45, smoothstep(0.1, 0.4, f)) * show));
        ao = mix(0.82, 0.45 + 0.55 * smoothstep(0.0, 0.32, f), show);
        lit = mix(0.86, smoothstep(0.10, 0.30, 1.0 - f) , show * 0.9);
      } else if (tex == 3) {
        // Porte de garage : panneaux horizontaux.
        float f = fract(-vUv.y / 0.5), edge = min(f, 1.0 - f) * 0.5, show = 1.0 - smoothstep(0.004, 0.02, foot);
        ao = 1.0 - 0.5 * (1.0 - smoothstep(0.002, 0.014, edge)) * max(show, 0.4);
        n = normalize(N + vec3(0.0, 0.0, (f < 0.5 ? 0.6 : -0.6) * (1.0 - smoothstep(0.004, 0.016, edge)) * show));
      } else if (tex == 4) {
        // Porte d'entrée : deux panneaux moulurés en bas.
        vec2 q = vec2(vUv.x * 0.84, vUv.y * 2.1), c = vec2(0.42, 0.62), b = vec2(0.26, 0.40), a = abs(q - c) - b;
        float dist = max(a.x, a.y), show = 1.0 - smoothstep(0.004, 0.02, foot), bevel = 1.0 - smoothstep(0.0, 0.016, abs(dist));
        vec2 side = a.x > a.y ? vec2(sign(q.x - c.x), 0.0) : vec2(0.0, sign(q.y - c.y));
        n = normalize(N + (normalize(vAxis.xyz) * side.x + vec3(0.0, 0.0, side.y)) * bevel * 0.7 * show);
        ao = 1.0 - 0.3 * bevel;
        gloss = 0.05; rough = 0.35;
      } else if (tex == 5) {
        // Toit plat : gravillons.
        float show = 1.0 - smoothstep(0.01, 0.05, foot);
        col *= mix(1.0, 0.72 + 0.56 * hash1(floor(vPos.xy * 45.0)), show) * (0.94 + 0.12 * fbm(vPos.xy * 0.7));
        n = normalize(n + 0.5 * show * (vec3(hash2(floor(vPos.xy * 45.0)), 0.5) - 0.5));
      } else if (tex == 7) {
        // Zinc, tôle : satiné, il prend un peu du ciel.
        col *= 0.95 + 0.10 * noise(vPos.xy * 3.0 + vPos.z * 2.0);
        rough = 0.40; gloss = 0.055; mirror = 0.22;
      } else if (tex == 9) {
        // Terre cuite : faîtières, arêtiers, rives, mitrons ; chaque pièce a sa nuance.
        col *= 0.90 + 0.20 * hash1(vec2(vKind.y, 3.0));
        col *= 0.95 + 0.10 * noise(w * 30.0);
        gloss = 0.012; rough = 0.75;
      } else if (tex == 10) {
        // Sous-face : lames de 10 cm.
        float f = abs(fract(vUv.y / 0.10) - 0.5) * 0.10, show = 1.0 - smoothstep(0.004, 0.03, foot);
        ao = 1.0 - 0.45 * (smoothstep(0.045, 0.05, f)) * show;
      } else if (tex == 11) {
        col *= 0.92 + 0.16 * fbm(w * 14.0 + vPos.z * 9.0);
      } else if (tex == 12) {
        // Pelouse : touffes, nuances, brins de près.
        float show = 1.0 - smoothstep(0.01, 0.06, foot), mid = 1.0 - smoothstep(0.08, 0.4, foot);
        float big = fbm(vPos.xy * 0.35), small = fbm(vPos.xy * 2.6 + 5.0), blade = noise(vPos.xy * vec2(46.0, 60.0));
        col *= 0.80 + 0.28 * big + 0.20 * (small - 0.5) * 1.4 + 0.42 * (blade - 0.5) * show + 0.18 * (noise(vPos.xy * 14.0) - 0.5) * mid;
        col *= mix(vec3(1.04, 1.0, 0.86), vec3(0.95, 1.0, 1.0), big);
        n = normalize(n + vec3(noise(vPos.xy * 38.0) - 0.5, noise(vPos.xy * 38.0 + 19.0) - 0.5, 0.0) * 0.7 * show);
      } else if (tex == 13) {
        // Gravier : petits cailloux clairs.
        float show = 1.0 - smoothstep(0.006, 0.035, foot);
        vec2 g = vPos.xy * 36.0;
        g += 1.5 * (vec2(noise(g * 0.7), noise(g * 0.7 + 23.0)) - 0.5);
        vec2 i = floor(g);
        vec2 c = i + 0.5 + 0.35 * (hash2(i) - 0.5);
        col *= mix(1.0, (0.70 + 0.55 * hash1(i + 4.0)) * (1.0 - 0.45 * smoothstep(0.28, 0.62, length(g - c))), show) * (0.92 + 0.16 * fbm(vPos.xy * 1.3));
        n = normalize(n + vec3((g - c) * 0.9, 0.0) * show);
      } else if (tex == 14) {
        // Dalles de 60 × 40 cm, à joints croisés.
        float r = floor(vUv.y / 0.4), s = vUv.x / 0.6 + mod(r, 2.0) * 0.5, show = 1.0 - smoothstep(0.01, 0.05, foot);
        vec2 f = vec2(fract(s) * 0.6, fract(vUv.y / 0.4) * 0.4);
        float edge = min(min(f.x, 0.6 - f.x), min(f.y, 0.4 - f.y));
        col *= (0.90 + 0.18 * hash1(vec2(floor(s), r))) * (1.0 - 0.42 * (1.0 - smoothstep(0.004, 0.012, edge)) * max(show, 0.35)) * (0.95 + 0.1 * noise(vPos.xy * 25.0));
      } else if (tex == 15) {
        // Bout ou coupe des tuiles.
        col *= 0.72; ao = 0.75;
      } else {
        gloss = 0.03; rough = 0.5;
      }

      // Lumière : soleil, ciel, et ce que renvoie le sol.
      float face = dot(N, uSun), c = max(dot(n, uSun), 0.0);
      float sun = c * lit * smoothstep(-0.02, 0.05, face);
      vec2 open = vec2(1.0);
      #ifdef MAPS
      if (sun > 0.0) { sun *= sunlight(vPos, N); }
      open = openness(vPos, n, N);
      #endif
      #ifndef MAPS
      if (tex >= 12 && tex <= 14) {
        float near = 1e3;
        for (int i = 0; i < 3; i++) { vec2 m = (uFoot[i].xy + uFoot[i].zw) * 0.5, b = abs(uFoot[i].zw - uFoot[i].xy) * 0.5, q = abs(vPos.xy - m) - b; near = min(near, length(max(q, 0.0))); }
        open.x = 1.0 - 0.6 * exp(-near / 0.7);
      }
      #endif
      float up = 0.5 + 0.5 * n.z;
      vec3 sky = uSkyE * up * open.x * ao, low = uGroundE * (1.0 - up) * open.y * ao;
      vec3 light = uSunE * sun + sky + low;
      if (tex == 8) {
        // Vitre : l'intérieur sombre et ses rideaux, et le reflet du dehors.
        vec3 R = reflect(-V, N), inside = col * 0.16;
        float f = 0.05 + 0.95 * pow(1.0 - max(dot(N, V), 0.0), 5.0);
        if (vUv.x < 1.5) {
          float edge = min(vUv.x, 1.0 - vUv.x) + 0.035 * vUv.y * vUv.y, fold = 0.78 + 0.22 * sin(vUv.x * 95.0 + sin(vUv.y * 2.0) * 0.6);
          inside = mix(inside, vec3(0.50, 0.49, 0.46) * fold * (0.55 + 0.45 * vUv.y), 1.0 - smoothstep(0.175, 0.19, edge));
        }
        // Le reflet est pris un peu plus haut que nature : du ciel dans les carreaux, plutôt que la pelouse seule.
        write(inside * light + around(normalize(R + vec3(0.0, 0.0, 0.95 - 0.45 * vUv.y)), 0.07) * min(1.0, f * 2.4 + 0.15) * (0.4 + 0.6 * open.x));
        return;
      }
      vec3 c3 = col * light * (1.0 - mirror * 0.55);
      if (gloss > 0.0) {
        vec3 m = normalize(mix(N, n, tex == 1 ? 0.35 : 1.0)), H = normalize(V + uSun), R = reflect(-V, m);
        float a = rough * rough, nh = max(dot(m, H), 0.0), q = nh * nh * (a * a - 1.0) + 1.0;
        float fres = 0.04 + 0.96 * pow(1.0 - max(dot(m, V), 0.0), 5.0);
        c3 += uSunE * sun * gloss * a * a / (q * q) * 0.22;
        vec3 env = around(R, 0.25) * mix(open.y, open.x, smoothstep(-0.1, 0.2, R.z)) * ao;
        env = mix(vec3(dot(env, vec3(0.3, 0.6, 0.1))), env, 0.5);
        c3 += env * (mirror * mix(col, vec3(1.0), 0.12) + gloss * fres);
        // Ardoise à l'ombre : le ciel s'y reflète encore (au soleil, la teinte choisie comprend déjà ce reflet).
        c3 += env * sheen * fres * (1.0 - min(1.0, sun * 1.6));
      }
      // Au loin, le sol se perd dans la brume claire.
      if (tex == 12 || tex == 14) { c3 = mix(c3, backdrop(gl_FragCoord.y / uScene.w, uHaze, uTop), smoothstep(uScene.z * 1.25, uScene.z * 4.6, length(vPos.xy - uScene.xy))); }
      write(c3);
    }
  `;

  // Ombres : la profondeur seule.
  var DEPTH_V = 'in vec3 aPos; uniform mat4 uMvp; void main() { gl_Position = uMvp * vec4(aPos, 1.0); }';
  var DEPTH_F = 'OUTPUT void main() { fragColor = vec4(1.0); }';
  // Images plein écran : ciel, cumul des images, image finale.
  var FULL_V = 'in vec3 aPos; out vec2 vAt; void main() { vAt = aPos.xy; gl_Position = vec4(aPos.xy, 0.0, 1.0); }';
  var SKY_F = `
    in vec2 vAt; uniform vec3 uHaze; uniform vec3 uTop; uniform float uEncode;
    OUTPUT
    ${COMMON}
    ${ENCODE}
    void main() {
      vec3 c = backdrop(vAt.y * 0.5 + 0.5, uHaze, uTop);
      fragColor = vec4(uEncode > 0.5 ? encode(c) + (hash1(gl_FragCoord.xy) - 0.5) / 255.0 : c, 1.0);
    }
  `;
  var SUM_F = 'in vec2 vAt; uniform sampler2D uImage; OUTPUT void main() { fragColor = vec4(texture(uImage, vAt * 0.5 + 0.5).rgb, 1.0); }';
  var SHOW_F = `
    in vec2 vAt; uniform sampler2D uImage; uniform float uCount;
    OUTPUT
    ${COMMON}
    ${ENCODE}
    void main() { fragColor = vec4(encode(texture(uImage, vAt * 0.5 + 0.5).rgb / uCount) + (hash1(gl_FragCoord.xy) - 0.5) / 255.0, 1.0); }
  `;

  // Dessin pour WebGL 2, ou retouché pour WebGL 1 (vieux téléphones). Les commentaires ne partent pas à la carte graphique.
  function source(text, vertex, v2, maps) {
    text = text.replace(/\/\/[^\n]*/g, '').replace('OUTPUT', v2 ? 'out vec4 fragColor;' : '\n#define fragColor gl_FragColor\n');
    var head = maps ? '#define MAPS\n' : '';
    if (v2) {
      return '#version 300 es\n' + head + '#define SHADOW sampler2DShadow\n#define TAP(m, q) textureLod(m, q, 0.0)\nprecision highp float;\nprecision highp int;\nprecision highp sampler2DShadow;\n' + text;
    }
    text = text.replace(/\bin (vec[234])/g, (vertex ? 'attribute' : 'varying') + ' $1').replace(/\bout (vec[234])/g, 'varying $1').replace(/\btexture\(/g, 'texture2D(');
    return (vertex ? '' : '#extension GL_OES_standard_derivatives : enable\n') + head
      + '#define SHADOW sampler2D\n#define TAP(m, q) step((q).z, texture2D(m, (q).xy).r)\nprecision highp float;\nprecision highp int;\n' + text;
  }

  // ---------- Matrices 4 × 4 (colonnes) et vecteurs ----------

  function perspective(fov, aspect, near, far) {
    var f = 1 / Math.tan(fov / 2), nf = 1 / (near - far);
    return [f / aspect, 0, 0, 0, 0, f, 0, 0, 0, 0, (far + near) * nf, -1, 0, 0, 2 * far * near * nf, 0];
  }
  function lookAt(eye, target, up) {
    var z = norm(minus(eye, target)), x = norm(cross(up, z)), y = cross(z, x);
    return [x[0], y[0], z[0], 0, x[1], y[1], z[1], 0, x[2], y[2], z[2], 0, -dot(x, eye), -dot(y, eye), -dot(z, eye), 1];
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
  function minus(a, b) { return [a[0] - b[0], a[1] - b[1], a[2] - b[2]]; }
  function cross(a, b) { return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]]; }
  function norm(a) { var l = Math.sqrt(dot(a, a)) || 1; return [a[0] / l, a[1] / l, a[2] / l]; }
  function clamp(x, a, b) { return Math.max(a, Math.min(b, x)); }
  // Couleur « #RRGGBB » en lumière (la lumière s'additionne, pas les codes de l'écran).
  function light(hex) {
    var n = parseInt(String(hex || '#808080').replace('#', ''), 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255].map(function (v) { v /= 255; return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
  }
  // Suite de Halton : des points bien répartis entre 0 et 1.
  function halton(i, base) { var f = 1, r = 0; for (i++; i > 0; i = Math.floor(i / base)) { f /= base; r += f * (i % base); } return r; }
  // Projection droite vers la lumière d, autour de la maison : lignes u, v (0 à 1) et profondeur.
  function toward(d, center, radius) {
    var a = norm(Math.abs(d[2]) > 0.95 ? cross([1, 0, 0], d) : cross([0, 0, 1], d)), b = cross(d, a), k = 1 / (2 * radius);
    return [
      [a[0] * k, a[1] * k, a[2] * k, 0.5 - dot(a, center) * k],
      [b[0] * k, b[1] * k, b[2] * k, 0.5 - dot(b, center) * k],
      [-d[0] * k, -d[1] * k, -d[2] * k, 0.5 + dot(d, center) * k]
    ];
  }
  // Les mêmes lignes en matrice, pour les coordonnées de texture (0 à 1) ou pour dessiner (-1 à 1).
  function matrix(rows, clip) {
    var m = new Float32Array(16);
    rows.forEach(function (r, i) { for (var c = 0; c < 4; c++) { m[c * 4 + i] = clip ? r[c] * 2 - (c === 3 ? 1 : 0) : r[c]; } });
    m[15] = 1;
    return m;
  }

  function create(canvas, opts) {
    opts = opts || {};
    var fail = function (text) { if (opts.onError) { opts.onError(text); } return null; };
    var gl = null, v2 = false, ask = { antialias: true, alpha: false, stencil: false };
    try {
      if (!opts.old) { gl = canvas.getContext('webgl2', ask); v2 = !!gl; }
      if (!gl) { gl = canvas.getContext('webgl', ask) || canvas.getContext('experimental-webgl', ask); }
    } catch (e) { gl = null; }
    if (!gl) { return fail('La 3D n\'est pas disponible sur cet appareil (WebGL désactivé).'); }

    var kit = null;             // programmes, tampons et cartes d'ombre
    var house = null, mesh = null, range = null, uploaded = false;
    var colors = {}, covering = 'mecanique', roofChosen = false, showCotes = true;
    Object.keys(DEFAULTS).forEach(function (k) { colors[k] = DEFAULTS[k]; });
    var view = { yaw: START.yaw, pitch: START.pitch, dist: 20, above: 20, zoom: 1, target: [0, 0, 0], eye: [0, 0, 1] };
    var center = [0, 0, 0], radius = 10, mvp = null, sun = SUN, home = START.yaw, roofLight = [1, 1, 1];
    var overlay = opts.overlay || null, octx = overlay ? overlay.getContext('2d') : null;
    var frame = 0, moving = true, done = 0, batch = 1, last = 0, slow = 0, still = 0;
    var quick = FINE, run = 0;   // finesse pendant le mouvement ; images de suite en mouvement

    // ---------- Carte graphique ----------

    function program(vs, fs, maps) {
      var p = gl.createProgram();
      [[gl.VERTEX_SHADER, vs], [gl.FRAGMENT_SHADER, fs]].forEach(function (q) {
        var s = gl.createShader(q[0]);
        gl.shaderSource(s, source(q[1], q[0] === gl.VERTEX_SHADER, v2, maps));
        gl.compileShader(s);
        gl.attachShader(p, s);
        q.push(s);
        p.shaders = (p.shaders || []).concat(s);
      });
      ['aPos', 'aUv', 'aNormal', 'aAxis', 'aMeta'].forEach(function (name, i) { gl.bindAttribLocation(p, i, name); });
      gl.linkProgram(p);
      if (!gl.getProgramParameter(p, gl.LINK_STATUS) && !gl.isContextLost()) {
        throw new Error(p.shaders.map(function (s) { return gl.getShaderInfoLog(s); }).concat(gl.getProgramInfoLog(p)).join('\n'));
      }
      p.shaders.forEach(function (s) { gl.deleteShader(s); });
      var places = {};
      return { id: p, at: function (name) { if (places[name] === undefined) { places[name] = gl.getUniformLocation(p, name); } return places[name]; } };
    }
    // Carte de profondeur, pour les ombres.
    function depthMap(size) {
      var t = gl.createTexture(), f = gl.createFramebuffer();
      gl.bindTexture(gl.TEXTURE_2D, t);
      if (v2) {
        gl.texStorage2D(gl.TEXTURE_2D, 1, gl.DEPTH_COMPONENT16, size, size);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_COMPARE_MODE, gl.COMPARE_REF_TO_TEXTURE);
        gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_COMPARE_FUNC, gl.LEQUAL);
      } else {
        gl.texImage2D(gl.TEXTURE_2D, 0, gl.DEPTH_COMPONENT, size, size, 0, gl.DEPTH_COMPONENT, gl.UNSIGNED_SHORT, null);
      }
      [gl.TEXTURE_MIN_FILTER, gl.TEXTURE_MAG_FILTER].forEach(function (k) { gl.texParameteri(gl.TEXTURE_2D, k, v2 ? gl.LINEAR : gl.NEAREST); });
      [gl.TEXTURE_WRAP_S, gl.TEXTURE_WRAP_T].forEach(function (k) { gl.texParameteri(gl.TEXTURE_2D, k, gl.CLAMP_TO_EDGE); });
      gl.bindFramebuffer(gl.FRAMEBUFFER, f);
      gl.framebufferTexture2D(gl.FRAMEBUFFER, gl.DEPTH_ATTACHMENT, gl.TEXTURE_2D, t, 0);
      if (v2) { gl.drawBuffers([gl.NONE]); gl.readBuffer(gl.NONE); } else {
        var c = gl.createRenderbuffer();
        gl.bindRenderbuffer(gl.RENDERBUFFER, c);
        gl.renderbufferStorage(gl.RENDERBUFFER, gl.RGBA4, size, size);
        gl.framebufferRenderbuffer(gl.FRAMEBUFFER, gl.COLOR_ATTACHMENT0, gl.RENDERBUFFER, c);
      }
      var ok = gl.checkFramebufferStatus(gl.FRAMEBUFFER) === gl.FRAMEBUFFER_COMPLETE;
      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      return ok ? { texture: t, target: f, size: size } : null;
    }
    // Image à grande dynamique, pour cumuler ; avec sa profondeur si « deep ».
    function image(w, h, deep) {
      var t = gl.createTexture(), f = gl.createFramebuffer(), r = null;
      gl.bindTexture(gl.TEXTURE_2D, t);
      gl.texStorage2D(gl.TEXTURE_2D, 1, gl.RGBA16F, w, h);
      [gl.TEXTURE_MIN_FILTER, gl.TEXTURE_MAG_FILTER].forEach(function (k) { gl.texParameteri(gl.TEXTURE_2D, k, gl.NEAREST); });
      [gl.TEXTURE_WRAP_S, gl.TEXTURE_WRAP_T].forEach(function (k) { gl.texParameteri(gl.TEXTURE_2D, k, gl.CLAMP_TO_EDGE); });
      gl.bindFramebuffer(gl.FRAMEBUFFER, f);
      gl.framebufferTexture2D(gl.FRAMEBUFFER, gl.COLOR_ATTACHMENT0, gl.TEXTURE_2D, t, 0);
      if (deep) {
        r = gl.createRenderbuffer();
        gl.bindRenderbuffer(gl.RENDERBUFFER, r);
        gl.renderbufferStorage(gl.RENDERBUFFER, gl.DEPTH_COMPONENT24, w, h);
        gl.framebufferRenderbuffer(gl.FRAMEBUFFER, gl.DEPTH_ATTACHMENT, gl.RENDERBUFFER, r);
      }
      var ok = gl.checkFramebufferStatus(gl.FRAMEBUFFER) === gl.FRAMEBUFFER_COMPLETE;
      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      return { texture: t, target: f, depth: r, w: w, h: h, ok: ok };
    }
    function dispose(i) {
      if (!i) { return; }
      gl.deleteTexture(i.texture);
      gl.deleteFramebuffer(i.target);
      if (i.depth) { gl.deleteRenderbuffer(i.depth); }
    }

    function start() {
      kit = { house: gl.createBuffer(), full: gl.createBuffer(), maps: true, half: false, passes: null };
      gl.bindBuffer(gl.ARRAY_BUFFER, kit.full);
      gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 0, 3, -1, 0, -1, 3, 0]), gl.STATIC_DRAW);
      if (v2) {
        kit.half = !!(gl.getExtension('EXT_color_buffer_float') || gl.getExtension('EXT_color_buffer_half_float'));
      } else {
        gl.getExtension('OES_standard_derivatives');
        kit.maps = !!gl.getExtension('WEBGL_depth_texture');
      }
      if (kit.maps) {
        kit.live = { sun: depthMap(2048), sky: depthMap(1024) };
        kit.maps = !!(kit.live.sun && kit.live.sky);
      }
      kit.main = program(VERTEX, FRAGMENT, kit.maps);
      kit.sky = program(FULL_V, SKY_F);
      kit.depth = program(DEPTH_V, DEPTH_F);
      if (kit.maps && kit.half) {
        kit.sum = program(FULL_V, SUM_F);
        kit.show = program(FULL_V, SHOW_F);
        kit.fine = { sun: depthMap(2048), sky: depthMap(1024) };
        kit.half = !!(kit.fine.sun && kit.fine.sky);
      } else { kit.half = false; }
      uploaded = false;
    }

    function bind(full) {
      gl.bindBuffer(gl.ARRAY_BUFFER, full ? kit.full : kit.house);
      gl.enableVertexAttribArray(0);
      gl.vertexAttribPointer(0, 3, gl.FLOAT, false, full ? 12 : 36, 0);
      for (var i = 1; i < 5; i++) { if (full) { gl.disableVertexAttribArray(i); } else { gl.enableVertexAttribArray(i); } }
      if (full) { return; }
      gl.vertexAttribPointer(1, 3, gl.FLOAT, false, 36, 12);
      gl.vertexAttribPointer(2, 4, gl.BYTE, true, 36, 24);
      gl.vertexAttribPointer(3, 4, gl.BYTE, true, 36, 28);
      gl.vertexAttribPointer(4, 4, gl.UNSIGNED_BYTE, false, 36, 32);
    }
    function full(p) {
      gl.useProgram(p.id);
      bind(true);
      gl.disable(gl.DEPTH_TEST);
      gl.depthMask(false);
      gl.drawArrays(gl.TRIANGLES, 0, 3);
      gl.depthMask(true);
    }

    // Maison → carte graphique : la couverture, les volumes, les détails, puis le sol.
    function upload() {
      if (!mesh) { mesh = Mesh.build(house, covering); }
      var parts = [mesh.toit, mesh.gros, mesh.fin, mesh.sol], words = 9, total = parts.reduce(function (n, p) { return n + p.n; }, 0), at = 0;
      gl.bindBuffer(gl.ARRAY_BUFFER, kit.house);
      gl.bufferData(gl.ARRAY_BUFFER, total * words * 4, gl.STATIC_DRAW);
      parts.forEach(function (p) { gl.bufferSubData(gl.ARRAY_BUFFER, at * words * 4, p.f.subarray(0, p.n * words)); at += p.n; });
      range = { toit: mesh.toit.n, gros: mesh.toit.n + mesh.gros.n, house: total - mesh.sol.n, all: total };
      if (kit.maps) { bake(kit.live, sun, skyDirections(12, 4, 0), 4); }
      uploaded = true;
    }

    // ---------- Lumière ----------

    // Directions du ciel (up) et du sol (down), bien réparties ; « turn » : une autre série à chaque image.
    function skyDirections(up, down, turn) {
      var out = [], shift = halton(turn, 2), spin = halton(turn, 3) * Math.PI * 2;
      for (var i = 0; i < up + down; i++) {
        var sky = i < up, z = sky ? ((i + shift) / up) % 1 : -((((i - up) + shift) / down) % 1), a = spin + i * 2.39996, r;
        z = sky ? Math.max(0.03, z) : Math.min(-0.03, z);
        r = Math.sqrt(1 - z * z);
        out.push([Math.cos(a) * r, Math.sin(a) * r, z]);
      }
      return out;
    }
    // Cartes d'ombre du soleil (toute la maison) et du ciel (les volumes, une case par direction).
    function bake(maps, sun, dirs, grid) {
      gl.useProgram(kit.depth.id);
      bind(false);
      gl.enable(gl.DEPTH_TEST);
      gl.depthMask(true);
      gl.disable(gl.BLEND);
      gl.enable(gl.POLYGON_OFFSET_FILL);
      gl.polygonOffset(1.5, 2);
      maps.sunRows = toward(sun, center, radius);
      gl.bindFramebuffer(gl.FRAMEBUFFER, maps.sun.target);
      gl.viewport(0, 0, maps.sun.size, maps.sun.size);
      gl.clear(gl.DEPTH_BUFFER_BIT | (v2 ? 0 : gl.COLOR_BUFFER_BIT));
      gl.uniformMatrix4fv(kit.depth.at('uMvp'), false, matrix(maps.sunRows, true));
      gl.drawArrays(gl.TRIANGLES, 0, range.house);
      gl.bindFramebuffer(gl.FRAMEBUFFER, maps.sky.target);
      gl.clear(gl.DEPTH_BUFFER_BIT | (v2 ? 0 : gl.COLOR_BUFFER_BIT));
      var cell = Math.floor(maps.sky.size / grid);
      maps.grid = grid;
      maps.count = dirs.length;
      maps.x = new Float32Array(64); maps.y = new Float32Array(64); maps.z = new Float32Array(64); maps.d = new Float32Array(48);
      dirs.forEach(function (d, i) {
        var rows = toward(d, center, radius);
        maps.x.set(rows[0], i * 4); maps.y.set(rows[1], i * 4); maps.z.set(rows[2], i * 4); maps.d.set(d, i * 3);
        gl.viewport((i % grid) * cell, Math.floor(i / grid) * cell, cell, cell);
        gl.uniformMatrix4fv(kit.depth.at('uMvp'), false, matrix(rows, true));
        gl.drawArrays(gl.TRIANGLES, 0, range.gros);
      });
      gl.disable(gl.POLYGON_OFFSET_FILL);
      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
    }

    // ---------- Vue ----------

    function camera(jx, jy) {
      // Vue de dessus : un peu plus de recul, tout le toit reste dans l'image.
      var w = canvas.width, h = Math.max(1, canvas.height), t = view.target, cp = Math.cos(view.pitch);
      var d = (view.dist + (view.above - view.dist) * clamp((view.pitch - START.pitch) / (45 * DEG), 0, 1)) * view.zoom;
      var eye = [t[0] + d * cp * Math.cos(view.yaw), t[1] + d * cp * Math.sin(view.yaw), Math.max(0.25, t[2] + d * Math.sin(view.pitch))];
      var proj = perspective(FOV, w / h, Math.max(0.1, d - radius * 1.6), d * 3 + 900);
      proj[8] += jx * 2 / w;
      proj[9] += jy * 2 / h;
      view.eye = eye;
      return multiply(proj, lookAt(eye, t, [0, 0, 1]));
    }

    // Une image de la scène, dans la cible en cours ; linear : en lumière (pour le cumul), sinon en couleurs d'écran.
    function scene(m, maps, linear) {
      var p = kit.sky, haze = light(HAZE), sky = light(SKY), u;
      gl.disable(gl.BLEND);
      gl.disable(gl.CULL_FACE);
      gl.clearColor(haze[0], haze[1], haze[2], 1);
      gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);
      gl.useProgram(p.id);
      gl.uniform3fv(p.at('uHaze'), haze);
      gl.uniform3fv(p.at('uTop'), sky);
      gl.uniform1f(p.at('uEncode'), linear ? 0 : 1);
      full(p);
      bind(false);
      gl.enable(gl.DEPTH_TEST);
      gl.depthFunc(gl.LEQUAL);
      // D'abord les profondeurs seules (sans la couverture, percée à l'égout) : ce qui est caché ne sera pas peint.
      gl.useProgram(kit.depth.id);
      gl.colorMask(false, false, false, false);
      gl.enable(gl.POLYGON_OFFSET_FILL);
      gl.polygonOffset(1, 4);
      gl.uniformMatrix4fv(kit.depth.at('uMvp'), false, new Float32Array(m));
      gl.drawArrays(gl.TRIANGLES, range.toit, range.house - range.toit);
      gl.disable(gl.POLYGON_OFFSET_FILL);
      gl.colorMask(true, true, true, true);
      p = kit.main;
      gl.useProgram(p.id);
      var flat = [];
      PARTS.forEach(function (k) {
        // Couverture et zinc posé dessus : la teinte choisie est celle que l'on voit au soleil, à plat sur le pan.
        var c = light(colors[k === 'bande' ? 'zinguerie' : k] || FIXED[k]), on = k === 'toiture' ? SHADE[covering] : (k === 'bande' ? 1 : 0);
        flat.push.apply(flat, on ? c.map(function (v, i) { return v / (roofLight[i] * on); }) : c);
      });
      gl.uniformMatrix4fv(p.at('uMvp'), false, new Float32Array(m));
      gl.uniform3fv(p.at('uColors'), new Float32Array(flat));
      gl.uniform3fv(p.at('uEye'), view.eye);
      gl.uniform3fv(p.at('uSun'), maps && maps.dir ? maps.dir : sun);
      gl.uniform3fv(p.at('uSunE'), SUN_E);
      gl.uniform3fv(p.at('uSkyE'), SKY_E);
      gl.uniform3fv(p.at('uGroundE'), GROUND_E);
      gl.uniform3fv(p.at('uHaze'), haze);
      gl.uniform3fv(p.at('uTop'), sky);
      gl.uniform1f(p.at('uCover'), COVERINGS[covering].id);
      gl.uniform1f(p.at('uDepth'), mesh.depth);
      gl.uniform1f(p.at('uSharp'), linear ? 2.2 : 1);
      gl.uniform1f(p.at('uEncode'), linear ? 0 : 1);
      gl.uniform4f(p.at('uScene'), center[0], center[1], radius, canvas.height);
      if (kit.maps) {
        gl.activeTexture(gl.TEXTURE0);
        gl.bindTexture(gl.TEXTURE_2D, maps.sun.texture);
        gl.activeTexture(gl.TEXTURE1);
        gl.bindTexture(gl.TEXTURE_2D, maps.sky.texture);
        gl.activeTexture(gl.TEXTURE0);
        gl.uniform1i(p.at('uSunMap'), 0);
        gl.uniform1i(p.at('uSkyMap'), 1);
        gl.uniformMatrix4fv(p.at('uSunM'), false, matrix(maps.sunRows, false));
        // Bord des ombres (m), et recul devant les murs : une case et demie de la carte du ciel, sinon elle se dessine sur l'enduit.
        gl.uniform2f(p.at('uSunSoft'), linear ? 0 : 0.045 / (2 * radius), clamp(3 * radius * maps.grid / maps.sky.size, 0.04, 0.2));
        gl.uniform4fv(p.at('uSkyX'), maps.x);
        gl.uniform4fv(p.at('uSkyY'), maps.y);
        gl.uniform4fv(p.at('uSkyZ'), maps.z);
        gl.uniform3fv(p.at('uSkyD'), maps.d);
        gl.uniform1i(p.at('uSkyN'), maps.count);
        gl.uniform1f(p.at('uSkyGrid'), maps.grid);
      } else {
        var feet = [];
        for (u = 0; u < 3; u++) { feet = feet.concat((house.footprint || [])[u] || [1e5, 1e5, 1e5 + 1, 1e5 + 1]); }
        gl.uniform4fv(p.at('uFoot'), new Float32Array(feet));
      }
      gl.drawArrays(gl.TRIANGLES, 0, range.all);
      if (kit.maps) {
        gl.activeTexture(gl.TEXTURE1); gl.bindTexture(gl.TEXTURE_2D, null);
        gl.activeTexture(gl.TEXTURE0); gl.bindTexture(gl.TEXTURE_2D, null);
      }
    }

    // Image directe, pendant qu'on tourne la maison.
    function live() {
      mvp = camera(0, 0);
      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      gl.viewport(0, 0, canvas.width, canvas.height);
      scene(mvp, kit.live, false);
      drawCotes();
    }
    // Une image de plus dans le cumul : léger décalage, soleil et ciel pris ailleurs dans leur étendue.
    function refine() {
      var w = canvas.width, h = canvas.height, P = kit.passes, i = done;
      if (!P || P.scene.w !== w || P.scene.h !== h) {
        if (P) { dispose(P.scene); dispose(P.sum); }
        P = kit.passes = { scene: image(w, h, true), sum: image(w, h, false) };
        if (!P.scene.ok || !P.sum.ok) { kit.half = false; dispose(P.scene); dispose(P.sum); kit.passes = null; return false; }
      }
      var a = halton(i, 5) * Math.PI * 2, r = Math.sqrt(halton(i, 7)) * Math.tan(1.1 * DEG), x = norm(cross([0, 0, 1], sun)), y = cross(sun, x);
      kit.fine.dir = norm([0, 1, 2].map(function (k) { return sun[k] + (x[k] * Math.cos(a) + y[k] * Math.sin(a)) * r; }));
      bake(kit.fine, kit.fine.dir, skyDirections(3, 1, i), 2);
      // Écart d'un point, plus serré au centre.
      var tent = function (v) { v = v * 2 - 1; return (v < 0 ? -1 : 1) * (1 - Math.sqrt(1 - Math.abs(v))) * 0.85; };
      gl.bindFramebuffer(gl.FRAMEBUFFER, P.scene.target);
      gl.viewport(0, 0, w, h);
      scene(camera(tent(halton(i, 2)), tent(halton(i, 3))), kit.fine, true);
      gl.bindFramebuffer(gl.FRAMEBUFFER, P.sum.target);
      if (!i) { gl.clearColor(0, 0, 0, 0); gl.clear(gl.COLOR_BUFFER_BIT); }
      gl.enable(gl.BLEND);
      gl.blendFunc(gl.ONE, gl.ONE);
      gl.useProgram(kit.sum.id);
      gl.bindTexture(gl.TEXTURE_2D, P.scene.texture);
      gl.uniform1i(kit.sum.at('uImage'), 0);
      full(kit.sum);
      gl.disable(gl.BLEND);
      done++;
      return true;
    }
    function present() {
      gl.bindFramebuffer(gl.FRAMEBUFFER, null);
      gl.viewport(0, 0, canvas.width, canvas.height);
      gl.useProgram(kit.show.id);
      gl.bindTexture(gl.TEXTURE_2D, kit.passes.sum.texture);
      gl.uniform1i(kit.show.at('uImage'), 0);
      gl.uniform1f(kit.show.at('uCount'), done);
      full(kit.show);
      gl.bindTexture(gl.TEXTURE_2D, null);
      mvp = camera(0, 0);
    }

    // Boucle : image directe tant que ça bouge, puis affinage image par image, puis plus rien (la batterie se repose).
    function tick(now) {
      frame = 0;
      if (!house || gl.isContextLost()) { return; }
      var gap = now - last;
      last = now;
      if (!uploaded) { upload(); moving = true; }
      if (moving) {
        // Moins de 25 images par seconde : l'image qui bouge perd un peu de finesse, celle à l'arrêt la garde.
        slow = run++ && gap > 40 ? slow + 1 : Math.max(0, slow - 0.5);
        if (slow > 3 && quick > 0.5 && !opts.patient) { slow = 0; quick = Math.max(0.5, Math.min(quick, window.devicePixelRatio || 1) * clamp(Math.sqrt(30 / gap), 0.5, 0.85)); }
        glide(gap);
        size(true);
        live();
        moving = false;
        done = 0;
        still = 0;
        next();
        return;
      }
      run = 0;
      if (spin) { moving = true; next(); return; }
      if (done >= TOTAL) { return; }
      // Un court répit après le dernier geste, avant de reprendre toute la finesse, puis d'affiner.
      if (++still < 6) { next(); return; }
      if (size(false)) { live(); if (kit.half) { next(); } return; }
      if (!kit.half) { return; }
      if (done && !opts.patient) {
        if (gap > 300) { slow++; if (slow > 4) { done = TOTAL; slow = 0; return; } }
        batch = gap < 22 ? Math.min(4, batch + 1) : (gap > 40 ? Math.max(1, batch - 1) : batch);
      }
      for (var k = 0; k < batch && done < TOTAL; k++) { if (!refine()) { return; } }
      if (done >= 8 || done >= TOTAL) { present(); }
      if (done < TOTAL) { next(); } else if (opts.onSettle) { opts.onSettle(); }
    }
    function next() { if (!frame) { frame = window.requestAnimationFrame(tick); } }
    function redraw() { moving = true; still = 0; if (!frame) { last = performance.now(); } next(); }

    // Côté montré au départ : la façade avant au soleil ; un toit en L se voit de l'arrière, dans l'angle de son aile
    // (sauf si ses lucarnes sont toutes devant). Et la lumière que reçoivent les pans au soleil, selon leur pente.
    function face() {
      var m = house.model, sum = [0, 0, 0], all = 0;
      var back = m.kind === 'lshape' && (!m.dormers.length || m.dormers.some(function (d) { return !d.side.front; }));
      home = START.yaw + (back ? 250 * DEG : 0);
      sun = back ? [-SUN[0], -SUN[1], SUN[2]] : SUN;
      (m.pans.length ? m.pans : [{ n: [0, 0, 1], pts: [] }]).forEach(function (p) {
        if (p.n[0] * sun[0] + p.n[1] * sun[1] < 0) { return; }
        var v = Core.math.newell(p.pts.length ? p.pts : [[0, 0, 0], [1, 0, 0], [0, 1, 0]]), size = Math.sqrt(dot(v, v)), up = 0.5 + 0.5 * p.n[2];
        all += size;
        for (var i = 0; i < 3; i++) { sum[i] += size * (SUN_E[i] * Math.max(0, dot(p.n, sun)) + SKY_E[i] * up + GROUND_E[i] * (1 - up)); }
      });
      roofLight = sum.map(function (v) { return v / all; });
    }

    // Recul et hauteur visée : la maison remplit l'image au départ, sans en sortir de quelque côté qu'on la tourne.
    function fit() {
      var b = house.bounds, m = house.model, x = (b.min[0] + b.max[0]) / 2, y = (b.min[1] + b.max[1]) / 2, pts = [], best = null;
      var kv = Math.tan(FOV / 2), kh = kv * canvas.width / Math.max(1, canvas.height);
      var keep = function (p, part) { pts.push([p[0] - x, p[1] - y, p[2], part]); };
      m.pans.forEach(function (p) { p.pts.forEach(function (q) { keep(q, 0.9); }); });
      m.walls.forEach(function (w) { [0, w.length].forEach(function (s) { [0, m.hw].forEach(function (z) { keep([w.o[0] + w.u[0] * s, w.o[1] + w.u[1] * s, z], 0.9); }); }); });
      m.stacks.forEach(function (s) { var q = s.side.at(s.u, s.v, s.top + 0.45); keep(q, 0.94); });
      if (m.existing) { [m.existing.min, m.existing.max].forEach(function (q) { keep([q[0], q[1], m.existing.max[2]], 0.94); }); }
      house.cotes.forEach(function (c) { keep(c.a, 0.96); keep(c.b, 0.96); });
      var frame = function (a, z, pitch) {
        var cp = Math.cos(pitch), sp = Math.sin(pitch), f = [-cp * Math.cos(a), -cp * Math.sin(a), -sp], right = norm(cross(f, [0, 0, 1])), up = cross(right, f), out = [1, 1, 1];
        pts.forEach(function (p) {
          var q = [p[0], p[1], p[2] - z], deep = dot(q, f), h = dot(q, up) / (kv * p[3]);
          out = [Math.max(out[0], Math.abs(dot(q, right)) / (kh * p[3]) - deep), Math.max(out[1], h - deep), Math.max(out[2], -h - deep)];
        });
        return out;
      };
      for (var i = 0; i <= 16; i++) {
        var z = b.max[2] * i * 0.04, t = frame(home, z, START.pitch), gap = Math.abs(t[1] - t[2]);
        if (!best || gap < best[0]) { best = [gap, z]; }
      }
      var reach = function (pitch) {
        var d = 1;
        for (var turn = 0; turn < 24; turn++) { d = Math.max.apply(null, [d].concat(frame(turn * 15 * DEG, best[1], pitch))); }
        return d;
      };
      view.target = [x, y, best[1]];
      view.dist = reach(START.pitch);
      view.above = Math.max(view.dist, reach(65 * DEG));
    }

    // ---------- Cotes ----------

    // Point 3D → pixel de « on » (null s'il est derrière la caméra).
    function project(p, on) {
      var c = transform(mvp, p);
      if (c[3] <= 0.01) { return null; }
      return [(c[0] / c[3] + 1) / 2 * on.width, (1 - c[1] / c[3]) / 2 * on.height];
    }

    // Étiquettes : dans l'image, et écartées l'une de l'autre quand elles se touchent.
    function labels(ctx, list, px) {
      ctx.font = '600 ' + px + 'px system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
      var h = px * 1.7, W = ctx.canvas.width, H = ctx.canvas.height;
      list = list.map(function (q) { return { text: q[0], x: q[1], y: q[2], w: ctx.measureText(q[0]).width + px }; });
      for (var turn = 0; turn < 6; turn++) {
        list.forEach(function (a, i) {
          a.x = clamp(a.x, a.w / 2 + 4, Math.max(a.w / 2 + 4, W - a.w / 2 - 4));
          a.y = clamp(a.y, h / 2 + 4, Math.max(h / 2 + 4, H - h / 2 - 4));
          list.slice(i + 1).forEach(function (b) {
            var over = h * 1.12 - Math.abs(a.y - b.y);
            if (Math.abs(a.x - b.x) > (a.w + b.w) / 2 + px * 0.3 || over <= 0) { return; }
            var way = a.y <= b.y ? 1 : -1;
            a.y -= way * over / 2;
            b.y += way * over / 2;
          });
        });
      }
      list.forEach(function (q) { label(ctx, q, h, px); });
    }
    function label(ctx, q, h, px) {
      var w = q.w, r = h / 2, x0 = q.x - w / 2, y0 = q.y - h / 2;
      ctx.beginPath();
      ctx.moveTo(x0 + r, y0); ctx.lineTo(x0 + w - r, y0); ctx.arc(x0 + w - r, y0 + r, r, -Math.PI / 2, Math.PI / 2);
      ctx.lineTo(x0 + r, y0 + h); ctx.arc(x0 + r, y0 + r, r, Math.PI / 2, Math.PI * 1.5); ctx.closePath();
      ctx.save();
      ctx.shadowColor = 'rgba(20, 30, 38, 0.28)'; ctx.shadowBlur = px * 0.5; ctx.shadowOffsetY = px * 0.12;
      ctx.fillStyle = 'rgba(255, 255, 255, 0.96)';
      ctx.fill();
      ctx.restore();
      ctx.fillStyle = '#1F2A33';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(q.text, q.x, q.y + px * 0.05);
    }

    function cotesOn(ctx, scale) {
      if (!showCotes || !house || !mvp) { return; }
      var px = Math.round(12 * scale), e = view.eye, t = view.target, far = Math.hypot(e[0] - t[0], e[1] - t[1], e[2] - t[2]) + radius * 0.25, texts = [];
      house.cotes.forEach(function (c) {
        var a = project(c.a, ctx.canvas), b = project(c.b, ctx.canvas);
        if (!a || !b) { return; }
        // Derrière la maison : la cote passerait sur le toit ; elle revient en tournant la maison.
        var m = [(c.a[0] + c.b[0]) / 2, (c.a[1] + c.b[1]) / 2, (c.a[2] + c.b[2]) / 2];
        if (Math.hypot(e[0] - m[0], e[1] - m[1], e[2] - m[2]) > far) { return; }
        if (c.kind !== 'label') {
          var dx = b[0] - a[0], dy = b[1] - a[1], l = Math.sqrt(dx * dx + dy * dy) || 1, nx = -dy / l * 5 * scale, ny = dx / l * 5 * scale;
          // Trait blanc dessous, pour rester lisible sur le toit comme sur la pelouse.
          [['rgba(255, 255, 255, 0.75)', 4], ['#1F2A33', 1.6]].forEach(function (q) {
            ctx.strokeStyle = q[0];
            ctx.lineWidth = q[1] * scale;
            ctx.lineCap = 'round';
            ctx.beginPath();
            ctx.moveTo(a[0], a[1]); ctx.lineTo(b[0], b[1]);
            [a, b].forEach(function (p) { ctx.moveTo(p[0] - nx, p[1] - ny); ctx.lineTo(p[0] + nx, p[1] + ny); });
            ctx.stroke();
          });
          if (l < 24 * scale) { return; }
        }
        var at = c.at === undefined ? 0.5 : c.at;
        texts.push([c.text, a[0] + (b[0] - a[0]) * at, a[1] + (b[1] - a[1]) * at]);
      });
      labels(ctx, texts, px);
    }

    function drawCotes() {
      if (!octx) { return; }
      // À la finesse de l'écran, même quand l'image qui bouge en a moins.
      var ratio = Math.min(window.devicePixelRatio || 1, FINE), w = Math.round((canvas.clientWidth || 600) * ratio), h = Math.round((canvas.clientHeight || 400) * ratio);
      if (overlay.width !== w || overlay.height !== h) { overlay.width = w; overlay.height = h; }
      octx.clearRect(0, 0, w, h);
      cotesOn(octx, ratio);
    }

    // Taille de l'image, selon la place dans la page ; vrai si elle change. moves : finesse du mouvement.
    function size(moves) {
      var ratio = Math.min(window.devicePixelRatio || 1, moves ? quick : FINE);
      var w = Math.max(1, Math.round((canvas.clientWidth || 600) * ratio)), h = Math.max(1, Math.round((canvas.clientHeight || 400) * ratio));
      if (canvas.width === w && canvas.height === h) { return false; }
      var shape = canvas.width / canvas.height;
      canvas.width = w;
      canvas.height = h;
      if (house && Math.abs(shape - w / h) > 0.01) { fit(); }
      return true;
    }
    function resize() { size(); redraw(); }

    // ---------- Doigts et souris ----------

    var pointers = {}, pinch = null, press = null, lastTap = null, spin = null, speed = [0, 0, 0];
    var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    function turn(dx, dy) {
      view.yaw -= dx * 0.009;
      view.pitch = clamp(view.pitch + dy * 0.007, 4 * DEG, 82 * DEG);
    }
    // Élan : la maison finit doucement de tourner quand le doigt se lève.
    function glide(gap) {
      if (!spin) { return; }
      gap = clamp(gap, 1, 50);
      turn(spin[0] * gap, spin[1] * gap);
      var k = Math.exp(-gap / 160);
      spin = [spin[0] * k, spin[1] * k];
      if (Math.hypot(spin[0], spin[1]) < 0.015) { spin = null; }
    }
    canvas.addEventListener('pointerdown', function (e) {
      if (canvas.setPointerCapture) { canvas.setPointerCapture(e.pointerId); }
      spin = null;
      speed = [0, 0, e.timeStamp];
      pointers[e.pointerId] = [e.clientX, e.clientY];
      var ids = Object.keys(pointers);
      press = ids.length === 1 ? { t: e.timeStamp, x: e.clientX, y: e.clientY } : null;
      if (ids.length === 2) {
        var p = pointers[ids[0]], q = pointers[ids[1]];
        pinch = { d: Math.hypot(p[0] - q[0], p[1] - q[1]), zoom: view.zoom };
      }
    });
    // Deux touchers brefs au même endroit, sans glisser (à l'heure du geste, pas à celle où il est lu : le téléphone
    // peut être occupé à dessiner).
    function doubleTap(e) {
      var near = function (a, d) { return Math.hypot(e.clientX - a.x, e.clientY - a.y) < d; };
      var tap = press && e.type === 'pointerup' && e.timeStamp - press.t < 300 && near(press, 12);
      var twice = tap && lastTap && press.t - lastTap.t < 350 && near(lastTap, 40);
      lastTap = tap && !twice ? { t: e.timeStamp, x: e.clientX, y: e.clientY } : null;
      press = null;
      return twice;
    }
    canvas.addEventListener('pointermove', function (e) {
      var prev = pointers[e.pointerId];
      if (!prev) { return; }
      var ids = Object.keys(pointers), dx = e.clientX - prev[0], dy = e.clientY - prev[1];
      if (ids.length === 1) {
        turn(dx, dy);
        var dt = Math.max(1, e.timeStamp - speed[2]), k = Math.min(1, dt / 60);
        speed = [speed[0] * (1 - k) + dx / dt * k, speed[1] * (1 - k) + dy / dt * k, e.timeStamp];
        redraw();
      }
      pointers[e.pointerId] = [e.clientX, e.clientY];
      if (ids.length === 2 && pinch) {
        var p = pointers[ids[0]], q = pointers[ids[1]], d = Math.hypot(p[0] - q[0], p[1] - q[1]);
        view.zoom = clamp(pinch.zoom * pinch.d / Math.max(10, d), 0.35, 2.5);
        redraw();
      }
    });
    var up = function (e) {
      var alone = Object.keys(pointers).length === 1 && pointers[e.pointerId];
      delete pointers[e.pointerId];
      if (Object.keys(pointers).length < 2) { pinch = null; }
      if (doubleTap(e)) { reset(); return; }
      if (alone && !calm && e.timeStamp - speed[2] < 60 && Math.hypot(speed[0], speed[1]) > 0.12) { spin = [clamp(speed[0], -2.5, 2.5), clamp(speed[1], -2.5, 2.5)]; redraw(); }
    };
    canvas.addEventListener('pointerup', up);
    canvas.addEventListener('pointercancel', up);
    canvas.addEventListener('wheel', function (e) {
      e.preventDefault();
      view.zoom = clamp(view.zoom * (e.deltaY > 0 ? 1.1 : 0.9), 0.35, 2.5);
      redraw();
    }, { passive: false });
    window.addEventListener('resize', resize);
    // Le téléphone peut reprendre la carte graphique (application mise de côté) : tout est redessiné au retour.
    canvas.addEventListener('webglcontextlost', function (e) { e.preventDefault(); if (frame) { window.cancelAnimationFrame(frame); frame = 0; } });
    canvas.addEventListener('webglcontextrestored', function () { try { start(); redraw(); } catch (e) { fail('La 3D n\'a pas pu démarrer sur cet appareil.'); } });

    function reset() {
      view.yaw = home;
      view.pitch = START.pitch;
      view.zoom = 1;
      spin = null;
      if (house) { fit(); }
      redraw();
    }

    try { start(); } catch (e) { return fail('La 3D n\'a pas pu démarrer sur cet appareil.'); }

    return {
      setHouse: function (params) {
        var result = Core.build(params);
        if (result.problems.length) { return result; }
        house = result;
        mesh = null;
        uploaded = false;
        var b = house.bounds, turned = home;
        face();
        if (turned !== home) { view.yaw = home; }
        center = [(b.min[0] + b.max[0]) / 2, (b.min[1] + b.max[1]) / 2, b.max[2] / 2];
        radius = Math.hypot(b.max[0] - b.min[0] + 0.8, b.max[1] - b.min[1] + 0.8, b.max[2] + 0.8) / 2;
        size();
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
      // Couverture (mecanique, plate, canal, ardoise, bac_acier, zinc, shingle) : relief du toit, faîtières et rives, et
      // sa teinte si aucune couleur de toiture n'a été choisie.
      setCovering: function (name) {
        name = COVERINGS[name] ? name : 'mecanique';
        if (name !== covering) { covering = name; mesh = null; uploaded = false; }
        if (!roofChosen) { colors.toiture = COVERINGS[covering].color; }
        redraw();
      },
      covering: function () { return covering; },
      colors: function () { var c = {}; Object.keys(colors).forEach(function (k) { c[k] = colors[k]; }); return c; },
      setCotes: function (on) { showCotes = !!on; if (mvp) { drawCotes(); } else { redraw(); } },
      // Image de la vue (ciel, maison, cotes si elles sont affichées), affinée, pour l'enregistrer ou la partager.
      snapshot: function () {
        var c = document.createElement('canvas'), x = c.getContext('2d'), until = performance.now() + 2500, pixel = new Uint8Array(4);
        if (size(false)) { done = 0; }
        c.width = canvas.width; c.height = canvas.height;
        if (house && !gl.isContextLost()) {
          if (!uploaded) { upload(); done = 0; }
          if (moving) { done = 0; }
          live();
          while (kit.half && done < TOTAL && performance.now() < until) {
            if (!refine()) { break; }
            // Attendre la carte graphique, pour ne pas dépasser le temps prévu.
            if (done % 4 === 0) { gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, pixel); }
          }
          if (kit.half && done >= 8) { present(); }
          moving = false;
        }
        x.drawImage(canvas, 0, 0);
        if (overlay) { x.drawImage(overlay, 0, 0); }
        return c;
      },
      // Point de vue : tour (degrés, -125 au départ), hauteur (degrés) et recul (1 au départ).
      look: function (yaw, pitch, zoom) {
        view.yaw = yaw * DEG;
        view.pitch = clamp(pitch, 4, 82) * DEG;
        view.zoom = clamp(zoom || 1, 0.35, 2.5);
        spin = null;
        redraw();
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

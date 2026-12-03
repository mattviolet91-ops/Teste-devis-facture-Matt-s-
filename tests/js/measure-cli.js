// Calcul du métré par measure-core.js (le calcul du téléphone) : lit { data, config } en JSON
// sur l'entrée standard et écrit le résultat. Utilisé par tests/Feature/MeasurementParityTest.php.
'use strict';
const path = require('path');
const Core = require(path.join(__dirname, '..', '..', 'public', 'js', 'measure-core.js'));

let input = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', (chunk) => { input += chunk; });
process.stdin.on('end', () => {
  const { cases, config, templates, spoken, polygons } = JSON.parse(input);
  const out = {
    results: (cases || []).map((data) => Core.calculate(data, config)),
    templates: (templates || []).map((p) => Core.roofTemplate(p)),
    spoken: (spoken || []).map((text) => Core.spoken(text)),
    polygons: (polygons || []).map((points) => Core.polygon(points)),
  };
  process.stdout.write(JSON.stringify(out));
});

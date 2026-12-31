// Attestation d'assurance (Réglages → Assurance) : le téléphone prépare le fichier avant l'envoi.
// Photo : redressée et allégée. PDF : ses pages partent aussi en images, car les PDF protégés,
// trop récents ou trop lourds des assureurs ne s'ajoutent pas tels quels à la fin des devis.
(function () {
  'use strict';

  var SIDE = 2000;
  var QUALITY = 0.85;
  var MAX_PAGES = 4;
  var script = document.currentScript;

  try { new DataTransfer(); } catch (e) { return; }

  // ---------- Images ----------

  function toJpeg(canvas) {
    return new Promise(function (resolve, reject) {
      canvas.toBlob(function (blob) { if (blob) { resolve(blob); } else { reject(new Error('Image illisible')); } }, 'image/jpeg', QUALITY);
    });
  }
  function whiteCanvas(width, height) {
    var canvas = document.createElement('canvas');
    canvas.width = Math.round(width);
    canvas.height = Math.round(height);
    var ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    return canvas;
  }
  function lighterPhoto(file) {
    return new Promise(function (resolve, reject) {
      var img = new Image();
      var url = URL.createObjectURL(file);
      img.onload = function () {
        var ratio = Math.min(1, SIDE / Math.max(img.naturalWidth, img.naturalHeight));
        var canvas = whiteCanvas(img.naturalWidth * ratio, img.naturalHeight * ratio);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        resolve(toJpeg(canvas));
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('Image illisible')); };
      img.src = url;
    });
  }
  // Pages d'un PDF en images (le lecteur de PDF de l'application ouvre aussi les PDF protégés contre la copie).
  function pagesOf(buffer) {
    return import(script.dataset.lib).then(function (lib) {
      lib.GlobalWorkerOptions.workerSrc = script.dataset.worker;
      return lib.getDocument({ data: new Uint8Array(buffer), isEvalSupported: false }).promise;
    }).then(function (pdf) {
      var files = [];
      var next = function (number) {
        if (number > Math.min(pdf.numPages, MAX_PAGES)) { return files; }
        return pdf.getPage(number).then(function (page) {
          var size = page.getViewport({ scale: 1 });
          var viewport = page.getViewport({ scale: SIDE / Math.max(size.width, size.height) });
          var canvas = whiteCanvas(viewport.width, viewport.height);
          return page.render({ canvasContext: canvas.getContext('2d'), viewport: viewport }).promise.then(function () { return toJpeg(canvas); });
        }).then(function (blob) {
          files.push(new File([blob], 'page-' + number + '.jpg', { type: 'image/jpeg' }));
          return next(number + 1);
        });
      };
      return next(1);
    });
  }

  function put(input, files) {
    var list = new DataTransfer();
    files.forEach(function (file) { list.items.add(file); });
    input.files = list.files;
    input.disabled = !files.length;
  }
  function weight(files) { return files.reduce(function (sum, file) { return sum + file.size; }, 0); }
  function count(n) { return n + ' page' + (n > 1 ? 's' : ''); }

  // ---------- Nouvelle attestation ----------

  var input = document.querySelector('[data-certificate]');
  if (input) {
    var form = input.form;
    var pages = form.querySelector('[data-certificate-pages]');
    var name = form.querySelector('[data-certificate-name]');
    var status = form.querySelector('[data-certificate-status]');
    var hint = status.textContent;
    var busy = false;
    var waiting = false;

    var prepare = function (file) {
      var isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name);
      if (!isPdf) {
        return lighterPhoto(file).then(function (blob) {
          put(input, [new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' })]);
          return 'Photo prête. Touchez « Enregistrer ».';
        });
      }
      return file.arrayBuffer().then(pagesOf).then(function (files) {
        put(pages, files);
        // Trop lourd pour l'hébergement : seules les pages en images partent.
        if (file.size > Number(input.dataset.maxFile) || file.size + weight(files) > Number(input.dataset.maxTotal) - 100000) {
          input.name = '';
          name.value = file.name;
          name.disabled = false;
        }
        return 'Attestation prête (' + count(files.length) + '). Touchez « Enregistrer ».';
      });
    };

    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      put(pages, []);
      input.name = 'certificate';
      name.disabled = true;
      if (!file) { status.textContent = hint; return; }
      busy = true;
      status.textContent = 'Préparation du fichier…';
      prepare(file).catch(function (error) {
        if (error && error.name === 'PasswordException') {
          input.value = '';
          return 'Ce PDF demande un mot de passe pour s\'ouvrir. Choisissez plutôt une photo de l\'attestation.';
        }
        return hint; // illisible ici : le serveur dira ce qui ne va pas
      }).then(function (text) {
        busy = false;
        status.textContent = text;
        if (waiting) { waiting = false; if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); } }
      });
    });
    form.addEventListener('submit', function (event) {
      if (!busy) { return; }
      event.preventDefault();
      waiting = true;
      status.textContent = 'Préparation du fichier… L\'enregistrement part tout seul juste après.';
    });
  }

  // ---------- Attestation déjà envoyée : « Corriger » ----------

  var fix = document.querySelector('[data-certificate-fix]');
  if (fix) {
    var ready = false;
    fix.addEventListener('submit', function (event) {
      if (ready) { return; }
      event.preventDefault();
      var text = fix.querySelector('[data-certificate-status]');
      var button = fix.querySelector('[type="submit"]');
      if (button.disabled) { return; }
      button.disabled = true;
      text.textContent = 'Correction en cours…';
      fetch(fix.getAttribute('data-certificate-fix'), { credentials: 'same-origin' }).then(function (response) {
        if (!response.ok) { throw new Error('HTTP ' + response.status); }
        return response.arrayBuffer();
      }).then(pagesOf).then(function (files) {
        put(fix.querySelector('[data-certificate-pages]'), files);
        ready = true;
        button.disabled = false;
        if (fix.requestSubmit) { fix.requestSubmit(); } else { fix.submit(); }
      }).catch(function () {
        button.disabled = false;
        text.textContent = 'Ce fichier ne peut pas être lu. Ajoutez plutôt une photo de l\'attestation, plus haut.';
      });
    });
  }
})();

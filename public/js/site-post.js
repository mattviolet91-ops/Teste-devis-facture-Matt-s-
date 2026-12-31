// Publier un chantier sur le site : photos réduites dans le téléphone, dictée des notes,
// ville par la position (IGN) ou tapée, boutons qui patientent pendant la rédaction et l'envoi.
(function () {
  'use strict';

  var MAX = 2000;
  var QUALITY = 0.85;
  var LIMIT = 12;

  // Message affiché près de la commande touchée (photos, dictée, position).
  function say(text, near) {
    var box = near && near.closest ? near.closest('.field') : null;
    var status = (box && box.querySelector('[data-post-status]')) || document.querySelector('[data-post-status]');
    if (status) { status.textContent = text; }
  }

  // ---------- Photos : aperçu et réduction avant l'envoi ----------

  function loadImage(file) {
    if (window.createImageBitmap) {
      return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () { return loadWithImg(file); });
    }
    return loadWithImg(file);
  }
  function loadWithImg(file) {
    return new Promise(function (resolve, reject) {
      var img = new Image();
      img.onload = function () { resolve(img); };
      img.onerror = function () { reject(new Error('Image illisible')); };
      img.src = URL.createObjectURL(file);
    });
  }
  function compress(file) {
    return loadImage(file).then(function (img) {
      var ratio = Math.min(1, MAX / Math.max(img.width, img.height));
      var canvas = document.createElement('canvas');
      canvas.width = Math.round(img.width * ratio);
      canvas.height = Math.round(img.height * ratio);
      var ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', QUALITY); });
    });
  }

  document.querySelectorAll('[data-post-photos]').forEach(function (input) {
    var previews = document.querySelector(input.getAttribute('data-post-photos'));
    var form = input.form;
    input.addEventListener('change', function () {
      var files = Array.prototype.slice.call(input.files || []);
      if (files.length > LIMIT) {
        say(LIMIT + ' photos au plus : seules les ' + LIMIT + ' premières sont gardées.', input);
        files = files.slice(0, LIMIT);
      }
      if (previews) {
        previews.innerHTML = '';
        files.forEach(function (file) {
          var img = document.createElement('img');
          img.alt = '';
          img.src = URL.createObjectURL(file);
          previews.appendChild(img);
        });
      }
      if (!files.length || typeof window.DataTransfer !== 'function') { return; }
      form.dataset.compressing = '1';
      Promise.all(files.map(function (file) { return compress(file).catch(function () { return null; }); }))
        .then(function (blobs) {
          var list = new DataTransfer();
          blobs.forEach(function (blob, i) {
            var name = (files[i].name || 'photo').replace(/\.[^.]+$/, '') + '.jpg';
            list.items.add(blob && blob.size < files[i].size ? new File([blob], name, { type: 'image/jpeg' }) : files[i]);
          });
          input.files = list.files;
        })
        .catch(function () { /* on garde les photos d'origine */ })
        .then(function () {
          delete form.dataset.compressing;
          if (form._waiting) { var button = form._waiting; form._waiting = null; submit(form, button); }
        });
    });
  });

  // ---------- Envoi : attendre les photos, confirmer, faire patienter ----------

  function submit(form, button) {
    if (form.requestSubmit) {
      try { form.requestSubmit(button || undefined); return; } catch (e) { /* bouton refusé : envoi simple */ }
      form.requestSubmit();
    } else {
      form.submit();
    }
  }

  document.querySelectorAll('form[data-post-form]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      var button = event.submitter || null;
      if (form.dataset.compressing) {
        event.preventDefault();
        form._waiting = button;
        say('Préparation des photos…', form.querySelector('[data-post-photos]'));
        return;
      }
      if (button && button.hasAttribute('data-confirm-text') && !window.confirm(button.getAttribute('data-confirm-text'))) {
        event.preventDefault();
        return;
      }
      if (button && button.hasAttribute('data-busy-label')) {
        setTimeout(function () {
          if (!form.dataset.sending) { return; }
          button._label = button.innerHTML; // remis par app.js si l'envoi échoue
          button.textContent = button.getAttribute('data-busy-label');
        }, 0);
      }
    });
  });

  // ---------- Dictée des notes ----------

  var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
  function capitalize(text) { return text.charAt(0).toUpperCase() + text.slice(1); }
  function join(base, text) {
    text = text.trim();
    if (!text) { return base; }
    if (!base) { return capitalize(text); }
    return base + (/[.!?…]$/.test(base) ? ' ' : '. ') + capitalize(text);
  }

  document.querySelectorAll('[data-dictate-target]').forEach(function (button) {
    var target = document.getElementById(button.getAttribute('data-dictate-target'));
    if (!Recognition || !target) { return; }
    button.hidden = false;
    var label = button.querySelector('[data-dictate-label]');
    var listening = null;
    button.addEventListener('click', function () {
      if (listening) { listening.stop(); return; }
      var rec = new Recognition();
      var base = target.value.replace(/\s+$/, '');
      var heard = '';
      rec.lang = 'fr-FR';
      rec.continuous = true;
      rec.interimResults = true;
      rec.onresult = function (event) {
        var interim = '';
        for (var i = event.resultIndex; i < event.results.length; i++) {
          if (event.results[i].isFinal) { heard += ' ' + event.results[i][0].transcript; } else { interim += ' ' + event.results[i][0].transcript; }
        }
        target.value = join(base, heard + interim);
      };
      rec.onerror = function (event) {
        say(event.error === 'not-allowed' || event.error === 'service-not-allowed'
          ? 'Micro refusé : autorisez-le pour ce site dans les réglages du navigateur (ou utilisez le micro du clavier).'
          : 'Rien compris : réessayez en parlant près du téléphone.', button);
      };
      rec.onend = function () {
        listening = null;
        target.value = join(base, heard);
        target.dispatchEvent(new Event('input', { bubbles: true }));
        button.classList.remove('is-listening');
        if (label) { label.textContent = 'Dicter'; }
        if (heard.trim()) { say('Dictée ajoutée. Relisez et corrigez si besoin.', button); }
      };
      try { rec.start(); } catch (e) { say('Dictée indisponible : utilisez le micro du clavier.', button); return; }
      listening = rec;
      button.classList.add('is-listening');
      if (label) { label.textContent = 'Arrêter la dictée'; }
      say('Parlez : touchez « Arrêter la dictée » quand vous avez fini.', button);
    });
  });

  // ---------- Ville : suggestions et position (IGN) ----------

  var city = document.querySelector('[data-city-input]');
  var postal = document.querySelector('[data-postal-input]');
  var options = city && city.list;
  var known = {};
  var timer = null;
  if (city && options) {
    city.addEventListener('input', function () {
      var q = city.value.trim();
      if (known[q] && postal) { postal.value = known[q]; return; }
      clearTimeout(timer);
      if (q.length < 3) { return; }
      timer = setTimeout(function () {
        fetch('https://data.geopf.fr/geocodage/search?type=municipality&autocomplete=1&limit=6&q=' + encodeURIComponent(q))
          .then(function (response) { return response.ok ? response.json() : Promise.reject(); })
          .then(function (data) {
            options.innerHTML = '';
            (data.features || []).forEach(function (feature) {
              var p = feature.properties || {};
              var name = p.city || p.name;
              if (!name) { return; }
              known[name] = p.postcode || '';
              var option = document.createElement('option');
              option.value = name;
              option.label = (p.postcode || '') + (p.context ? ' · ' + p.context : '');
              options.appendChild(option);
            });
          })
          .catch(function () { /* hors ligne : saisie libre */ });
      }, 250);
    });
  }

  document.querySelectorAll('[data-locate]').forEach(function (button) {
    button.addEventListener('click', function () {
      if (!navigator.geolocation) { say('Position indisponible sur ce téléphone : tapez la ville.', button); return; }
      say('Recherche de votre position…', button);
      navigator.geolocation.getCurrentPosition(function (position) {
        // Seules la ville et le code postal sont gardés.
        var url = 'https://data.geopf.fr/geocodage/reverse?limit=1&index=address&lon=' + position.coords.longitude.toFixed(4) + '&lat=' + position.coords.latitude.toFixed(4);
        fetch(url)
          .then(function (response) { return response.ok ? response.json() : Promise.reject(); })
          .then(function (data) {
            var p = data.features && data.features[0] && data.features[0].properties;
            if (!p || !p.city) { say('Ville introuvable : tapez-la.', button); return; }
            if (city) { city.value = p.city; }
            if (postal) { postal.value = p.postcode || ''; }
            say('Ville trouvée : ' + p.city + (p.postcode ? ' (' + p.postcode + ')' : '') + '.', button);
          })
          .catch(function () { say('Ville introuvable (réseau) : tapez-la.', button); });
      }, function (error) {
        say(error.code === 1
          ? 'Position refusée : autorisez-la dans les réglages du navigateur, ou tapez la ville.'
          : 'Position introuvable : tapez la ville.', button);
      }, { enableHighAccuracy: false, timeout: 15000, maximumAge: 300000 });
    });
  });
})();

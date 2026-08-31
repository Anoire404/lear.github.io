/**
 * upload.js — Gestion upload fichier RH
 */
(function () {
  'use strict';

  var t = window.UPLOAD_I18N || {
    selectFile: 'Veuillez sélectionner un fichier Excel.',
    analyzing:  'Analyse en cours...',
    badFormat:  'Format .%ext% non supporté. Utilisez .xlsx, .xls ou .csv',
    tooLarge:   'Fichier trop volumineux (max 10 Mo)'
  };

  var fileReady = false;

  window.addEventListener('load', function () {
    var btn   = document.getElementById('analyzeBtn');
    var form  = document.getElementById('uploadForm');
    var input = document.getElementById('excel1');
    var zone  = document.getElementById('dropzone1');

    if (!btn || !form || !input) return;

    // État initial : bouton visuellement désactivé (pas d'attribut disabled)
    setButtonState(btn, false);

    // ── Changement de fichier ───────────────────────────────────────────────
    input.addEventListener('change', function () {
      var f = input.files && input.files[0];
      if (f) processFile(f, btn, zone);
    });

    // ── Drag & Drop ─────────────────────────────────────────────────────────
    if (zone) {
      zone.addEventListener('dragover',  function(e){ e.preventDefault(); zone.classList.add('dragover'); });
      zone.addEventListener('dragleave', function()  { zone.classList.remove('dragover'); });
      zone.addEventListener('drop', function (e) {
        e.preventDefault();
        zone.classList.remove('dragover');
        var f = e.dataTransfer.files[0];
        if (!f) return;
        try {
          var dt = new DataTransfer();
          dt.items.add(f);
          input.files = dt.files;
        } catch(x) {}
        processFile(f, btn, zone);
      });
    }

    // ── Soumission ──────────────────────────────────────────────────────────
    form.addEventListener('submit', function (e) {
      if (!fileReady) {
        e.preventDefault();
        alert(t.selectFile);
        return;
      }
      var bar = document.getElementById('progressContainer');
      if (bar) bar.removeAttribute('hidden');
      setButtonState(btn, false);
      btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> ' + t.analyzing;
    });
  });

  // ── Traitement du fichier ─────────────────────────────────────────────────
  function processFile(file, btn, zone) {
    var ext = file.name.split('.').pop().toLowerCase();
    if (['xlsx','xls','csv'].indexOf(ext) === -1) {
      alert(t.badFormat.replace('%ext%', ext));
      return;
    }
    if (file.size > 10 * 1024 * 1024) {
      alert(t.tooLarge);
      return;
    }

    // Mise à jour UI zone
    if (zone) {
      zone.classList.add('file-loaded');
      zone.classList.remove('dragover');
      var icon = zone.querySelector('.upload-icon i');
      if (icon) icon.className = 'fa-solid fa-circle-check';
    }

    var nameEl = document.getElementById('file1Name');
    var sizeEl = document.getElementById('file1Size');
    var infoEl = document.getElementById('file1Info');
    if (nameEl) nameEl.textContent = file.name;
    if (sizeEl) sizeEl.textContent = fmtSize(file.size);
    if (infoEl) infoEl.removeAttribute('hidden');

    fileReady = true;
    setButtonState(btn, true);
  }

  // ── Activer / désactiver le bouton visuellement ───────────────────────────
  function setButtonState(btn, active) {
    if (active) {
      btn.style.opacity  = '1';
      btn.style.cursor   = 'pointer';
      btn.style.pointerEvents = 'auto';
      btn.style.transform = '';
    } else {
      btn.style.opacity  = '0.45';
      btn.style.cursor   = 'not-allowed';
      btn.style.pointerEvents = 'none';
    }
  }

  function fmtSize(b) {
    if (b < 1024) return b + ' o';
    if (b < 1048576) return (b/1024).toFixed(1) + ' Ko';
    return (b/1048576).toFixed(1) + ' Mo';
  }
})();

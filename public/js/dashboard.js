/**
 * dashboard.js — LEAR Production Dashboard
 * Graphiques Chart.js + filtrage par onglet + export
 */
(function () {
  'use strict';

  var t = window.DASHBOARD_I18N || {
    row: 'ligne', rows: 'lignes',
    exportPdfUnavailable: 'Export PDF non disponible (bibliothèque non chargée).',
    exportPngUnavailable: 'Export PNG non disponible (bibliothèque non chargée).'
  };
  function rowLabel(n) { return n + ' ' + (n > 1 ? t.rows : t.row); }

  // ── Initialisation ─────────────────────────────────────────────────────────
  document.addEventListener('DOMContentLoaded', function () {
    initCharts();
    initSearch();
    initSheetTabs();
    initExports();
  });

  // ── Graphiques ─────────────────────────────────────────────────────────────
  function initCharts() {
    // Lit les données depuis le tag <script id="chartsData" type="application/json">
    var scriptTag = document.getElementById('chartsData');
    if (!scriptTag) return;

    var charts;
    try {
      charts = JSON.parse(scriptTag.textContent || scriptTag.innerHTML);
    } catch (e) {
      console.error('Charts JSON parse error:', e);
      return;
    }

    charts.forEach(function (cfg) {
      var canvas = document.getElementById('canvas_' + cfg.id);
      if (!canvas) return;
      try {
        renderChart(canvas, cfg);
      } catch (e) {
        console.warn('Chart render error [' + cfg.id + ']:', e);
      }
    });
  }

  function renderChart(canvas, cfg) {
    var type = cfg.type || 'bar';

    // Chart.js 3+ : 'horizontalBar' → 'bar' avec indexAxis:'y'
    var indexAxis = 'x';
    if (type === 'horizontalBar') {
      type = 'bar';
      indexAxis = 'y';
    }

    // Tronque les labels longs
    var labels = (cfg.labels || []).map(function (l) {
      var s = String(l || '');
      return s.length > 20 ? s.substring(0, 18) + '…' : s;
    });

    new Chart(canvas, {
      type: type,
      data: {
        labels: labels,
        datasets: cfg.datasets || [],
      },
      options: {
        indexAxis: indexAxis,
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: {
            position: 'top',
            labels: { font: { size: 12 }, color: '#374151' },
          },
          tooltip: {
            callbacks: {
              label: function (ctx) {
                var v = ctx.raw;
                // Ajoute unité si c'est un graphique PPH
                if ((cfg.id || '').includes('pph')) {
                  return ' ' + v + ' pcs/h';
                }
                if ((cfg.id || '').includes('ct')) {
                  return ' ' + v + ' s';
                }
                return ' ' + v;
              },
            },
          },
        },
        scales: {
          x: {
            grid: { color: 'rgba(0,0,0,0.05)' },
            ticks: { color: '#6B7280', font: { size: 11 } },
          },
          y: {
            grid: { color: 'rgba(0,0,0,0.05)' },
            ticks: { color: '#6B7280', font: { size: 11 } },
          },
        },
      },
    });
  }

  // ── Recherche dans le tableau ──────────────────────────────────────────────
  function initSearch() {
    var input = document.getElementById('searchProcess');
    if (!input) return;
    input.addEventListener('input', function () {
      filterActiveHall(input.value);
    });
  }

  // ── Onglets Hall 1 / Hall 2 ───────────────────────────────────────────────
  function initSheetTabs() {
    var tabs = document.querySelectorAll('.hall-tab');
    if (!tabs.length) return;

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        // Désactive tous les onglets et cache tous les tableaux
        tabs.forEach(function (t) { t.classList.remove('active'); });
        document.querySelectorAll('.hall-table-wrap').forEach(function (w) {
          w.classList.add('hall-hidden');
        });

        // Active l'onglet cliqué et son tableau
        tab.classList.add('active');
        var hallNum = tab.getAttribute('data-hall');
        var wrap = document.getElementById('hall_' + hallNum);
        if (wrap) wrap.classList.remove('hall-hidden');

        // Met à jour le compteur dans la toolbar
        var rows = wrap ? wrap.querySelectorAll('.sap-row') : [];
        var badge = document.getElementById('tableCount');
        if (badge) badge.textContent = rowLabel(rows.length);

        // Réinitialise la recherche
        var searchInput = document.getElementById('searchProcess');
        if (searchInput) { searchInput.value = ''; filterActiveHall(''); }
      });
    });

    // Initialise le compteur pour le premier onglet
    var firstWrap = document.querySelector('.hall-table-wrap:not(.hall-hidden)');
    if (firstWrap) {
      var rows = firstWrap.querySelectorAll('.sap-row');
      var badge = document.getElementById('tableCount');
      if (badge) badge.textContent = rowLabel(rows.length);
    }
  }

  function filterActiveHall(query) {
    var q = (query || '').toLowerCase().trim();
    var activeWrap = document.querySelector('.hall-table-wrap:not(.hall-hidden)');
    if (!activeWrap) {
      // Fallback : tableau sans onglets
      activeWrap = document.querySelector('.sap-table-wrapper');
    }
    if (!activeWrap) return;

    var rows = activeWrap.querySelectorAll('.sap-row');
    var count = 0;
    rows.forEach(function (row) {
      var process = row.getAttribute('data-process') || '';
      var cc      = row.getAttribute('data-cc') || '';
      var match   = !q || process.includes(q) || cc.includes(q);
      row.classList.toggle('hidden', !match);
      if (match) count++;
    });

    var badge = document.getElementById('tableCount');
    if (badge) badge.textContent = rowLabel(count);
  }

  // ── Exports ────────────────────────────────────────────────────────────────
  function initExports() {
    // PDF via html2pdf.js (CDN chargé dans base.html.twig)
    var btnPdf = document.getElementById('exportPdf');
    if (btnPdf) {
      btnPdf.addEventListener('click', function () {
        if (typeof html2pdf === 'undefined') {
          alert(t.exportPdfUnavailable);
          return;
        }
        var el = document.getElementById('dashboardCapture');
        html2pdf().set({
          margin: 8,
          filename: 'dashboard-lear.pdf',
          image: { type: 'jpeg', quality: 0.95 },
          html2canvas: { scale: 2, useCORS: true },
          jsPDF: { unit: 'mm', format: 'a3', orientation: 'landscape' },
        }).from(el).save();
      });
    }

    // PNG via html2canvas
    var btnPng = document.getElementById('exportPng');
    if (btnPng) {
      btnPng.addEventListener('click', function () {
        if (typeof html2canvas === 'undefined') {
          alert(t.exportPngUnavailable);
          return;
        }
        html2canvas(document.getElementById('dashboardCapture'), { scale: 2, useCORS: true })
          .then(function (canvas) {
            var a = document.createElement('a');
            a.download = 'dashboard-lear.png';
            a.href = canvas.toDataURL('image/png');
            a.click();
          });
      });
    }

    // Excel — télécharge le tableau visible en CSV
    var btnXls = document.getElementById('exportExcel');
    if (btnXls) {
      btnXls.addEventListener('click', function () {
        exportTableCsv();
      });
    }
  }

  function exportTableCsv() {
    var table = document.getElementById('processTable');
    if (!table) return;

    var rows = [];
    // En-têtes
    var ths = table.querySelectorAll('thead th');
    rows.push(Array.from(ths).map(function (th) {
      return '"' + th.textContent.trim().replace(/"/g, '""') + '"';
    }).join(';'));

    // Lignes visibles
    table.querySelectorAll('#processTableBody .sap-row').forEach(function (tr) {
      if (tr.classList.contains('hidden')) return;
      var cells = Array.from(tr.querySelectorAll('td')).map(function (td) {
        return '"' + td.textContent.trim().replace(/"/g, '""') + '"';
      });
      rows.push(cells.join(';'));
    });

    var csv  = '\uFEFF' + rows.join('\r\n'); // BOM UTF-8 pour Excel
    var blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    var url  = URL.createObjectURL(blob);
    var a    = document.createElement('a');
    a.href = url;
    a.download = 'production-lear.csv';
    a.click();
    URL.revokeObjectURL(url);
  }

})();

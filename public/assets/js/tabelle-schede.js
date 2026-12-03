/**
 * Tabelle a schede sul telefono (design-system.css, sezione 23).
 *
 * Copia il testo di ogni <th> nel data-label delle celle della stessa
 * colonna e aggiunge .table-schede: sotto i 576 px il CSS nasconde il thead
 * e mostra ogni riga come una scheda con l'etichetta sopra ogni valore.
 *
 * Vale per ogni table.table con un thead. Opt-out con data-no-schede sulla
 * tabella (o su un contenitore): calendari, griglie, documentazione API.
 * Le celle con colspan (righe vuote, totali) restano senza etichetta.
 *
 * Caricato da tutti i layout (gestionale, area soci, mini-sito, ospite).
 * window.tabelleSchede(radice) riapplica dopo un aggiornamento via AJAX.
 */
(function () {
    'use strict';

    function etichette(tabella) {
        var thead = tabella.tHead;
        if (!thead || thead.rows.length === 0) {
            return null;
        }
        var testi = [];
        var riga = thead.rows[thead.rows.length - 1];
        for (var i = 0; i < riga.cells.length; i++) {
            var cella = riga.cells[i];
            var testo = (cella.getAttribute('data-label') || cella.textContent || '').replace(/\s+/g, ' ').trim();
            for (var s = 0; s < (cella.colSpan || 1); s++) {
                testi.push(testo);
            }
        }
        return testi;
    }

    function aSchede(tabella) {
        if (tabella.closest('[data-no-schede]')) {
            return;
        }
        var testi = etichette(tabella);
        if (!testi) {
            return;
        }
        tabella.classList.add('table-schede');

        var gruppi = Array.prototype.slice.call(tabella.tBodies);
        if (tabella.tFoot) {
            gruppi.push(tabella.tFoot);
        }
        gruppi.forEach(function (gruppo) {
            Array.prototype.forEach.call(gruppo.rows, function (tr) {
                var colonna = 0;
                Array.prototype.forEach.call(tr.cells, function (td) {
                    var span = td.colSpan || 1;
                    if (span === 1 && td.tagName === 'TD' && !td.hasAttribute('data-label')) {
                        td.setAttribute('data-label', testi[colonna] || '');
                    }
                    colonna += span;
                });
            });
        });
    }

    function applica(radice) {
        var tabelle = (radice || document).querySelectorAll('table.table');
        Array.prototype.forEach.call(tabelle, aSchede);
    }

    window.tabelleSchede = applica;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { applica(); });
    } else {
        applica();
    }
})();

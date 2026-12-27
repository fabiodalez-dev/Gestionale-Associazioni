// Editor della tessera formato carta (issue #209). Lavora in millimetri e manda
// al server un JSON che lì viene ricontrollato tutto. I conti sui testi sono gli
// stessi di ImpaginaTessera.php, con lo stesso font: vanno cambiati insieme.
(function () {
    'use strict';

    var radice = document.getElementById('editorTessera');
    if (!radice) return;
    var $ = function (id) { return document.getElementById(id); };
    var dati = window.datiEditorTessera;
    var L = dati.larghezza, A = dati.altezza;
    var MM_PUNTO = 25.4 / 72;
    var SICUREZZA = 3; // mm dal bordo in cui è meglio non mettere niente
    var carta = $('carta'), livello = $('elementiCarta');
    var FACCE = { fronte: 'Fronte', retro: 'Retro' };
    var NOMI = { testo: 'Testo', logo: 'Logo', foto: 'Foto del socio', qr: 'QR di verifica', forma: 'Riquadro' };

    var disegno, faccia = 'fronte', scelto = null, versione = dati.versione;
    var scala = 4, zoom = 1, prossimoId = 1, nodi = {}, storia = [], posto = -1, salvato = '';

    // ---- Dati ----
    function copia(x) { return JSON.parse(JSON.stringify(x)); }
    function tondo(n) { return Math.round(n * 100) / 100; }
    function limita(n, min, max) { return Math.min(max, Math.max(min, n)); }
    function conId(d) {
        ['fronte', 'retro'].forEach(function (f) { if (d[f]) d[f].elementi.forEach(function (e) { e.id = prossimoId++; }); });
        return d;
    }
    function senzaId() { return JSON.stringify(disegno, function (k, v) { return k === 'id' ? undefined : v; }); }
    function lato() { return disegno[faccia]; }
    function trova(id) { return lato().elementi.filter(function (e) { return e.id === id; })[0] || null; }
    function eTesto(e) { return e.tipo === 'campo' || e.tipo === 'testo'; }
    function valori() { return dati.esempi[$('esempio').value].valori; }
    function nome(e) {
        if (e.tipo === 'campo') return dati.campi[e.campo];
        if (e.tipo === 'testo') return 'Testo «' + unaRiga(e.testo).slice(0, 24) + '»';
        if (e.tipo === 'forma' && Math.min(e.w, e.h) <= 1) return 'Linea';
        return NOMI[e.tipo];
    }
    function di(testo) { $('annuncio').textContent = testo; }

    // ---- Testi (come ImpaginaTessera.php) ----
    var metro = $('metro'), misure = {};
    function larghezza(testo, punti, grassetto) {
        if (testo === '') return 0;
        var chiave = (grassetto ? 'b' : 'n') + testo;
        if (misure[chiave] === undefined) {
            metro.style.fontWeight = grassetto ? 'bold' : 'normal';
            metro.textContent = testo;
            misure[chiave] = metro.getBoundingClientRect().width / 100;
        }
        return misure[chiave] * punti * MM_PUNTO;
    }
    function unaRiga(t) { return String(t).replace(/\s+/g, ' ').trim(); }
    function puntiPer(testo, punti, w, g) {
        var larga = larghezza(testo, punti, g);
        return larga <= w ? punti : Math.max(dati.puntiMinimi, Math.floor(punti * w / larga * 10) / 10);
    }
    function taglia(testo, punti, w, g) {
        if (larghezza(testo, punti, g) <= w) return testo;
        var c = Array.from(testo);
        while (c.length && larghezza(c.join('') + '…', punti, g) > w) c.pop();
        return c.join('').trimEnd() + '…';
    }
    function impagina(e) {
        var punti = e.dimensione, righe = [];
        function pronta(t) { return e.maiuscolo ? unaRiga(t).toLocaleUpperCase('it-IT') : unaRiga(t); }
        if (e.tipo === 'campo') {
            var valore = unaRiga(valori()[e.campo] || '');
            if (valore !== '') righe = [pronta((e.prefisso || '') + ' ' + valore)];
            righe.forEach(function (r) { punti = puntiPer(r, punti, e.w, e.grassetto); });
        } else {
            var paragrafi = e.testo.split('\n').map(pronta);
            paragrafi.join(' ').split(' ').forEach(function (p) { punti = puntiPer(p, punti, e.w, e.grassetto); });
            paragrafi.forEach(function (paragrafo) {
                var riga = '';
                paragrafo.split(' ').forEach(function (parola) {
                    var prova = riga === '' ? parola : riga + ' ' + parola;
                    if (riga !== '' && larghezza(prova, punti, e.grassetto) > e.w) { righe.push(riga); riga = parola; } else riga = prova;
                });
                righe.push(riga);
            });
        }
        var pronte = righe.map(function (r) { return taglia(r, punti, e.w, e.grassetto); });
        return { punti: punti, righe: pronte, tagliato: pronte.join('') !== righe.join('') };
    }
    function altezza(e) {
        if (e.tipo === 'qr') return e.w;
        if (!eTesto(e)) return e.h;
        var i = impagina(e);
        return Math.max(1, i.righe.length) * i.punti * dati.interlinea * MM_PUNTO;
    }

    // ---- Disegno sullo schermo ----
    // Gli stili si scrivono da qui (CSSOM), mai come attributi nell'HTML
    function mm(n) { return (n * scala) + 'px'; }
    function immagine(src, modo) {
        var i = document.createElement('img');
        i.src = src; i.alt = ''; i.draggable = false; i.className = 'dt-' + modo;
        return i;
    }
    function contenuto(e, dentro) {
        dentro.textContent = '';
        dentro.className = 'dt-dentro';
        dentro.style.backgroundColor = '';
        if (eTesto(e)) {
            var t = impagina(e), px = t.punti * MM_PUNTO * scala;
            dentro.style.color = e.colore;
            dentro.style.fontSize = px + 'px';
            dentro.style.lineHeight = (px * dati.interlinea) + 'px';
            dentro.style.fontWeight = e.grassetto ? 'bold' : 'normal';
            dentro.style.textAlign = e.allinea;
            t.righe.forEach(function (r) { var d = document.createElement('div'); d.className = 'dt-riga'; d.textContent = r || '\u00a0'; dentro.appendChild(d); });
            if (!t.righe.length) { dentro.classList.add('dt-vuoto'); dentro.textContent = '(vuoto)'; }
        } else if (e.tipo === 'forma') {
            dentro.style.backgroundColor = e.colore;
        } else if (e.tipo === 'qr') {
            dentro.appendChild(immagine(dati.qr, 'pieno'));
        } else if (e.tipo === 'logo' && dati.logo) {
            dentro.appendChild(immagine(dati.logo, 'pieno'));
        } else {
            var manca = e.tipo === 'logo' || !dati.esempi[$('esempio').value].foto;
            dentro.classList.add(manca ? 'dt-manca' : 'dt-foto');
            dentro.textContent = e.tipo === 'logo' ? 'Logo' : 'Foto';
        }
    }
    function maniglie(e) {
        if (e.id !== scelto || e.bloccato) return [];
        return eTesto(e) ? ['o', 'e'] : ['no', 'ne', 'so', 'se'];
    }
    function disegnaElemento(e, ordine) {
        var n = nodi[e.id];
        if (!n) {
            n = nodi[e.id] = document.createElement('div');
            n.dataset.id = e.id;
            n.tabIndex = 0;
            n.setAttribute('role', 'button');
            n.setAttribute('aria-describedby', 'aiutoTastiera');
            n.appendChild(document.createElement('div'));
            livello.appendChild(n);
        }
        var h = altezza(e);
        n.className = 'dt-elemento' + (e.id === scelto ? ' is-scelto' : '') + (e.bloccato ? ' is-bloccato' : '');
        n.style.left = mm(e.x); n.style.top = mm(e.y); n.style.width = mm(e.w); n.style.height = mm(h);
        n.style.zIndex = ordine + 1;
        n.setAttribute('aria-pressed', e.id === scelto ? 'true' : 'false');
        n.setAttribute('aria-label', nome(e) + ', ' + testoMm(e.x) + ' da sinistra, ' + testoMm(e.y) + ' dall\'alto' + (e.bloccato ? ', bloccato' : ''));
        contenuto(e, n.firstChild);
        var volute = maniglie(e).join();
        if (n.dataset.maniglie !== volute) {
            n.dataset.maniglie = volute;
            while (n.children.length > 1) n.removeChild(n.lastChild);
            maniglie(e).forEach(function (m) {
                var s = document.createElement('span');
                s.className = 'dt-maniglia dt-' + m; s.dataset.maniglia = m; s.setAttribute('aria-hidden', 'true');
                n.appendChild(s);
            });
        }
    }
    function testoMm(n) { return String(tondo(n)).replace('.', ',') + ' mm'; }
    function disegnaCarta() {
        carta.style.width = mm(L); carta.style.height = mm(A);
        carta.style.backgroundColor = lato().colore;
        carta.style.setProperty('--mm', scala + 'px');
        var fondo = $('sfondoCarta'), sfondo = dati.sfondi[lato().immagine || ''];
        fondo.hidden = !sfondo;
        if (sfondo && fondo.getAttribute('src') !== sfondo.url) fondo.src = sfondo.url;
        var ids = {};
        lato().elementi.forEach(function (e, i) { ids[e.id] = true; disegnaElemento(e, i); });
        Object.keys(nodi).forEach(function (id) { if (!ids[id]) { nodi[id].remove(); delete nodi[id]; } });
        disegnaRighelli();
    }
    var righelliPer = 0;
    function disegnaRighelli() {
        if (righelliPer === scala) return;
        righelliPer = scala;
        [['righelloX', L, 'left'], ['righelloY', A, 'top']].forEach(function (r) {
            var box = $(r[0]);
            box.textContent = '';
            box.style[r[2] === 'left' ? 'width' : 'height'] = mm(r[1]);
            for (var i = 0; i <= r[1]; i += 10) {
                var s = document.createElement('span');
                s.textContent = i; s.style[r[2]] = mm(i);
                box.appendChild(s);
            }
        });
    }

    // ---- Pannello ----
    var campi = radice.querySelectorAll('[data-prop]');
    var mostrato = null; // lato ed elemento a cui si riferiscono i valori nei campi
    function pannello() {
        // Il campo in cui si scrive non si tocca, ma solo finché parla dello stesso elemento
        var chiave = faccia + ':' + scelto, scrive = mostrato === chiave ? document.activeElement : null;
        mostrato = chiave;
        var e = scelto === null ? null : trova(scelto);
        $('nessunoScelto').hidden = !!e;
        $('proprieta').hidden = !e;
        if (e) {
            $('nomeScelto').textContent = nome(e);
            radice.querySelectorAll('[data-per]').forEach(function (b) { b.hidden = b.dataset.per.split(' ').indexOf(e.tipo) < 0; });
            campi.forEach(function (c) {
                var p = c.dataset.prop, limiti = limitiDi(e, p);
                if (limiti) { c.min = limiti[0]; c.max = limiti[1]; c.disabled = e.bloccato && p !== 'dimensione'; }
                if (c === scrive) return;
                if (c.type === 'checkbox') c.checked = !!e[p];
                else if (e[p] !== undefined) c.value = e[p];
            });
            $('blocca').setAttribute('aria-pressed', e.bloccato ? 'true' : 'false');
            $('bloccaTesto').textContent = e.bloccato ? 'Sblocca' : 'Blocca';
            $('elimina').disabled = e.bloccato;
            var i = lato().elementi.indexOf(e);
            $('avanti').disabled = i === lato().elementi.length - 1;
            $('indietro').disabled = i === 0;
        }
        elenco();
        if ($('coloreSfondo') !== scrive) $('coloreSfondo').value = lato().colore;
        $('togliSfondo').hidden = !lato().immagine;
        ['fronte', 'retro'].forEach(function (f) {
            var b = radice.querySelector('[data-faccia="' + f + '"]');
            b.classList.toggle('active', f === faccia);
            b.setAttribute('aria-pressed', f === faccia ? 'true' : 'false');
        });
        radice.querySelector('[data-faccia="retro"]').hidden = !disegno.retro;
        $('aggiungiRetro').hidden = !!disegno.retro;
        $('togliRetro').hidden = !disegno.retro;
        $('annulla').disabled = posto <= 0;
        $('ripeti').disabled = posto >= storia.length - 1;
        avvisi();
    }
    /** I livelli, dal più avanti al più indietro. */
    function elenco() {
        var ul = $('livelli'), attivo = document.activeElement && document.activeElement.dataset.livello;
        ul.textContent = '';
        lato().elementi.slice().reverse().forEach(function (e) {
            var li = document.createElement('li'), b = document.createElement('button');
            b.type = 'button'; b.dataset.livello = e.id;
            b.className = 'dt-livello' + (e.id === scelto ? ' active' : '');
            b.setAttribute('aria-pressed', e.id === scelto ? 'true' : 'false');
            b.textContent = nome(e) + (e.bloccato ? ' (bloccato)' : '');
            li.appendChild(b); ul.appendChild(li);
            if (String(e.id) === attivo) b.focus();
        });
    }
    function avvisi() {
        var tutti = [], facce = ['fronte', 'retro'].filter(function (f) { return disegno[f]; });
        if (!facce.some(function (f) { return disegno[f].elementi.some(function (e) { return e.tipo === 'qr'; }); })) {
            tutti.push('Senza QR la tessera stampata non si legge allo scanner: check-in e verifica restano solo con il numero.');
        }
        var els = lato().elementi;
        els.forEach(function (e, i) {
            var h = altezza(e);
            if (e.tipo !== 'forma' && (e.x < SICUREZZA || e.y < SICUREZZA - 1 || e.x + e.w > L - SICUREZZA + 0.01 || e.y + h > A - SICUREZZA + 1)) {
                tutti.push(nome(e) + ': è troppo vicino al bordo e il taglio può toccarlo.');
            }
            if (eTesto(e) && impagina(e).tagliato) tutti.push(nome(e) + ': con questo esempio il testo non ci sta e si taglia. Allarga il riquadro, o usa nome e cognome su due righe.');
            if (e.tipo === 'logo' && !dati.logo) tutti.push('L\'associazione non ha un logo: caricalo in Configurazioni. Fino ad allora lo spazio resta vuoto.');
            if (e.tipo === 'qr' && els.slice(i + 1).some(function (a) { return a.x < e.x + e.w && a.x + a.w > e.x && a.y < e.y + h && a.y + altezza(a) > e.y; })) {
                tutti.push('Qualcosa copre il QR: potrebbe non leggersi.');
            }
        });
        var sfondo = dati.sfondi[lato().immagine || ''];
        if (sfondo && sfondo.avviso) tutti.push(sfondo.avviso);
        if (lato().immagine && !sfondo) tutti.push('L\'immagine di sfondo non c\'è più: caricala di nuovo o toglila.');
        var testo = tutti.join('\n'), box = $('avvisi');
        if (box.dataset.testo === testo) return;
        box.dataset.testo = testo;
        box.hidden = !tutti.length;
        box.textContent = '';
        tutti.forEach(function (t) { var d = document.createElement('li'); d.textContent = t; box.appendChild(d); });
    }
    function mostra() { disegnaCarta(); pannello(); }

    // ---- Storia ----
    var ultimaSpinta = { id: null, quando: 0 };
    function registra(chiave) {
        var stato = JSON.stringify(disegno);
        if (posto >= 0 && storia[posto] === stato) return;
        // Tante frecce di fila valgono un solo «Annulla»
        var unisci = chiave && ultimaSpinta.id === chiave && Date.now() - ultimaSpinta.quando < 800 && posto > 0 && posto === storia.length - 1;
        ultimaSpinta = { id: chiave || null, quando: Date.now() };
        if (unisci) storia[posto] = stato;
        else { storia = storia.slice(0, posto + 1).slice(-99); storia.push(stato); posto = storia.length - 1; }
        statoSalvataggio();
        pannello();
    }
    function vaiA(p) {
        if (p < 0 || p >= storia.length) return;
        posto = p;
        ultimaSpinta.id = null;
        disegno = JSON.parse(storia[p]);
        if (!disegno[faccia]) faccia = 'fronte';
        if (scelto !== null && !trova(scelto)) scelto = null;
        statoSalvataggio();
        var fuocoQui = radice.contains(document.activeElement);
        mostrato = null;
        mostra();
        // Se l'elemento con il fuoco è sparito, la tastiera resta nell'editor
        if (fuocoQui && !radice.contains(document.activeElement)) carta.focus();
    }
    function statoSalvataggio(testo) {
        var sporco = senzaId() !== salvato;
        $('statoSalvataggio').textContent = testo || (sporco ? 'Modifiche non salvate' : versione === 0 ? 'Mai salvato' : 'Salvato');
        return sporco;
    }

    // ---- Azioni ----
    function scegli(id, fuoco) {
        // Prima si chiude la modifica in corso nei campi: è dell'elemento di prima
        if (scelto !== id) { registra(); scelto = id; mostra(); }
        if (fuoco && nodi[id]) nodi[id].focus();
    }
    function limitiDi(e, p) {
        if (!dati.limiti[p]) return null;
        if (e.tipo === 'qr') {
            if (p === 'w') return [dati.qrMinimo, A];
            if (p === 'x') return [0, tondo(L - e.w)];
            if (p === 'y') return [0, tondo(A - e.w)];
        }
        return dati.limiti[p];
    }
    function metti(e, p, valore) {
        var l = limitiDi(e, p);
        e[p] = tondo(limita(valore, l[0], l[1]));
    }
    function stringiQr(e) { if (e.tipo === 'qr') { metti(e, 'x', e.x); metti(e, 'y', e.y); } }
    function aggiungi(tipo) {
        if (lato().elementi.length >= dati.maxElementi) { di('Hai raggiunto il massimo di ' + dati.maxElementi + ' elementi per lato.'); return; }
        var e;
        if (dati.campi[tipo]) e = { tipo: 'campo', campo: tipo, prefisso: '', x: 5, y: 5, w: 45, dimensione: 9, colore: '#222222', grassetto: false, maiuscolo: false, allinea: 'left' };
        else if (tipo === 'testo') e = { tipo: 'testo', testo: 'Scrivi qui', x: 5, y: 5, w: 45, dimensione: 8, colore: '#222222', grassetto: false, maiuscolo: false, allinea: 'left' };
        else if (tipo === 'qr') e = { tipo: 'qr', x: 63.6, y: 32, w: 18 };
        else if (tipo === 'linea') e = { tipo: 'forma', x: 5, y: 25, w: 40, h: 0.4, colore: '#003366' };
        else if (tipo === 'rettangolo') e = { tipo: 'forma', x: 5, y: 20, w: 30, h: 12, colore: '#cbd5e1' };
        else e = { tipo: tipo, x: 5, y: 5, w: tipo === 'foto' ? 16 : 14, h: tipo === 'foto' ? 20 : 10 };
        // Non proprio sopra un altro
        while (e.tipo !== 'qr' && lato().elementi.some(function (a) { return a.x === e.x && a.y === e.y; }) && e.y < 45) e.y += 5;
        e.bloccato = false;
        e.id = prossimoId++;
        lato().elementi.push(e);
        scelto = e.id;
        disegnaCarta();
        registra();
        nodi[e.id].focus();
        di(nome(e) + ' aggiunto.');
    }
    function elimina(e) {
        if (e.bloccato) { di('È bloccato: sbloccalo per eliminarlo.'); return; }
        lato().elementi.splice(lato().elementi.indexOf(e), 1);
        scelto = null;
        disegnaCarta();
        registra();
        di(nome(e) + ' eliminato. Con «Annulla» torna.');
        carta.focus();
    }
    function duplica(e) {
        if (lato().elementi.length >= dati.maxElementi) { di('Hai raggiunto il massimo di ' + dati.maxElementi + ' elementi per lato.'); return; }
        var n = copia(e);
        n.id = prossimoId++; n.bloccato = false;
        metti(n, 'x', e.x + 2); metti(n, 'y', e.y + 2);
        lato().elementi.push(n);
        scelto = n.id;
        disegnaCarta();
        registra();
        nodi[n.id].focus();
        di(nome(n) + ' duplicato.');
    }
    function ordina(e, passo) {
        var els = lato().elementi, i = els.indexOf(e), j = i + passo;
        if (j < 0 || j >= els.length) return;
        els.splice(j, 0, els.splice(i, 1)[0]);
        disegnaCarta();
        registra();
        di(nome(e) + (passo > 0 ? ' portato avanti.' : ' portato indietro.'));
    }
    function sceltoOra(azione) { return function () { var e = scelto === null ? null : trova(scelto); if (e) azione(e); }; }

    // ---- Trascinamento ----
    var presa = null;
    function guide(x, y) { $('guidaX').hidden = !x; $('guidaY').hidden = !y; }
    function aggancia(e, alt) {
        guide(false, false);
        if (!$('aggancio').checked || alt) return;
        e.x = Math.round(e.x); e.y = Math.round(e.y);
        var h = altezza(e), cx = Math.abs(presa.x + e.w / 2 - L / 2) < 0.6, cy = Math.abs(presa.y + h / 2 - A / 2) < 0.6;
        if (cx) e.x = L / 2 - e.w / 2;
        if (cy) e.y = A / 2 - h / 2;
        guide(cx, cy);
    }
    livello.addEventListener('pointerdown', function (ev) {
        var n = ev.target.closest('.dt-elemento');
        if (!n || ev.button > 0 || presa) return;
        var e = trova(+n.dataset.id), eraScelto = scelto === e.id;
        scegli(e.id);
        // Con il dito il primo tocco sceglie, così la pagina si può ancora scorrere
        if (e.bloccato || (ev.pointerType === 'touch' && !eraScelto)) return;
        presa = { id: e.id, puntatore: ev.pointerId, da: copia(e), alto: altezza(e), px: ev.clientX, py: ev.clientY, maniglia: ev.target.dataset.maniglia || null, x: e.x, y: e.y, mosso: false };
        try { n.setPointerCapture(ev.pointerId); } catch (errore) { /* eventi senza un puntatore vero */ }
    });
    livello.addEventListener('pointermove', function (ev) {
        if (!presa || ev.pointerId !== presa.puntatore) return;
        var e = trova(presa.id), dx = (ev.clientX - presa.px) / scala, dy = (ev.clientY - presa.py) / scala;
        if (!presa.mosso && Math.abs(ev.clientX - presa.px) + Math.abs(ev.clientY - presa.py) < 3) return;
        presa.mosso = true;
        if (presa.maniglia) ridimensiona(e, dx, dy, ev.altKey);
        else {
            e.x = presa.x = presa.da.x + dx; e.y = presa.y = presa.da.y + dy;
            aggancia(e, ev.altKey);
            metti(e, 'x', e.x); metti(e, 'y', e.y);
        }
        disegnaElemento(e, lato().elementi.indexOf(e));
        campi.forEach(function (c) { if (['x', 'y', 'w', 'h'].indexOf(c.dataset.prop) >= 0 && e[c.dataset.prop] !== undefined) c.value = e[c.dataset.prop]; });
    });
    function ridimensiona(e, dx, dy, alt) {
        var da = presa.da, m = presa.maniglia, griglia = $('aggancio').checked && !alt;
        var passo = function (n) { return griglia ? Math.round(n) : n; };
        var aOvest = m.indexOf('o') === m.length - 1, aNord = m.charAt(0) === 'n';
        var minimo = e.tipo === 'qr' ? dati.qrMinimo : (eTesto(e) ? 3 : 0.2);
        var destra = da.x + da.w, basso = da.y + presa.alto;
        var w = Math.max(minimo, aOvest ? destra - passo(da.x + dx) : passo(destra + dx) - da.x);
        if (e.tipo === 'qr') {
            // Resta quadrato e dentro la carta, con l'angolo opposto fermo
            w = Math.min(w, aOvest ? destra : L - da.x, aNord ? basso : A - da.y);
            e.w = tondo(w); e.x = tondo(aOvest ? destra - w : da.x); e.y = tondo(aNord ? basso - w : da.y);
            stringiQr(e);
            return;
        }
        metti(e, 'w', w);
        if (aOvest) metti(e, 'x', destra - e.w);
        if (!eTesto(e)) {
            metti(e, 'h', Math.max(0.2, aNord ? basso - passo(da.y + dy) : passo(basso + dy) - da.y));
            if (aNord) metti(e, 'y', basso - e.h);
        }
    }
    function lascia(ev) {
        if (!presa || ev.pointerId !== presa.puntatore) return;
        var e = trova(presa.id), mosso = presa.mosso;
        if (ev.type === 'pointercancel' && e) { ['x', 'y', 'w', 'h'].forEach(function (p) { if (presa.da[p] !== undefined) e[p] = presa.da[p]; }); mosso = false; }
        presa = null;
        guide(false, false);
        if (mosso) { registra(); di(nome(e) + ': ' + testoMm(e.x) + ' da sinistra, ' + testoMm(e.y) + ' dall\'alto.'); }
        mostra();
    }
    livello.addEventListener('pointerup', lascia);
    livello.addEventListener('pointercancel', lascia);
    carta.addEventListener('pointerdown', function (ev) { if (!ev.target.closest('.dt-elemento') && scelto !== null) scegli(null); });
    livello.addEventListener('focusin', function (ev) { var n = ev.target.closest('.dt-elemento'); if (n && !presa) scegli(+n.dataset.id); });

    // ---- Tastiera ----
    livello.addEventListener('keydown', function (ev) {
        var n = ev.target.closest('.dt-elemento'), e = n && trova(+n.dataset.id);
        if (!e || ev.ctrlKey || ev.metaKey) return;
        var frecce = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[ev.key];
        if (frecce) {
            ev.preventDefault();
            if (e.bloccato) { di('È bloccato: sbloccalo per spostarlo.'); return; }
            var passo = ev.shiftKey ? 5 : 0.5;
            metti(e, 'x', e.x + frecce[0] * passo); metti(e, 'y', e.y + frecce[1] * passo);
            disegnaCarta();
            registra('freccia' + e.id);
            di(testoMm(e.x) + ' da sinistra, ' + testoMm(e.y) + ' dall\'alto');
        } else if (ev.key === 'Delete' || ev.key === 'Backspace') {
            ev.preventDefault();
            elimina(e);
        } else if (ev.key === 'Enter' || ev.key === ' ') {
            ev.preventDefault();
            radice.querySelector('[data-prop="x"]').focus();
        } else if (ev.key === 'Escape') {
            scelto = null;
            mostra();
            carta.focus();
        }
    });
    radice.addEventListener('keydown', function (ev) {
        if (!(ev.ctrlKey || ev.metaKey)) return;
        var tasto = ev.key.toLowerCase();
        // Nei campi di testo «Annulla» resta quello del browser
        if (/^(z|y)$/.test(tasto) && ev.target.matches('textarea, input[type="text"], input[type="number"]')) return;
        if (tasto === 'z') { ev.preventDefault(); vaiA(posto + (ev.shiftKey ? 1 : -1)); }
        else if (tasto === 'y') { ev.preventDefault(); vaiA(posto + 1); }
        else if (tasto === 'd' && scelto !== null && ev.target.closest('.dt-elemento')) { ev.preventDefault(); duplica(trova(scelto)); }
        else if (tasto === 's') { ev.preventDefault(); salva(false); }
    });

    // ---- Collegamenti del pannello ----
    campi.forEach(function (c) {
        var p = c.dataset.prop;
        c.addEventListener('input', function () {
            var e = scelto === null ? null : trova(scelto);
            if (!e) return;
            if (c.type === 'checkbox') e[p] = c.checked;
            else if (dati.limiti[p]) {
                var n = parseFloat(c.value.replace(',', '.'));
                if (isNaN(n)) return;
                metti(e, p, n);
                if (p === 'dimensione') e[p] = Math.round(e[p] * 10) / 10;
                if (p === 'w') stringiQr(e);
            } else e[p] = c.value;
            disegnaCarta();
            avvisi();
        });
        c.addEventListener('change', function () {
            var e = scelto === null ? null : trova(scelto);
            if (!e) return;
            // Il valore scritto torna nei limiti anche nel campo
            if (dati.limiti[p]) c.value = e[p];
            registra();
        });
    });
    radice.querySelectorAll('[data-aggiungi]').forEach(function (b) { b.addEventListener('click', function () { aggiungi(b.dataset.aggiungi); }); });
    $('livelli').addEventListener('click', function (ev) { var b = ev.target.closest('[data-livello]'); if (b) scegli(+b.dataset.livello); });
    $('avanti').addEventListener('click', sceltoOra(function (e) { ordina(e, 1); }));
    $('indietro').addEventListener('click', sceltoOra(function (e) { ordina(e, -1); }));
    $('duplica').addEventListener('click', sceltoOra(duplica));
    $('elimina').addEventListener('click', sceltoOra(elimina));
    $('blocca').addEventListener('click', sceltoOra(function (e) { e.bloccato = !e.bloccato; disegnaCarta(); registra(); di(nome(e) + (e.bloccato ? ' bloccato.' : ' sbloccato.')); }));
    $('annulla').addEventListener('click', function () { vaiA(posto - 1); });
    $('ripeti').addEventListener('click', function () { vaiA(posto + 1); });
    radice.querySelectorAll('[data-faccia]').forEach(function (b) {
        b.addEventListener('click', function () { faccia = b.dataset.faccia; scelto = null; mostra(); di(FACCE[faccia]); });
    });
    $('aggiungiRetro').addEventListener('click', function () {
        disegno.retro = { colore: '#ffffff', immagine: null, elementi: [] };
        faccia = 'retro'; scelto = null;
        disegnaCarta(); registra();
        di('Retro aggiunto.');
    });
    $('togliRetro').addEventListener('click', function () {
        disegno.retro = null;
        faccia = 'fronte'; scelto = null;
        disegnaCarta(); registra();
        di('Retro tolto. Con «Annulla» torna.');
    });
    radice.querySelectorAll('[data-disposizione]').forEach(function (b) {
        b.addEventListener('click', function () {
            var nuovo = copia(dati.disposizioni[b.dataset.disposizione]);
            // La grafica già caricata resta
            nuovo.immagine = disegno.fronte.immagine;
            nuovo.elementi.forEach(function (e) { e.id = prossimoId++; });
            disegno.fronte = nuovo;
            faccia = 'fronte'; scelto = null;
            disegnaCarta(); registra();
            di('Disposizione applicata al fronte. Con «Annulla» torni a prima.');
        });
    });
    $('esempio').addEventListener('change', mostra);
    $('griglia').addEventListener('change', function () { carta.classList.toggle('con-griglia', this.checked); });

    // ---- Sfondo ----
    $('coloreSfondo').addEventListener('input', function () { lato().colore = this.value; disegnaCarta(); });
    $('coloreSfondo').addEventListener('change', function () { registra(); });
    $('togliSfondo').addEventListener('click', function () { lato().immagine = null; disegnaCarta(); registra(); });
    $('fileSfondo').addEventListener('change', function () {
        var campo = this;
        if (!campo.files.length) return;
        var corpo = new FormData(), dove = faccia;
        corpo.append('immagine', campo.files[0]);
        campo.disabled = true;
        errore('');
        invia(dati.carica, corpo).then(function (r) {
            dati.sfondi[r.nome] = { url: r.url, avviso: r.avviso };
            if (disegno[dove]) disegno[dove].immagine = r.nome;
            disegnaCarta(); registra();
            di('Immagine di sfondo caricata.');
        }).catch(function (e) { errore(e.message); }).then(function () { campo.disabled = false; campo.value = ''; });
    });

    // ---- Salvataggio ----
    function errore(testo) { $('errore').hidden = !testo; $('erroreTesto').textContent = testo; $('conflitto').hidden = true; }
    var RISPOSTE = {
        403: 'Non hai più il permesso di modificare questa tessera.',
        404: 'Questo modello non c\'è più: forse è stato eliminato.',
        413: 'Il file è troppo pesante per questo server.',
        419: 'La sessione è scaduta. Accedi di nuovo in un\'altra scheda, poi ricarica questa: le modifiche non salvate si perdono.',
        429: 'Troppe richieste di fila: aspetta un minuto e riprova.'
    };
    function invia(url, corpo) {
        return fetch(url, { method: 'POST', body: corpo, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': radice.dataset.token }, credentials: 'same-origin' }).then(function (r) {
            return r.json().catch(function () { return null; }).then(function (j) {
                if (r.ok && j) return j;
                // Solo la validazione e il conflitto rispondono in JSON, il resto è una
                // pagina HTML. Un 200 senza JSON è il login: la sessione è finita
                var primo = j && r.status < 500 && (j.errors ? Object.values(j.errors)[0][0] : j.message);
                var e = new Error(primo || (r.ok ? RISPOSTE[419] : RISPOSTE[r.status]) || 'Qualcosa non ha funzionato. Riprova.');
                e.stato = r.status; e.versione = j && j.versione;
                throw e;
            });
        }, function () { throw new Error('Non riesco a contattare il server. Controlla la connessione e riprova.'); });
    }
    var inCorso = false, versioneAltrui = null, attivaDopo = false;
    function salva(attiva) {
        if (inCorso) return;
        inCorso = true;
        var testo = senzaId(), corpo = new FormData();
        corpo.append('_method', 'PUT');
        corpo.append('disegno', testo);
        corpo.append('versione', versione);
        corpo.append('attiva', attiva ? '1' : '0');
        $('salva').disabled = $('usa').disabled = true;
        errore('');
        statoSalvataggio('Salvataggio…');
        invia(dati.salva, corpo).then(function (r) {
            versione = r.versione;
            salvato = testo;
            if (attiva) { $('statoUso').textContent = 'In uso'; $('statoUso').className = 'badge bg-success'; $('moduloClassica').hidden = false; }
            statoSalvataggio();
            di(r.message);
            $('esito').textContent = r.message;
        }).catch(function (e) {
            statoSalvataggio();
            errore(e.message);
            if (e.stato === 409) { versioneAltrui = e.versione; attivaDopo = attiva; $('conflitto').hidden = false; }
        }).then(function () { inCorso = false; $('salva').disabled = $('usa').disabled = false; });
    }
    $('salva').addEventListener('click', function () { salva(false); });
    $('usa').addEventListener('click', function () { salva(true); });
    $('salvaComunque').addEventListener('click', function () { versione = versioneAltrui; salva(attivaDopo); });
    $('ricarica').addEventListener('click', function () { salvato = senzaId(); window.location.reload(); });
    window.addEventListener('beforeunload', function (ev) { if (senzaId() !== salvato) ev.preventDefault(); });

    radice.querySelectorAll('[data-anteprima]').forEach(function (b) {
        b.addEventListener('click', function () {
            $('anteprimaDisegno').value = senzaId();
            $('anteprimaEsempio').value = $('esempio').value;
            $('anteprimaFormato').value = b.dataset.anteprima;
            $('moduloAnteprima').submit();
        });
    });

    // ---- Zoom ----
    function adatta() {
        var spazio = $('banco').clientWidth - 40; // il righello a sinistra e un po' d'aria
        scala = Math.max(2, limita(spazio / L, 2, 9) * zoom);
        $('zoomValore').textContent = Math.round(zoom * 100) + '%';
        $('zoomMeno').disabled = zoom <= 0.5;
        $('zoomPiu').disabled = zoom >= 4;
        disegnaCarta();
    }
    $('zoomPiu').addEventListener('click', function () { zoom = Math.min(4, zoom + 0.25); adatta(); });
    $('zoomMeno').addEventListener('click', function () { zoom = Math.max(0.5, zoom - 0.25); adatta(); });
    $('zoomAdatta').addEventListener('click', function () { zoom = 1; adatta(); });
    window.addEventListener('resize', adatta);

    // ---- Avvio ----
    disegno = conId(dati.disegno);
    salvato = senzaId();
    storia = [JSON.stringify(disegno)];
    posto = 0;
    adatta();
    pannello();
    statoSalvataggio();
    // Le misure dei testi valgono solo con il font della stampa
    if (document.fonts && document.fonts.load) {
        Promise.all(['', 'bold '].map(function (p) { return document.fonts.load(p + '20px "Tessera DejaVu"'); })).then(function () { misure = {}; mostra(); }, function () { errore('Il font della stampa non si è caricato: le misure dei testi possono cambiare. Ricarica la pagina.'); });
    }
    radice.dataset.pronto = '1';
})();

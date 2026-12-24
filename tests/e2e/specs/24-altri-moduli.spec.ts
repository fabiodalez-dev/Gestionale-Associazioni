import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * Due form nella stessa pagina: chi ne salva uno viene avvisato se l'altro ha
 * modifiche non salvate. Lo script da solo, su una pagina minima.
 */
const SCRIPT = readFileSync(join(process.cwd(), 'public/assets/js/azioni-dichiarative.js'), 'utf8');

const PAGINA = `<!DOCTYPE html><html><body>
<form id="uno" data-altri-moduli="Perdi il secondo?">
  <input name="nome" value="Lotteria">
  <select name="tipo"><option>A</option><option selected>B</option></select>
  <select name="raccolta"><option>Nessuna</option><option>Festa</option></select>
  <button>Salva uno</button>
</form>
<form id="due" data-altri-moduli="Perdi il primo?"><input name="dal" value=""><button>Salva due</button></form>
</body></html>`;

test('salvare un modulo avvisa se l\'altro ha modifiche non salvate', async ({ page }) => {
    await page.setContent(PAGINA);
    await page.addScriptTag({ content: SCRIPT });
    await page.evaluate(() => {
        const w = window as unknown as { inviati: string[] };
        w.inviati = [];
        document.addEventListener('submit', (e) => {
            e.preventDefault();
            w.inviati.push((e.target as HTMLFormElement).id);
        });
    });
    const inviati = () => page.evaluate(() => (window as unknown as { inviati: string[] }).inviati);
    const domande: string[] = [];
    let risposta = false;
    page.on('dialog', async (d) => {
        domande.push(d.message());
        await (risposta ? d.accept() : d.dismiss());
    });

    // Nessuna modifica, o solo nel modulo che si salva: nessuna domanda
    await page.locator('#due input').fill('1');
    await page.getByText('Salva due').click();
    expect(await inviati()).toEqual(['due']);
    expect(domande).toEqual([]);

    // L'altro modulo ha modifiche: si può tornare indietro o andare avanti
    await page.getByText('Salva uno').click();
    expect(await inviati()).toEqual(['due']);
    expect(domande).toEqual(['Perdi il secondo?']);
    risposta = true;
    await page.getByText('Salva uno').click();
    expect(await inviati()).toEqual(['due', 'uno']);

    // Conta anche una scelta cambiata in un elenco
    await page.locator('select[name=raccolta]').selectOption('Festa');
    await page.getByText('Salva due').click();
    expect(domande.at(-1)).toBe('Perdi il primo?');
});

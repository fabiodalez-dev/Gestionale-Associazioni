import { expect, test, type Locator, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/** Editor della tessera formato carta (#209): trascinamento, tastiera, annulla, salvataggio, anteprima. */

async function apriEditor(page: Page): Promise<void> {
    await loginAdmin(page);
    await page.goto('/tessere/templates');
    await page.getByRole('button', { name: 'Disegna la tessera' }).click();
    await expect(page).toHaveURL(/\/tessere\/templates\/[^/]+\/disegno$/);
    await expect(page.locator('#editorTessera')).toHaveAttribute('data-pronto', '1');
    // Si parte sempre dalla stessa disposizione, anche se la bozza è di una prova precedente
    await page.locator('[data-disposizione="classica"]').click();
}

const elemento = (page: Page, nome: string): Locator => page.locator('#elementiCarta').getByRole('button', { name: new RegExp(`^${nome},`) });
const numero = async (page: Page, etichetta: string): Promise<number> => Number(await page.getByLabel(etichetta).inputValue());

async function trascina(page: Page, da: Locator, dx: number, dy: number): Promise<void> {
    await da.scrollIntoViewIfNeeded();
    const box = await da.boundingBox();
    if (!box) throw new Error('Elemento non visibile');
    const x = box.x + box.width / 2;
    const y = box.y + box.height / 2;
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x + dx / 2, y + dy / 2, { steps: 4 });
    await page.mouse.move(x + dx, y + dy, { steps: 4 });
    await page.mouse.up();
}

async function salvaEAspetta(page: Page, pulsante: string): Promise<void> {
    const risposta = page.waitForResponse((r) => /\/disegno$/.test(r.url()) && r.request().method() === 'POST');
    await page.getByRole('button', { name: pulsante }).click();
    expect((await risposta).status()).toBe(200);
    await expect(page.locator('#statoSalvataggio')).toHaveText('Salvato');
}

test.describe('Builder delle tessere', () => {
    test.beforeEach(async ({ page }) => {
        azzeraThrottle();
        page.on('dialog', (d) => d.accept());
    });

    test('da computer: trascina, ridimensiona, tastiera, annulla e ripeti', async ({ page }) => {
        await apriEditor(page);
        const cognome = elemento(page, 'Cognome');
        await cognome.click();
        const prima = [await numero(page, 'Da sinistra (mm)'), await numero(page, 'Dall\'alto (mm)')];

        await trascina(page, cognome, 40, 30);
        const dopo = [await numero(page, 'Da sinistra (mm)'), await numero(page, 'Dall\'alto (mm)')];
        expect(dopo[0]).toBeGreaterThan(prima[0]);
        expect(dopo[1]).toBeGreaterThan(prima[1]);
        // Aggancio alla griglia da 1 mm
        expect(Number.isInteger(dopo[0])).toBe(true);

        await page.locator('#annulla').click();
        await expect(page.getByLabel('Da sinistra (mm)')).toHaveValue(String(prima[0]));
        await page.locator('#ripeti').click();
        await expect(page.getByLabel('Da sinistra (mm)')).toHaveValue(String(dopo[0]));

        // Tastiera: frecce, duplica, elimina, annulla
        await cognome.focus();
        await page.keyboard.press('ArrowRight');
        await expect(page.getByLabel('Da sinistra (mm)')).toHaveValue(String(dopo[0] + 0.5));
        await page.keyboard.press('Shift+ArrowLeft');
        await expect(page.getByLabel('Da sinistra (mm)')).toHaveValue(String(dopo[0] - 4.5));
        await page.keyboard.press('Control+d');
        await expect(cognome).toHaveCount(2);
        await page.keyboard.press('Delete');
        await expect(cognome).toHaveCount(1);

        // Maniglia: il QR resta quadrato e non scende sotto i 16 mm
        await elemento(page, 'QR di verifica').click();
        await trascina(page, page.locator('[data-maniglia="no"]'), 300, 300);
        await expect(page.getByLabel('Larghezza (mm)')).toHaveValue('16');
    });

    test('da computer: due Ctrl+Z di fila annullano due aggiunte', async ({ page }) => {
        await apriEditor(page);
        const elementi = await page.locator('.dt-elemento').count();
        await page.locator('[data-aggiungi="linea"]').click();
        await page.locator('[data-aggiungi="rettangolo"]').click();
        await expect(page.locator('.dt-elemento')).toHaveCount(elementi + 2);
        // Il primo toglie l'elemento con il fuoco: la tastiera deve restare nell'editor
        await page.keyboard.press('Control+z');
        await expect(page.locator('#carta')).toBeFocused();
        await page.keyboard.press('Control+z');
        await expect(page.locator('.dt-elemento')).toHaveCount(elementi);
    });

    test('da computer: QR tolto, blocco, retro e nome lungo', async ({ page }) => {
        await apriEditor(page);
        const qr = elemento(page, 'QR di verifica');
        await qr.click();
        await page.locator('#blocca').click();
        await expect(page.locator('#elimina')).toBeDisabled();
        await page.locator('#blocca').click();
        await page.locator('#elimina').click();
        await expect(page.locator('#avvisi')).toContainText('Senza QR');
        await page.locator('#annulla').click();
        await expect(qr).toBeVisible();
        await expect(page.locator('#avvisi')).not.toContainText('Senza QR');

        // Il cognome lungo si rimpicciolisce invece di uscire
        const testo = elemento(page, 'Cognome').locator('.dt-dentro');
        const grande = await testo.evaluate((n) => parseFloat(getComputedStyle(n).fontSize));
        await page.getByLabel('Dati di esempio').selectOption('lungo');
        await expect.poll(() => testo.evaluate((n) => parseFloat(getComputedStyle(n).fontSize))).toBeLessThan(grande);

        // In maiuscolo si vede subito e resta dentro il riquadro
        await page.getByLabel('Dati di esempio').selectOption('normale');
        await elemento(page, 'Cognome').click();
        await page.getByLabel('Tutto maiuscolo').check();
        await expect(testo).toHaveText('ROSSI');
        await page.getByLabel('Tutto maiuscolo').uncheck();
        await expect(testo).toHaveText('Rossi');
        await page.locator('[data-aggiungi="numero_socio_breve"]').click();
        await expect(elemento(page, 'Numero socio senza zeri iniziali')).toHaveText('42');

        await page.locator('#togliRetro, #aggiungiRetro').locator('visible=true').first().click();
        if (await page.locator('#aggiungiRetro').isVisible()) await page.locator('#aggiungiRetro').click();
        await expect(page.locator('.dt-elemento')).toHaveCount(0);
        await page.locator('[data-aggiungi="testo"]').click();
        await page.getByLabel('Testo', { exact: true }).fill('<b>Regolamento</b>');
        await expect(page.locator('.dt-elemento')).toContainText('<b>Regolamento</b>');
        await page.locator('[data-faccia="fronte"]').click();
        await expect(qr).toBeVisible();
        await page.locator('#togliRetro').click();
    });

    test('da computer: sfondo, anteprima, uso e ritorno alla classica', async ({ page }) => {
        const socio = creaSocioConTessera(emailUnica('builder'));
        await apriEditor(page);

        // Immagine vera, fatta nel browser: piccola, quindi con l'avviso sui dpi
        const png = await page.evaluate(() => {
            const c = document.createElement('canvas');
            c.width = 500;
            c.height = 320;
            c.getContext('2d')!.fillRect(0, 0, 500, 320);
            return c.toDataURL('image/png').split(',')[1];
        });
        await page.locator('#fileSfondo').setInputFiles({ name: 'grafica.png', mimeType: 'image/png', buffer: Buffer.from(png, 'base64') });
        await expect(page.locator('#sfondoCarta')).toBeVisible();
        await expect(page.locator('#avvisi')).toContainText('dpi');
        await page.locator('#fileSfondo').setInputFiles({ name: 'finta.png', mimeType: 'image/png', buffer: Buffer.from('<html></html>') });
        await expect(page.locator('#errore')).toBeVisible();

        const anteprima = page.context().waitForEvent('response', (r) => r.url().endsWith('/disegno/anteprima'));
        await page.getByRole('button', { name: 'Anteprima PDF' }).click();
        const pdf = await anteprima;
        expect(pdf.status()).toBe(200);
        expect(pdf.headers()['content-type']).toContain('application/pdf');

        const tipo = async (): Promise<string> => (await page.request.get(`/tessere/${socio.tessera_id}/stampa`)).headers()['content-type'];
        await salvaEAspetta(page, 'Salva bozza');
        await salvaEAspetta(page, 'Usa questo disegno');
        await expect(page.locator('#statoUso')).toHaveText('In uso');
        expect(await tipo()).toContain('application/pdf');

        // Ricaricando la pagina il disegno è quello salvato
        await page.reload();
        await expect(page.locator('#sfondoCarta')).toBeVisible();
        await page.locator('#moduloClassica button').click();
        await expect(page.getByText('Tessera classica ripristinata')).toBeVisible();
        expect(await tipo()).toContain('text/html');
    });

    test('se il server risponde con una pagina il messaggio è chiaro e il lavoro resta', async ({ page, context }) => {
        await apriEditor(page);
        await page.locator('[data-aggiungi="linea"]').click();
        const elementi = await page.locator('.dt-elemento').count();
        await page.route('**/disegno', (r) => r.fulfill({ status: 404, contentType: 'text/html', body: '<html></html>' }));
        await page.locator('#salva').click();
        await expect(page.locator('#errore')).toContainText('non c\'è più');
        await page.unroute('**/disegno');

        // Sessione finita: il server rimanda al login, non è un salvataggio riuscito
        await context.clearCookies();
        await page.locator('#salva').click();
        await expect(page.locator('#errore')).toContainText('sessione è scaduta');
        await expect(page.locator('#statoSalvataggio')).toHaveText('Modifiche non salvate');
        await expect(page.locator('.dt-elemento')).toHaveCount(elementi);
    });

    test('due finestre: la seconda che salva viene avvisata', async ({ page, context }) => {
        await apriEditor(page);
        const seconda = await context.newPage();
        await seconda.goto(page.url());
        await expect(seconda.locator('#editorTessera')).toHaveAttribute('data-pronto', '1');
        await page.locator('[data-aggiungi="linea"]').click();
        await salvaEAspetta(page, 'Salva bozza');

        await seconda.locator('[data-aggiungi="rettangolo"]').click();
        await seconda.getByRole('button', { name: 'Salva bozza' }).click();
        await expect(seconda.locator('#errore')).toContainText('altra persona');
        await seconda.getByRole('button', { name: 'Salva comunque il mio' }).click();
        await expect(seconda.locator('#statoSalvataggio')).toHaveText('Salvato');
    });

    test.describe('da telefono', () => {
        test.use({ viewport: { width: 390, height: 780 }, hasTouch: true });

        test('toccando un altro elemento il campo con il fuoco mostra i suoi valori', async ({ page }) => {
            await apriEditor(page);
            const cognome = elemento(page, 'Cognome');
            const qr = elemento(page, 'QR di verifica');
            const daSinistra = page.getByLabel('Da sinistra (mm)');
            await qr.tap();
            const delQr = await daSinistra.inputValue();
            await cognome.tap();
            await daSinistra.tap();
            await daSinistra.fill('20');
            await qr.tap();
            await expect(daSinistra).toHaveValue(delQr);
            // La modifica fatta prima del tocco resta al suo elemento e si può annullare
            await expect(cognome).toHaveAttribute('aria-label', /, 20 mm da sinistra/);
            await page.locator('#annulla').tap();
            await expect(cognome).not.toHaveAttribute('aria-label', /, 20 mm da sinistra/);
            await expect(daSinistra).toHaveValue(delQr);
        });

        test('si vede tutta, si modifica con i campi e con il dito, si salva', async ({ page }) => {
            await apriEditor(page);
            expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
            const carta = await page.locator('#carta').boundingBox();
            expect(carta!.x + carta!.width).toBeLessThanOrEqual(390);

            const cognome = elemento(page, 'Cognome');
            await cognome.tap();
            await expect(cognome).toHaveAttribute('aria-pressed', 'true');
            await page.getByLabel('Da sinistra (mm)').fill('20');
            await page.getByLabel('Da sinistra (mm)').blur();
            await expect(cognome).toHaveAttribute('aria-label', /20 mm da sinistra/);

            // Il secondo tocco sposta: il dito si simula con eventi di tipo touch
            await cognome.evaluate((n) => {
                const box = n.getBoundingClientRect();
                const invia = (tipo: string, dx: number): void => {
                    n.dispatchEvent(new PointerEvent(tipo, { bubbles: true, pointerId: 7, pointerType: 'touch', clientX: box.x + 5 + dx, clientY: box.y + 5 }));
                };
                invia('pointerdown', 0);
                invia('pointermove', 30);
                invia('pointerup', 30);
            });
            expect(await numero(page, 'Da sinistra (mm)')).toBeGreaterThan(20);
            await salvaEAspetta(page, 'Salva bozza');
        });
    });
});

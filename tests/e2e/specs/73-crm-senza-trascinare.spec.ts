import { expect, test } from '@playwright/test';
import { loginAdmin } from '../helpers';

/** Le schede del CRM si riordinano e si aprono anche senza trascinare, da tastiera (#471). */
test('sposta una scheda su e giù con i pulsanti e la apre con Invio', async ({ page }) => {
    const prefisso = `Contatto ${Date.now()}`;
    await loginAdmin(page);
    await page.goto('/crm');
    for (const nome of ['uno', 'due', 'tre']) {
        await page.getByRole('button', { name: 'Nuovo contatto' }).click();
        await page.locator('#crm_titolo').fill(`${prefisso} ${nome}`);
        await page.locator('#crmForm').getByRole('button', { name: 'Salva' }).click();
        await expect(page.getByRole('button', { name: `${prefisso} ${nome}`, exact: true })).toBeVisible();
    }
    const schede = page.locator('.kanban-card', { hasText: prefisso });
    const ordine = async () => (await schede.locator('.kanban-title').allInnerTexts()).map((t) => t.replace(`${prefisso} `, '').trim());
    const prima = await ordine();
    const ultima = `${prefisso} ${prima[2]}`;

    // Due volte su, di seguito: resta il fuoco sul pulsante e si salva l'ordine finale
    const su = page.getByRole('button', { name: `Sposta su: ${ultima}` });
    await su.focus();
    let salvataggi = 0;
    page.on('response', (r) => { if (r.url().endsWith('/sposta') && r.ok()) salvataggi++; });
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await expect(su).toBeFocused();
    expect(await ordine()).toEqual([prima[2], prima[0], prima[1]]);
    await expect(page.locator('#crmEsito')).toContainText(`${ultima}: posizione`);
    await expect.poll(() => salvataggi).toBe(2);
    await page.reload();
    expect(await ordine()).toEqual([prima[2], prima[0], prima[1]]);

    // Tanti spostamenti con il server lento: uno in corso e uno solo in attesa, con l'ordine finale
    salvataggi = 0;
    await page.route('**/sposta', async (r) => { await new Promise((ok) => setTimeout(ok, 400)); await r.continue(); });
    const giu = page.getByRole('button', { name: `Sposta giù: ${ultima}` });
    await giu.focus();
    for (const tasto of ['giù', 'giù', 'su']) {
        await (tasto === 'su' ? su : giu).press('Enter');
    }
    await expect.poll(() => salvataggi).toBe(2);
    await page.waitForTimeout(600);
    expect(salvataggi).toBe(2);
    await page.unroute('**/sposta');
    await page.reload();
    expect(await ordine()).toEqual([prima[0], prima[2], prima[1]]);

    // Con tutti i campi compilati i pulsanti restano dentro la scheda, anche nelle colonne strette
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.getByRole('button', { name: ultima, exact: true }).click();
    await page.locator('#crm_valore').fill('12500');
    await page.locator('#crm_azione').fill('2027-03-12');
    await page.locator('#crm_responsabile').selectOption({ index: 1 });
    await page.locator('#crmForm').getByRole('button', { name: 'Salva' }).click();
    const scheda = page.locator('.kanban-card', { hasText: ultima });
    await expect(scheda).toContainText('12.500');
    const bordo = (await scheda.boundingBox())!;
    for (const nome of ['Sposta su', 'Sposta giù']) {
        const p = (await scheda.getByRole('button', { name: `${nome}: ${ultima}` }).boundingBox())!;
        expect(p.x + p.width).toBeLessThanOrEqual(bordo.x + bordo.width);
    }

    // Il pulsante non apre la scheda; il titolo sì, anche da tastiera
    await expect(page.locator('#crmModal')).toBeHidden();
    await page.getByRole('button', { name: ultima, exact: true }).press('Enter');
    await expect(page.locator('#crmModalTitolo')).toHaveText(ultima);
});

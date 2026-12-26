import { expect, test } from '@playwright/test';
import { fixture, loginAdmin } from '../helpers';

/** Più documenti nel cestino in una volta (#214). */
test('sceglie più documenti e li sposta nel cestino', async ({ page }) => {
    const prefisso = `cestino-${Date.now()}`;
    for (const nome of ['uno', 'due', 'tre']) {
        fixture('crea-documento-pubblico', { titolo: `${prefisso}-${nome}.pdf` });
    }
    await loginAdmin(page);
    await page.goto(`/documenti?search=${prefisso}`);
    const pulsante = page.locator('#cestinaScelti');
    await expect(pulsante).toBeDisabled();

    // Tutti, poi uno in meno
    await page.getByLabel('Seleziona tutti i documenti della pagina').check();
    await expect(pulsante).toHaveText(/\(3\)/);
    await page.getByLabel(`Seleziona ${prefisso}-tre.pdf`).uncheck();
    await expect(pulsante).toHaveText(/\(2\)/);

    // La conferma dice che sono pubblicati; con «Annulla» non succede nulla
    const messaggi: string[] = [];
    page.on('dialog', async (finestra) => {
        messaggi.push(finestra.message());
        await (messaggi.length === 1 ? finestra.dismiss() : finestra.accept());
    });
    await pulsante.click();
    await expect.poll(() => messaggi.length).toBe(1);
    expect(messaggi[0]).toContain('Spostare 2 documenti nel cestino?');
    expect(messaggi[0]).toContain('Pubblicati sul sito: 2');
    await expect(page.locator('tbody tr')).toHaveCount(3);

    await pulsante.click();
    await expect(page.getByText('2 documenti spostati nel cestino.')).toBeVisible();
    // I filtri restano
    await expect(page.locator('input[type="text"][name="search"]')).toHaveValue(prefisso);
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await page.goto('/documenti/cestino');
    await expect(page.getByText(`${prefisso}-uno.pdf`)).toBeVisible();
});

import { expect, test } from '@playwright/test';
import { fixture, loginAdmin, SUPER_ADMIN } from '../helpers';

/** Il super admin raggruppa le associazioni sotto un tag, filtra l'elenco e lo elimina. */
test('un tag si crea con la ricerca, filtra le associazioni e si elimina', async ({ page }) => {
    test.setTimeout(90_000);
    fixture('crea-elenco-associazioni');
    page.on('dialog', (finestra) => void finestra.accept());
    const nome = `Sportive ${Date.now()}`;

    await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
    await page.goto('/associazioni');
    await page.locator('.page-head').getByRole('link', { name: 'Tag', exact: true }).click();
    const nuovo = page.getByTestId('nuovo-tag');
    await nuovo.getByLabel('Nome').fill(nome);

    // La ricerca non guarda gli accenti; «Seleziona tutte» vale per ciò che si vede
    const cerca = nuovo.getByRole('searchbox', { name: "Cerca un'associazione" });
    await cerca.fill('elenco societa');
    await expect(nuovo.getByLabel('Associazione Spenta')).toBeHidden();
    await nuovo.getByRole('button', { name: 'Seleziona tutte' }).click();
    await cerca.fill('societa 9');
    await nuovo.getByRole('button', { name: 'Nessuna' }).click();
    // Invio nella ricerca non salva
    await cerca.press('Enter');
    await cerca.fill('');
    await expect(nuovo.getByRole('checkbox', { checked: true })).toHaveCount(8);
    await expect(nuovo.getByLabel('Associazione Spenta')).not.toBeChecked();
    await nuovo.getByRole('button', { name: 'Crea il tag' }).click();
    await expect(page.getByText(`Tag «${nome}» creato.`)).toBeVisible();

    const scheda = page.locator('[data-testid^="tag-"]', { hasText: nome });
    await scheda.getByRole('link', { name: '8 associazioni' }).click();
    await expect(page.locator('.assoc-card')).toHaveCount(8);
    await expect(page.locator('.assoc-card').first().getByText(nome)).toBeVisible();
    await page.getByRole('navigation', { name: 'Filtra per tag' }).getByRole('link', { name: 'Tutte' }).click();
    expect(await page.locator('.assoc-card').count()).toBeGreaterThan(8);

    // Dalla scheda di un'associazione si toglie il suo
    await page.getByRole('link', { name: 'Modifica Elenco Società 1' }).click();
    const finestra = page.locator('#modalAssociazione');
    await finestra.getByLabel(nome).uncheck();
    await finestra.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Associazione aggiornata con successo.')).toBeVisible();

    await page.goto('/associazioni/tag');
    await expect(scheda.getByRole('link', { name: '7 associazioni' })).toBeVisible();
    await scheda.getByRole('button', { name: 'Elimina il tag' }).click();
    await expect(page.getByText(`Tag «${nome}» eliminato. Le associazioni restano.`)).toBeVisible();
    await expect(scheda).toHaveCount(0);
});

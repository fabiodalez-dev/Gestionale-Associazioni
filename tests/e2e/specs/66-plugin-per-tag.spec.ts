import { expect, test } from '@playwright/test';
import { azzeraThrottle, fixture, loginAdmin, nuovaSessione, SUPER_ADMIN } from '../helpers';

/** Un plugin limitato a un tag si vede solo nelle associazioni che ce l'hanno. */
test('un plugin segue il tag: chi entra lo riceve, chi esce lo perde', async ({ page }) => {
    test.setTimeout(150_000);
    azzeraThrottle();
    fixture('crea-elenco-associazioni');
    page.on('dialog', (finestra) => void finestra.accept());
    const tag = `Con visite ${Date.now()}`;
    const plugin = page.getByTestId('plugin-registro-visite');
    // Senza «exact»: il nome del link comprende il simbolo dell'icona
    const visite = page.locator('#mainSidebar').getByRole('link', { name: 'Visite' });
    const comeSuper = async (pagina: string) => {
        await nuovaSessione(page);
        await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
        await page.goto(pagina);
    };
    const comeAdmin = async () => {
        await nuovaSessione(page);
        await loginAdmin(page);
    };

    await comeSuper('/associazioni/tag');
    const nuovo = page.getByTestId('nuovo-tag');
    await nuovo.getByLabel('Nome').fill(tag);
    await nuovo.getByLabel('Elenco Società 1').check();
    await nuovo.getByRole('button', { name: 'Crea il tag' }).click();
    await expect(page.getByText(`Tag «${tag}» creato.`)).toBeVisible();

    await page.goto('/gestione-plugin');
    await plugin.locator('summary', { hasText: 'Accendi' }).click();
    await plugin.getByLabel('La tua password').fill(SUPER_ADMIN.password);
    await plugin.getByRole('button', { name: 'Conferma: accendi' }).click();
    await expect(page.getByText('«Registro delle visite» è acceso.')).toBeVisible();
    // Le scelte compaiono solo con «Solo alcune»
    await expect(plugin.getByLabel(new RegExp(tag))).toBeHidden();
    await plugin.getByLabel('Solo alcune').check();
    await plugin.getByLabel(new RegExp(tag)).check();
    await plugin.getByRole('button', { name: 'Salva le associazioni' }).click();
    await expect(page.getByText('Associazioni di «Registro delle visite» salvate.')).toBeVisible();
    await expect(plugin.getByTestId('comprese')).toHaveText('Adesso in Elenco Società 1.');

    await comeAdmin();
    await expect(visite).toHaveCount(0);
    expect((await page.goto('/plugin/registro-visite'))?.status()).toBe(404);

    await comeSuper('/associazioni/tag');
    const scheda = page.locator('[data-testid^="tag-"]', { hasText: tag });
    await expect(scheda.getByText('Plugin assegnati a questo tag: Registro delle visite.')).toBeVisible();
    await scheda.getByLabel('Associazione E2E').check();
    await scheda.getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText(`Tag «${tag}» salvato.`)).toBeVisible();

    await comeAdmin();
    await visite.click();
    await expect(page.getByRole('heading', { name: 'Visite' })).toBeVisible();

    // Tolto il tag il plugin non torna a tutte: lo decide il super admin
    await comeSuper('/associazioni/tag');
    await scheda.getByRole('button', { name: 'Elimina il tag' }).click();
    await expect(page.getByText(`Tag «${tag}» eliminato.`)).toBeVisible();
    await page.goto('/gestione-plugin');
    await expect(plugin.getByTestId('comprese')).toContainText('Adesso in nessuna');
    await plugin.getByLabel('Tutte le associazioni').check();
    await plugin.getByRole('button', { name: 'Salva le associazioni' }).click();
    await expect(plugin.getByTestId('comprese')).toHaveCount(0);
    await plugin.getByRole('button', { name: 'Spegni' }).click();
    await expect(page.getByText('Plugin spento. I suoi dati restano.')).toBeVisible();
});

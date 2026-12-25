import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, emailUnica, fixture, loginAdmin, loginSocio, nuovaSessione, SOCIO_PASSWORD } from '../helpers';

/** «Cerco un sostituto»: si accende, un volontario cede il turno, un altro lo prende, l'ufficio approva. */

const nessunoScorrimento = async (page: Page): Promise<void> => {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
};

async function impostazioni(page: Page, acceso: boolean): Promise<void> {
    await page.goto('/configurazioni?section=volontariato');
    await page.locator('#sostituti').setChecked(acceso);
    await page.locator('#approva_sostituti').setChecked(acceso);
    await nessunoScorrimento(page);
    await page.locator('form[action$="/configurazioni/volontariato"]').getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Impostazioni salvate.')).toBeVisible();
}

async function percorso(page: Page, prefisso: string): Promise<void> {
    page.on('dialog', (d) => d.accept());
    const { mansione_id } = fixture<{ mansione_id: string }>('crea-mansione', { titolo: `Mansione ${prefisso} ${Date.now()}` });
    const [cede, prende] = [emailUnica(`${prefisso}-cede`), emailUnica(`${prefisso}-prende`)];
    for (const email of [cede, prende]) {
        creaSocioConTessera(email, { password: SOCIO_PASSWORD });
        fixture('marca-volontario', { email, mansione: mansione_id });
    }
    const turno = fixture<{ turno_id: string; titolo: string }>('crea-turno', { titolo: `Turno ${prefisso} ${Date.now()}`, posti: 1, mansione: mansione_id, 'auto-conferma': 1 });
    const chiCopre = (): string[] =>
        fixture<{ assegnazioni: Array<{ socio_email: string; stato: string }> }>('stato-turno', { turno: turno.turno_id })
            .assegnazioni.filter((a) => a.stato === 'confermato')
            .map((a) => a.socio_email);

    await loginAdmin(page);
    await impostazioni(page, true);

    // Il primo volontario ha il turno e cerca un sostituto
    await nuovaSessione(page);
    await loginSocio(page, cede);
    await page.goto('/area-soci/volontariato');
    await page.locator('li.list-group-item', { hasText: turno.titolo }).getByRole('button', { name: /Mi offro/i }).click();
    const mio = page.locator('.card', { hasText: 'I miei turni' }).locator('li.list-group-item', { hasText: turno.titolo });
    await mio.getByRole('button', { name: 'Cerco un sostituto' }).click();
    await expect(mio.getByText('Stai cercando un sostituto')).toBeVisible();
    await nessunoScorrimento(page);

    // Il secondo lo prende: serve l'ok, quindi il turno non cambia ancora
    await nuovaSessione(page);
    await loginSocio(page, prende);
    await page.goto('/area-soci/volontariato');
    const richiesta = page.locator('.card', { hasText: 'Cercano un sostituto' }).locator('li.list-group-item', { hasText: turno.titolo });
    await expect(richiesta).toBeVisible();
    await nessunoScorrimento(page);
    await richiesta.getByRole('button', { name: 'Prendo io il turno' }).click();
    await expect(richiesta.getByText('Hai detto di sì')).toBeVisible();
    expect(chiCopre()).toEqual([cede]);

    // L'ufficio approva
    await nuovaSessione(page);
    await loginAdmin(page);
    await page.goto(`/turni/${turno.turno_id}`);
    await nessunoScorrimento(page);
    await page.getByRole('button', { name: 'Approva il passaggio' }).click();
    await expect(page.getByText('Turno passato.')).toBeVisible();
    expect(chiCopre()).toEqual([prende]);

    // Come prima della prova
    await impostazioni(page, false);
}

test.describe('Sostituzioni dei turni', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'sostituto'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'sostituto-tel');
    });
});

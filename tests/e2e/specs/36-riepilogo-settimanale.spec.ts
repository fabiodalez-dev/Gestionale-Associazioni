import { expect, test } from '@playwright/test';
import { SUPER_ADMIN, azzeraThrottle, loginAdmin } from '../helpers';

/** La dashboard propone il riepilogo una volta; poi giorno e spegnimento stanno nel profilo. */

test.describe('Riepilogo settimanale', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer: si accende dalla dashboard e si cambia dal profilo', async ({ page }) => {
        await loginAdmin(page);
        const proposta = page.locator('[data-proponi-riepilogo]');
        await proposta.getByRole('button', { name: 'Sì, ogni lunedì' }).click();
        await expect(page.getByText('Riepilogo settimanale acceso: arriva ogni lunedì.')).toBeVisible();
        await expect(proposta).toHaveCount(0);

        await page.goto('/profilo');
        const giorno = page.locator('#riepilogo_giorno');
        await expect(giorno).toHaveValue('1');
        await giorno.selectOption('5');
        await page.locator('#riepilogo').getByRole('button', { name: 'Salva' }).click();
        await expect(page.getByText('arriva ogni venerdì')).toBeVisible();
        await expect(giorno).toHaveValue('5');

        // Spento dal profilo non torna a proporsi
        await giorno.selectOption('');
        await page.locator('#riepilogo').getByRole('button', { name: 'Salva' }).click();
        await expect(page.getByText('Il riepilogo settimanale è spento.')).toBeVisible();
        await page.goto('/dashboard');
        await expect(proposta).toHaveCount(0);
    });

    test('da telefono: un super admin sceglie per ogni associazione', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await loginAdmin(page, SUPER_ADMIN.email, SUPER_ADMIN.password);
        const proposta = page.locator('[data-proponi-riepilogo]');
        // Vista di tutte le associazioni: niente da proporre
        await expect(proposta).toHaveCount(0);
        await page.goto('/profilo');
        await expect(page.locator('#riepilogo')).toHaveCount(0);

        await page.goto('/dashboard');
        await page.locator('form[action$="/tenant/switch"]:visible', { hasText: 'Associazione E2E' }).getByRole('button').first().click();
        const no = proposta.getByRole('button', { name: 'No, grazie' });
        await expect(no).toBeVisible();
        expect((await no.boundingBox())!.height).toBeGreaterThanOrEqual(40);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        await no.click();
        await expect(page.getByText('Il riepilogo settimanale è spento.')).toBeVisible();
        await expect(proposta).toHaveCount(0);
    });
});

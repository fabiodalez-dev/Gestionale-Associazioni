import { createHmac } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';
import { SUPER_ADMIN, azzeraThrottle, fixture } from '../helpers';

/** Codice dell'app di verifica per il passo di 30 secondi indicato (RFC 6238). */
function codice(segreto: string, passo: number): string {
    const bit = [...segreto].map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
    const chiave = Buffer.from((bit.match(/.{8}/g) ?? []).map((b) => parseInt(b, 2)));
    const contatore = Buffer.alloc(8);
    contatore.writeBigUInt64BE(BigInt(passo));
    const firma = createHmac('sha1', chiave).update(contatore).digest();
    const numero = firma.readUInt32BE(firma[19] & 15) & 0x7fffffff;
    return String(numero % 1_000_000).padStart(6, '0');
}

const SCHERMI = { computer: { width: 1280, height: 800 }, telefono: { width: 390, height: 844 } };

/** Entra con un super admin nuovo. Il codice vale una volta sola: dopo serve quello del passo seguente. */
async function entra(page: Page) {
    const dati = fixture<{ email: string; segreto: string; file: string }>('crea-super-con-codice');
    const passo = Math.floor(Date.now() / 30_000);
    await page.goto('/login');
    await page.locator('#email').fill(dati.email);
    await page.locator('#password').fill(SUPER_ADMIN.password);
    await page.locator('button.btn-login').click();
    await page.locator('#code').fill(codice(dati.segreto, passo));
    await page.getByRole('button', { name: 'Verifica' }).click();
    await expect(page).toHaveURL(/dashboard/);

    return { dati, passo };
}

test.describe('Backup', () => {
    for (const [nome, viewport] of Object.entries(SCHERMI)) {
        test(`richiesta e scarico con password e codice, da ${nome}`, async ({ page }) => {
            azzeraThrottle();
            await page.setViewportSize(viewport);
            const { dati, passo } = await entra(page);

            await page.goto('/backup');
            await expect(page.getByTestId('riga-backup').filter({ hasText: dati.file })).toContainText('Riuscito');

            // Senza cron la pagina lo dice e non offre il pulsante; con il cron la richiesta va in coda
            const adesso = page.getByRole('button', { name: 'Fai un backup adesso' });
            if (await adesso.isVisible()) {
                expect((await adesso.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(36);
                await adesso.click();
                await expect(page.getByTestId('backup-in-attesa')).toContainText('Backup in coda');
            } else {
                await expect(page.getByText('I backup li esegue il cron, che non risulta attivo')).toBeVisible();
            }

            await page.locator('#file').selectOption(dati.file);
            await page.locator('#password-scarica').fill('sbagliata');
            await page.locator('#codice-scarica').fill('000000');
            await page.getByRole('button', { name: 'Scarica', exact: true }).click();
            await expect(page.getByText('Password o codice non corretti')).toBeVisible();

            await page.locator('#file').selectOption(dati.file);
            await page.locator('#password-scarica').fill(SUPER_ADMIN.password);
            // Il codice dell'accesso vale una volta sola: serve quello dopo
            await page.locator('#codice-scarica').fill(codice(dati.segreto, passo + 1));
            const scaricamento = page.waitForEvent('download');
            await page.getByRole('button', { name: 'Scarica', exact: true }).click();
            expect((await scaricamento).suggestedFilename()).toBe(dati.file);
        });

        test(`copia fuori dal server verso un indirizzo interno rifiutata, da ${nome}`, async ({ page }) => {
            azzeraThrottle();
            await page.setViewportSize(viewport);
            const { dati, passo } = await entra(page);
            await page.goto('/backup');
            const fuori = page.locator('#fuori-server');
            // Alla seconda esecuzione i dati ci sono già e il modulo è chiuso
            if (!(await fuori.locator('#host').isVisible())) {
                await fuori.getByText('Cambia i dati').click();
            }
            await fuori.locator('#tipo').selectOption('sftp');
            await fuori.locator('#host').fill('127.0.0.1');
            await fuori.locator('#porta').fill('22');
            await fuori.locator('#utente').fill('prova');
            await fuori.locator('#segreto').fill('prova-e2e');
            await fuori.locator('#password-fuori').fill(SUPER_ADMIN.password);
            await fuori.locator('#codice-fuori').fill(codice(dati.segreto, passo + 1));
            await fuori.getByRole('button', { name: 'Salva i dati' }).click();
            await expect(page.getByText('Ora prova il collegamento')).toBeVisible();

            const accendi = fuori.getByRole('button', { name: 'Prova e accendi' });
            expect((await accendi.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(36);
            await accendi.click();
            await expect(page.getByText('non è un indirizzo pubblico')).toBeVisible();
            await expect(page.getByTestId('stato-copia')).toContainText('Spenta');
        });
    }
});

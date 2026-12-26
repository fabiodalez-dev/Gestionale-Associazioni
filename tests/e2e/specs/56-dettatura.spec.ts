import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/**
 * Dettatura vocale con un riconoscimento finto, messo nella pagina prima dei
 * suoi script: qui non c'è un microfono e la voce vera non si prova.
 */

type Finta = {
    /** Senza: il browser conosce la dettatura ma non quella sul dispositivo. */
    locale?: boolean;
    pacchetto?: 'available' | 'downloadable' | 'unavailable';
    /** Un browser che ha la proprietà ma non la rispetta. */
    ignoraLocale?: boolean;
};

type Prova = {
    avvii: boolean[];
    richieste: { metodo: string; langs: string[]; processLocally: boolean }[];
    fermate: string[];
    ultima: { finale: (testo: string) => void; provvisorio: (testo: string) => void; errore: (codice: string) => void } | null;
};

const PROVA = '__dettatura';

async function browserFinto(page: Page, finta: Finta = {}): Promise<void> {
    await page.addInitScript(({ chiave, opzioni }) => {
        const prova: Prova = { avvii: [], richieste: [], fermate: [], ultima: null };
        let pacchetto = opzioni.pacchetto ?? 'available';

        class Voce {
            lang = '';
            continuous = false;
            interimResults = false;
            onstart: (() => void) | null = null;
            onend: (() => void) | null = null;
            onresult: ((e: unknown) => void) | null = null;
            onerror: ((e: unknown) => void) | null = null;

            start(): void {
                prova.avvii.push((this as unknown as { processLocally?: boolean }).processLocally === true);
                const risultato = (testo: string, isFinal: boolean): void => this.onresult?.({ resultIndex: 0, results: [Object.assign([{ transcript: testo }], { isFinal })] });
                prova.ultima = {
                    finale: (testo) => risultato(testo, true),
                    provvisorio: (testo) => risultato(testo, false),
                    errore: (error) => { this.onerror?.({ error }); this.onend?.(); },
                };
                setTimeout(() => this.onstart?.());
            }

            stop(): void {
                prova.fermate.push('stop');
                setTimeout(() => this.onend?.());
            }

            abort(): void {
                prova.fermate.push('abort');
                setTimeout(() => this.onend?.());
            }
        }

        if (opzioni.locale !== false) {
            let valore = false;
            Object.defineProperty(Voce.prototype, 'processLocally', {
                get: () => valore,
                set: (nuovo: boolean) => { valore = opzioni.ignoraLocale ? false : nuovo; },
            });
            Object.assign(Voce, {
                available: async (o: { langs: string[]; processLocally: boolean }) => {
                    prova.richieste.push({ metodo: 'available', ...o });
                    return pacchetto;
                },
                install: async (o: { langs: string[]; processLocally: boolean }) => {
                    prova.richieste.push({ metodo: 'install', ...o });
                    pacchetto = 'available';
                    return true;
                },
            });
        }
        Object.defineProperty(window, 'SpeechRecognition', { value: Voce, configurable: true });
        Object.defineProperty(window, 'webkitSpeechRecognition', { value: Voce, configurable: true });
        (window as unknown as Record<string, Prova>)[chiave] = prova;
    }, { chiave: PROVA, opzioni: finta });
}

const leggi = (page: Page): Promise<Omit<Prova, 'ultima'>> =>
    page.evaluate((chiave) => {
        const { avvii, richieste, fermate } = (window as unknown as Record<string, Prova>)[chiave];
        return { avvii, richieste, fermate };
    }, PROVA);

const di = (page: Page, tipo: 'finale' | 'provvisorio' | 'errore', testo: string): Promise<void> =>
    page.evaluate(([chiave, metodo, valore]) => {
        (window as unknown as Record<string, Prova>)[chiave].ultima?.[metodo as 'finale'](valore);
    }, [PROVA, tipo, testo]);

async function imposta(page: Page, accesa: boolean): Promise<void> {
    await page.goto('/configurazioni?section=dettatura');
    await page.getByLabel('Attiva la dettatura vocale').setChecked(accesa);
    await page.locator('form[action$="/configurazioni/dettatura"]').getByRole('button', { name: 'Salva' }).click();
    await expect(page.getByText('Impostazioni salvate.')).toBeVisible();
}

async function nuovoVerbale(page: Page): Promise<void> {
    await page.goto('/verbali');
    await page.getByRole('button', { name: 'Nuovo Verbale' }).click();
    await expect(page.locator('#deliberazioni')).toBeVisible();
}

const detta = (page: Page, campo: string) => page.getByRole('button', { name: `Detta: ${campo}` });
const stato = (page: Page, campo: string) => page.locator('.dettatura', { has: detta(page, campo) }).getByRole('status');

test.describe.serial('Dettatura vocale', () => {
    test.beforeEach(async ({ page }) => {
        azzeraThrottle();
        await loginAdmin(page);
        await imposta(page, true);
    });

    test.afterEach(async ({ page }) => {
        await imposta(page, false);
    });

    test('il pulsante non compare se il browser non sa farlo sul dispositivo', async ({ page }) => {
        await browserFinto(page, { locale: false });
        const script = page.waitForResponse((r) => r.url().includes('dettatura.js'));
        await nuovoVerbale(page);
        await script;
        await expect(page.locator('.dettatura')).toHaveCount(0);
        expect((await leggi(page)).avvii).toEqual([]);
    });

    test('il pulsante non compare se l\'italiano non c\'è', async ({ page }) => {
        await browserFinto(page, { pacchetto: 'unavailable' });
        await nuovoVerbale(page);
        await expect.poll(async () => (await leggi(page)).richieste).toEqual([{ metodo: 'available', langs: ['it-IT'], processLocally: true }]);
        await expect(page.locator('.dettatura')).toHaveCount(0);
    });

    test('il testo entra al cursore, si annulla e non supera il campo', async ({ page }) => {
        await browserFinto(page);
        await nuovoVerbale(page);
        const campo = page.locator('#deliberazioni');
        await campo.fill('Si approva il bilancio.');
        await campo.evaluate((el: HTMLTextAreaElement) => {
            el.setSelectionRange(10, 10);
            (window as unknown as { eventi: string[] }).eventi = [];
            ['input', 'change'].forEach((tipo) => el.addEventListener(tipo, () => (window as unknown as { eventi: string[] }).eventi.push(tipo)));
        });

        await detta(page, 'Deliberazioni').click();
        await expect(stato(page, 'Deliberazioni')).toHaveText(/Sto ascoltando/);
        await expect(detta(page, 'Deliberazioni')).toHaveAttribute('aria-pressed', 'true');

        // Il provvisorio resta fuori dal campo
        await di(page, 'provvisorio', 'all\'unan');
        await expect(page.locator('.dettatura-bozza').filter({ hasText: 'all\'unan' })).toBeVisible();
        await expect(campo).toHaveValue('Si approva il bilancio.');
        await di(page, 'finale', ' all\'unanimità');
        await expect(campo).toHaveValue('Si approva all\'unanimità il bilancio.');
        expect(await page.evaluate(() => (window as unknown as { eventi: string[] }).eventi)).toEqual(expect.arrayContaining(['input', 'change']));

        await campo.press('ControlOrMeta+z');
        await expect(campo).toHaveValue('Si approva il bilancio.');

        await campo.evaluate((el: HTMLTextAreaElement) => { el.maxLength = 30; el.setSelectionRange(23, 23); });
        await di(page, 'finale', 'Parole di troppo');
        await expect(campo).toHaveValue('Si approva il bilancio. Parole');
        await expect(stato(page, 'Deliberazioni')).toContainText('campo è pieno');
        expect((await leggi(page)).avvii).toEqual([true]);
    });

    test('salvando subito, le ultime parole restano nel verbale', async ({ page }) => {
        await browserFinto(page);
        await nuovoVerbale(page);
        const titolo = `Dettato ${Date.now()}`;
        await page.locator('#titolo').fill(titolo);
        await page.locator('#data_riunione').fill('2026-12-01');
        await detta(page, 'Deliberazioni').click();
        await expect(stato(page, 'Deliberazioni')).toHaveText(/Sto ascoltando/);
        await di(page, 'finale', 'Prima frase.');
        await di(page, 'provvisorio', 'Ultima frase detta');
        const invio = page.waitForRequest((r) => r.method() === 'POST' && r.url().endsWith('/verbali'));
        // Direttamente l'invio, senza dare al browser il tempo di chiudere la frase
        await page.locator('#deliberazioni').evaluate((el: HTMLTextAreaElement) => el.form?.requestSubmit());
        expect(new URLSearchParams((await invio).postData() ?? '').get('deliberazioni')).toBe('Prima frase. Ultima frase detta');
    });

    test('si ferma con Esc, cambiando campo, con un errore e dopo un lungo silenzio', async ({ page }) => {
        await browserFinto(page);
        await page.clock.install();
        await nuovoVerbale(page);
        const pulsante = detta(page, 'Deliberazioni');
        const avvia = async (): Promise<void> => {
            await pulsante.click();
            await page.clock.runFor(50);
            await expect(stato(page, 'Deliberazioni')).toHaveText(/Sto ascoltando/);
        };
        const ferma = async (testo: RegExp): Promise<void> => {
            await expect(stato(page, 'Deliberazioni')).toHaveText(testo);
            await expect(pulsante).toHaveAttribute('aria-pressed', 'false');
            await page.clock.runFor(50);
        };

        // Esc ferma la dettatura e lascia aperta la finestra
        await avvia();
        await page.keyboard.press('Escape');
        await ferma(/Dettatura fermata/);
        await expect(page.locator('#verbaleModal')).toBeVisible();

        await avvia();
        await page.locator('#titolo').focus();
        await ferma(/Dettatura fermata/);

        await avvia();
        await page.clock.runFor(31_000);
        await ferma(/non sento parlare/);

        await avvia();
        await di(page, 'errore', 'service-not-allowed');
        await ferma(/Scrivi da tastiera/);
        await page.clock.runFor(5_000);

        // Ogni avvio è sul dispositivo e dopo l'errore non se ne fanno altri
        expect((await leggi(page)).avvii).toEqual([true, true, true, true]);
        await page.locator('#deliberazioni').fill('Scritto a mano');
        await expect(page.locator('#deliberazioni')).toHaveValue('Scritto a mano');
    });

    test('il primo clic chiede e installa il pacchetto', async ({ page }) => {
        await browserFinto(page, { pacchetto: 'downloadable' });
        await nuovoVerbale(page);
        await detta(page, 'Ordine del Giorno').click();
        await expect(stato(page, 'Ordine del Giorno')).toContainText('Continuare?');
        expect((await leggi(page)).richieste.map((r) => r.metodo)).toEqual(['available']);
        await page.locator('.dettatura').getByRole('button', { name: 'Scarica', exact: true }).click();
        await expect(stato(page, 'Ordine del Giorno')).toContainText('Pronto');

        const { richieste, avvii } = await leggi(page);
        expect(richieste.map((r) => r.metodo)).toEqual(['available', 'install', 'available']);
        expect(richieste.every((r) => r.processLocally && r.langs.join() === 'it-IT')).toBe(true);
        expect(avvii).toEqual([]);

        await detta(page, 'Deliberazioni').click();
        await expect(stato(page, 'Deliberazioni')).toHaveText(/Sto ascoltando/);
    });

    test('non parte se il browser non conferma il riconoscimento sul dispositivo', async ({ page }) => {
        await browserFinto(page, { ignoraLocale: true });
        await nuovoVerbale(page);
        await detta(page, 'Deliberazioni').click();
        await expect(stato(page, 'Deliberazioni')).toContainText('Scrivi da tastiera');
        expect((await leggi(page)).avvii).toEqual([]);
    });

    test('nell\'editor delle comunicazioni il testo entra al cursore', async ({ page }) => {
        await browserFinto(page);
        await page.goto('/comunicazioni');
        const corpo = page.frameLocator('#gjs-editor iframe.gjs-frame').locator('body');
        const pulsante = detta(page, 'Testo dell\'email');
        await pulsante.click();
        await expect(stato(page, 'Testo dell\'email')).toHaveText(/Sto ascoltando/);

        // Senza un testo aperto nasce un blocco, e le frasi dopo continuano lì
        await di(page, 'finale', 'Cari soci <b>tutti</b>');
        await di(page, 'finale', 'ci vediamo sabato');
        const blocco = corpo.locator('p', { hasText: 'Cari soci' });
        await expect(blocco).toHaveText('Cari soci <b>tutti</b> ci vediamo sabato');

        // Con il testo aperto si scrive dove sta il cursore
        await blocco.dispatchEvent('dblclick');
        await expect(blocco).toHaveAttribute('contenteditable', 'true');
        await blocco.press('ControlOrMeta+Home');
        await di(page, 'finale', 'Buongiorno');
        await expect(blocco).toHaveText('Buongiorno Cari soci <b>tutti</b> ci vediamo sabato');
        await blocco.press('Escape');
        await expect(pulsante).toHaveAttribute('aria-pressed', 'false');
    });

    test('in un blocco appena trascinato resta solo il testo dettato', async ({ page }) => {
        await browserFinto(page);
        await page.goto('/comunicazioni');
        await expect(detta(page, 'Testo dell\'email')).toBeVisible();
        const html = () => page.evaluate(() => (window as unknown as { grapesjs: { editors: { getHtml: () => string }[] } }).grapesjs.editors[0].getHtml());
        await page.evaluate(() => {
            const editor = (window as unknown as { grapesjs: { editors: { select: (c: unknown) => void; addComponents: (c: unknown) => unknown[] }[] } }).grapesjs.editors[0];
            editor.select(editor.addComponents({ type: 'text', content: 'Insert your text here' })[0]);
        });
        await detta(page, 'Testo dell\'email').click();
        await expect(stato(page, 'Testo dell\'email')).toHaveText(/Sto ascoltando/);
        await di(page, 'finale', 'Ci vediamo sabato');
        await expect(page.frameLocator('#gjs-editor iframe.gjs-frame').locator('body')).toContainText('Ci vediamo sabato');
        await expect(page.frameLocator('#gjs-editor iframe.gjs-frame').locator('body')).not.toContainText('Insert your text here');
        expect(await html()).toContain('Ci vediamo sabato');
        expect(await html()).not.toContain('Insert your text here');
    });

    test('nell\'editor il testo aperto perde l\'esempio e tiene le ultime parole al cursore', async ({ page }) => {
        await browserFinto(page);
        await page.goto('/comunicazioni');
        const pulsante = detta(page, 'Testo dell\'email');
        await expect(pulsante).toBeVisible();
        const corpo = page.frameLocator('#gjs-editor iframe.gjs-frame').locator('body');
        const html = () => page.evaluate(() => (window as unknown as { grapesjs: { editors: { getHtml: () => string }[] } }).grapesjs.editors[0].getHtml());
        const apri = async (testo: string) => {
            await page.evaluate((content) => {
                const editor = (window as unknown as { grapesjs: { editors: { select: (c: unknown) => void; addComponents: (c: unknown) => unknown[] }[] } }).grapesjs.editors[0];
                editor.select(editor.addComponents({ type: 'text', tagName: 'p', content })[0]);
            }, testo);
            const blocco = corpo.locator('p', { hasText: testo });
            await blocco.dispatchEvent('dblclick');
            await expect(blocco).toHaveAttribute('contenteditable', 'true');
            await blocco.press('ControlOrMeta+Home');
            return blocco;
        };

        // Aperto in modifica, come dopo averlo trascinato con il mouse
        await apri('Insert your text here');
        await pulsante.click();
        await expect(stato(page, 'Testo dell\'email')).toHaveText(/Sto ascoltando/);
        await di(page, 'finale', 'Ci vediamo sabato');
        await expect(corpo).toContainText('Ci vediamo sabato');
        await page.locator('#subject').click();
        await expect(pulsante).toHaveAttribute('aria-pressed', 'false');
        expect(await html()).toContain('Ci vediamo sabato');
        expect(await html()).not.toContain('Insert your text here');

        // Le parole ancora provvisorie restano al cursore anche se il clic chiude il testo
        const blocco = await apri('Inizio fine');
        for (let i = 0; i < 6; i++) {
            await blocco.press('ArrowRight');
        }
        await pulsante.click();
        await expect(stato(page, 'Testo dell\'email')).toHaveText(/Sto ascoltando/);
        await di(page, 'finale', 'uno');
        await di(page, 'provvisorio', 'due');
        await page.locator('#subject').click();
        await expect(corpo).toContainText('Inizio uno due fine');
        expect(await html()).toContain('Inizio uno due fine');
    });

    test('da telefono, nella scheda del socio, il modulo non scorre di lato', async ({ page }) => {
        await browserFinto(page);
        const { socio_id: socio } = creaSocioConTessera(emailUnica('dettatura'));
        await page.setViewportSize({ width: 390, height: 780 });
        await page.goto(`/soci/${socio}`);
        await page.locator('[data-bs-target="#inviaEmailSocioModal"]').click();
        await detta(page, 'Messaggio').click();
        await expect(stato(page, 'Messaggio')).toHaveText(/Sto ascoltando/);
        await di(page, 'finale', 'La aspettiamo in sede');
        await expect(page.locator('#invia-email-corpo')).toHaveValue('La aspettiamo in sede');
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
        await page.keyboard.press('Escape');
    });
});

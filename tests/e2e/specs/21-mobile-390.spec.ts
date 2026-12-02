import { test, expect, type Browser, type Page } from '@playwright/test';
import { fixture, loginAccount, loginAdmin, loginSocio, SUPER_ADMIN } from '../helpers';

/**
 * Ogni pagina GET dell'app aperta a 390x844 (iPhone 12-15): risponde, non
 * scorre in orizzontale e non ha campi sotto i 16 px (sotto quella soglia
 * Safari su iOS ingrandisce la pagina quando il campo prende il focus).
 *
 * L'elenco viene da `e2e:fixture rotte-mobile`: le rotte GET per area, con
 * API, installer, export/PDF/download e kiosk esclusi e le rotte non
 * risolvibili riportate in 'saltate' con il motivo. Una pagina in 403 o
 * senza URL fa fallire il test, salvo le voci elencate (con il motivo) in
 * ATTESI_403 e SENZA_URL: nessuna pagina viene saltata in silenzio. Al caricamento del file
 * la fixture gira senza dati (--senza-dati) così i titoli dei test non
 * dipendono dallo stato del DB; gli URL veri si risolvono nel beforeAll.
 */

type Area = 'admin' | 'soci' | 'account' | 'pubblico';
type Rotta = { nome: string; uri: string; url: string | null; motivo: string | null };
type Elenco = {
    aree: Record<Area, Rotta[]>;
    saltate: { uri: string; motivo: string }[];
    socio_email: string;
    socio_password: string;
    account_email: string;
};

const VIEWPORT = { width: 390, height: 844 };

const elencoStatico = fixture<Elenco>('rotte-mobile', { 'senza-dati': 1 });

let elencoRisolto: Elenco | null = null;
function risolto(): Elenco {
    elencoRisolto ??= fixture<Elenco>('rotte-mobile');
    return elencoRisolto;
}

type Misure = {
    larghezzaPagina: number;
    larghezzaFinestra: number;
    piuLarghi: string[];
    campiPiccoli: string[];
};

/** Misure prese nella pagina: overflow orizzontale e font dei campi. */
async function misura(page: Page): Promise<Misure> {
    return page.evaluate(() => {
        const finestra = window.innerWidth;
        const descrivi = (el: Element): string => {
            const id = el.id ? `#${el.id}` : '';
            const classi = typeof el.className === 'string' && el.className.trim() !== ''
                ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.')
                : '';
            return `${el.tagName.toLowerCase()}${id}${classi}`;
        };
        const visibile = (el: Element): boolean => {
            const stile = getComputedStyle(el);
            return stile.display !== 'none' && stile.visibility !== 'hidden' && el.getClientRects().length > 0;
        };

        // Elementi che escono a destra della finestra, i più larghi prima;
        // quelli dentro un contenitore che scorre per conto suo non contano.
        const scorreDaSolo = (el: Element): boolean => {
            for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
                const ox = getComputedStyle(p).overflowX;
                if (ox === 'auto' || ox === 'scroll' || ox === 'hidden' || ox === 'clip') {
                    return true;
                }
            }
            return false;
        };
        const fuori: { nome: string; destra: number; larghezza: number }[] = [];
        for (const el of Array.from(document.body.querySelectorAll('*'))) {
            const r = el.getBoundingClientRect();
            if (r.width > 0 && r.right > finestra + 1 && visibile(el) && !scorreDaSolo(el)) {
                fuori.push({ nome: descrivi(el), destra: Math.round(r.right), larghezza: Math.round(r.width) });
            }
        }
        fuori.sort((a, b) => b.larghezza - a.larghezza);

        const nonTestuali = ['checkbox', 'radio', 'hidden', 'range', 'color', 'file', 'submit', 'button', 'reset', 'image'];
        const campiPiccoli: string[] = [];
        for (const el of Array.from(document.querySelectorAll('input, select, textarea'))) {
            if (el instanceof HTMLInputElement && nonTestuali.includes(el.type)) {
                continue;
            }
            if (!visibile(el)) {
                continue;
            }
            const px = parseFloat(getComputedStyle(el).fontSize);
            if (px < 16) {
                campiPiccoli.push(`${descrivi(el)}[name=${el.getAttribute('name') ?? ''}] ${px}px`);
            }
        }

        return {
            larghezzaPagina: document.documentElement.scrollWidth,
            larghezzaFinestra: finestra,
            piuLarghi: fuori.slice(0, 6).map((f) => `${f.nome} (largo ${f.larghezza}, fino a ${f.destra})`),
            campiPiccoli,
        };
    });
}

/**
 * Pagine che rispondono 403 di proposito all'utente con cui si apre l'area
 * (anche al super admin, per le pagine del gestionale), con il motivo.
 * Un 403 non elencato qui fa fallire il test; una voce che non risponde più
 * 403 anche.
 */
const ATTESI_403: Record<string, string> = {};

/**
 * Pagine il cui URL non si costruisce dai dati del tenant e2e, con il
 * motivo. Un URL non risolto e non elencato qui fa fallire il test: vanno
 * aggiunti i dati in RotteMobileDati.
 */
const SENZA_URL: Record<string, string> = {};

async function controllaPagina(page: Page, rotta: Rotta, superAdmin?: () => Promise<Page>): Promise<void> {
    const attuale = risolto().aree[areaDi(rotta)].find((r) => r.uri === rotta.uri);
    if (!attuale?.url) {
        const motivo = SENZA_URL[rotta.uri];
        expect(motivo, `${rotta.uri}: URL non risolto (${attuale?.motivo ?? 'rotta assente'}), servono i dati in RotteMobileDati`).toBeTruthy();
        test.skip(true, motivo);
    }
    expect(SENZA_URL[rotta.uri], `${rotta.uri}: l'URL ora si risolve, togliere la voce da SENZA_URL`).toBeUndefined();
    const url = attuale!.url!;

    let risposta = await page.goto(url, { waitUntil: 'load' });
    // Pagine della piattaforma: negate all'admin dell'associazione, si
    // riaprono con il super admin.
    if (risposta?.status() === 403 && superAdmin) {
        page = await superAdmin();
        risposta = await page.goto(url, { waitUntil: 'load' });
    }
    const status = risposta?.status() ?? 0;
    const atteso403 = ATTESI_403[rotta.uri];
    if (status === 403) {
        expect(atteso403, `${url}: 403 anche dopo il retry col super admin, non previsto in ATTESI_403`).toBeTruthy();
        test.skip(true, atteso403);
    }
    expect(atteso403, `${url} risponde ${status}, togliere la voce da ATTESI_403`).toBeUndefined();
    expect(status, `${url} risponde ${status}`).toBeLessThan(400);
    if (areaDi(rotta) !== 'pubblico') {
        // Una sessione persa farebbe passare la pagina di login al posto della vera
        expect(new URL(page.url()).pathname, `${url} rimanda al login`).not.toMatch(/\/login$/);
    }

    const m = await misura(page);
    expect(
        m.larghezzaPagina,
        `${url} scorre in orizzontale (${m.larghezzaPagina} > ${m.larghezzaFinestra}). Elementi più larghi: ${m.piuLarghi.join('; ')}`,
    ).toBeLessThanOrEqual(m.larghezzaFinestra);
    expect(m.campiPiccoli, `${url}: campi sotto i 16 px`).toEqual([]);
}

const areaPerUri = new Map<string, Area>();
for (const [area, rotte] of Object.entries(elencoStatico.aree) as [Area, Rotta[]][]) {
    for (const r of rotte) {
        areaPerUri.set(r.uri, area);
    }
}
function areaDi(rotta: Rotta): Area {
    return areaPerUri.get(rotta.uri) ?? 'pubblico';
}

/** Una pagina per area, con la sessione già aperta, riusata da tutti i test. */
function areaMobile(area: Area, titolo: string, accedi: (page: Page) => Promise<void>): void {
    test.describe(titolo, () => {
        let browser: Browser;
        let page: Page;
        let paginaSuper: Page | null = null;

        const nuovaPagina = async (): Promise<Page> => {
            const baseURL = test.info().project.use.baseURL;
            const contesto = await browser.newContext({ viewport: VIEWPORT, baseURL, locale: 'it-IT' });
            return contesto.newPage();
        };

        test.beforeAll(async ({ browser: b }: { browser: Browser }) => {
            browser = b;
            page = await nuovaPagina();
            await accedi(page);
        });

        test.afterAll(async () => {
            await page?.context().close();
            await paginaSuper?.context().close();
        });

        const superAdmin = area === 'admin'
            ? async (): Promise<Page> => {
                if (paginaSuper === null) {
                    paginaSuper = await nuovaPagina();
                    await loginAdmin(paginaSuper, SUPER_ADMIN.email, SUPER_ADMIN.password);
                }
                return paginaSuper;
            }
            : undefined;

        for (const rotta of elencoStatico.aree[area]) {
            test(`${rotta.uri} a 390 px`, async () => {
                await controllaPagina(page, rotta, superAdmin);
            });
        }
    });
}

areaMobile('admin', 'Gestionale (admin) a 390 px', async (page) => {
    await loginAdmin(page);
});

areaMobile('soci', 'Area soci a 390 px', async (page) => {
    const dati = risolto();
    await loginSocio(page, dati.socio_email, dati.socio_password);
});

areaMobile('account', 'Account del mini-sito a 390 px', async (page) => {
    await loginAccount(page, risolto().account_email);
});

areaMobile('pubblico', 'Pagine pubbliche (ospite) a 390 px', async () => {
    // Nessun accesso: ospite.
});

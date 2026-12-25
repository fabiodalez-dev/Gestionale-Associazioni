import { expect, test, type Page } from '@playwright/test';
import {
    azzeraThrottle,
    configuraFormIscrizione,
    emailUnica,
    fixture,
    inviaIscrizione,
    loginAccount,
    loginAdmin,
    nuovaSessione,
    registraAccount,
    statoRichiesta,
} from '../helpers';

/** Ammissione dei soci in una seduta del direttivo: dalle domande all'allegato del verbale. */

type Candidato = { email: string; nome: string };

/** Domanda di iscrizione fatta dal sito, con un nome che si riconosce nell'elenco. */
async function domanda(page: Page, prefisso: string, cognome: string): Promise<Candidato> {
    const email = emailUnica(prefisso);
    azzeraThrottle();
    await registraAccount(page, { nome: 'Candidato', cognome, email });
    await expect(page).toHaveURL(/login$/);
    fixture('verifica-account', { email });
    await loginAccount(page, email);
    await inviaIscrizione(page, { telefono: '+39 333 1112233', data_nascita: '1992-04-18' });
    await expect(page.getByText('Richiesta di iscrizione inviata!')).toBeVisible();
    await nuovaSessione(page);
    return { email, nome: `Candidato ${cognome}` };
}

/** Niente scorrimento orizzontale della pagina. */
async function senzaScorrimento(page: Page): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

async function percorso(page: Page, prefisso: string): Promise<void> {
    const ammesso = await domanda(page, `${prefisso}-a`, 'Ammessi');
    const respinto = await domanda(page, `${prefisso}-b`, 'Respinti');
    const rinviato = await domanda(page, `${prefisso}-c`, 'Rinviati');
    const riunione = fixture<{ riunione_id: string; titolo: string }>('crea-riunione', { titolo: `Ammissioni ${prefisso} ${Date.now()}`, svolta: 1 });

    // Dalle richieste alla riunione
    await loginAdmin(page);
    await page.goto('/richieste-iscrizione');
    await page.locator('#sedutaRiunione').selectOption(riunione.riunione_id);
    for (const { email } of [ammesso, respinto, rinviato]) {
        await page.locator('tr', { hasText: email }).getByLabel(/per la seduta/i).check();
    }
    await page.getByRole('button', { name: 'Porta in seduta' }).click();
    await expect(page).toHaveURL(new RegExp(`/riunioni/${riunione.riunione_id}/`));
    await expect(page.getByText('3 domande portate in seduta.')).toBeVisible();

    // Prima della delibera il PDF è una bozza
    const bozza = page.getByRole('link', { name: 'Bozza in PDF' });
    const pdf = await page.request.get((await bozza.getAttribute('href')) as string);
    expect(pdf.headers()['content-type']).toContain('application/pdf');

    await senzaScorrimento(page);

    // «Segna tutti ammessi», poi gli esiti diversi
    await page.getByRole('button', { name: 'Segna tutti ammessi' }).click();
    const esito = (candidato: Candidato) => page.getByLabel(`Esito per ${candidato.nome}`);
    await expect(esito(ammesso)).toHaveValue('ammesso');
    await expect(esito(rinviato)).toHaveValue('ammesso');
    // Con «Respinto» si aprono i voti su quella persona
    const rigaRespinto = page.locator('li.list-group-item', { hasText: respinto.nome });
    await expect(rigaRespinto.getByLabel('Contrari')).toBeHidden();
    await esito(respinto).selectOption('respinto');
    await expect(rigaRespinto.getByLabel('Contrari')).toBeVisible();
    await expect(rigaRespinto.getByText('Per respingere, i contrari')).toBeVisible();
    await esito(rinviato).selectOption('rinviato');
    await page.locator('#deliberaNumero').fill('7/E2E');
    await page.locator('#deliberaData').fill(new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Rome' }));
    page.on('dialog', (finestra) => finestra.accept());

    // Chi è respinto ha bisogno di un motivo; ciò che era scritto resta
    await page.getByRole('button', { name: 'Registra la delibera' }).click();
    await expect(page.getByText('Scrivi il motivo per chi è respinto').first()).toBeVisible();
    await expect(esito(rinviato)).toHaveValue('rinviato');
    expect(statoRichiesta(ammesso.email).socio_stato).not.toBe('Attivo');
    await page.getByLabel(`Motivo del rifiuto di ${respinto.nome}`).fill('Domanda incompleta');

    // Il voto comune è a favore: per respingere serve il voto su quella persona
    await page.getByRole('button', { name: 'Registra la delibera' }).click();
    await expect(rigaRespinto.getByText('il voto comune è a favore dell')).toBeVisible();
    await rigaRespinto.getByLabel('Favorevoli').fill('0');
    await rigaRespinto.getByLabel('Contrari').fill('1');
    await rigaRespinto.getByLabel('Astenuti').fill('0');
    await senzaScorrimento(page);
    await page.getByRole('button', { name: 'Registra la delibera' }).click();
    await expect(page.getByText('Delibera registrata.')).toBeVisible();
    await expect(page.getByText('Delibera n. 7/E2E')).toBeVisible();

    expect(statoRichiesta(ammesso.email).socio_stato).toBe('Attivo');
    const rifiuto = statoRichiesta(respinto.email);
    expect(rifiuto.motivo_rifiuto).toBe('Domanda incompleta');
    expect(rifiuto.socio_stato).not.toBe('Attivo');
    // Chi è rinviato si ritrova fra le domande da decidere
    await page.goto('/richieste-iscrizione');
    await expect(page.locator('tr', { hasText: rinviato.email }).getByLabel(/per la seduta/i)).toBeVisible();

    // Il verbale nasce con l'allegato
    await page.goto(`/riunioni/${riunione.riunione_id}`);
    await page.getByRole('button', { name: /Genera bozza verbale/i }).click();
    await expect(page).toHaveURL(/verbali/);
    const { verbale_id: verbale } = fixture<{ verbale_id: string }>('stato-riunione', { riunione: riunione.riunione_id });
    await page.goto(`/allegati/verbali/${verbale}`);
    await expect(page.getByText(/ammission\S*\.pdf/).first()).toBeVisible();

    await page.goto(`/riunioni/${riunione.riunione_id}/ammissioni`);
    await expect(page.getByRole('link', { name: 'Allegato in PDF' })).toBeVisible();
    await senzaScorrimento(page);
}

test.describe('Ammissione dei soci in una seduta', () => {
    // Tre domande dal sito prima della seduta: serve più del tempo normale
    test.slow();
    test.beforeEach(() => {
        azzeraThrottle();
        configuraFormIscrizione();
    });

    test('da computer', async ({ page }) => percorso(page, 'seduta'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'seduta-tel');
    });
});

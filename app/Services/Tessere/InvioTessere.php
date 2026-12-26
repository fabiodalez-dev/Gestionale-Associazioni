<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Email\EmailLayout;
use App\Services\Email\EmailPlaceholders;
use App\Services\Email\EmailService;
use App\Services\RegistroAttivita\Annota;
use App\Services\Soci\SocioActivityLogger;
use App\Settings\WalletSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Tessere per email, su richiesta della segreteria. L'email porta un link
 * firmato al PDF di quella sola tessera, non l'allegato.
 */
class InvioTessere
{
    public const TEMPLATE = 'invio_tessera';

    /** Tessere per volta. */
    public const MASSIMO = 500;

    public const GIORNI_LINK = 30;

    /** Entro questi minuti un secondo invio della stessa tessera è un doppio clic. */
    private const MINUTI_DOPPIO_CLIC = 10;

    public const SENZA_EMAIL = 'senza un indirizzo email che funziona';

    private const PULSANTI = ['pdf' => 'Scarica la tessera (PDF)', 'apple' => 'Aggiungi ad Apple Wallet', 'google' => 'Aggiungi a Google Wallet'];

    public function __construct(
        private readonly EmailService $email,
        private readonly EmailLayout $layout,
        private readonly SocioActivityLogger $storico,
    ) {}

    /** Perché oggi non si può mandare niente; null se si può. */
    public function impedimento(Associazione $associazione): ?string
    {
        return match (true) {
            ! $this->email->isConfigured($associazione) => 'La posta non è configurata: nessuna tessera inviata. Imposta il server SMTP in Email → Impostazioni SMTP.',
            $this->modello($associazione) === null => 'Il modello «Invio della tessera» è spento: nessuna tessera inviata. Accendilo in Email → Template.',
            default => null,
        };
    }

    /**
     * Mette in coda un'email per tessera.
     *
     * @param  Collection<int, Tessera>  $tessere  già nel perimetro di chi invia
     * @return array{in_coda: int, esclusi: list<array{tessera: string|null, nome: string, motivo: string}>}
     */
    public function invia(Associazione $associazione, Collection $tessere): array
    {
        $modello = $this->modello($associazione);
        $wallet = $associazione->impostazioni(WalletSettings::class);
        $formati = array_keys(array_filter(['pdf' => true, 'apple' => $wallet->apple(), 'google' => $wallet->google()]));
        $lotto = (string) Str::uuid();
        $priorita = $tessere->count() === 1 ? 3 : 5;
        $inCoda = 0;
        $esclusi = [];

        foreach ($tessere as $tessera) {
            $motivo = $modello === null ? 'modello spento' : DB::transaction(
                fn (): ?string => $this->accoda($associazione, $tessera->id, $modello, $formati, $lotto, $priorita)
            );
            if ($motivo === null) {
                $inCoda++;
            } else {
                $esclusi[] = ['tessera' => $tessera->id, 'nome' => (string) $tessera->socio?->nome_completo, 'motivo' => $motivo];
            }
        }

        Annota::invio(Tessera::class, 'Invio delle tessere', $inCoda);

        return ['in_coda' => $inCoda, 'esclusi' => $esclusi];
    }

    /** Link firmato a tempo. Porta anche il socio: se la tessera passa a un altro, il link vecchio non la mostra. */
    public static function link(Tessera $tessera, string $formato = 'pdf'): string
    {
        return URL::temporarySignedRoute('tessere.scarica', now()->addDays(self::GIORNI_LINK), [
            'tessera' => $tessera->id, 'socio' => $tessera->socio_id, 'formato' => $formato,
        ]);
    }

    /**
     * Tiene per un giorno l'elenco delle tessere appena emesse in blocco.
     *
     * @param  list<string>  $ids
     */
    public function ricordaEmesse(Associazione $associazione, array $ids): string
    {
        $lotto = (string) Str::uuid();
        Cache::put(self::chiaveEmesse($associazione, $lotto), $ids, now()->addDay());

        return $lotto;
    }

    /** @return list<string> */
    public function emesse(Associazione $associazione, string $lotto): array
    {
        return Cache::get(self::chiaveEmesse($associazione, $lotto), []);
    }

    private static function chiaveEmesse(Associazione $associazione, string $lotto): string
    {
        return 'tessere-emesse:'.$associazione->id.':'.$lotto;
    }

    /**
     * Il lucchetto sulla tessera fa vedere al secondo clic l'email del primo.
     *
     * @param  array{oggetto: string, corpo: string}  $modello
     * @param  list<string>  $formati
     * @return string|null motivo per cui resta fuori, null se è in coda
     */
    private function accoda(Associazione $associazione, string $id, array $modello, array $formati, string $lotto, int $priorita): ?string
    {
        $tessera = Tessera::query()->forAssociazione($associazione->id)->lockForUpdate()->find($id);
        $socio = $tessera?->socio;
        if ($tessera === null || $socio === null) {
            return 'tessera eliminata';
        }
        $motivo = $tessera->motivoNonInviabile();
        if ($motivo !== null) {
            return $motivo;
        }
        if ($tessera->emailInCoda()->exists()) {
            return 'già in coda';
        }
        if ($tessera->inviata_il?->gt(now()->subMinutes(self::MINUTI_DOPPIO_CLIC))) {
            return 'già inviata pochi minuti fa';
        }
        $destinatario = self::destinatario($socio);
        if ($destinatario === null) {
            return self::SENZA_EMAIL;
        }

        $valori = EmailPlaceholders::buildValues($associazione, $socio, [
            'NUMERO_TESSERA' => $tessera->numero_tessera,
            'ANNO_VALIDITA' => AnnoSociale::per($associazione)->etichetta($tessera->anno_validita),
            'DATA_SCADENZA' => $tessera->data_scadenza->format('d/m/Y'),
            'LINK_TESSERA' => self::link($tessera),
        ]);
        $pulsanti = $this->pulsanti($tessera, $formati);
        $corpo = $modello['corpo'];
        if (! str_contains($corpo, '{PULSANTI_TESSERA}') && ! str_contains($corpo, '{LINK_TESSERA}')) {
            // Un modello riscritto senza link manderebbe un'email senza tessera
            $corpo .= '<p>{PULSANTI_TESSERA}</p>';
        }

        $this->email->queueEmail(
            $associazione->id,
            $destinatario['email'],
            $destinatario['nome'],
            // L'oggetto si legge nella coda e nel registro: niente link che apre la tessera
            html_entity_decode(EmailPlaceholders::render($modello['oggetto'], [...$valori, 'LINK_TESSERA' => '', 'PULSANTI_TESSERA' => '']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            // Senza socio: è un'email di servizio, parte anche a chi ha rifiutato le comunicazioni
            $this->layout->wrap(EmailPlaceholders::render($corpo, [...$valori, 'PULSANTI_TESSERA' => $pulsanti]), $associazione),
            $socio->id,
            $lotto,
            self::TEMPLATE,
            $priorita,
            $tessera->id,
        );
        $this->storico->log($socio, 'Invio Tessera', 'Tessera '.$tessera->numero_tessera.' messa in coda per email');

        return null;
    }

    /**
     * @return array{oggetto: string, corpo: string}|null null se il modello è spento
     */
    private function modello(Associazione $associazione): ?array
    {
        $salvato = $this->email->getTemplate($associazione->id, self::TEMPLATE);
        if ($salvato !== null) {
            return $salvato->attivo ? ['oggetto' => (string) $salvato->oggetto, 'corpo' => (string) $salvato->corpo_html] : null;
        }
        $predefinito = DefaultEmailTemplates::all()[self::TEMPLATE];

        return ['oggetto' => $predefinito['oggetto'], 'corpo' => $predefinito['corpo_html']];
    }

    /**
     * Per un minorenne si scrive a chi ne ha la tutela.
     *
     * @return array{email: string, nome: string}|null
     */
    private static function destinatario(Socio $socio): ?array
    {
        if ($socio->isMinorenne() && filled($socio->tutore_email)) {
            return ['email' => $socio->tutore_email, 'nome' => $socio->tutore_nome ?: $socio->nome_completo];
        }

        return filled($socio->email) && ! $socio->emailNonFunziona() ? ['email' => $socio->email, 'nome' => $socio->nome_completo] : null;
    }

    /** @param  list<string>  $formati */
    private function pulsanti(Tessera $tessera, array $formati): string
    {
        return implode(' ', array_map(fn (string $formato): string => '<a href="'.e(self::link($tessera, $formato)).'" style="display:inline-block;margin:0 6px 8px 0;padding:10px 18px;background:'
            .($formato === 'pdf' ? '#0D9488' : '#1F2937').';color:#ffffff;border-radius:6px;text-decoration:none;">'.self::PULSANTI[$formato].'</a>', $formati));
    }
}

<?php

namespace App\Services\Verifica;

use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Services\Tessere\TesseraQrService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Codici di verifica pubblica dei documenti PDF (#77): ricevute delle
 * quote e attestati annuali di volontariato.
 *
 * Il codice è di 12 caratteri Crockford base32 (60 bit da random_bytes),
 * stampato come XXXX-XXXX-XXXX con un QR che punta alla pagina di
 * verifica. La rotta NON è firmata: il codice stesso fa da capability e
 * deve poter essere digitato a mano.
 *
 * Fuori scope per scelta: attestati di partecipazione agli eventi (non
 * esistono) e ricevute delle donazioni (solo email, nessun PDF). La
 * tabella li accoglierebbe con un nuovo `tipo`.
 */
class DocumentoVerificaService
{
    /** Alfabeto Crockford base32: niente I, L, O, U. */
    public const ALFABETO = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const LUNGHEZZA = 12;

    public function __construct(private readonly TesseraQrService $qr) {}

    /**
     * Codice della ricevuta, creato al primo uso (le ricevute emesse prima
     * di questa funzione lo ricevono alla prima stampa del PDF).
     */
    public function perRicevuta(Ricevuta $ricevuta, ?Socio $socio = null): DocumentoVerificabile
    {
        $esistente = $this->perOrigine($ricevuta)
            ->where('tipo', DocumentoVerificabile::TIPO_RICEVUTA)
            ->oldest()
            ->first();

        if ($esistente !== null) {
            return $esistente;
        }

        $nome = $ricevuta->intestatario_nome ?? $socio?->nome;
        $cognome = $ricevuta->intestatario_cognome ?? $socio?->cognome;

        return $this->crea($ricevuta, DocumentoVerificabile::TIPO_RICEVUTA, [
            'associazione_id' => $ricevuta->associazione_id,
            'nominativo_abbreviato' => self::nominativoAbbreviato($nome, $cognome),
            'riferimento' => $ricevuta->numero.'/'.$ricevuta->anno,
            'data_documento' => ($ricevuta->emessa_at ?? now())->toDateString(),
            'importo' => $ricevuta->importo,
        ]);
    }

    /**
     * Codice dell'attestato di volontariato di un socio per un anno. Se il
     * totale delle ore non è cambiato riusa il codice già stampato;
     * altrimenti annulla il precedente (che dichiarava un totale diverso)
     * e ne emette uno nuovo.
     */
    public function perAttestatoVolontariato(Socio $socio, int $anno, float $totale): DocumentoVerificabile
    {
        return DB::transaction(function () use ($socio, $anno, $totale): DocumentoVerificabile {
            $validi = $this->perOrigine($socio)
                ->where('tipo', DocumentoVerificabile::TIPO_ATTESTATO_VOLONTARIATO)
                ->where('riferimento', (string) $anno)
                ->whereNull('annullato_at')
                ->latest()
                ->lockForUpdate()
                ->get();

            $corrente = $validi->first();

            if ($corrente !== null && round((float) $corrente->ore, 2) === round($totale, 2)) {
                return $corrente;
            }

            if ($validi->isNotEmpty()) {
                DocumentoVerificabile::allTenants()
                    ->whereKey($validi->modelKeys())
                    ->update(['annullato_at' => now()]);
            }

            return $this->crea($socio, DocumentoVerificabile::TIPO_ATTESTATO_VOLONTARIATO, [
                'associazione_id' => $socio->associazione_id,
                'nominativo_abbreviato' => self::nominativoAbbreviato($socio->nome, $socio->cognome),
                'riferimento' => (string) $anno,
                'data_documento' => now()->toDateString(),
                'ore' => round($totale, 2),
            ]);
        });
    }

    /**
     * Annulla i codici ancora validi di un'origine (ricevuta o socio).
     * Va chiamato in modo esplicito PRIMA di cancellare l'origine: il
     * cascade del database non fa scattare gli eventi Eloquent.
     */
    public function annullaPerOrigine(Model $origine): int
    {
        return $this->perOrigine($origine)
            ->whereNull('annullato_at')
            ->update(['annullato_at' => now()]);
    }

    /**
     * Annulla la ricevuta della quota (se ne ha una) prima che la quota,
     * e con lei la ricevuta, venga cancellata.
     */
    public function annullaPerQuota(Quota $quota): int
    {
        $ricevuta = Ricevuta::allTenants()->where('quota_id', $quota->getKey())->first();

        return $ricevuta !== null ? $this->annullaPerOrigine($ricevuta) : 0;
    }

    /**
     * Eliminazione definitiva del socio: le sue quote e ricevute vanno via
     * per cascade, quindi si annullano prima le ricevute e gli attestati.
     */
    public function annullaPerSocio(Socio $socio): int
    {
        $ricevute = Ricevuta::allTenants()
            ->whereIn('quota_id', Quota::allTenants()->where('socio_id', $socio->getKey())->select('id'))
            ->pluck('id');

        $annullati = DocumentoVerificabile::allTenants()
            ->where('origine_type', (new Ricevuta)->getMorphClass())
            ->whereIn('origine_id', $ricevute)
            ->whereNull('annullato_at')
            ->update(['annullato_at' => now()]);

        return $annullati + $this->annullaPerOrigine($socio);
    }

    /**
     * Eliminazione dell'associazione: i codici restano (la FK è SET NULL)
     * perché le ricevute già stampate risultino annullate e non false, ma
     * senza il nominativo, che va via con il resto dei dati del tenant.
     */
    public function annullaPerAssociazione(Associazione $associazione): int
    {
        $documenti = fn (): Builder => DocumentoVerificabile::allTenants()
            ->where('associazione_id', $associazione->getKey());

        $annullati = $documenti()->whereNull('annullato_at')->update(['annullato_at' => now()]);
        $documenti()->update(['nominativo_abbreviato' => null]);

        return $annullati;
    }

    /**
     * Documento corrispondente al codice digitato o letto dal QR, null se
     * il codice è malformato o inesistente. Ricerca su tutte le
     * associazioni: la verifica è pubblica e senza tenant.
     */
    public function trova(?string $codice): ?DocumentoVerificabile
    {
        $normalizzato = self::normalizza($codice);

        if ($normalizzato === null) {
            return null;
        }

        return DocumentoVerificabile::allTenants()->where('codice', $normalizzato)->first();
    }

    /**
     * URL pubblico di verifica (stampato nel QR), con il codice leggibile.
     */
    public function url(DocumentoVerificabile $documento): string
    {
        return route('verifica-documento.show', ['codice' => $documento->codice_formattato]);
    }

    /**
     * QR del link di verifica in SVG, per l'embed nei PDF Dompdf.
     */
    public function qrSvg(DocumentoVerificabile $documento): string
    {
        return $this->qr->generateSvg($this->url($documento), 3);
    }

    /**
     * Codice normalizzato (maiuscolo, senza trattini né spazi, I/L→1,
     * O→0), null se non è un codice valido.
     */
    public static function normalizza(?string $codice): ?string
    {
        if ($codice === null) {
            return null;
        }

        $codice = strtr(strtoupper((string) preg_replace('/[\s\-]+/', '', $codice)), ['I' => '1', 'L' => '1', 'O' => '0']);

        if (strlen($codice) !== self::LUNGHEZZA || strspn($codice, self::ALFABETO) !== self::LUNGHEZZA) {
            return null;
        }

        return $codice;
    }

    /**
     * Nuovo codice casuale: ogni byte di random_bytes fornisce 5 bit (256 è
     * multiplo di 32, quindi la distribuzione resta uniforme).
     */
    public static function generaCodice(): string
    {
        $codice = '';

        foreach (str_split(random_bytes(self::LUNGHEZZA)) as $byte) {
            $codice .= self::ALFABETO[ord($byte) & 31];
        }

        return $codice;
    }

    /**
     * Nome e iniziale del cognome ("Mario R."): la verifica è pubblica,
     * niente cognome completo né codice fiscale.
     */
    public static function nominativoAbbreviato(?string $nome, ?string $cognome): ?string
    {
        $nome = trim((string) $nome);
        $cognome = trim((string) $cognome);
        $nominativo = trim($nome.' '.($cognome !== '' ? mb_strtoupper(mb_substr($cognome, 0, 1)).'.' : ''));

        return $nominativo !== '' ? mb_substr($nominativo, 0, 120) : null;
    }

    /**
     * @return Builder<DocumentoVerificabile>
     */
    private function perOrigine(Model $origine): Builder
    {
        return DocumentoVerificabile::allTenants()
            ->where('origine_type', $origine->getMorphClass())
            ->where('origine_id', $origine->getKey());
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    private function crea(Model $origine, string $tipo, array $dati): DocumentoVerificabile
    {
        for ($tentativo = 1; ; $tentativo++) {
            $codice = self::generaCodice();

            if (DocumentoVerificabile::allTenants()->where('codice', $codice)->exists()) {
                continue;
            }

            try {
                return DocumentoVerificabile::create($dati + [
                    'codice' => $codice,
                    'tipo' => $tipo,
                    'origine_type' => $origine->getMorphClass(),
                    'origine_id' => $origine->getKey(),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Collisione concorrente sul codice (60 bit: praticamente mai)
                if ($tentativo >= 5) {
                    throw $e;
                }
            }
        }
    }
}

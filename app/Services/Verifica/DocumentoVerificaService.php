<?php

namespace App\Services\Verifica;

use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\DocumentoVerificabile;
use App\Models\Quota;
use App\Models\RegistroArchiviato;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Verbale;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Codici di verifica pubblica dei documenti PDF (#77): ricevute di
 * quote e donazioni (#379), attestati annuali di volontariato e attestati di partecipazione.
 *
 * Il codice è di 12 caratteri Crockford base32 (60 bit da random_bytes),
 * stampato come XXXX-XXXX-XXXX con un QR che punta alla pagina di
 * verifica. La rotta NON è firmata: il codice stesso fa da capability e
 * deve poter essere digitato a mano.
 */
class DocumentoVerificaService
{
    /** Alfabeto Crockford base32: niente I, L, O, U. */
    public const ALFABETO = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const LUNGHEZZA = 12;

    public function __construct(private readonly TesseraQrService $qr) {}

    /**
     * Codice della ricevuta, creato al primo uso (le ricevute emesse prima
     * di questa funzione lo ricevono alla prima stampa del PDF). Due prime
     * stampe in parallelo (invio in coda e download) non creano due codici:
     * la seconda insert collide su chiave_valida e restituisce il primo.
     */
    public function perRicevuta(Ricevuta $ricevuta, ?Socio $socio = null): DocumentoVerificabile
    {
        $tipo = $ricevuta->donazione_id !== null ? DocumentoVerificabile::TIPO_RICEVUTA_DONAZIONE : DocumentoVerificabile::TIPO_RICEVUTA;
        $esistente = $this->perOrigine($ricevuta)
            ->where('tipo', $tipo)
            ->oldest()
            ->first();

        if ($esistente !== null) {
            return $esistente;
        }

        $nome = $ricevuta->intestatario_nome ?? $socio?->nome;
        $cognome = $ricevuta->intestatario_cognome ?? $socio?->cognome;

        return $this->crea($ricevuta, $tipo, [
            'chiave_valida' => DocumentoVerificabile::TIPO_RICEVUTA.':'.$ricevuta->getKey(),
            'associazione_id' => $ricevuta->associazione_id,
            'nominativo_abbreviato' => $ricevuta->donazione_id !== null ? $this->donatore($ricevuta) : self::nominativoAbbreviato($nome, $cognome),
            'riferimento' => $ricevuta->numero.'/'.$ricevuta->anno,
            'data_documento' => OraItaliana::di($ricevuta->emessa_at ?? now())->toDateString(),
            'importo' => $ricevuta->importo,
        ]);
    }

    /**
     * Codice dell'attestato di volontariato di un socio per un anno. Se il
     * totale delle ore non è cambiato riusa il codice già stampato;
     * altrimenti annulla il precedente (che dichiarava un totale diverso)
     * e ne emette uno nuovo.
     *
     * Il lockForUpdate non blocca nulla quando non c'è ancora alcuna riga:
     * l'unicità la garantisce chiave_valida. Se una richiesta parallela ha
     * emesso il codice per prima si riparte e lo si riusa (stesso totale) o
     * lo si sostituisce (totale diverso).
     */
    public function perAttestatoVolontariato(Socio $socio, int $anno, float $totale): DocumentoVerificabile
    {
        $chiave = DocumentoVerificabile::TIPO_ATTESTATO_VOLONTARIATO.':'.$socio->getKey().':'.$anno;

        for ($tentativo = 1; ; $tentativo++) {
            $documento = DB::transaction(function () use ($socio, $anno, $totale, $chiave): DocumentoVerificabile {
                $validi = $this->perOrigine($socio)
                    ->where('tipo', DocumentoVerificabile::TIPO_ATTESTATO_VOLONTARIATO)
                    ->where('riferimento', (string) $anno)
                    ->whereNull('annullato_at')
                    ->latest()
                    ->lockForUpdate()
                    ->get();

                $corrente = $validi->first();

                if ($corrente !== null && self::stesseOre($corrente, $totale)) {
                    return $corrente;
                }

                if ($validi->isNotEmpty()) {
                    DocumentoVerificabile::allTenants()
                        ->whereKey($validi->modelKeys())
                        ->update(['annullato_at' => now(), 'chiave_valida' => null]);
                }

                return $this->crea($socio, DocumentoVerificabile::TIPO_ATTESTATO_VOLONTARIATO, [
                    'chiave_valida' => $chiave,
                    'associazione_id' => $socio->associazione_id,
                    'nominativo_abbreviato' => self::nominativoAbbreviato($socio->nome, $socio->cognome),
                    'riferimento' => (string) $anno,
                    'data_documento' => OraItaliana::oggi()->toDateString(),
                    'ore' => round($totale, 2),
                ]);
            });

            // Codice emesso da una richiesta parallela con un totale diverso:
            // si ripete il giro, che lo annulla e ne emette uno corretto
            if (self::stesseOre($documento, $totale) || $tentativo >= 3) {
                return $documento;
            }
        }
    }

    /**
     * Codice dell'attestato di partecipazione: uno per attestato, creato
     * quando si rilascia. Se il nome del socio è stato corretto, la verifica
     * segue il nome che si legge sul PDF.
     */
    public function perAttestatoPartecipazione(AttestatoPartecipazione $attestato, Socio $socio): DocumentoVerificabile
    {
        $nominativo = self::nominativoAbbreviato($socio->nome, $socio->cognome);
        $esistente = $this->perOrigine($attestato)->oldest()->first();

        if ($esistente !== null) {
            $esistente->update(['nominativo_abbreviato' => $nominativo]);

            return $esistente;
        }

        return $this->crea($attestato, DocumentoVerificabile::TIPO_ATTESTATO_PARTECIPAZIONE, [
            'chiave_valida' => DocumentoVerificabile::TIPO_ATTESTATO_PARTECIPAZIONE.':'.$attestato->getKey(),
            'associazione_id' => $attestato->associazione_id,
            'nominativo_abbreviato' => $nominativo,
            'riferimento' => $attestato->titolo,
            'data_documento' => $attestato->data_al->toDateString(),
            'ore' => $attestato->ore,
        ]);
    }

    /**
     * Codice del verbale, creato alla prima firma con codice e annullato se si
     * riapre. Niente titolo: la verifica è pubblica.
     */
    public function perVerbale(Verbale $verbale, string $impronta): DocumentoVerificabile
    {
        return $this->diVerbale($verbale) ?? $this->crea($verbale, DocumentoVerificabile::TIPO_VERBALE, [
            'chiave_valida' => DocumentoVerificabile::TIPO_VERBALE.':'.$verbale->getKey(),
            'associazione_id' => $verbale->associazione_id,
            'riferimento' => $verbale->numero_completo,
            'data_documento' => $verbale->data_riunione->toDateString(),
            'impronta' => $impronta,
        ]);
    }

    /**
     * Codice di un registro archiviato (#384). Il codice c'è già, perché è
     * stampato nel PDF: qui si salva con l'impronta di quel file.
     */
    public function perRegistro(RegistroArchiviato $registro, DocumentoVerificabile $documento, string $impronta): DocumentoVerificabile
    {
        $tipo = DocumentoVerificabile::REGISTRI[$registro->tipo];
        $documento->fill([
            'associazione_id' => $registro->associazione_id,
            'tipo' => $tipo,
            'origine_type' => $registro->getMorphClass(),
            'origine_id' => $registro->getKey(),
            'riferimento' => trim($registro->anno.($registro->parti > 1 ? ' ('.$registro->parte.'/'.$registro->parti.')' : '')) ?: null,
            'data_documento' => OraItaliana::oggi()->toDateString(),
            'impronta' => $impronta,
            'chiave_valida' => $tipo.':'.$registro->getKey(),
        ])->save();

        return $documento;
    }

    public function diVerbale(Verbale $verbale): ?DocumentoVerificabile
    {
        return $this->perOrigine($verbale)->whereNull('annullato_at')->first();
    }

    private static function stesseOre(DocumentoVerificabile $documento, float $totale): bool
    {
        return round((float) $documento->ore, 2) === round($totale, 2);
    }

    /**
     * Annulla i codici ancora validi di un'origine (ricevuta, socio o attestato).
     * Va chiamato in modo esplicito PRIMA di cancellare l'origine: il
     * cascade del database non fa scattare gli eventi Eloquent.
     */
    public function annullaPerOrigine(Model $origine): int
    {
        return $this->perOrigine($origine)
            ->whereNull('annullato_at')
            ->update(['annullato_at' => now(), 'chiave_valida' => null]);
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
     * Ricevute delle quote e attestati di partecipazione del socio: vanno
     * letti PRIMA dell'eliminazione definitiva, perché se ne vanno per cascade.
     *
     * @return list<string>
     */
    public function documentiDelSocio(Socio $socio): array
    {
        return Ricevuta::allTenants()
            ->whereIn('quota_id', Quota::allTenants()->where('socio_id', $socio->getKey())->select('id'))
            ->pluck('id')
            ->merge(AttestatoPartecipazione::query()->withoutGlobalScopes()->where('socio_id', $socio->getKey())->pluck('id'))
            ->map(fn ($id): string => (string) $id)
            ->values()
            ->all();
    }

    /**
     * Eliminazione definitiva del socio: annulla i codici delle sue
     * ricevute e degli attestati di partecipazione (raccolti con
     * documentiDelSocio prima del DELETE) e di quelli di volontariato. Va
     * chiamato DOPO che il DELETE è riuscito, così un fallimento non lascia
     * annullati i documenti di un socio che esiste ancora.
     *
     * @param  list<string>|null  $documenti  null = li legge ora
     */
    public function annullaPerSocio(Socio $socio, ?array $documenti = null): int
    {
        $documenti ??= $this->documentiDelSocio($socio);

        $annullati = $documenti === [] ? 0 : DocumentoVerificabile::allTenants()
            ->whereIn('origine_type', [(new Ricevuta)->getMorphClass(), (new AttestatoPartecipazione)->getMorphClass()])
            ->whereIn('origine_id', $documenti)
            ->whereNull('annullato_at')
            ->update(['annullato_at' => now(), 'chiave_valida' => null]);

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
        $documenti()->update(['nominativo_abbreviato' => null, 'chiave_valida' => null]);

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
     * QR del link di verifica, per un <img> nei PDF.
     */
    public function qrPdf(DocumentoVerificabile $documento): string
    {
        return $this->qr->perPdf($this->url($documento));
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

    /** Il codice fiscale arrivato dopo può dire che il donatore è un ente, da scrivere per intero. */
    public function aggiornaDonatore(Ricevuta $ricevuta): void
    {
        $this->perOrigine($ricevuta)->where('tipo', DocumentoVerificabile::TIPO_RICEVUTA_DONAZIONE)
            ->update(['nominativo_abbreviato' => $this->donatore($ricevuta)]);
    }

    /**
     * Il donatore nella verifica pubblica. Il nome è un campo solo e non si sa
     * dove comincia il cognome: di una persona restano le iniziali. Un ente,
     * che ha un codice fiscale di 11 cifre, si legge per intero.
     */
    private function donatore(Ricevuta $ricevuta): ?string
    {
        if ((bool) $ricevuta->donazione()->withoutGlobalScopes()->value('anonimo')) {
            return 'Anonimo';
        }
        $nome = trim((string) $ricevuta->intestatario_nome);
        if ($nome === '') {
            return null;
        }
        if (preg_match('/^\d{11}$/', (string) $ricevuta->intestatario_codice_fiscale) !== 1) {
            $nome = implode(' ', array_map(fn (string $parola): string => mb_strtoupper(mb_substr($parola, 0, 1)).'.', (array) preg_split('/\s+/', $nome)));
        }

        return mb_substr($nome, 0, 120);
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
     * Nuovo codice. Se $dati['chiave_valida'] è già occupata (richiesta
     * parallela arrivata prima) restituisce il documento che la occupa.
     *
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
                // Lettura con lock: in REPEATABLE READ vede la riga appena
                // confermata dall'altra transazione, non la fotografia iniziale
                $vincitore = isset($dati['chiave_valida'])
                    ? DocumentoVerificabile::allTenants()->where('chiave_valida', $dati['chiave_valida'])->lockForUpdate()->first()
                    : null;

                if ($vincitore !== null) {
                    return $vincitore;
                }

                // Collisione concorrente sul codice (60 bit: praticamente mai)
                if ($tentativo >= 5) {
                    throw $e;
                }
            }
        }
    }
}

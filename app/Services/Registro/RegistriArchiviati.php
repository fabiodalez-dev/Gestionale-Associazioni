<?php

namespace App\Services\Registro;

use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Collection as Righe;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Copie dei registri ufficiali che non cambiano più (#384). Del protocollo si
 * archivia un anno finito, e una copia nuova annulla il codice della precedente.
 * Libro soci e registro dei volontari si archiviano interi com'erano quel
 * giorno: le copie di giorni diversi restano tutte valide.
 */
class RegistriArchiviati
{
    /** Righe per ogni PDF. */
    public const BLOCCO = 150;

    public function __construct(
        private readonly LibroSociService $libro,
        private readonly PdfABlocchi $pdf,
        private readonly DocumentoVerificaService $verifiche,
        private readonly LogoAssociazione $logo,
    ) {}

    /** @return Collection<int, RegistroArchiviato> una riga per ogni PDF */
    public function archivia(Associazione $associazione, string $tipo, ?int $anno, Utente $utente): Collection
    {
        $righe = $this->righe($tipo, $anno);
        if ($righe->isEmpty()) {
            throw ValidationException::withMessages(['registro' => 'Il registro è vuoto: non c\'è niente da archiviare.']);
        }
        $contenuto = self::contenuto($tipo, $righe);
        $this->rifiutaUguale($tipo, $anno, $contenuto);

        $cartella = $this->pdf->nuovaCartella();
        $nuovi = [];
        try {
            // Il codice va stampato nel PDF, l'impronta si conosce solo dopo: per questo sta nella pagina di verifica
            $parti = $tipo === RegistroArchiviato::VOLONTARI ? 1 : (int) ceil($righe->count() / self::BLOCCO);
            $codici = array_map(fn (): DocumentoVerificabile => new DocumentoVerificabile(['codice' => DocumentoVerificaService::generaCodice()]), range(1, $parti));
            $file = $this->pdf->renderizza($this->blocchi($associazione, $tipo, $anno, $righe, $codici), self::vista($tipo), $cartella, ['paper' => 'a4', 'orientation' => 'landscape']);

            return DB::transaction(function () use ($associazione, $tipo, $anno, $utente, $righe, $contenuto, $codici, $file, &$nuovi): Collection {
                // Due clic insieme non fanno due copie
                Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
                $this->rifiutaUguale($tipo, $anno, $contenuto);
                if ($tipo === RegistroArchiviato::PROTOCOLLO) {
                    $this->copie($tipo, $anno)->each(fn (RegistroArchiviato $r) => $this->verifiche->annullaPerOrigine($r));
                }
                $lotto = (string) Str::uuid();
                foreach ($file as $i => $percorso) {
                    $registro = RegistroArchiviato::create([
                        'associazione_id' => $associazione->id, 'tipo' => $tipo, 'anno' => $anno, 'lotto' => $lotto, 'parte' => $i + 1, 'parti' => count($file),
                        'righe' => $righe->count(), 'contenuto' => $contenuto, 'archiviato_da' => $utente->id,
                    ]);
                    $this->verifiche->perRegistro($registro, $codici[$i], (string) hash_file('sha256', $percorso));
                    $nuovi[] = $registro->addMedia($percorso)->usingFileName($registro->nomeFile())->toMediaCollection(RegistroArchiviato::COLLEZIONE);
                }

                return RegistroArchiviato::query()->where('lotto', $lotto)->with('verifica')->orderBy('parte')->get()->toBase();
            });
        } catch (Throwable $e) {
            // Il database torna indietro da solo, i file no
            foreach ($nuovi as $media) {
                rescue(fn () => Storage::disk($media->disk)->deleteDirectory(dirname($media->getPathRelativeToRoot())));
            }
            throw $e;
        } finally {
            File::deleteDirectory($cartella);
        }
    }

    /** Il file salvato, solo se è ancora quello archiviato. */
    public function percorso(RegistroArchiviato $registro): ?string
    {
        $media = $registro->getFirstMedia(RegistroArchiviato::COLLEZIONE);
        $percorso = $media?->getPath();

        return $percorso !== null && is_file($percorso) && hash_equals((string) $registro->verifica?->impronta, (string) hash_file('sha256', $percorso)) ? $percorso : null;
    }

    /** Toglie la copia con tutte le sue parti. I codici restano, annullati. */
    public function elimina(RegistroArchiviato $registro): void
    {
        DB::transaction(fn () => RegistroArchiviato::query()->where('lotto', $registro->lotto)->get()->each(function (RegistroArchiviato $parte): void {
            $this->verifiche->annullaPerOrigine($parte);
            $parte->delete();
        }));
    }

    /**
     * Quello che serve al riquadro nelle pagine dei registri, null per chi non
     * può vederlo. Del protocollo dice anche se la copia valida è superata.
     *
     * @return array{tipo: string, anno: int|null, copie: Collection<string, Collection<int, RegistroArchiviato>>, superata: bool}|null
     */
    public function riquadro(?Utente $utente, string $tipo, ?int $anno = null): ?array
    {
        if ($utente === null || $utente->cannot('elenca', [RegistroArchiviato::class, $tipo]) || ($tipo === RegistroArchiviato::PROTOCOLLO && ! self::annoFinito($anno))) {
            return null;
        }
        $copie = $this->copie($tipo, $anno);
        $valida = $copie->first(fn (RegistroArchiviato $r): bool => $r->verifica?->isAnnullato() === false);

        return ['tipo' => $tipo, 'anno' => $anno, 'copie' => $copie->toBase()->groupBy('lotto'),
            'superata' => $tipo === RegistroArchiviato::PROTOCOLLO && $valida !== null && $valida->contenuto !== self::contenuto($tipo, $this->righe($tipo, $anno))];
    }

    public static function annoFinito(?int $anno): bool
    {
        return $anno !== null && $anno >= 2000 && $anno < OraItaliana::oggi()->year;
    }

    /** @return Righe<int, RegistroArchiviato> dalla più recente */
    private function copie(string $tipo, ?int $anno): Righe
    {
        return RegistroArchiviato::query()->where('tipo', $tipo)->where('anno', $anno)->with(['verifica', 'autore'])->orderByDesc('created_at')->orderBy('lotto')->orderBy('parte')->get();
    }

    private function rifiutaUguale(string $tipo, ?int $anno, string $contenuto): void
    {
        $uguale = $this->copie($tipo, $anno)->first(fn (RegistroArchiviato $r): bool => $r->contenuto === $contenuto && $r->verifica?->isAnnullato() === false
            && ($tipo === RegistroArchiviato::PROTOCOLLO || $r->created_at?->gte(OraItaliana::mezzanotte())));
        if ($uguale !== null) {
            throw ValidationException::withMessages(['registro' => 'C\'è già una copia uguale, archiviata il '.OraItaliana::di($uguale->created_at)?->format('d/m/Y').'.']);
        }
    }

    /** @return Collection<int, mixed> */
    private function righe(string $tipo, ?int $anno): Collection
    {
        return match ($tipo) {
            RegistroArchiviato::PROTOCOLLO => RegistrazioneProtocollo::query()->where('anno', $anno)->orderBy('numero')->with('precedente')->get()->toBase(),
            RegistroArchiviato::LIBRO_SOCI => collect($this->libro->righe()),
            default => VolontarioRegistro::query()->orderBy('numero')->get()->toBase(),
        };
    }

    /**
     * Impronta dei dati stampati, per sapere se il registro è cambiato dopo la copia.
     *
     * @param  Collection<int, mixed>  $righe
     */
    private static function contenuto(string $tipo, Collection $righe): string
    {
        $giorno = fn (?\DateTimeInterface $d): ?string => $d?->format('Y-m-d');

        return hash('sha256', (string) json_encode($righe->map(fn (mixed $r): array => match ($tipo) {
            RegistroArchiviato::PROTOCOLLO => [$r->numero_completo, $giorno($r->created_at), $giorno($r->data), $r->verso, $r->mezzo, $r->corrispondente, $r->oggetto, $r->riferimento,
                $r->precedente?->numero_completo, $giorno($r->annullata_il), $r->motivo_annullo],
            RegistroArchiviato::LIBRO_SOCI => [$r['progressivo'], $r['anno'], $r['socio']->id, $r['socio']->cognome, $r['socio']->nome, $r['socio']->numero_socio, $r['socio']->codice_fiscale,
                $giorno($r['socio']->data_nascita), $giorno($r['socio']->data_iscrizione), $r['socio']->stato, $r['delibera_numero'], $giorno($r['delibera_data']),
                $giorno($r['cessazione']?->data), $r['cessazione']?->tipo, $r['cessazione']?->motivo],
            default => [$r->numero, $r->sezione, $r->nome_completo, $r->codice_fiscale, $r->nato_a, $giorno($r->nato_il), $r->residenza, $giorno($r->iniziato_il), $giorno($r->cessato_il)],
        })->values()->all(), JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function vista(string $tipo): string
    {
        return match ($tipo) {
            RegistroArchiviato::PROTOCOLLO => 'adempimenti.pdf.protocollo',
            RegistroArchiviato::LIBRO_SOCI => 'registro.libro-soci.pdf',
            default => 'adempimenti.pdf.volontari',
        };
    }

    /**
     * I dati di ogni PDF, uno alla volta.
     *
     * @param  Collection<int, mixed>  $righe
     * @param  list<DocumentoVerificabile>  $codici
     * @return iterable<int, array<string, mixed>>
     */
    private function blocchi(Associazione $associazione, string $tipo, ?int $anno, Collection $righe, array $codici): iterable
    {
        $quando = OraItaliana::adesso();
        $archivio = fn (int $i): array => ['archivio' => ['quando' => $quando, 'parte' => $i + 1, 'parti' => count($codici), 'codice' => $codici[$i]->codice_formattato,
            'url' => $this->verifiche->url($codici[$i]), 'qr' => $this->verifiche->qrPdf($codici[$i])]];
        $intestazione = ['associazione' => $associazione, 'logoImg' => $this->logo->imgPdf($associazione, 'height:50px; width:auto;')];

        if ($tipo === RegistroArchiviato::VOLONTARI) {
            yield $intestazione + $archivio(0) + ['volontari' => $righe];

            return;
        }
        $prima = null;
        foreach ($righe->chunk(self::BLOCCO)->values() as $i => $blocco) {
            $blocco = $blocco->values();
            if ($tipo === RegistroArchiviato::PROTOCOLLO) {
                yield $intestazione + $archivio($i) + ['anno' => $anno, 'registrazioni' => $blocco];

                continue;
            }
            yield $archivio($i) + [
                'anno' => null, 'campi' => CampiLibroSoci::perArchivio(), 'associazione' => $associazione, 'totaliPerAnno' => $righe->countBy('anno')->all(),
                'totaleParti' => count($codici), 'generatoIl' => $quando->format('d/m/Y H:i'), 'righe' => $blocco->all(), 'parte' => $i + 1, 'annoPrecedente' => $prima,
            ];
            $prima = $blocco->last()['anno'];
        }
    }
}

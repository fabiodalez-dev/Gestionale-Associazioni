<?php

namespace App\Services\Fatture;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Services\Economia\PrimaNotaService;
use App\Settings\AsdFiscoSettings;
use App\Support\ScorporoIva;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Ciclo delle fatture: totali, numerazione, emissione del file XML, incassi e
 * pagamenti in prima nota.
 */
class FattureService
{
    public const CATEGORIA_ENTRATE = 'Fatture emesse';

    public function __construct(private FatturaXml $xml, private PrimaNotaService $primaNota) {}

    /**
     * Righe con il totale e somme della fattura, in centesimi interi.
     *
     * @param  list<array{descrizione: string, quantita: string|float, prezzo: string|float}>  $righe
     * @return array{righe: list<array{descrizione: string, quantita: string, prezzo: string, totale: string}>, imponibile: string, imposta: string, totale: string}
     */
    public static function calcola(array $righe, float $aliquota): array
    {
        $calcolate = [];
        $imponibile = 0;
        foreach ($righe as $riga) {
            $quantita = (int) round((float) $riga['quantita'] * 100);
            $totale = (int) round($quantita * ScorporoIva::inCentesimi($riga['prezzo']) / 100);
            $imponibile += $totale;
            $calcolate[] = [
                'descrizione' => trim($riga['descrizione']),
                'quantita' => self::euro($quantita),
                'prezzo' => self::euro(ScorporoIva::inCentesimi($riga['prezzo'])),
                'totale' => self::euro($totale),
            ];
        }
        $imposta = (int) round($imponibile * round($aliquota * 100) / 10000);

        return [
            'righe' => $calcolate,
            'imponibile' => self::euro($imponibile),
            'imposta' => self::euro($imposta),
            'totale' => self::euro($imponibile + $imposta),
        ];
    }

    /**
     * Numera la bozza e salva il file XML. Il numero non cambia se la fattura,
     * scartata dal Sistema di interscambio, viene corretta e riemessa; il
     * progressivo del file sì, perché un nome già usato viene rifiutato.
     */
    public function emetti(FatturaEmessa $fattura): void
    {
        DB::transaction(function () use ($fattura): void {
            // La riga dell'associazione mette in fila le emissioni contemporanee
            $associazione = Associazione::query()->lockForUpdate()->findOrFail($fattura->associazione_id);
            $fattura->refresh();
            if (! $fattura->isBozza()) {
                throw ValidationException::withMessages(['fattura' => 'La fattura è già stata emessa.']);
            }

            $cliente = $fattura->contattoEsterno;
            $manca = $this->xml->mancanti($associazione, $cliente);
            if ($manca !== []) {
                throw ValidationException::withMessages(['fattura' => ['Mancano dati per emettere la fattura:', ...$manca]]);
            }

            $emesse = FatturaEmessa::query()->forAssociazione($associazione->id);
            $anno = $fattura->data->year;
            // Fatture già emesse con un altro programma: si continua da lì
            $partenza = $associazione->fatturazione();
            if ($fattura->numero === null || $fattura->anno !== $anno) {
                if ($fattura->numero !== null) {
                    throw ValidationException::withMessages(['fattura' => "La fattura ha già il numero {$fattura->numeroCompleto()}: la data deve restare nel {$fattura->anno}."]);
                }
                $ultima = (clone $emesse)->where('anno', $anno)->orderByDesc('numero')->first();
                if ($ultima !== null && $fattura->data->lt($ultima->data)) {
                    throw ValidationException::withMessages(['fattura' => "La data non può precedere quella dell'ultima fattura emessa ({$ultima->data->format('d/m/Y')})."]);
                }
                $fattura->numero = max($ultima->numero ?? 0, $partenza->ultimo_numero_anno === $anno ? $partenza->ultimo_numero : 0) + 1;
                $fattura->anno = $anno;
            }

            $fattura->progressivo_invio = max((int) (clone $emesse)->max('progressivo_invio'), $partenza->ultimo_progressivo) + 1;
            $fattura->cliente = $cliente->only(['nome', 'partita_iva', 'codice_fiscale', 'indirizzo', 'cap', 'comune', 'provincia', 'nazione', 'codice_destinatario', 'pec']);
            $fattura->stato = FatturaEmessa::STATO_EMESSA;
            $fattura->compensata = $this->compensa($fattura);

            try {
                $fattura->xml = $this->xml->genera($fattura, $associazione);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['fattura' => 'Il file non rispetta lo schema della fattura elettronica: '.$e->getMessage()]);
            }
            $fattura->save();
        });
    }

    /**
     * Vero se la nota di credito riduce una fattura ancora da incassare; se
     * la fattura è già incassata il denaro va restituito, e la nota si salda
     * con un'uscita.
     */
    private function compensa(FatturaEmessa $nota): bool
    {
        if ($nota->tipo !== FatturaEmessa::TIPO_NOTA_CREDITO || $nota->fattura_collegata_id === null) {
            return false;
        }
        $fattura = FatturaEmessa::query()->lockForUpdate()->findOrFail($nota->fattura_collegata_id);
        if ($fattura->isBozza()) {
            throw ValidationException::withMessages(['fattura' => 'La fattura da rettificare è stata riaperta: riemettila prima della nota di credito.']);
        }
        $giaStornato = $fattura->noteCredito->sum(fn (FatturaEmessa $n) => ScorporoIva::inCentesimi((string) $n->importoDovuto()));
        if (ScorporoIva::inCentesimi((string) $nota->importoDovuto()) > ScorporoIva::inCentesimi((string) $fattura->importoDovuto()) - $giaStornato) {
            throw ValidationException::withMessages(['fattura' => 'La nota di credito supera quanto resta da stornare della fattura '.$fattura->numeroCompleto().'.']);
        }

        return $fattura->incassata_il === null;
    }

    /** Fattura scartata dal Sistema di interscambio: si corregge e si riemette. */
    public function riapri(FatturaEmessa $fattura): void
    {
        DB::transaction(function () use ($fattura): void {
            // Stesso ordine di emetti(): associazione, documento, fattura rettificata
            Associazione::query()->lockForUpdate()->findOrFail($fattura->associazione_id);
            $fattura = FatturaEmessa::query()->lockForUpdate()->findOrFail($fattura->id);
            if ($fattura->isBozza() || $fattura->incassata_il !== null) {
                throw ValidationException::withMessages(['fattura' => 'Si riapre solo una fattura emessa e non incassata.']);
            }
            if ($fattura->noteCredito()->exists()) {
                throw ValidationException::withMessages(['fattura' => 'La fattura ha una nota di credito: se è stata scartata, riapri prima quella.']);
            }
            if ($fattura->compensata && $fattura->fatturaCollegata()->lockForUpdate()->first()?->incassata_il !== null) {
                throw ValidationException::withMessages(['fattura' => 'La fattura rettificata è già saldata: annulla prima il suo saldo.']);
            }
            // Il cliente si rilegge dai contatti, che di solito si correggono dopo lo scarto
            $fattura->update(['stato' => FatturaEmessa::STATO_BOZZA, 'xml' => null, 'cliente' => null, 'compensata' => false]);
        });
    }

    public function incassa(FatturaEmessa $fattura, string $data, ?string $metodo, ?string $utenteId): void
    {
        DB::transaction(function () use ($fattura, $data, $metodo, $utenteId): void {
            $fattura = FatturaEmessa::query()->lockForUpdate()->findOrFail($fattura->id);
            if (! $fattura->isDaSaldare()) {
                throw ValidationException::withMessages(['fattura' => 'La fattura non è da incassare.']);
            }
            $fattura->update(['incassata_il' => $data]);
            $notaCredito = $fattura->tipo === FatturaEmessa::TIPO_NOTA_CREDITO;
            $tipo = $notaCredito ? Movimento::TIPO_USCITA : Movimento::TIPO_ENTRATA;

            $this->primaNota->registraDocumento($fattura, [
                'associazione_id' => $fattura->associazione_id,
                'tipo' => $tipo,
                'importo' => $fattura->daIncassare(),
                'data' => $data,
                'categoria_id' => $this->primaNota->categoria($fattura->associazione_id, self::CATEGORIA_ENTRATE, $tipo)?->id,
                'descrizione' => ucfirst($fattura->etichetta()).' — '.($fattura->cliente['nome'] ?? ''),
                'metodo' => $metodo,
                'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
                'registrato_da' => $utenteId,
            ]);
        });
    }

    /**
     * @param  bool  $conBonifico  lo dice la banca o la distinta dei bonifici, non chi registra a mano
     * @param  bool  $contoConfermato  il bonifico è andato sull'IBAN della fattura, che da ora è un conto conosciuto
     */
    public function paga(FatturaRicevuta $fattura, string $data, ?string $metodo, ?string $categoriaId, ?string $utenteId, bool $conBonifico = false, bool $contoConfermato = false): void
    {
        DB::transaction(function () use ($fattura, $data, $metodo, $categoriaId, $utenteId, $conBonifico, $contoConfermato): void {
            $fattura = FatturaRicevuta::query()->lockForUpdate()->findOrFail($fattura->id);
            if ($fattura->pagata_il !== null) {
                throw ValidationException::withMessages(['fattura' => 'La fattura risulta già pagata.']);
            }
            // Bolletta azzerata da un conguaglio: si chiude senza movimento
            if ((float) $fattura->totale === 0.0 && (float) $fattura->ritenuta === 0.0) {
                $fattura->update(['pagata_il' => $data]);

                return;
            }
            if ($fattura->daPagare() <= 0) {
                throw ValidationException::withMessages(['fattura' => 'Non resta niente da pagare: controlla totale e ritenuta.']);
            }
            $conto = $fattura->pagamentoDi($data, $conBonifico, 'fattura');
            $tipo = $fattura->isNotaCredito() ? Movimento::TIPO_ENTRATA : Movimento::TIPO_USCITA;
            $categoria = $categoriaId !== null ? CategoriaMovimento::query()->where('tipo', $tipo)->find($categoriaId) : null;
            $fattura->update(['pagata_il' => $data, 'categoria_id' => $categoria->id ?? null, 'iban_confermato' => $contoConfermato && $fattura->iban !== null]);

            $this->primaNota->registraDocumento($fattura, [
                'associazione_id' => $fattura->associazione_id,
                'tipo' => $tipo,
                'importo' => $fattura->daPagare(),
                'data' => $data,
                'categoria_id' => $categoria->id ?? null,
                'descrizione' => ($fattura->isNotaCredito() ? 'Nota di credito ' : 'Fattura ').$fattura->numero.' — '.$fattura->fornitore,
                'metodo' => $metodo,
                'conto_id' => $conto,
                'registrato_da' => $utenteId,
            ]);
        });
    }

    /** Annulla incasso o pagamento: toglie il movimento e riapre il documento. */
    public function annullaPagamento(FatturaEmessa|FatturaRicevuta $fattura): void
    {
        DB::transaction(function () use ($fattura): void {
            $this->primaNota->annullaDocumento($fattura);
            $fattura->update($fattura instanceof FatturaEmessa ? ['incassata_il' => null] : ['pagata_il' => null, 'iban_confermato' => false]);
            if ($fattura instanceof FatturaRicevuta) {
                $fattura->annullaBonifico();
            }
        });
    }

    private static function euro(int $centesimi): string
    {
        return number_format($centesimi / 100, 2, '.', '');
    }
}

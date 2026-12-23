<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Pratica da presentare al RUNTS o al Registro delle attività sportive: tipo,
 * termine calcolato dalla data dell'evento, documenti già pronti. L'invio si fa
 * sul portale.
 */
class PraticaRegistro extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    /**
     * Termini del D.M. 106/2020, art. 20 (testo modificato dal D.M. 2/2026),
     * dell'art. 48 D.Lgs. 117/2017 e dell'art. 6 D.Lgs. 39/2021.
     *
     * @var array<string, array{registro: string, nome: string, evento: string, termine: string|null, documenti: list<string>}>
     */
    public const TIPI = [
        'iscrizione' => ['registro' => 'RUNTS', 'nome' => 'Iscrizione', 'evento' => 'Data di inizio della pratica', 'termine' => null, 'documenti' => [
            'Atto costitutivo, o dichiarazione che non si trova',
            'Statuto adeguato al Codice del Terzo settore e registrato all\'Agenzia delle entrate',
            'Ultimi due bilanci approvati, con i verbali di approvazione (se l\'ente è già attivo)',
            'Attestazione di adesione a una rete associativa (se aderisce)',
            'Accettazione e requisiti dei componenti dell\'organo di controllo (se previsto)',
        ]],
        'statuto' => ['registro' => 'RUNTS', 'nome' => 'Modifica dello statuto', 'evento' => 'Data dell\'assemblea', 'termine' => '+30 days', 'documenti' => [
            'Nuovo statuto registrato all\'Agenzia delle entrate',
            'Verbale dell\'assemblea straordinaria, in un file separato',
        ]],
        'cariche' => ['registro' => 'RUNTS', 'nome' => 'Cambio delle cariche sociali', 'evento' => 'Data della nomina', 'termine' => '+30 days', 'documenti' => [
            'Verbale di nomina',
            'Generalità, poteri e data di nomina di ogni componente',
            'Accettazione e requisiti dei componenti dell\'organo di controllo (se cambia)',
        ]],
        'dati' => ['registro' => 'RUNTS', 'nome' => 'Cambio di sede, contatti o attività', 'evento' => 'Data della variazione', 'termine' => '+30 days', 'documenti' => [
            'Delibera della variazione (se serve)',
        ]],
        'bilancio' => ['registro' => 'RUNTS', 'nome' => 'Deposito del bilancio', 'evento' => 'Chiusura dell\'esercizio', 'termine' => '+180 days', 'documenti' => [
            'Bilancio o rendiconto per cassa approvato',
            'Rendiconti delle raccolte fondi',
            'Relazione dell\'organo di controllo e del revisore (se nominati)',
            'Bilancio sociale (se dovuto)',
        ]],
        'numeri' => ['registro' => 'RUNTS', 'nome' => 'Numero di soci, volontari e lavoratori (ODV e APS)', 'evento' => 'Anno a cui si riferiscono i dati (31 dicembre)', 'termine' => 'giugno', 'documenti' => []],
        'sport' => ['registro' => 'Registro sport', 'nome' => 'Aggiornamento annuale', 'evento' => 'Anno a cui si riferiscono i dati (31 dicembre)', 'termine' => 'gennaio', 'documenti' => [
            'Dati dell\'associazione e statuto vigente',
            'Componenti dell\'organo amministrativo',
            'Elenco dei tesserati',
            'Attività sportive, didattiche e formative dell\'anno',
        ]],
    ];

    protected $table = 'pratiche_registri';

    protected $fillable = [
        'associazione_id',
        'tipo',
        'evento_il',
        'documenti',
        'inviata_il',
        'numero_pratica',
        'conclusa_il',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'evento_il' => 'date',
            'documenti' => 'array',
            'inviata_il' => 'date',
            'conclusa_il' => 'date',
        ];
    }

    public function nome(): string
    {
        return (self::TIPI[$this->tipo]['registro'] ?? '').': '.(self::TIPI[$this->tipo]['nome'] ?? $this->tipo);
    }

    /** Ultimo giorno utile, null se la pratica non ha un termine. */
    public function entro(): ?Carbon
    {
        $termine = self::TIPI[$this->tipo]['termine'] ?? null;

        return match ($termine) {
            null => null,
            'gennaio' => Carbon::create($this->evento_il->year + 1, 1, 31),
            'giugno' => Carbon::create($this->evento_il->year + 1, 6, 30),
            default => Carbon::instance($this->evento_il->copy()->modify($termine)),
        };
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereNull('inviata_il')->get()
            ->filter(fn (self $p) => $p->entro()?->betweenIncluded($dal, $al) ?? false)
            ->map(fn (self $p) => ['titolo' => $p->nome(), 'dettaglio' => 'Pratica da inviare', 'data' => $p->entro(), 'url' => route('pratiche.show', $p)])
            ->values()->all();
    }
}

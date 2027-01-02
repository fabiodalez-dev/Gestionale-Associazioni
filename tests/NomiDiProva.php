<?php

namespace Tests;

/**
 * Nomi e cognomi per `fake()` nelle prove. Quelli di Faker sono pochi e comuni:
 * ogni tanto al socio di contorno capitava proprio «Verdi», o lo stesso cognome
 * di un altro, e un `assertDontSee` falliva senza motivo.
 *
 * Questi non si trovano nelle pagine né nelle prove, e non si ripetono finché ce
 * ne sono. Anche vie, città ed email di Faker ne sono fatte.
 */
final class NomiDiProva
{
    private const UOMINI = [
        'Alighiero', 'Amerigo', 'Anastasio', 'Arcibaldo', 'Arduino', 'Aroldo', 'Ausonio', 'Bacchisio', 'Battista', 'Bettino', 'Bortolo', 'Cirino', 'Damiano', 'Domiziano',
        'Edilio', 'Egisto', 'Eliziario', 'Eriberto', 'Erminio', 'Eusebio', 'Eustachio', 'Folco', 'Furio', 'Gavino', 'Gerlando', 'Giacinto', 'Giobbe', 'Ilario', 'Ippolito',
        'Laerte', 'Lamberto', 'Liborio', 'Manfredi', 'Muzio', 'Nazzareno', 'Odone', 'Orfeo', 'Osvaldo', 'Pericle', 'Priamo', 'Romolo', 'Rosolino', 'Serse', 'Silverio',
        'Tancredi', 'Teseo', 'Timoteo', 'Tolomeo', 'Ulrico', 'Vinicio',
    ];

    private const DONNE = [
        'Annunziata', 'Artemide', 'Assunta', 'Bibiana', 'Brigitta', 'Cassiopea', 'Cesidia', 'Cleopatra', 'Clodovea', 'Concetta', 'Cosetta', 'Diamante', 'Doriana', 'Edvige',
        'Eufemia', 'Filomena', 'Flaviana', 'Gelsomina', 'Genziana', 'Gilda', 'Graziella', 'Guendalina', 'Ileana', 'Ivonne', 'Loredana', 'Lucrezia', 'Maddalena', 'Marianita',
        'Maruska', 'Mietta', 'Mirella', 'Morgana', 'Nayade', 'Ninfa', 'Nunzia', 'Olimpia', 'Ortensia', 'Penelope', 'Piccarda', 'Prisca', 'Rosalba', 'Samira', 'Selvaggia',
        'Sibilla', 'Soriana', 'Ursula', 'Violante', 'Vitalba', 'Zelida',
    ];

    private const RADICI = ['Bald', 'Brug', 'Calv', 'Corb', 'Dond', 'Falz', 'Frig', 'Gavr', 'Grim', 'Lomb', 'Manf', 'Nold', 'Orsat', 'Pelg', 'Quart', 'Rav', 'Stref', 'Tamb', 'Trev', 'Ubald', 'Vend', 'Zamb'];

    private const FINALI = ['acchi', 'aldi', 'andri', 'aschi', 'atelli', 'egari', 'elloni', 'ennati', 'eschi', 'etroni', 'iconi', 'ignani', 'imberti', 'ioletti', 'occhi', 'olari', 'ombelli', 'onati', 'ordani', 'osetti', 'ubini', 'uzzoli'];

    /** @var array<string, list<string>> i nomi ancora da usare, già mescolati */
    private array $restano = [];

    public function firstName(?string $gender = null): string
    {
        return match ($gender ?? ['male', 'female'][random_int(0, 1)]) {
            'male' => $this->firstNameMale(),
            default => $this->firstNameFemale(),
        };
    }

    public function firstNameMale(): string
    {
        return $this->prossimo('uomini', self::UOMINI);
    }

    public function firstNameFemale(): string
    {
        return $this->prossimo('donne', self::DONNE);
    }

    public function lastName(): string
    {
        return $this->prossimo('cognomi', self::cognomi());
    }

    /** @return list<string> */
    public static function tutti(): array
    {
        return [...self::UOMINI, ...self::DONNE, ...self::cognomi()];
    }

    /** @return list<string> */
    private static function cognomi(): array
    {
        static $cognomi = [];
        if ($cognomi === []) {
            foreach (self::RADICI as $radice) {
                foreach (self::FINALI as $finale) {
                    $cognomi[] = $radice.$finale;
                }
            }
        }

        return $cognomi;
    }

    /** @param  list<string>  $elenco */
    private function prossimo(string $quale, array $elenco): string
    {
        if (($this->restano[$quale] ?? []) === []) {
            shuffle($elenco);
            $this->restano[$quale] = $elenco;
        }

        return (string) array_pop($this->restano[$quale]);
    }
}

<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Cancella i token dell'API scaduti da più di un giorno, con la stessa regola
 * di AuthenticateApiV1: chi ha una scadenza sua segue quella, gli altri il
 * limite di sistema. sanctum:prune-expired applica il limite a tutti, e
 * toglierebbe anche token ancora buoni.
 */
class TokenPulisci extends Command
{
    protected $signature = 'token:pulisci';

    protected $description = 'Cancella i token personali dell\'API scaduti da più di un giorno';

    public function handle(): int
    {
        $ieri = now()->subDay();
        $minuti = config('sanctum.expiration');
        $tolti = PersonalAccessToken::query()->where('expires_at', '<', $ieri)
            ->when(is_numeric($minuti) && (int) $minuti > 0, fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereNull('expires_at')->where('created_at', '<', $ieri->copy()->subMinutes((int) $minuti))))
            ->delete();
        $this->info('Token scaduti cancellati: '.$tolti);

        return self::SUCCESS;
    }
}

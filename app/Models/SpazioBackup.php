<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo spazio esterno dove vanno le copie dei backup. Una riga sola: riguarda
 * l'intera installazione.
 *
 * @property array{host: string, porta: int, utente: string, password: string, cartella: string, tls: bool, bucket: string, regione: string} $dati
 */
class SpazioBackup extends Model
{
    use HasUuids;

    public const FTP = 'ftp';

    public const SFTP = 'sftp';

    public const S3 = 's3';

    protected $table = 'spazi_backup';

    protected $fillable = ['tipo', 'dati', 'chiave_host', 'copie', 'attivo'];

    protected $hidden = ['dati'];

    protected function casts(): array
    {
        return ['dati' => 'encrypted:array', 'copie' => 'integer', 'attivo' => 'boolean'];
    }

    /** I dati si leggono solo con la chiave dell'applicazione che li ha cifrati. */
    public function leggibile(): bool
    {
        try {
            $this->getAttribute('dati');

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /** Una sottocartella solo nostra: qui si cancellano le copie vecchie, e lo spazio può essere di più installazioni. */
    public function cartella(): string
    {
        return ltrim(trim($this->dati['cartella'], '/').'/gestionale-'.substr((string) $this->id, 0, 8), '/');
    }
}

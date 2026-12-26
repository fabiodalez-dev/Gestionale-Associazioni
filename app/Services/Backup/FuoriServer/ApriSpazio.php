<?php

namespace App\Services\Backup\FuoriServer;

use App\Models\SpazioBackup;
use App\Rules\HostSmtpPubblico;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionOptions;
use phpseclib4\Net\SFTP;
use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Apre il collegamento con lo spazio esterno. L'indirizzo si controlla a ogni
 * apertura e ci si collega all'IP controllato, non al nome: così il pannello
 * non diventa un modo per raggiungere la rete interna del server.
 */
class ApriSpazio
{
    /** Secondi di attesa prima di arrendersi. */
    private const ATTESA = 15;

    /** @param  int  $byte  quanto si sta per mandare: serve a S3 per sapere quanto aspettare */
    public function apri(SpazioBackup $spazio, int $byte = 0): SpazioEsterno
    {
        $dati = $spazio->dati;
        $ip = $this->indirizzoPubblico($dati['host'], $dati['porta']);

        return match ($spazio->tipo) {
            SpazioBackup::SFTP => (new SpazioSftp(new SFTP($ip, $dati['porta'], self::ATTESA), $spazio->cartella()))
                ->accedi($spazio->chiave_host, $dati['utente'], $dati['password']),
            SpazioBackup::S3 => new SpazioFlysystem($this->s3($dati, self::attesaS3($byte)), $spazio->cartella()),
            default => new SpazioFlysystem($this->ftp($ip, $dati), $spazio->cartella()),
        };
    }

    /** La chiave con cui si presenta ora il server SFTP, in base64. */
    public function chiaveHost(SpazioBackup $spazio): string
    {
        $dati = $spazio->dati;

        return SpazioSftp::chiave(new SFTP($this->indirizzoPubblico($dati['host'], $dati['porta']), $dati['porta'], self::ATTESA));
    }

    /**
     * Il client HTTP conta come silenzio anche il tempo in cui manda i dati:
     * l'attesa deve bastare all'intero archivio, almeno a 2 Mbit/s.
     */
    public static function attesaS3(int $byte): int
    {
        return self::ATTESA * 2 + intdiv($byte, 250_000);
    }

    private function indirizzoPubblico(string $host, int $porta): string
    {
        $indirizzi = HostSmtpPubblico::indirizziAmmessi($host, $porta) ?? [];
        // L'elenco di Symfony comprende anche gli IPv4 dentro IPv6 e le reti dei provider
        if ($indirizzi === [] || IpUtils::checkIp($indirizzi[0], IpUtils::PRIVATE_SUBNETS)) {
            throw new RuntimeException('Il server «'.$host.'» non si trova o non è un indirizzo pubblico.');
        }

        return $indirizzi[0];
    }

    /** @param  array{utente: string, password: string, porta: int, tls: bool, ...}  $dati */
    private function ftp(string $ip, array $dati): Filesystem
    {
        if (! extension_loaded('ftp')) {
            throw new RuntimeException('Su questo server manca l\'estensione «ftp» di PHP. Attivala dal pannello dell\'hosting oppure usa SFTP o S3.');
        }

        return new Filesystem(new FtpAdapter(new FtpConnectionOptions(
            host: $ip,
            root: '',
            username: $dati['utente'],
            password: $dati['password'],
            port: $dati['porta'],
            ssl: $dati['tls'],
            timeout: self::ATTESA,
            // Altrimenti il server FTP potrebbe mandarci verso un altro indirizzo
            ignorePassiveAddress: true,
        )));
    }

    /** @param  array{host: string, porta: int, utente: string, password: string, bucket: string, regione: string, ...}  $dati */
    private function s3(array $dati, int $attesa): Filesystem
    {
        $http = (new NoPrivateNetworkHttpClient(HttpClient::create()))->withOptions(['max_redirects' => 0, 'timeout' => $attesa]);

        return new Filesystem(new AsyncAwsS3Adapter(new S3Client([
            // La porta entra nella firma: quella solita va lasciata fuori, come fanno i server
            'endpoint' => 'https://'.$dati['host'].($dati['porta'] === 443 ? '' : ':'.$dati['porta']),
            'region' => $dati['regione'],
            'accessKeyId' => $dati['utente'],
            'accessKeySecret' => $dati['password'],
            'pathStyleEndpoint' => 'true',
        ], null, $http), $dati['bucket']));
    }
}

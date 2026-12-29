<?php

namespace Tests\Feature\Adempimenti;

use App\Services\Adempimenti\LetturaEmail;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Dati per il protocollo da una PEC o da un'email (#320). */
class LetturaEmailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 10:00:00');
    }

    public static function daticert(string $tipo = 'posta-certificata', string $prima = '', string $giorno = '21/12/2026'): string
    {
        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            {$prima}<postacert tipo="{$tipo}" errore="nessuno">
              <intestazione>
                <mittente>ambiente@pec.comune.example.it</mittente>
                <destinatari tipo="certificato">noi@pec.example.it</destinatari>
                <destinatari tipo="esterno">altri@example.it</destinatari>
                <risposte>ambiente@pec.comune.example.it</risposte>
                <oggetto>Osservazioni VIA: è tutto &amp; subito</oggetto>
              </intestazione>
              <dati>
                <gestore-emittente>Gestore</gestore-emittente>
                <data zona="+0100"><giorno>{$giorno}</giorno><ora>10:11:12</ora></data>
                <identificativo>opec12345.20261221.01@pec.gestore.example</identificativo>
              </dati>
            </postacert>
            XML;
    }

    /** Busta come la scrivono i gestori: firmata fuori, con dentro testo, messaggio originale e daticert.xml. */
    public static function busta(string $xml, string $codifica = 'base64', string $dentro = "Subject: Originale\r\n\r\nCiao"): string
    {
        $corpo = $codifica === 'base64' ? chunk_split(base64_encode($xml)) : quoted_printable_encode($xml);

        return implode("\r\n", [
            'Return-Path: <posta-certificata@pec.gestore.example>', 'From: "Per conto di: ambiente@pec.comune.example.it"', ' <posta-certificata@pec.gestore.example>',
            'To: noi@pec.example.it', 'Subject: POSTA CERTIFICATA: Osservazioni', 'Date: Mon, 21 Dec 2026 10:11:13 +0100', 'Message-ID: <altro@pec.gestore.example>', 'MIME-Version: 1.0',
            'Content-Type: multipart/signed; protocol="application/pkcs7-signature"; micalg=sha-256;', "\tboundary=\"----FIRMA\"", '', 'Busta firmata', '------FIRMA',
            'Content-Type: multipart/mixed; boundary=parti', '', '--parti', 'Content-Type: text/plain; charset=utf-8', '', 'Messaggio di posta certificata', '--parti',
            'Content-Type: message/rfc822; name="postacert.eml"', 'Content-Disposition: attachment; filename="postacert.eml"', '', $dentro, '--parti',
            'Content-Type: application/xml; name="daticert.xml"', 'Content-Transfer-Encoding: '.$codifica, 'Content-Disposition: attachment; filename="daticert.xml"', '', $corpo, '--parti--', '',
            '------FIRMA', 'Content-Type: application/pkcs7-signature; name="smime.p7s"', '', 'AAAA', '------FIRMA--', '',
        ]);
    }

    /** @return array<string, array{string}> */
    public static function codifiche(): array
    {
        return ['base64' => ['base64'], 'quoted-printable' => ['quoted-printable']];
    }

    #[DataProvider('codifiche')]
    public function test_pec_ricevuta(string $codifica): void
    {
        $this->assertSame([
            'verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-21', 'corrispondente' => 'ambiente@pec.comune.example.it',
            'oggetto' => 'Osservazioni VIA: è tutto & subito', 'identificativo_messaggio' => 'opec12345.20261221.01@pec.gestore.example', 'ricevuta' => false,
        ], app(LetturaEmail::class)->leggi(self::busta(self::daticert(), $codifica)));
    }

    public function test_una_ricevuta_riguarda_una_pec_mandata_da_noi(): void
    {
        foreach (['accettazione', 'avvenuta-consegna', 'errore-consegna'] as $tipo) {
            $dati = app(LetturaEmail::class)->leggi(self::busta(self::daticert($tipo)));

            $this->assertSame(['uscita', 'noi@pec.example.it, altri@example.it', true], [$dati['verso'], $dati['corrispondente'], $dati['ricevuta']]);
        }
    }

    public function test_non_si_guarda_dentro_il_messaggio_allegato(): void
    {
        // Una PEC normale che ne inoltra un'altra: la busta esterna qui non ha daticert.xml
        $inoltro = str_replace('name="daticert.xml"', 'name="altro.xml"', self::busta('<x/>', dentro: self::busta(self::daticert())));

        $dati = app(LetturaEmail::class)->leggi($inoltro);

        $this->assertSame([null, 'email', 'POSTA CERTIFICATA: Osservazioni'], [$dati['verso'], $dati['mezzo'], $dati['oggetto']]);
    }

    public function test_xml_pericoloso_o_rotto_si_ignora(): void
    {
        $entita = self::daticert(prima: '<!DOCTYPE postacert [<!ENTITY x SYSTEM "file:///etc/passwd">]>');
        foreach ([$entita, '<postacert', '<altro/>', ''] as $xml) {
            $dati = app(LetturaEmail::class)->leggi(self::busta($xml));

            $this->assertSame('email', $dati['mezzo']);
            $this->assertStringNotContainsString('root:', (string) json_encode($dati));
        }
    }

    public function test_email_normale(): void
    {
        $dati = app(LetturaEmail::class)->leggi("\xEF\xBB\xBFFrom: =?UTF-8?Q?Citt=C3=A0_di_X?= <info@example.it>\nSubject: =?ISO-8859-1?Q?Perch=E9?=\n =?UTF-8?B?IG5vPw==?=\nDate: Sun, 20 Dec 2026 23:30:00 +0000 (UTC)\nMessage-Id: <abc 1@example.it>\n\nTesto");

        $this->assertSame([
            // Le 23:30 UTC in Italia sono già il giorno dopo
            'verso' => null, 'mezzo' => 'email', 'data' => '2026-12-21', 'corrispondente' => 'Città di X <info@example.it>',
            'oggetto' => 'Perché no?', 'identificativo_messaggio' => 'abc1@example.it', 'ricevuta' => false,
        ], $dati);
    }

    public function test_dati_mancanti_lunghi_o_nel_futuro(): void
    {
        $dati = app(LetturaEmail::class)->leggi('Subject: '.str_repeat('à', 300)."\r\nDate: Mon, 28 Dec 2037 10:00:00 +0100\r\n");
        $this->assertSame([255, null, null, null], [mb_strlen((string) $dati['oggetto']), $dati['data'], $dati['corrispondente'], $dati['identificativo_messaggio']]);

        $this->assertNull(app(LetturaEmail::class)->leggi("Subject: x\r\nDate: ieri mattina presto\r\n\r\n")['data']);
        $this->assertNull(app(LetturaEmail::class)->leggi(self::busta(self::daticert(giorno: '31/02/20x')))['data']);
        $this->assertNull(app(LetturaEmail::class)->leggi(self::busta(self::daticert(giorno: '30/12/2026')))['data']);
    }

    public function test_parti_annidate_senza_fine(): void
    {
        $corpo = 'x';
        foreach (range(1, 30) as $n) {
            $corpo = "--b{$n}\r\nContent-Type: multipart/mixed; boundary=b".($n - 1)."\r\n\r\n{$corpo}\r\n--b{$n}--";
        }

        $this->assertSame('Tante', app(LetturaEmail::class)->leggi("Subject: Tante\r\nContent-Type: multipart/mixed; boundary=b30\r\n\r\n{$corpo}")['oggetto']);
        $this->assertSame('Senza', app(LetturaEmail::class)->leggi("Subject: Senza\r\nContent-Type: multipart/mixed\r\n\r\nx")['oggetto']);
    }

    public function test_un_altro_file_si_rifiuta(): void
    {
        foreach (['', '%PDF-1.7 abc', "Ciao\nmondo", "X-Prova: 1\r\n\r\nFrom: dentro@example.it"] as $contenuto) {
            try {
                app(LetturaEmail::class)->leggi($contenuto);
                $this->fail('Doveva rifiutare: '.$contenuto);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('.eml', $e->getMessage());
            }
        }
    }
}

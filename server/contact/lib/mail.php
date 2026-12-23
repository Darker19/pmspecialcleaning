<?php
// Gedeelde functies voor het contactformulier van pmspecialcleaning.nl: versturen via Migadu (SMTP)
// en bewaren als het niet mag of lukt. Instellingen komen uit .env (zie compose.yml en .env.example).

const DATA = '/app/data';
const BEWAARD = DATA . '/bewaard';      // berichten die (nog) niet gemaild zijn
const MAX_PER_DAG = 20;                 // gelijk aan de limiet op formulier@ in Migadu

function instelling(string $naam): string {
    $waarde = getenv($naam);
    if ($waarde === false || $waarde === '') {
        throw new RuntimeException("Instelling $naam ontbreekt in .env");
    }
    return $waarde;
}

// Zet het bericht in een losse mail.
function maakMail(array $b): string {
    $replyNaam = str_replace(['"', '<', '>', ',', ';', '\\'], '', $b['naam']);

    $tekst = "Nieuw bericht via het contactformulier van pmspecialcleaning.nl\n\n"
        . "Naam:      {$b['naam']}\n"
        . "E-mail:    {$b['email']}\n"
        . "Telefoon:  " . ($b['telefoon'] !== '' ? $b['telefoon'] : '-') . "\n"
        . "Ontvangen: " . date('d-m-Y H:i', $b['tijd']) . "\n\n"
        . $b['bericht'] . "\n\n"
        . "-- \nBeantwoorden gaat rechtstreeks naar {$b['email']}.\n";

    return bouwMail('Contactformulier: ' . $b['naam'], $tekst, $b['tijd'], [
        'Reply-To: ' . mb_encode_mimeheader($replyNaam, 'UTF-8') . " <{$b['email']}>",
    ]);
}

// Seintje aan info@ dat een bericht vaststaat. Bewust zonder tekst van de bezoeker:
// die kan juist de reden zijn dat de mail geweigerd wordt.
function maakSeintje(array $b, string $bestand): string {
    return bouwMail('Contactformulier: een bericht kan niet verstuurd worden',
        "Een bericht via pmspecialcleaning.nl van " . date('d-m-Y H:i', $b['tijd']) . " kan niet gemaild worden.\n"
        . "Vraag Ricardo om het op te zoeken, want iemand wacht op antwoord.\n\n"
        . "Voor Ricardo: het staat op de server in /srv/pmcleaning-contact/data/bewaard:\n" . basename($bestand) . "\n"
        . "De server blijft het proberen. Is er al geantwoord? Haal het bestand dan weg.\n", time());
}

// Een mail van formulier@ naar info@ (platte tekst, UTF-8).
function bouwMail(string $onderwerp, string $tekst, int $tijd, array $extra = []): string {
    $van = instelling('MAIL_FROM');
    $domein = substr(strrchr($van, '@'), 1);
    $kop = [
        'From: ' . mb_encode_mimeheader('Website PM Specialcleaning', 'UTF-8') . " <$van>",
        'To: <' . instelling('MAIL_TO') . '>',
        ...$extra,
        'Subject: ' . mb_encode_mimeheader($onderwerp, 'UTF-8'),
        'Date: ' . date(DATE_RFC2822, $tijd),
        // Steeds hetzelfde voor hetzelfde bericht, zodat een dubbele mail te herkennen is
        'Message-ID: <' . substr(hash('sha256', $onderwerp . $tekst . $tijd), 0, 24) . "@$domein>",
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    return implode("\r\n", $kop) . "\r\n\r\n" . chunk_split(base64_encode($tekst), 76, "\r\n");
}

// Verstuurt een mail via smtps://<SMTP_HOST>:465 en telt hem mee voor de daglimiet als het lukt. Uitkomst:
//   'ok'         Migadu heeft de mail aangenomen
//   'daglimiet'  vandaag is er geen ruimte meer, niet geprobeerd
//   'geweigerd'  Migadu weigert deze mail; een andere mail kan wel lukken
//   'storing'    geen verbinding of inloggen lukt niet
function verstuur(string $mail): string {
    if (dagTeller(1) < 0) {
        return 'daglimiet';
    }
    $pos = 0;
    $ch = curl_init('smtps://' . instelling('SMTP_HOST') . ':465');
    curl_setopt_array($ch, [
        CURLOPT_USERNAME => instelling('SMTP_USER'),
        CURLOPT_PASSWORD => instelling('SMTP_PASS'),
        CURLOPT_MAIL_FROM => '<' . instelling('MAIL_FROM') . '>',
        CURLOPT_MAIL_RCPT => ['<' . instelling('MAIL_TO') . '>'],
        CURLOPT_UPLOAD => true,
        CURLOPT_READFUNCTION => function ($ch, $fd, $len) use ($mail, &$pos) {
            $stuk = substr($mail, $pos, $len);
            $pos += strlen($stuk);
            return $stuk;
        },
        CURLOPT_USE_SSL => CURLUSESSL_ALL,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    if (curl_exec($ch) !== false) {
        return 'ok';
    }
    // Komt in `docker compose logs`; zonder de inhoud van het bericht
    error_log('Versturen via Migadu mislukt: ' . curl_error($ch));
    // Fout 67 = inloggen geweigerd (PHP heeft daar geen naam voor)
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);   // laatste antwoord van de mailserver
    dagTeller(-1);
    return $code >= 400 && curl_errno($ch) !== 67 ? 'geweigerd' : 'storing';
}

// Bewaart een bericht als JSON-bestand, zodat het later alsnog gemaild kan worden.
// Geeft false terug als dat niet lukt; meld de bezoeker dan nooit dat het verstuurd is.
function bewaar(array $b, string $reden): bool {
    if (!is_dir(BEWAARD) && !mkdir(BEWAARD, 0700, true) && !is_dir(BEWAARD)) {
        return false;
    }
    $b['reden'] = $reden;
    $bestand = BEWAARD . '/' . date('Ymd-His', $b['tijd']) . '-' . bin2hex(random_bytes(4)) . '.json';
    $ok = schrijfBericht($bestand, $b);
    error_log($ok ? "Bericht bewaard ($reden): " . basename($bestand) : "BERICHT NIET BEWAARD ($reden)");
    return $ok;
}

// Schrijft eerst een tijdelijk bestand, zodat er nooit een half bericht staat (volle schijf, of net op het hele uur).
function schrijfBericht(string $bestand, array $b): bool {
    $json = json_encode($b, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        return false;
    }
    $tijdelijk = $bestand . '.tmp';
    if (file_put_contents($tijdelijk, $json) !== strlen($json) || !rename($tijdelijk, $bestand)) {
        @unlink($tijdelijk);
        return false;
    }
    return true;
}

// Teller per dag voor alles wat via formulier@ verstuurd is. $erbij = 0 leest alleen, -1 geeft een plek terug.
// Geeft het aantal van vandaag terug, of -1 als er geen ruimte meer is.
function dagTeller(int $erbij = 0): int {
    $fp = fopen(DATA . '/verstuurd.json', 'c+');
    flock($fp, LOCK_EX);
    $t = json_decode(stream_get_contents($fp) ?: '{}', true) ?: [];
    $vandaag = date('Y-m-d');
    if (($t['dag'] ?? '') !== $vandaag) {
        $t = ['dag' => $vandaag, 'aantal' => 0];
    }
    $resultaat = $t['aantal'];
    if ($erbij > 0) {
        if ($t['aantal'] + $erbij > MAX_PER_DAG) {
            $resultaat = -1;
        } else {
            $t['aantal'] += $erbij;
            $resultaat = $t['aantal'];
        }
    } elseif ($erbij < 0) {
        $t['aantal'] = max(0, $t['aantal'] + $erbij);
        $resultaat = $t['aantal'];
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($t));
    flock($fp, LOCK_UN);
    fclose($fp);
    return $resultaat;
}

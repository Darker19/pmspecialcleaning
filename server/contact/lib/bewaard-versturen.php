<?php
// Verstuurt bewaarde berichten alsnog (daglimiet bereikt, Migadu was even niet bereikbaar of weigerde).
// Draait elk uur via pmcleaning-bewaard.timer op de VPS: docker exec pmcleaning-contact-php-1 php /app/lib/bewaard-versturen.php
// Houdt zich aan dezelfde daglimiet; wat niet past, blijft staan voor de volgende keer.
// Eén bericht dat niet lukt, houdt de andere niet tegen. Na 3 weigeringen probeert hij het nog eens per dag.
// Staat een bericht vast (3 weigeringen of ouder dan een dag), dan gaat daar één keer een seintje over naar info@.

require '/app/lib/mail.php';

const MAX_POGINGEN = 3;
const DAG = 86400;

// Geeft de uitkomst van verstuur() terug, of 'wacht' als het bericht nu niet aan de beurt is.
function probeer(string $bestand): string {
    $b = json_decode((string)file_get_contents($bestand), true, flags: JSON_THROW_ON_ERROR);
    $pogingen = $b['pogingen'] ?? 0;
    $uitkomst = 'wacht';
    // Een kwartier speling, omdat de timer niet elke keer op dezelfde seconde draait
    if ($pogingen < MAX_POGINGEN || time() - $b['laatste'] >= DAG - 900) {
        $uitkomst = verstuur(maakMail($b));
        if ($uitkomst === 'ok') {
            unlink($bestand);
        }
        if ($uitkomst === 'ok' || $uitkomst === 'daglimiet') {
            return $uitkomst;
        }
        if ($uitkomst === 'geweigerd') {
            $b['pogingen'] = ++$pogingen;
            $b['laatste'] = time();
            schrijfBericht($bestand, $b);
        }
    }
    if (empty($b['gemeld']) && ($pogingen >= MAX_POGINGEN || time() - $b['tijd'] >= DAG)) {
        // Eerst opschrijven, dan mailen: anders komt het seintje bij een volle schijf elk uur
        if (schrijfBericht($bestand, ['gemeld' => true] + $b) && verstuur(maakSeintje($b, $bestand)) !== 'ok') {
            schrijfBericht($bestand, $b);
        }
    }
    return $uitkomst;
}

$bestanden = glob(BEWAARD . '/*.json') ?: [];
shuffle($bestanden);   // zo kunnen dezelfde berichten nooit steeds de rest ophouden
$verstuurd = 0;
$storingen = 0;
foreach ($bestanden as $bestand) {
    try {
        $uitkomst = probeer($bestand);
    } catch (Throwable $e) {
        error_log('Bewaard bericht ' . basename($bestand) . ' overgeslagen: ' . $e->getMessage());
        continue;
    }
    $verstuurd += $uitkomst === 'ok' ? 1 : 0;
    $storingen += $uitkomst === 'storing' ? 1 : 0;
    // Twee storingen: het ligt waarschijnlijk aan de verbinding, dus het volgende uur verder
    if ($uitkomst === 'daglimiet' || $storingen >= 2) {
        break;
    }
}
$over = count(glob(BEWAARD . '/*.json') ?: []);
if ($verstuurd > 0 || $over > 0) {
    echo date('c') . " bewaard verstuurd: $verstuurd, nog bewaard: $over\n";
}

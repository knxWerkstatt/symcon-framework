<?php

declare(strict_types=1);

/**
 * Test KachelEnergiefluss: Nachricht für eine Beispielanlage (Platzhalter-IDs, keine Kundendaten)
 * Aufruf: php tests/test_energiefluss.php [ausgabe.json]
 * Hannes Hacker - KNX Werkstatt
 * Version: v7
 * Erstellt: 02.01.2027, 13:36
 * v7: Versionszeile; Idents der Collectoren stehen jetzt in libs/CollectorBase.php
 * v6: Ampel automatisch vom Collector
 * v5: Prüfung Visualisierungstyp je Symcon-Version
 * v4: Prüfungen Dezimalkomma
 * v3: Netz als Basiskomponente (Eigenschaften statt Teilnehmerzeile), Einheit kW, Inselbetrieb
 * v2: Platzhalter-IDs statt Anlagen-IDs
 */

require __DIR__ . '/ips_stubs.php';
require __DIR__ . '/../KachelEnergiefluss/module.php';

$now = time();
$fail = 0;
function check(string $what, $actual, $expected): void
{
    global $fail;
    // Zahlen locker vergleichen (JSON macht aus 150.0 eine 150)
    $ok = (is_numeric($actual) && is_numeric($expected)) ? (float) $actual === (float) $expected : $actual == $expected && gettype($actual) === gettype($expected);
    if (!$ok) {
        $fail++;
    }
    printf("%s %s: %s%s\n", $ok ? 'OK  ' : 'FAIL', $what, json_encode($actual, JSON_UNESCAPED_UNICODE),
        $ok ? '' : ' (erwartet ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ')');
}
function v(int $id, $value, string $text, int $updated): void
{
    $GLOBALS['IPS_VARS'][$id] = ['value' => $value, 'text' => $text, 'updated' => $updated];
}

// Testwerte (Beispielanlage: 2 PV, Heizstab, Steckdose, 2 Speicher, Netz)
v(10001, 150, '150 W', $now - 20);          // PV 1
v(10002, 122, '122 W', $now - 200);         // PV 2, überfällig (> 120 s)
v(10003, 660, '0,66 kW', $now - 5);         // Hausverbrauch
v(10004, 0.0, '0 W', $now - 5);             // Shelly 3
v(10005, 0, '0 W', $now - 5);               // Heizstab
v(10006, '35.7°C 0kW', '35.7°C 0kW', $now - 5);
v(10007, 380, '380 W', $now - 5);           // Akku 1 roh positiv = Entladen (deshalb Invert wie in der Energieverteilung)
v(10008, 15, '15 %', $now - 5);
v(10009, 0, '0 W', $now - 5);               // Akku 2
v(10010, 23, '23 %', $now - 5);
v(10011, 0, '0 W', $now - 5);               // Netz Bezug
v(10012, 0, '0 W', $now - 5);               // Netz Überschuss
v(10013, false, 'kein Alarm', $now - 5);    // Watchdog Akku 1 Alarm
v(10014, false, 'kein Alarm', $now - 5);    // Watchdog Heizstab Alarm
$GLOBALS['IPS_INSTANCES'][10015] = 102;     // ModBus Akku 2
$GLOBALS['IPS_INSTANCES'][10016] = 104;     // Shelly 3 inaktiv

$participants = [
    ['Block' => 'gen', 'Name' => 'PV 1', 'Icon' => 'pv', 'PowerVariable' => 10001, 'StatusMode' => 'age', 'LateAfter' => 120, 'FailAfter' => 600],
    ['Block' => 'gen', 'Name' => 'PV 2', 'Icon' => 'pv', 'PowerVariable' => 10002, 'StatusMode' => 'age', 'LateAfter' => 120, 'FailAfter' => 600],
    ['Block' => 'con', 'Name' => 'Heizstab', 'Icon' => 'heat', 'PowerVariable' => 10005, 'InfoVariable' => 10006, 'StatusMode' => 'bool', 'StatusObject' => 10014, 'StatusInvert' => true],
    ['Block' => 'con', 'Name' => 'Shelly 3', 'Icon' => 'plug', 'PowerVariable' => 10004, 'StatusMode' => 'instance', 'StatusObject' => 10016],
    ['Block' => 'hyb', 'Name' => 'Akku 1', 'Icon' => 'bat', 'PowerVariable' => 10007, 'Invert' => true, 'SocVariable' => 10008, 'StatusMode' => 'bool', 'StatusObject' => 10013, 'StatusInvert' => true],
    ['Block' => 'hyb', 'Name' => 'Akku 2', 'Icon' => 'bat', 'PowerVariable' => 10009, 'Invert' => true, 'SocVariable' => 10010, 'StatusMode' => 'instance', 'StatusObject' => 10015]
];

$m = new KachelEnergiefluss();
$m->props = ['Participants' => json_encode($participants), 'HouseVariable' => 10003,
    'GridVariable' => 10011, 'GridVariable2' => 10012, 'GridStatusMode' => 'age'];
$m->Create();
check('Vollansicht ab 9.1: Typ 2', $m->visType, 2);
$GLOBALS['IPS_KERNEL'] = '8.1';
$m->Create();
check('vor 9.1: Typ 1', $m->visType, 1);
unset($GLOBALS['IPS_KERNEL']);
$m->ApplyChanges();
$msg = json_decode(end($m->sent), true);

check('Anzahl Erzeuger', count($msg['gen']), 2);
check('Anzahl Verbraucher', count($msg['con']), 2);
check('Anzahl Speicher (Netz nicht in der Liste)', count($msg['hyb']), 2);
check('PV 1 p (+ ins Gebäude)', $msg['gen'][0]['p'], 150.0);
check('PV 1 kind', $msg['gen'][0]['kind'], 'src');
check('PV 1 Ampel', $msg['gen'][0]['st'], 'ok');
check('PV 2 überfällig', $msg['gen'][1]['st'], 'late');
check('Heizstab kind', $msg['con'][0]['kind'], 'load');
check('Heizstab Ampel (Watchdog invertiert)', $msg['con'][0]['st'], 'ok');
check('Heizstab inf', $msg['con'][0]['inf'], '35.7°C 0kW');
check('Shelly 3 Instanz inaktiv', $msg['con'][1]['st'], 'fail');
check('Akku 1 entlädt = + ins Gebäude', $msg['hyb'][0]['p'], 380.0);
check('Akku 1 soc', $msg['hyb'][0]['soc'], ['txt' => '15 %', 'raw' => 15.0]);
check('Akku 2 ruht', $msg['hyb'][1]['p'], 0.0);
check('Netz verbunden', $msg['grid']['island'], false);
check('Netz Ampel', $msg['grid']['st'], 'ok');
check('Platz Überschrift', $msg['ui']['top'], 50);
check('Netz ausgeglichen', $msg['bld']['sub'], 'ausgeglichen');
check('Gebäude Wert', $msg['bld']['txt'], '0,66 kW');
check('Gebäude unsicher (PV überfällig, Shelly Ausfall)', $msg['bld']['c'], 'unsure');
check('Zeitgeber aktiv (Ampel Alter)', $m->timers['AgeTimer'], 30000);
check('Meldungen registriert (Leistung Akku 1)', isset($m->messages[10007]), true);

// Netzbezug, alles ok: Gebäudefarbe rot (Einspeiser), Text Bezug
v(10002, 122, '122 W', $now - 5);
$GLOBALS['IPS_INSTANCES'][10016] = 102;
v(10011, 1250, '1,25 kW', $now - 5);
$m->Refresh();
$msg2 = json_decode(end($m->sent), true);
check('Netzbezug p', $msg2['grid']['p'], 1250.0);
check('Gebäude Bezug', $msg2['bld']['sub'], 'Bezug 1,25 kW');
check('Gebäude rot', $msg2['bld']['c'], 'crit');

// Einspeisung über zweite Variable
v(10011, 0, '0 W', $now - 5);
v(10012, 800, '800 W', $now - 5);
$m->Refresh();
$msg3 = json_decode(end($m->sent), true);
check('Einspeisung p', $msg3['grid']['p'], -800.0);
check('Einspeisung Text', $msg3['bld']['sub'], 'Einspeisung 800 W');
check('Gebäude grün (Einspeiser)', $msg3['bld']['c'], 'good');
$m->props['BuildingMode'] = 'eigen';
$m->Refresh();
check('Gebäude gelb (Eigenbedarf)', json_decode(end($m->sent), true)['bld']['c'], 'warn');

// Einheit kW: 0.2 kW PV wird zu 200 W (Fluss über Schwelle), Netz in kW
v(10001, 0.2, '0.2 kW', $now - 5);
v(10011, 0.3, '0.3 kW', $now - 5);
v(10012, 0, '0 kW', $now - 5);
$participants[0]['Unit'] = 'kW';
$m->props['Participants'] = json_encode($participants);
$m->props['GridUnit'] = 'kW';
$m->Refresh();
$msg4 = json_decode(end($m->sent), true);
check('kW-Variable in W', $msg4['gen'][0]['p'], 200.0);
check('kW-Text mit Komma', $msg4['gen'][0]['txt'], '0,2 kW');
check('Komma: Datum bleibt', KachelEnergiefluss::DecimalComma('25.12.2026'), '25.12.2026');
check('Komma: Version bleibt', KachelEnergiefluss::DecimalComma('1.2.3'), '1.2.3');
check('Komma: negativ', KachelEnergiefluss::DecimalComma('-0.38 kW'), '-0,38 kW');
check('Komma: Grad', KachelEnergiefluss::DecimalComma('35.7 °C'), '35,7 °C');
check('Komma: Prozent', KachelEnergiefluss::DecimalComma('8 %'), '8 %');
check('Netz kW -> Bezug 300 W', $msg4['bld']['sub'], 'Bezug 300 W');

// Inselbetrieb: Netz n/a, Gebäude grün bei vollständigen Daten
$m->props['GridConnected'] = false;
$m->Refresh();
$msg5 = json_decode(end($m->sent), true);
check('Insel: grid.island', $msg5['grid']['island'], true);
check('Insel: n/a', $msg5['bld']['sub'], 'n/a');
check('Insel: Gebäude grün', $msg5['bld']['c'], 'good');
$m->props['GridConnected'] = true;
$m->props['GridUnit'] = 'W';

// Initiale Anzeige enthält Skript
$tile = $m->GetVisualizationTile();
check('Kachel mit handleMessage', str_contains($tile, '<script>handleMessage('), true);

// Ampel automatisch vom Collector: Instanz 20000, Leistung 20001, Statusvariablen mit den echten Idents
function collector(int $instance, int $flag, string $info, int $snapshot): void
{
    foreach (['Leistung' => 500, 'StatusFlag' => $flag, 'StatusInfo' => $info, 'SnapshotReady' => $snapshot] as $ident => $value) {
        $id = $instance + 1 + array_search($ident, ['Leistung', 'StatusFlag', 'StatusInfo', 'SnapshotReady'], true);
        $GLOBALS['IPS_VARS'][$id] = ['value' => $value, 'text' => (string) $value, 'updated' => time(), 'parent' => $instance, 'ident' => $ident];
    }
}
$row = function (array $extra = []) use ($m): array {
    $m->props['Participants'] = json_encode([array_merge(['Block' => 'hyb', 'Name' => 'Akku', 'PowerVariable' => 20001, 'StatusMode' => 'collector'], $extra)]);
    $m->ApplyChanges();
    return json_decode(end($m->sent), true)['hyb'][0];
};
$m->props['GridStatusMode'] = 'none';
$m->names[20000] = 'SAX';
$GLOBALS['IPS_MODULE'] = $m;

collector(20000, 1, 'OK: alle Quellen frisch', time());
$r = $row();
check('Collector OK: grün', $r['st'], 'ok');
check('Collector OK: kein Text', $r['msg'], null);
check('Collector: Zeitgeber aktiv', $m->timers['AgeTimer'], 30000);
check('Collector: angemeldet auf StatusInfo und Snapshot', isset($m->messages[20003], $m->messages[20004]), true);
check('Collector: Prüfung nennt Instanz', str_contains($m->CheckStatus(), 'Akku: Collector „SAX“ erkannt, Ampel: grün'), true);

collector(20000, 2, 'Warnung: Seriennummer fehlt (optional)', time());
$r = $row();
check('Collector Warnung: gelb', $r['st'], 'late');
check('Collector Warnung: Text', $r['msg'], 'Warnung: Seriennummer fehlt (optional)');

collector(20000, 3, 'Fehler: Leistung keine Daten seit 09:58', time());
check('Collector Fehler: rot', $row()['st'], 'fail');

collector(20000, 0, 'Testmodus: automatische Abfrage ist aus', 0);
$r = $row();
check('Collector Testmodus: rot', $r['st'], 'fail');
check('Collector Testmodus: Text', $r['msg'], 'Testmodus: automatische Abfrage ist aus');

collector(20000, 1, 'OK: alle Quellen frisch', time() - 300);
$r = $row();
check('Collector steht: gelb trotz OK', $r['st'], 'late');
check('Collector steht: Text', str_starts_with($r['msg'], 'Collector steht seit '), true);
check('Collector steht lange: rot', $row(['FailAfter' => 200])['st'], 'fail');

// Zweite Variable aus einem anderen Collector: der schlechtere zählt
collector(20000, 1, 'OK: alle Quellen frisch', time());
collector(21000, 3, 'Fehler: Entladen', time());
check('zwei Collectoren: schlechterer zählt', $row(['PowerVariable2' => 21001])['msg'], 'Fehler: Entladen');

// Ohne Collector: keine Ampel, Kachel zeigt weiter an; manuelle Grundlagen bleiben neben einem Collector nutzbar
$r = $row(['PowerVariable' => 10007]);
check('ohne Collector: keine Ampel', $r['st'], 'none');
check('ohne Collector: Leistung da', $r['p'], -380.0);
check('ohne Collector: Prüfung sagt es', str_contains($m->CheckStatus(), 'Akku: kein Collector gefunden, Ampel: keine Ampel'), true);
collector(20000, 3, 'Fehler: Leistung', time());
$r = $row(['StatusMode' => 'age']);
check('Alter bleibt vom Collector unberührt', [$r['st'], $r['msg']], ['ok', null]);

// Netz über Collector
$m->props['GridVariable'] = 20001;
$m->props['GridStatusMode'] = 'collector';
$row();
check('Netz vom Collector', json_decode(end($m->sent), true)['grid']['msg'], 'Fehler: Leistung');

// Vertrag: die Idents müssen zu den Collectoren im selben Repo passen
$source = file_get_contents(__DIR__ . '/../libs/CollectorBase.php');
foreach (['StatusFlag', 'StatusInfo', 'SnapshotReady'] as $ident) {
    check("Collector legt $ident an", (bool) preg_match("/RegisterVariable\\w+\\('$ident'/", $source), true);
}

$form = json_decode($m->GetConfigurationForm(), true);
check('Versionszeile im Formular', (bool) preg_match('/^KachelEnergiefluss v\d+ · .*Build \d+$/', $form['elements'][0]['caption']), true);

if (isset($argv[1])) {
    file_put_contents($argv[1], json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
echo $fail ? "\n$fail Fehler\n" : "\nalle Prüfungen bestanden\n";
exit($fail ? 1 : 0);

<?php

declare(strict_types=1);

/**
 * Test LoggerVariablen ohne Symcon
 * Hannes Hacker - KNX Werkstatt
 * Version: v1
 * Erstellt: 30.12.2026, 08:36
 */

require __DIR__ . '/ips_stubs.php';
require __DIR__ . '/../LoggerVariablen/module.php';

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    if (!$ok) {
        $failed++;
    }
    echo ($ok ? 'ok      ' : 'FEHLER  ') . $name . "\n";
}

$GLOBALS['IPS_KERNELDIR'] = sys_get_temp_dir() . '/lgv_test_' . getmypid() . '/';
$GLOBALS['IPS_VARS'] = [
    10001 => ['value' => 21.5, 'location' => 'Haus\\Temperatur', 'updated' => 0],
    10002 => ['value' => false, 'location' => 'Haus\\Pumpe', 'updated' => 0],
];
$file = $GLOBALS['IPS_KERNELDIR'] . 'logger_variablen' . DIRECTORY_SEPARATOR . '1.csv';

function module(array $props = []): LoggerVariablen
{
    $m = new LoggerVariablen();
    $m->Create();
    $m->props = array_merge($m->props, ['Variables' => json_encode([['VariableID' => 10001], ['VariableID' => 10002], ['VariableID' => 10001], ['VariableID' => 999]])], $props);
    $m->ApplyChanges();
    return $m;
}

// CSV aus dem Download (ZIP oder roh)
function csvOf(string $url): string
{
    $data = base64_decode(substr($url, strpos($url, ',') + 1));
    if (strpos($url, 'data:application/zip') !== 0) {
        return $data;
    }
    $tmp = tempnam(sys_get_temp_dir(), 't');
    file_put_contents($tmp, $data);
    $zip = new ZipArchive();
    $zip->open($tmp);
    $csv = $zip->getFromIndex(0);
    $zip->close();
    unlink($tmp);
    return $csv;
}

$m = module();
check('ohne Start keine Anmeldung', $m->messages === [] && $m->timers['Flush'] === 0);
check('Download ohne Aufzeichnung', $m->Download(1) === 'Es gibt noch keine Aufzeichnung.');

$m->Start();
check('Start meldet beide Variablen an', array_keys($m->messages) === [10001, 10002]);
check('Start schreibt den Ausgangsstand', substr_count(file_get_contents($file), ';Start') === 2);

$m->MessageSink(1, 10001, VM_UPDATE, [21.5, false, 21.5]);
$m->MessageSink(2, 10002, VM_UPDATE, [true, true, false]);
$m->MessageSink(3, 10001, VM_UPDATE, ["a;\"b\"\nc", true, 21.5]);
check('Zeilen werden gesammelt', substr_count(file_get_contents($file), 'gleich') === 0 && strpos($m->buffers['Lines'], 'gleich') !== false);
$csv = csvOf($m->Download(1));
check('unveraenderte Aktualisierung steht drin', strpos($csv, ';10001;Haus\\Temperatur;21.5;gleich') !== false);
check('Bool als true/false', strpos($csv, ';10002;Haus\\Pumpe;true;geändert') !== false);
check('Trennzeichen, Anfuehrung und Umbruch maskiert', strpos($csv, ';"a;""b"" c";geändert') !== false);

$m->ApplyChanges(); // wie ein Neustart
check('Aufzeichnung laeuft nach ApplyChanges weiter', count($m->messages) === 2 && $m->timers['Flush'] === 10000);

$m->Stop();
$csv = csvOf($m->Download(1));
check('Stop: Grund als letzte Zeile, abgemeldet', strpos($csv, ';;von Hand gestoppt;;Ende') !== false && $m->messages === [] && $m->timers['Flush'] === 0);
$before = file_get_contents($file);
$m->MessageSink(4, 10001, VM_UPDATE, [1.0, true, 2.0]);
$m->Stop();
check('nach Stop kommt nichts dazu', file_get_contents($file) === $before);

$m->Start();
$m->attributes['EndsAt'] = time() - 1;
$m->Flush();
check('Zeitlimit beendet die Aufzeichnung', strpos(file_get_contents($file), 'Zeitlimit erreicht') !== false && $m->messages === []);

$m = module(['MaxSizeMB' => 1]);
$m->Start();
$long = str_repeat('x', 100000);
for ($i = 0; $i < 20; $i++) {
    $m->MessageSink($i, 10001, VM_UPDATE, [$long, true, '']);
}
clearstatcache();
check('Dateigroesse begrenzt', filesize($file) <= 1048576 + 200 && strpos(file_get_contents($file), 'maximale Dateigröße erreicht') !== false);

$m = module(['MaxSizeMB' => 5]);
$m->Start();
for ($i = 0; $i < 30; $i++) {
    $m->MessageSink($i, 10001, VM_UPDATE, [bin2hex(random_bytes(50000)), true, '']);
}
$m->Stop();
$all = '';
$sizes = [];
$lines = 0;
for ($part = 1; strpos($url = $m->Download($part), 'data:') === 0; $part++) {
    $sizes[] = strlen($url);
    $csv = csvOf($url);
    $lines += substr_count($csv, "\n") - 1; // ohne Kopfzeile
}
check('mehrere Teile', count($sizes) > 1);
check('jeder Teil unter 1 MB, auch bei schlecht packbaren Daten', max($sizes) < 1048576);
check('keine Zeile verloren', $lines === substr_count(file_get_contents($file), "\n") - 1);

$form = json_decode($m->GetConfigurationForm(), true);
check('Formular mit Version und Stand', strpos($form['elements'][0]['caption'], 'LoggerVariablen v1') === 0 && strpos($form['actions'][0]['caption'], 'Teil(en)') !== false);

$m->Destroy();
check('Instanz weg: Datei weg', !is_file($file));
@rmdir(dirname($file));
@rmdir($GLOBALS['IPS_KERNELDIR']);

echo $failed === 0 ? "Alle Tests bestanden\n" : "$failed Test(s) fehlgeschlagen\n";
exit($failed === 0 ? 0 : 1);

<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * Zyklustest ModBusCollector::Collect() mit eingespeisten Rohwerten (ohne Symcon, ohne Modbus)
 * Version: v4
 * Erstellt: 29.12.2026, 10:37
 *
 * Aufruf:  php tests/test_collector_module.php
 */

require __DIR__ . '/ips_stubs.php';
require __DIR__ . '/../ModBusCollector/module.php';

$fail = 0;
$pass = 0;
function check(string $msg, $got, $exp): void
{
    global $pass, $fail;
    if ($got === $exp) {
        $pass++;
        return;
    }
    $fail++;
    echo "FAIL: $msg | got=" . var_export($got, true) . ' exp=' . var_export($exp, true) . "\n";
}

/** Modul mit einspeisbaren Rohwerten; fehlender Eintrag = kein Read (null). */
class CollectorProbe extends ModBusCollector
{
    public array $raw = [];
    protected function readRegister(array $reg)
    {
        $raw = $this->raw[$reg['Name']] ?? null;
        // Antwort-Bytes laufen durch den echten Decode
        return isset($reg['DataType']) && $raw !== null
            ? CollectorLogic::decodeResponse($raw, $reg['DataType'], $this->props['ByteOrder'], $this->props['WordOrder'])
            : $raw;
    }
    public function info(): string { return $this->vars['StatusInfo']['value']; }
    public function flag(): int { return $this->vars['StatusFlag']['value']; }
}

function make(string $class, array $registers): ModBusCollector
{
    $m = new $class();
    $GLOBALS['IPS_MODULE'] = $m;
    $m->Create();
    $m->props['Registers'] = json_encode($registers);
    $m->ApplyChanges();
    return $m;
}

$regs = [
    ['Name' => 'SoC', 'Mandatory' => true, 'PruefRegel' => 'bereich', 'PruefParam' => '0,100', 'Zieltyp' => 'int'],
    ['Name' => 'Leistung', 'Mandatory' => true, 'Formel' => '($v - 32768) / 1000', 'Zieltyp' => 'float'],
    ['Name' => 'Seriennummer', 'Mandatory' => false, 'Zieltyp' => 'int'],
];

// ---- Datenfluss zum ModBus-Gateway: Senden und Empfangen muessen angegeben sein ----
// GUIDs wie im Symcon-Modul EM24-DIN; fehlt eine, meldet Symcon "Datenfluss ist inkompatibel"
$meta = json_decode(file_get_contents(__DIR__ . '/../ModBusCollector/module.json'), true);
check('module.json: zum Gateway', $meta['parentRequirements'], ['{E310B701-4AE7-458E-B618-EC13A1A6F6A8}']);
check('module.json: vom Gateway', $meta['implemented'], ['{77B31ABB-18FA-4B91-BB63-E5B2AB5588F4}']);

// ---- Echtes Modul ohne aktives Gateway -> rot, keine Daten ----
$m = make('ModBusCollector', $regs);
$m->Collect();
check('ohne gateway: Status Fehler', $m->vars['StatusFlag']['value'], CollectorLogic::S_ERROR);
check('ohne gateway: Info', $m->vars['StatusInfo']['value'],
    'Fehler: SoC keine Daten (noch nie OK); Leistung keine Daten (noch nie OK); Seriennummer keine Daten (noch nie OK) (optional)');
check('ohne gateway: nur Status und Marker geschrieben', $m->writes, ['StatusFlag', 'StatusInfo', 'SnapshotReady']);
check('ohne gateway: je Quelle eine Meldung', count($m->log), 3);
$m->Collect();
check('ohne gateway: zweiter Lauf meldet nicht erneut', count($m->log), 3);

// ---- Ohne Register ----
$m = make('ModBusCollector', []);
$m->Collect();
check('leer: STALE', $m->vars['StatusFlag']['value'], CollectorLogic::S_STALE);
check('leer: Info', $m->vars['StatusInfo']['value'], 'Keine Register konfiguriert');

// ---- Voller Zyklus mit Werten ----
$m = make('CollectorProbe', $regs);
$m->raw = ['SoC' => 55, 'Leistung' => 34768, 'Seriennummer' => 4711];
$m->Collect();
check('ok: Status', $m->flag(), CollectorLogic::S_OK);
check('ok: Info', strpos($m->info(), 'OK: alle Quellen frisch ('), 0);
check('ok: SoC', $m->vars['SoC']['value'], 55);
check('ok: Leistung normiert', $m->vars['Leistung']['value'], 2.0);
check('ok: Marker zuletzt', end($m->writes), 'SnapshotReady');
check('ok: keine Meldung', $m->log, []);

// optionales Register faellt aus -> gelb, alter Wert bleibt
unset($m->raw['Seriennummer']);
$m->Collect();
check('optional weg: Warnung', $m->flag(), CollectorLogic::S_WARN);
check('optional weg: Info mit Zeitpunkt', preg_match('/^Warnung: Seriennummer keine Daten seit \d\d:\d\d \(optional\)$/', $m->info()), 1);
check('optional weg: alter Wert bleibt', $m->vars['Seriennummer']['value'], 4711);
check('optional weg: Meldung', $m->log[0][1] ?? null, KL_WARNING);

// Entwarnung
$m->raw['Seriennummer'] = 4711;
$m->Collect();
check('entwarnung: Status', $m->flag(), CollectorLogic::S_OK);
check('entwarnung: Meldung', $m->log[1] ?? null, ['Seriennummer OK', KL_NOTIFY]);

// Plausibilitaet verletzt: Wert wird gemeldet, nicht unterdrueckt
$m->raw['SoC'] = 150;
$m->Collect();
check('bereich: Status Fehler', $m->flag(), CollectorLogic::S_ERROR);
check('bereich: Wert geschrieben', $m->vars['SoC']['value'], 150);

// nicht auswertbar: kein Schreiben
$m->raw['SoC'] = 'abc';
$m->Collect();
check('invalid: Status Fehler', $m->flag(), CollectorLogic::S_ERROR);
check('invalid: alter Wert bleibt', $m->vars['SoC']['value'], 150);

// ---- Formelfehler ----
$m = make('CollectorProbe', [['Name' => 'X', 'Mandatory' => true, 'Formel' => '$v /', 'Zieltyp' => 'float']]);
$m->raw = ['X' => 5];
$m->Collect();
check('formelfehler: Status Fehler', $m->flag(), CollectorLogic::S_ERROR);
check('formelfehler: nicht geschrieben', in_array('X', $m->writes, true), false);

// ---- Decode im Zyklus: Bytes -> Wert, kaputte Antwort -> nicht auswertbar ----
$m = make('CollectorProbe', [['Name' => 'P', 'Mandatory' => true, 'DataType' => 'INT32', 'Formel' => '$v / 1000', 'Zieltyp' => 'float']]);
$m->raw = ['P' => hex2bin('0304fffff830')];
$m->Collect();
check('decode-zyklus: Wert', $m->vars['P']['value'], -2.0);
check('decode-zyklus: Status', $m->flag(), CollectorLogic::S_OK);
$m->raw = ['P' => hex2bin('0302f830')];
$m->Collect();
check('decode-fehler: Status Fehler', $m->flag(), CollectorLogic::S_ERROR);
check('decode-fehler: Info', strpos($m->info(), 'Fehler: P nicht auswertbar seit '), 0);
check('decode-fehler: alter Wert bleibt', $m->vars['P']['value'], -2.0);

// ---- Lesen ueber das Gateway ----
$m = make('ModBusCollector', [
    ['Name' => 'U', 'Mandatory' => true, 'InputType' => 'modbus', 'Address' => 100, 'FC' => 4, 'Quantity' => 1, 'DataType' => 'UINT32', 'Zieltyp' => 'int'],
    ['Name' => 'T', 'Mandatory' => false, 'InputType' => 'modbus', 'Address' => 200, 'FC' => 3, 'Quantity' => 1, 'DataType' => 'INT16', 'Zieltyp' => 'float'],
    ['Name' => 'W', 'Mandatory' => false, 'InputType' => 'modbus', 'Address' => 300, 'FC' => 6, 'Quantity' => 1, 'DataType' => 'UINT16', 'Zieltyp' => 'int'],
]);
$m->props['WordOrder'] = 'lohi';
$m->parentActive = true;
$m->responses = [100 => hex2bin('040456781234')];
$m->Collect();
check('gateway: Anfrage, Anzahl an UINT32 angehoben', $m->requests[0], ['DataID' => '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}', 'Function' => 4, 'Address' => 100, 'Quantity' => 2, 'Data' => '']);
check('gateway: Wert mit lo-hi', $m->vars['U']['value'], 305419896);
check('gateway: Timeout trifft nur ein Register', $m->vars['StatusFlag']['value'], CollectorLogic::S_WARN);
check('gateway: schreibender FC wird nie gesendet', array_column($m->requests, 'Function'), [4, 3]);
check('gateway: Info', $m->vars['StatusInfo']['value'], 'Warnung: T keine Daten (noch nie OK) (optional); W nicht auswertbar (noch nie OK) (optional)');

// ---- "Werte jetzt lesen" schreibt nichts ----
$writes = count($m->writes);
$m->TestRead();
check('testread: Anzeige', $m->form['TestResult']['caption'], "U: OK, Wert 305419896, Rohwert 305419896\nT: keine Daten\nW: nicht auswertbar");
check('testread: nichts geschrieben', count($m->writes), $writes);

// ---- Vorhandene Symcon-Variable als Quelle ----
$GLOBALS['IPS_VARS'] = [
    501 => ['value' => 21.5, 'updated' => time() - 60],
    502 => ['value' => 7, 'updated' => time() - 600],
    503 => ['value' => true, 'updated' => time() - 600],
    504 => ['value' => 1, 'updated' => time(), 'parent' => 1],
];
$src = fn (string $n, int $id, int $stale) => ['Name' => $n, 'Mandatory' => true, 'InputType' => 'ips_variable', 'SourceVarID' => $id, 'StaleSeconds' => $stale, 'Zieltyp' => 'float'];
$m = make('ModBusCollector', [$src('Frisch', 501, 180), $src('Alt', 502, 180), $src('OhneAlter', 503, 0), $src('Eigene', 504, 0), $src('Fehlt', 999, 0)]);
$m->Collect();
check('variable: Wert', $m->vars['Frisch']['value'], 21.5);
check('variable: Boolean als Zahl, Alter aus', $m->vars['OhneAlter']['value'], 1.0);
$m->TestRead();
check('variable: Qualitaeten', $m->form['TestResult']['caption'],
    "Frisch: OK, Wert 21.5, Rohwert 21.5\nAlt: keine Daten\nOhneAlter: OK, Wert 1, Rohwert 1\nEigene: nicht auswertbar\nFehlt: nicht auswertbar");

// ---- Export und Import ----
function import(ModBusCollector $m, string $json): string
{
    ob_start();
    $m->ImportConfig(base64_encode($json));
    return ob_get_clean();
}
$m->props['PollInterval'] = 5000;
$export = base64_decode(substr($m->ExportConfig(), strlen('data:application/json;base64,')));
$saved = $m->props;
$m2 = make('ModBusCollector', []);
check('import: Meldung', import($m2, $export), 'Import uebernommen.');
check('import: Config identisch', json_decode($m2->props['Registers'], true), json_decode($saved['Registers'], true));
check('import: Intervall und Timer', [$m2->props['PollInterval'], $m2->timers['Collect']], [5000, 5000]);
check('import: Variablen angelegt', isset($m2->vars['Frisch']), true);
$before = $m2->props;
foreach ([
    'kein JSON' => 'xyz',
    'fremde Datei' => '{"module":"X","properties":{}}',
    'falscher Typ' => '{"module":"ModBusCollector","properties":{"PollInterval":"schnell"}}',
    'Register kaputt, Rest gueltig' => '{"module":"ModBusCollector","properties":{"PollInterval":1000,"Registers":"[]"}}',
] as $what => $json) {
    check("import: $what abgelehnt", strpos(import($m2, $json), 'Import abgebrochen'), 0);
}
check('import: abgelehnte Dateien aendern nichts', $m2->props, $before);

// ---- Umbenennung bestehender Variablen, eigene Namen bleiben ----
$m = make('ModBusCollector', []);
check('namen: neu', array_values($m->names), ['_status', '_statusinfo', '_snapshot_ts']);
$m->names = [crc32('StatusFlag') => 'Status', crc32('StatusInfo') => 'Status-Info', crc32('SnapshotReady') => 'Mein Name'];
$m->ApplyChanges();
check('namen: alt -> neu', array_values($m->names), ['_status', '_statusinfo', 'Mein Name']);

// ---- Namenskonflikte: nie still gruen ----
$m = make('CollectorProbe', [['Name' => 'A B', 'Mandatory' => true], ['Name' => 'A_B', 'Mandatory' => true], ['Name' => 'StatusFlag', 'Mandatory' => false]]);
$m->raw = ['A B' => 1, 'A_B' => 2, 'StatusFlag' => 1];
$m->Collect();
check('konflikt: Status Fehler', $m->flag(), CollectorLogic::S_ERROR);
check('konflikt: erstes Register behaelt den Wert', $m->vars['A_B']['value'], 1.0);
check('konflikt: Info', $m->info(), 'Fehler: A_B Name doppelt oder reserviert; StatusFlag Name doppelt oder reserviert (optional)');

// ---- Aufraeumen entfallener Register ----
$m->props['Registers'] = json_encode([['Name' => 'Neu']]);
$m->ApplyChanges();
check('aufraeumen', array_keys($m->vars), ['StatusFlag', 'StatusInfo', 'SnapshotReady', 'Neu']);

echo "\n" . ($fail === 0 ? 'ALLE TESTS OK' : 'TESTS FEHLGESCHLAGEN') . ": $pass pass, $fail fail\n";
exit($fail === 0 ? 0 : 1);

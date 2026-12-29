<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * Zyklustest ModBusCollector::Collect() mit eingespeisten Rohwerten (ohne Symcon, ohne Modbus)
 * Version: v3
 * Erstellt: 29.12.2026, 10:30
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

// ---- Echtes Modul: Lesen ist noch Stub -> rot, keine Daten ----
$m = make('ModBusCollector', $regs);
$m->Collect();
check('stub: Status Fehler', $m->vars['StatusFlag']['value'], CollectorLogic::S_ERROR);
check('stub: Info', $m->vars['StatusInfo']['value'],
    'Fehler: SoC keine Daten (noch nie OK); Leistung keine Daten (noch nie OK); Seriennummer keine Daten (noch nie OK) (optional)');
check('stub: nur Status und Marker geschrieben', $m->writes, ['StatusFlag', 'StatusInfo', 'SnapshotReady']);
check('stub: je Quelle eine Meldung', count($m->log), 3);
$m->Collect();
check('stub: zweiter Lauf meldet nicht erneut', count($m->log), 3);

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

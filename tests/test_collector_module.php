<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * Zyklustest CollectorModBus::Collect() mit eingespeisten Rohwerten (ohne Symcon, ohne Modbus)
 * Version: v8
 * Erstellt: 29.12.2026, 16:38
 *
 * Aufruf:  php tests/test_collector_module.php
 */

require __DIR__ . '/ips_stubs.php';
require __DIR__ . '/../CollectorModBus/module.php';
require __DIR__ . '/../CollectorCommon/module.php';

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
class CollectorProbe extends CollectorModBus
{
    public array $raw = [];
    protected function readRegister(array $reg)
    {
        $raw = $this->raw[$reg['Name']] ?? null;
        // Antwort-Bytes laufen durch den echten Decode
        return isset($reg['DataType']) && $raw !== null
            ? ModBusDecode::decodeResponse($raw, $reg['DataType'], $this->props['ByteOrder'], $this->props['WordOrder'])
            : $raw;
    }
    public function info(): string { return $this->vars['StatusInfo']['value']; }
    public function flag(): int { return $this->vars['StatusFlag']['value']; }
}

function make(string $class, array $registers): CollectorBase
{
    $m = new $class();
    $GLOBALS['IPS_MODULE'] = $m;
    $m->Create();
    $m->props['Registers'] = json_encode($registers);
    $m->ApplyChanges();
    $m->SetTestMode(false); // neue Instanzen starten im Testmodus
    $m->writes = [];
    return $m;
}

$regs = [
    ['Name' => 'SoC', 'Mandatory' => true, 'PruefRegel' => 'bereich', 'PruefParam' => '0,100', 'Zieltyp' => 'int'],
    ['Name' => 'Leistung', 'Mandatory' => true, 'Formel' => '($v - 32768) / 1000', 'Zieltyp' => 'float'],
    ['Name' => 'Seriennummer', 'Mandatory' => false, 'Zieltyp' => 'int'],
];

// ---- Datenfluss zum ModBus-Gateway: Senden und Empfangen muessen angegeben sein ----
// GUIDs wie im Symcon-Modul EM24-DIN; fehlt eine, meldet Symcon "Datenfluss ist inkompatibel"
check('module.json: GUID bleibt, sonst geht die Instanz verloren', json_decode(file_get_contents(__DIR__ . '/../CollectorModBus/module.json'), true)['id'], '{663B124C-E694-47B1-A0FA-8262952A7D05}');
$meta = json_decode(file_get_contents(__DIR__ . '/../CollectorModBus/module.json'), true);
check('module.json: zum Gateway', $meta['parentRequirements'], ['{E310B701-4AE7-458E-B618-EC13A1A6F6A8}']);
check('module.json: vom Gateway', $meta['implemented'], ['{77B31ABB-18FA-4B91-BB63-E5B2AB5588F4}']);

// ---- Echtes Modul ohne aktives Gateway -> rot, keine Daten ----
$m = make('CollectorModBus', $regs);
$m->Collect();
check('ohne gateway: Status Fehler', $m->vars['StatusFlag']['value'], CollectorLogic::S_ERROR);
check('ohne gateway: Info', $m->vars['StatusInfo']['value'],
    'Fehler: SoC keine Daten (noch nie OK); Leistung keine Daten (noch nie OK); Seriennummer keine Daten (noch nie OK) (optional)');
check('ohne gateway: nur Status und Marker geschrieben', $m->writes, ['StatusFlag', 'StatusInfo', 'SnapshotReady']);
check('ohne gateway: je Quelle eine Meldung', count($m->log), 3);
$m->Collect();
check('ohne gateway: zweiter Lauf meldet nicht erneut', count($m->log), 3);

// ---- Ohne Register ----
$m = make('CollectorModBus', []);
$m->Collect();
check('leer: STALE', $m->vars['StatusFlag']['value'], CollectorLogic::S_STALE);
check('leer: Info', $m->vars['StatusInfo']['value'], 'Keine Werte konfiguriert');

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
$m = make('CollectorModBus', [
    ['Name' => 'U', 'Mandatory' => true, 'InputType' => 'modbus', 'Address' => 100, 'FC' => 4, 'Quantity' => 1, 'DataType' => 'UINT32', 'Zieltyp' => 'int'],
    ['Name' => 'T', 'Mandatory' => false, 'InputType' => 'modbus', 'Address' => 200, 'FC' => 3, 'Quantity' => 1, 'DataType' => 'INT16', 'Zieltyp' => 'float'],
    ['Name' => 'W', 'Mandatory' => false, 'InputType' => 'modbus', 'Address' => 300, 'FC' => 6, 'Quantity' => 1, 'DataType' => 'UINT16', 'Zieltyp' => 'int'],
]);
$m->props['WordOrder'] = 'lohi';
$m->parentActive = true;
$m->responses = [100 => hex2bin('040456781234')];
$m->Collect();
check('gateway: Anfrage, Anzahl folgt aus dem Datentyp', $m->requests[0], ['DataID' => '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}', 'Function' => 4, 'Address' => 100, 'Quantity' => 2, 'Data' => '']);
check('gateway: Wert mit lo-hi', $m->vars['U']['value'], 305419896);
check('gateway: Timeout trifft nur ein Register', $m->vars['StatusFlag']['value'], CollectorLogic::S_WARN);
check('gateway: schreibender FC wird nie gesendet', array_column($m->requests, 'Function'), [4, 3]);
check('gateway: Info', $m->vars['StatusInfo']['value'], 'Warnung: T keine Daten (noch nie OK) (optional); W nicht auswertbar (noch nie OK) (optional)');

// ---- "Werte jetzt lesen" schreibt nichts ----
$writes = count($m->writes);
$GLOBALS['IPS_INSTANCES'] = [1 => 102, 700 => 102, 800 => 200];
$GLOBALS['IPS_CONNECTIONS'] = [1 => 700, 700 => 800];
$m->responses[200] = hex2bin('0304fff6'); // Byte-Count passt nicht
$m->TestRead();
$log = preg_replace('/\d+ ms|\d\d:\d\d:\d\d|\d+\.\d s/', '#', $m->form['TestResult']['caption']);
check('test: Protokoll', explode("\n", $log), [
    'Test gestartet um #, 3 Werte. Es wird nichts geschrieben.',
    '',
    'Verbindung über „Objekt 700“ (700) ... erfolgreich',
    'Verbindung über „Objekt 800“ (800) ... FEHLER: Instanz ist gestört (Status 200)',
    '',
    '[1/3] U (Pflicht)',
    'Rufe Register 100 mit Function Code 04 (Input Register) ab, 2 Register ... erfolgreich nach #, Antwort 04 04 56 78 12 34',
    'Wandle Antwort in UINT32 um (Big-Endian, niedriges Wort zuerst) ... erfolgreich: Rohwert 305419896 dez / 12345678 hex',
    'Prüfe Rohwert ... übersprungen, keine Prüfung eingestellt',
    'Übernehme Rohwert als int ... erfolgreich: 305419896',
    'Ergebnis: OK, Ausgabewert 305419896',
    '',
    '[2/3] T (optional)',
    'Rufe Register 200 mit Function Code 03 (Holding Register) ab, 1 Register ... erfolgreich nach #, Antwort 03 04 FF F6',
    'FEHLER: Antwortlänge passt nicht zu INT16: 0304fff6',
    'Abbruch: nicht auswertbar, der alte Wert bliebe stehen',
    '',
    '[3/3] W (optional)',
    'FEHLER: nur Function Code 03 und 04 erlaubt, eingestellt ist 6',
    'Abbruch: nicht auswertbar, der alte Wert bliebe stehen',
    '',
    'Fertig nach #: 1 von 3 Werten OK, _status wäre „Warnung“.',
]);
check('test: nichts geschrieben', count($m->writes), $writes);

// Prüfung, Formel und Ausfall im Protokoll; negativer Rohwert als Hex
$m = make('CollectorModBus', [
    ['Name' => 'A', 'Mandatory' => true, 'Address' => 1, 'DataType' => 'INT16', 'PruefRegel' => 'bereich', 'PruefParam' => '0,100', 'Formel' => '$v / 10'],
    ['Name' => 'B', 'Mandatory' => true, 'Address' => 1, 'DataType' => 'INT16', 'Formel' => '$v / 0'],
    ['Name' => 'C', 'Mandatory' => true, 'Address' => 9],
]);
$m->parentActive = true;
$m->responses = [1 => hex2bin('0302fff6')];
$m->TestRead();
$log = $m->form['TestResult']['caption'];
foreach ([
    'Rohwert -10 dez / FFF6 hex',
    'Prüfe Rohwert, Wertebereich 0,100 ... FEHLER: außerhalb Plausibilität',
    'Rechne um mit $v / 10 als float ... erfolgreich: -1',
    'Rechne um mit $v / 0 als float ... FEHLER: Division by zero',
    'keine Antwort vom Gerät',
    'Abbruch: keine Daten, der alte Wert bliebe stehen',
] as $line) {
    check("test: enthält $line", strpos($log, $line) !== false, true);
}
$m->Collect();
check('test: Zyklus danach schreibt wieder', end($m->writes), 'SnapshotReady');
check('test: Zyklus lässt das Protokoll stehen', $m->form['TestResult']['caption'], $log);

$m = make('CollectorModBus', []);
$m->TestRead();
check('test: ohne Register', strpos($m->form['TestResult']['caption'], 'Abbruch: keine Werte') !== false, true);

// ---- Vorhandene Symcon-Variable als Quelle ----
$GLOBALS['IPS_VARS'] = [
    501 => ['value' => 21.5, 'updated' => time() - 60],
    502 => ['value' => 7, 'updated' => time() - 600],
    503 => ['value' => true, 'updated' => time() - 600],
    504 => ['value' => 1, 'updated' => time(), 'parent' => 1],
];
$src = fn (string $n, int $id, int $stale) => ['Name' => $n, 'Mandatory' => true, 'InputType' => 'ips_variable', 'SourceVarID' => $id, 'StaleSeconds' => $stale, 'Zieltyp' => 'float'];
$m = make('CollectorCommon', [$src('Frisch', 501, 180), $src('Alt', 502, 180), $src('OhneAlter', 503, 0), $src('Eigene', 504, 0), $src('Fehlt', 999, 0)]);
$m->Collect();
check('variable: Wert', $m->vars['Frisch']['value'], 21.5);
check('variable: Boolean als Zahl, Alter aus', $m->vars['OhneAlter']['value'], 1.0);
$m->TestRead();
$log = $m->form['TestResult']['caption'];
foreach ([
    'Lese Variable „Objekt 501“ (501) ... erfolgreich: Rohwert 21.5, aktualisiert vor 60 s',
    'Lese Variable „Objekt 502“ (502) ... FEHLER: seit 600 s nicht aktualisiert, erlaubt sind 180 s',
    'FEHLER: Quellvariable 504 gehört zum Collector selbst',
    'FEHLER: Quellvariable 999 gibt es nicht',
    '2 von 5 Werten OK',
] as $line) {
    check("variable: enthält $line", strpos($log, $line) !== false, true);
}
check('variable: kein Verbindungstest', strpos($log, 'Verbindung'), false);

// ---- Formular: beide Module, Dialog passt zu Quelle und Pruefregel ----
$find = function (array $items, string $name) use (&$find) {
    foreach ($items as $item) {
        if (($item['name'] ?? '') === $name) {
            return $item;
        }
        $found = isset($item['items']) ? $find($item['items'], $name) : null;
        if ($found !== null) {
            return $found;
        }
    }
    return null;
};
// Das Dialog-Skript so ausfuehren, wie Symcon es tut: ausserhalb des Moduls
function MBC_UIRegisterForm(int $id, string $type, string $rule): string { return $GLOBALS['IPS_MODULE']->UIRegisterForm($type, $rule); }
function COC_UIRegisterForm(int $id, string $type, string $rule): string { return $GLOBALS['IPS_MODULE']->UIRegisterForm($type, $rule); }
foreach (['CollectorModBus' => 'MBC', 'CollectorCommon' => 'COC'] as $class => $prefix) {
    $m = make($class, []);
    $json = $m->GetConfigurationForm();
    check("formular $class: alles eingesetzt", preg_match('/"insert"|\{\{/', $json), 0);
    preg_match_all('/([A-Z]{3})_\w+\(/', $json, $calls);
    check("formular $class: nur eigener Prefix", array_unique($calls[1]), [$prefix]);
    preg_match_all('/' . $prefix . '_(\w+)\(/', $json . $m->UIRegisterForm('', 'aus'), $calls);
    foreach (array_unique($calls[1]) as $method) {
        check("formular $class: $method ist öffentlich", (new ReflectionMethod($class, $method))->isPublic(), true);
    }
    $form = json_decode($json, true);
    check("formular $class: Version ganz oben", preg_match("/^$class v\\d+ · [\\d.]+, [\\d:]+ · Kern v\\d+ · [\\d.]+, [\\d:]+ · Symcon AddOns [\\d.]+, Build \\d+$/u", $form['elements'][0]['caption']), 1);
    if ($class === 'CollectorModBus') { echo $form['elements'][0]['caption'], "\n"; }
    $formCommon = $form; // zuletzt CollectorCommon
    foreach (array_keys($m->props) as $property) {
        check("formular $class: Feld $property", $find($form['elements'], $property) !== null, true);
    }
    $list = $find($form['elements'], 'Registers');
    $open = function (array $Registers) use ($list) { $id = 1; return eval($list['form']); };
    $dialog = $open([]);
    check("dialog $class: ohne Prüfung kein Parameter", $find($dialog, 'PruefParam')['visible'], false);
    check("dialog $class: Prüfregel", $find($open(['PruefRegel' => 'bereich']), 'PruefParam')['caption'], 'Kleinster und größter Rohwert');
    foreach ($list['columns'] as $column) {
        check("dialog $class: Feld für Spalte " . $column['name'], $find($dialog, $column['name']) !== null, true);
    }
    $m->UIRuleChanged('aus');
    check("dialog $class: Umschalten", $m->form['PruefParam']['visible'], false);
    if ($class === 'CollectorModBus') {
        $panels = fn (array $d) => [$find($d, 'PanelModbus')['visible'], $find($d, 'PanelLegacy')['visible']];
        check('dialog: Modbus-Zeile', $panels($open(['InputType' => 'modbus'])), [true, false]);
        check('dialog: alte Variablenzeile', $panels($open(['InputType' => 'ips_variable'])), [false, true]);
        check('formular: ohne Altbestand kein Hinweis', $find($form['elements'], 'LegacyHint')['visible'], false);
    }
}

// ---- Altbestand: Symcon-Variable im CollectorModBus ----
$GLOBALS['IPS_VARS'] = [501 => ['value' => 21.5, 'updated' => time()]];
$old = [$src('Temp', 501, 180), ['Name' => 'U', 'Mandatory' => true, 'Address' => 1, 'DataType' => 'UINT16']];
$m = make('CollectorModBus', $old);
$m->parentActive = true;
$m->responses = [1 => hex2bin('03020007')];
$m->vars['Temp']['value'] = 19.0;
$m->ApplyChanges();
$m->Collect();
check('altbestand: Variable und Wert bleiben', $m->vars['Temp']['value'], 19.0);
check('altbestand: Modbus läuft weiter', $m->vars['U']['value'], 7.0);
check('altbestand: Status', [$m->vars['StatusFlag']['value'], $m->vars['StatusInfo']['value']],
    [CollectorLogic::S_ERROR, 'Fehler: Temp wird nicht mehr gelesen (Symcon-Variable, bitte in einen CollectorCommon übernehmen)']);
check('altbestand: Meldung', strpos($m->log[0][0], 'Nicht mehr gelesen') === 0, true);
$hint = $find(json_decode($m->GetConfigurationForm(), true)['elements'], 'LegacyHint');
check('altbestand: Hinweis nennt die Zeile', [$hint['visible'], strpos($hint['caption'], 'Variable ist: Temp.') !== false], [true, true]);
$oldExport = base64_decode(substr($m->ExportConfig(), strlen('data:application/json;base64,')));

// ---- CollectorCommon: Aktualisierung loest aus, Intervall kontrolliert ----
$m = make('CollectorCommon', [$src('T', 501, 180), $src('T2', 501, 0), $src('Eigene', crc32('StatusFlag'), 0)]);
$GLOBALS['IPS_VARS'][crc32('StatusFlag')] = ['value' => 1, 'updated' => time(), 'parent' => 1];
$m->ApplyChanges();
check('common: beobachtet die Quelle einmal, sich selbst nie', $m->messages, [501 => [VM_UPDATE]]);
check('common: Kontroll-Intervall', $m->timers['Collect'], 10000);
$m->MessageSink(0, 501, VM_UPDATE, []);
check('common: Aktualisierung zieht den Lauf vor', $m->timers['Collect'], 250);
$m->Collect();
check('common: Wert, danach wieder Intervall', [$m->vars['T']['value'], $m->timers['Collect']], [21.5, 10000]);
check('common: Marker zuletzt', end($m->writes), 'SnapshotReady');
$GLOBALS['IPS_VARS'][501]['updated'] = time() - 500;
$m->Collect();
check('common: verstummte Quelle fällt im Intervall auf', strpos($m->vars['StatusInfo']['value'], 'T keine Daten seit') !== false, true);
$m->SetTestMode(true);
$m->MessageSink(0, 501, VM_UPDATE, []);
check('common: im Testmodus löst nichts aus', $m->timers['Collect'], 0);
$m->Collect();
check('common: Testmodus bleibt aus', $m->timers['Collect'], 0);
$m->props['Registers'] = '[]';
$m->ApplyChanges();
check('common: Anmeldung entfernt', $m->messages, []);

// ---- CollectorCommon: Werte aus JSON ----
$full = '{"method":"NotifyStatus","params":{"switch:0":{"apower":230.5,"output":true,"temp":null},"a.b":[1,{"x":"on"}]}}';
check('json: Pfade', JsonPath::all($full), ['method' => 'NotifyStatus', 'params.switch:0.apower' => 230.5, 'params.switch:0.output' => true, 'params.a\\.b.0' => 1, 'params.a\\.b.1.x' => 'on']);
foreach (JsonPath::all($full) as $path => $value) {
    check("json: gefundener Pfad $path ist lesbar", JsonPath::read($full, $path), $value);
}
foreach (['params.switch:0', 'params.fehlt', 'params.switch:0.temp', 'method.x', ''] as $path) {
    check("json: kein Einzelwert $path", JsonPath::read($full, $path), null);
}
check('json: kein JSON', [JsonPath::read('online', 'a'), JsonPath::all('21.5')], [null, []]);

$GLOBALS['IPS_VARS'] = [601 => ['value' => $full, 'updated' => time()], 602 => ['value' => $full, 'updated' => time()], 501 => ['value' => 21.5, 'updated' => time()]];
$m = make('CollectorCommon', []);
$m->FindJsonValues(601);
$rows = json_decode($m->form['JsonValues']['values'], true);
check('auswahl: alle Werte, nichts angehakt', [count($rows), array_unique(array_column($rows, 'Use'))], [5, [false]]);
check('auswahl: Wert und Hinweis', [$rows[2]['Value'], $rows[2]['State'], $rows[4]['State']], ['true', '', 'Text, braucht eine Formel']);
$rows[1]['Use'] = $rows[2]['Use'] = true;
// Button-Skript so ausfuehren, wie Symcon es tut
function COC_AddJsonValues(int $id, int $variable, string $rows): void { $GLOBALS['IPS_MODULE']->AddJsonValues($variable, $rows); }
$script = '';
array_walk_recursive($formCommon, function ($v, $k) use (&$script) { if ($k === 'onClick' && strpos($v, 'AddJsonValues') !== false) { $script = $v; } });
$add = function (int $JsonSource, array $JsonValues) use ($script): string { $id = 1; ob_start(); eval($script); return ob_get_clean(); };
check('auswahl: übernommen', $add(601, $rows), '2 Werte übernommen.');
check('auswahl: Zeilen', array_map(fn ($r) => [$r['Name'], $r['JsonPath'], $r['Zieltyp']], json_decode($m->props['Registers'], true)),
    [['params.switch:0.apower', 'params.switch:0.apower', 'float'], ['params.switch:0.output', 'params.switch:0.output', 'int']]);
check('auswahl: nochmal ändert nichts', $add(601, $rows), 'Nichts übernommen: kein neuer Wert angehakt.');
$m->FindJsonValues(601);
check('auswahl: schon übernommen gesperrt', array_column(json_decode($m->form['JsonValues']['values'], true), 'editable'), [true, false, false, true, true]);
$rows[2]['Use'] = false;
check('auswahl: zweites gleiches Gerät', $add(602, $rows), '1 Wert übernommen.');
check('auswahl: Name eindeutig', json_decode($m->props['Registers'], true)[2]['Name'], 'params.switch:0.apower 2');
$m->FindJsonValues(501);
check('auswahl: kein JSON', [$m->form['JsonValues']['values'], strpos($m->form['JsonHint']['caption'], 'Kein JSON gefunden')], ['[]', 0]);

$json = fn (string $n, string $path, int $stale) => ['Name' => $n, 'Mandatory' => true, 'SourceVarID' => 601, 'JsonPath' => $path, 'StaleSeconds' => $stale, 'Zieltyp' => 'float'];
$m = make('CollectorCommon', [$json('P', 'params.switch:0.apower', 180), $json('An', 'params.switch:0.output', 180)]);
$message = function (string $content) use (&$m): void {
    $GLOBALS['IPS_VARS'][601] = ['value' => $content, 'updated' => time()];
    $m->MessageSink(0, 601, VM_UPDATE, [$content, true, '', time()]);
};
$message($full);
// zwei Teilnachrichten vor dem naechsten Lauf: keine darf verloren gehen
$message('{"params":{"switch:0":{"apower":99}}}');
$message('{"params":{"switch:0":{"output":false}}}');
$m->Collect();
check('json: Teilnachrichten', [$m->vars['P']['value'], $m->vars['An']['value'], $m->vars['StatusFlag']['value']], [99.0, 0.0, CollectorLogic::S_OK]);
// Alter gilt je Pfad, obwohl die Variable selbst frisch ist
$seen = json_decode($m->attributes['JsonSeen'], true);
$seen['601|params.switch:0.apower']['ts'] = time() - 500;
$m->attributes['JsonSeen'] = json_encode($seen);
$m->Collect();
check('json: nur der verstummte Pfad ist gestört', preg_match('/^Fehler: P keine Daten seit \d\d:\d\d$/', $m->vars['StatusInfo']['value']), 1);
check('json: alter Wert bleibt', $m->vars['P']['value'], 99.0);
$m->TestRead();
check('json: Protokoll', strpos($m->form['TestResult']['caption'], 'JSON-Pfad params.switch:0.apower ... FEHLER: seit 500 s nicht aktualisiert') !== false, true);
$message('online');
$m->Collect();
check('json: Nachricht ohne JSON stört den frischen Pfad nicht', strpos($m->vars['StatusInfo']['value'], 'An '), false);
$m = make('CollectorCommon', [$json('Nie', 'gibt.es.nicht', 0), $json('OhnePfad', '', 0)]);
$GLOBALS['IPS_VARS'][601]['value'] = $full;
$m->TestRead();
foreach (['Pfad in der Nachricht nicht vorhanden, auch früher noch nie', 'Variable enthält JSON, bitte einen JSON-Pfad eintragen'] as $line) {
    check("json: Protokoll $line", strpos($m->form['TestResult']['caption'], $line) !== false, true);
}

// ---- Testmodus ----
$m = new CollectorProbe();
$GLOBALS['IPS_MODULE'] = $m;
$m->Create();
$m->props['Registers'] = json_encode([['Name' => 'A', 'Mandatory' => true]]);
$m->raw = ['A' => 5];
$m->ApplyChanges();
check('testmodus: neue Instanz startet darin, Timer aus', $m->timers['Collect'], 0);
$m->Collect();
check('testmodus: Zyklus schreibt nichts', $m->vars['A']['value'], 0.0);
$m->TestRead();
check('testmodus: manuell lesen geht', strpos($m->form['TestResult']['caption'], 'Ergebnis: OK, Ausgabewert 5') !== false, true);
$m->CollectOnce();
check('einzellauf: Wert geschrieben, Marker zuletzt', [$m->vars['A']['value'], end($m->writes)], [5.0, 'SnapshotReady']);
check('einzellauf: Status bleibt STALE, Info zeigt Ergebnis', [$m->flag(), preg_match('/^Testmodus, Einzellauf um [\d:]+: OK: alle Quellen frisch/', $m->info())], [CollectorLogic::S_STALE, 1]);
check('einzellauf: Testmodus und Timer unverändert', [$m->attributes['TestMode'], $m->timers['Collect']], [1, 0]);
check('einzellauf: Protokoll', strpos($m->form['TestResult']['caption'], "A (Pflicht)\n") !== false && strpos($m->form['TestResult']['caption'], 'Geschrieben: 5 (OK)') !== false, true);
$form = json_decode($m->GetConfigurationForm(), true);
check('testmodus: Anzeige bei Verbindung', [$find($form['elements'], 'TestModeHint')['visible'], $find($form['elements'], 'PanelConnection')['caption']], [true, 'Verbindung (🔴 TESTMODUS AN)']);
check('testmodus: Button beendet', $find($form['actions'], 'TestModeButton')['onClick'], 'MBC_SetTestMode($id, false);');
$m->SetTestMode(false);
check('testmodus: aus, Timer laeuft', $m->timers['Collect'], 2000);
check('testmodus: aus, Anzeige weg', [$m->form['TestModeHint']['visible'], $m->form['PanelConnection']['caption']], [false, 'Verbindung']);
$m->Collect();
unset($m->raw['A']);
$m->CollectOnce();
check('einzellauf ohne Testmodus: normaler Status', $m->flag(), CollectorLogic::S_ERROR);
check('einzellauf: Ausfall im Protokoll', strpos($m->form['TestResult']['caption'], 'Nicht geschrieben: keine Daten, der alte Wert bleibt stehen') !== false, true);
$m->raw = ['A' => 5];
$m->Collect();
check('testmodus: aus, Status OK', $m->flag(), CollectorLogic::S_OK);
$m->SetTestMode(true);
check('testmodus: an, kein alter OK-Status', [$m->flag(), $m->info()], [CollectorLogic::S_STALE, 'Testmodus: automatische Abfrage ist aus']);
$m->ApplyChanges();
check('testmodus: bleibt nach Uebernehmen', $m->timers['Collect'], 0);
$m->attributes['TestMode'] = -1; // Update einer Instanz, die schon gelaufen ist
$m->ApplyChanges();
check('testmodus: laufende Instanz laeuft nach Update weiter', $m->timers['Collect'], 2000);

// ---- Export und Import ----
function import(CollectorBase $m, string $json): string
{
    ob_start();
    $m->ImportConfig(base64_encode($json));
    return ob_get_clean();
}
$m->props['PollInterval'] = 5000;
$export = base64_decode(substr($m->ExportConfig(), strlen('data:application/json;base64,')));
$saved = $m->props;
$m2 = make('CollectorModBus', []);
check('import: Meldung', import($m2, $export), 'Import übernommen, Anzahl Werte: 1.');
check('import: Config identisch', json_decode($m2->props['Registers'], true), json_decode($saved['Registers'], true));
check('import: Intervall und Timer', [$m2->props['PollInterval'], $m2->timers['Collect']], [5000, 5000]);
check('import: Variablen angelegt', isset($m2->vars['A']), true);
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

// Alte Dateien und Umzug der Variablenzeilen
$m2 = make('CollectorModBus', []);
check('import: Datei des ModBusCollector passt weiter', import($m2, str_replace('"CollectorModBus"', '"ModBusCollector"', $export)), 'Import übernommen, Anzahl Werte: 1.');
foreach (['CollectorModBus', 'ModBusCollector'] as $name) {
    $m2 = make('CollectorCommon', []);
    check("umzug aus $name", import($m2, str_replace('"CollectorModBus"', "\"$name\"", $oldExport)), 'Import übernommen, Anzahl Werte: 1.');
    check("umzug aus $name: nur Variablenzeile, eigenes Intervall", [json_decode($m2->props['Registers'], true), $m2->props['PollInterval']],
        [[['Name' => 'Temp', 'Mandatory' => true, 'SourceVarID' => 501, 'StaleSeconds' => 180, 'Zieltyp' => 'float']], 10000]);
}
check('umzug: Datei ohne Variablenzeilen abgelehnt', strpos(import($m2, $export), 'Import abgebrochen'), 0);
$common = base64_decode(substr($m2->ExportConfig(), strlen('data:application/json;base64,')));
check('import: CollectorCommon-Datei passt nicht in CollectorModBus', strpos(import(make('CollectorModBus', []), $common), 'Import abgebrochen'), 0);

// ---- Umbenennung bestehender Variablen, eigene Namen bleiben ----
$m = make('CollectorModBus', []);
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

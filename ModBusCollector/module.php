<?php

declare(strict_types=1);

require_once __DIR__ . '/CollectorLogic.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * ModBus Collector - Geraetemodul (Stufen 1-4 je Register, Geraete-Status, Config Export/Import)
 * Version: v7
 * Erstellt: 29.12.2026, 14:27
 *
 * Siehe Feinkonzept v3 (EMS_Collector_Feinkonzept.md):
 * Stufen 1-4 je Register, Register-Qualitaet intern, Geraete-Status-Aggregat
 * (mandatory), Ausgabe je Register = nur der Wert.
 */

class ModBusCollector extends IPSModule
{
    // GUID des ModBus-Gateway-Splitters (Parent), zum automatischen Verbinden
    private const GATEWAY_GUID = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';

    // Datentyp fuer Anfragen an das ModBus-Gateway (siehe parentRequirements in module.json)
    private const GATEWAY_TX = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';

    // Properties fuer Export/Import
    private const CONFIG_PROPERTIES = ['PollInterval', 'ByteOrder', 'WordOrder', 'WarnSeconds', 'ErrorSeconds', 'ReconnectEnable', 'LogLevel', 'Registers'];

    // Laenger darf ein Lauf nicht auf stumme Geraete warten, sonst bricht PHP ihn ohne Status ab
    private const MAX_RUN_SECONDS = 20;

    // Idents der eigenen Variablen, fuer Register gesperrt
    private const RESERVED_IDENTS = ['StatusFlag', 'StatusInfo', 'SnapshotReady'];

    // Nur waehrend eines Laufs gueltig
    private float $runStart = 0.0;
    private ?array $testLog = null; // Protokollzeilen von TestRead, null = normaler Zyklus

    public function Create(): void
    {
        parent::Create();

        // --- Geraeteebene (Feinkonzept Abschnitt 12) ---
        $this->RegisterPropertyInteger('PollInterval', 2000);
        $this->RegisterPropertyString('ByteOrder', 'big');
        $this->RegisterPropertyString('WordOrder', 'hilo');
        $this->RegisterPropertyInteger('WarnSeconds', 20);
        $this->RegisterPropertyInteger('ErrorSeconds', 120);
        $this->RegisterPropertyBoolean('ReconnectEnable', false); // V2
        $this->RegisterPropertyInteger('LogLevel', 3);

        // Registerliste als JSON-Array (Schema siehe form.json / Feinkonzept)
        $this->RegisterPropertyString('Registers', '[]');

        // Interner State je Quelle: last_ok_ts und letzte Qualitaet
        $this->RegisterAttributeString('State', '{}');

        // Testmodus: -1 noch nicht festgelegt (siehe ApplyChanges), 0 aus, 1 an
        $this->RegisterAttributeInteger('TestMode', -1);

        // Timer fuer den zyklischen Lauf
        $this->RegisterTimer('Collect', 0, 'MBC_Collect($_IPS[\'TARGET\']);');

        // Als Kind des ModBus-Gateways verbinden
        $this->ConnectParent(self::GATEWAY_GUID);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Geraete-Status-Profil und -Variablen sicherstellen
        $this->ensureStatusProfile();
        $this->ensureStatusVariables();

        // Wert-Variablen je Register anlegen, entfallene aufraeumen
        $this->applyRegisterVariables();

        // Neue Instanzen starten im Testmodus. Instanzen, die schon gelaufen sind, laufen nach dem Update weiter.
        if ($this->ReadAttributeInteger('TestMode') === -1) {
            $this->WriteAttributeInteger('TestMode', $this->ReadAttributeString('State') === '{}' ? 1 : 0);
        }
        $this->applyTestMode();
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        // Der Dialog wird je Zeile passend aufgebaut. Das Skript laeuft ausserhalb des Moduls, daher ueber den Prefix.
        $dialog = "return json_decode(MBC_UIRegisterForm(\$id, \$Registers['InputType'] ?? 'modbus', \$Registers['PruefRegel'] ?? 'aus'), true);";
        self::editFormItem($form['elements'], 'Registers', ['form' => $dialog]);
        foreach ($this->testModeFields() as $name => $values) {
            self::editFormItem($form['elements'], $name, $values);
            self::editFormItem($form['actions'], $name, $values);
        }
        return (string) json_encode($form);
    }

    // =========================================================================
    // Testmodus
    // =========================================================================

    /** Testmodus ein- oder ausschalten, wirkt sofort und bleibt nach einem Neustart erhalten. */
    public function SetTestMode(bool $Active): void
    {
        $this->WriteAttributeInteger('TestMode', $Active ? 1 : 0);
        $this->applyTestMode();
        if (!$Active) {
            $this->SetValue('StatusInfo', 'Automatische Abfrage gestartet, erster Zyklus steht noch aus');
        }
        $this->updateFields($this->testModeFields());
    }

    private function isTestMode(): bool
    {
        return $this->ReadAttributeInteger('TestMode') === 1;
    }

    /** Timer passend setzen. Im Testmodus darf kein alter OK-Status stehen bleiben. */
    private function applyTestMode(): void
    {
        $active = $this->isTestMode();
        $this->SetTimerInterval('Collect', $active ? 0 : $this->ReadPropertyInteger('PollInterval'));
        if ($active) {
            $this->SetValue('StatusFlag', CollectorLogic::S_STALE);
            $this->SetValue('StatusInfo', 'Testmodus: automatische Abfrage ist aus');
        }
    }

    /** Anzeige des Testmodus in den Bereichen Verbindung und Test. */
    private function testModeFields(): array
    {
        $active = $this->isTestMode();
        $interval = $this->ReadPropertyInteger('PollInterval');
        return [
            'PanelConnection' => ['caption' => $active ? 'Verbindung (🔴 TESTMODUS AN)' : 'Verbindung'],
            'TestModeHint'    => ['visible' => $active],
            'TestModeState'   => [
                'caption' => $active
                    ? 'Testmodus ist AN: Keine automatische Abfrage, gelesen wird nur mit „Werte jetzt lesen“.'
                    : 'Testmodus ist AUS: Der Collector fragt alle ' . $interval . ' ms ab und schreibt die Werte.',
                'color'   => $active ? 0xC0392B : 0x3E8E41,
            ],
            'TestModeButton'  => [
                'caption' => $active ? '🟢 Testmodus beenden, automatische Abfrage starten' : '🔴 Testmodus einschalten',
                'onClick' => 'MBC_SetTestMode($id, ' . ($active ? 'false' : 'true') . ');',
            ],
        ];
    }

    // =========================================================================
    // Bearbeiten-Dialog der Registerliste
    // =========================================================================

    /** Felder des Dialogs (JSON), Bereiche passend zu Quelle und Pruefregel der Zeile. */
    public function UIRegisterForm(string $InputType, string $PruefRegel): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $list = self::findFormItem($form['elements'], 'Registers');
        $dialog = $list['form'];
        foreach (array_merge($this->sourceFields($InputType), $this->ruleFields($PruefRegel)) as $name => $values) {
            self::editFormItem($dialog, $name, $values);
        }
        return (string) json_encode($dialog);
    }

    /** onChange der Quelle: nur die passenden Felder zeigen. */
    public function UISourceChanged(string $InputType): void
    {
        $this->updateFields($this->sourceFields($InputType));
    }

    /** onChange der Pruefregel: Parameterfeld und Erklaerung anpassen. */
    public function UIRuleChanged(string $PruefRegel): void
    {
        $this->updateFields($this->ruleFields($PruefRegel));
    }

    private function sourceFields(string $inputType): array
    {
        $isVariable = $inputType === 'ips_variable';
        return [
            'PanelModbus'   => ['visible' => !$isVariable],
            'PanelVariable' => ['visible' => $isVariable],
        ];
    }

    private function ruleFields(string $regel): array
    {
        $texts = [
            'bereich'       => ['Kleinster und größter Rohwert', 'Mit Komma getrennt, zum Beispiel 0,100. Kommazahlen mit Punkt schreiben. Geprüft wird vor der Umrechnung.'],
            'wertemenge'    => ['Erlaubte Rohwerte', 'Mit Komma getrennt, zum Beispiel 0,1,2,4. Geprüft wird vor der Umrechnung.'],
            'php_bedingung' => ['PHP-Bedingung', '$v steht für den Rohwert, zum Beispiel $v > 0 && $v < 100. Trifft sie nicht zu, gilt der Wert als nicht plausibel.'],
        ];
        [$caption, $hint] = $texts[$regel] ?? ['Prüf-Parameter', 'Jeder lesbare Rohwert wird akzeptiert.'];
        return [
            'PruefParam' => ['visible' => isset($texts[$regel]), 'caption' => $caption],
            'PruefHint'  => ['caption' => $hint],
        ];
    }

    private function updateFields(array $fields): void
    {
        foreach ($fields as $name => $values) {
            foreach ($values as $parameter => $value) {
                $this->UpdateFormField($name, $parameter, $value);
            }
        }
    }

    /** Formularelement per Name suchen, auch in Panels. */
    private static function findFormItem(array $items, string $name): ?array
    {
        foreach ($items as $item) {
            if (($item['name'] ?? '') === $name) {
                return $item;
            }
            $found = isset($item['items']) ? self::findFormItem($item['items'], $name) : null;
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /** Parameter eines Formularelements setzen, auch in Panels. */
    private static function editFormItem(array &$items, string $name, array $values): void
    {
        foreach ($items as &$item) {
            if (($item['name'] ?? '') === $name) {
                $item = array_merge($item, $values);
            } elseif (isset($item['items'])) {
                self::editFormItem($item['items'], $name, $values);
            }
        }
    }

    // =========================================================================
    // Zyklus und Form-Buttons
    // =========================================================================

    public function RequestAction($Ident, $Value): void
    {
        // TODO: ggf. Aktionen behandeln
    }

    /**
     * Zyklischer Lauf (Timer): je Register Stufe 1 lesen -> 2 pruefen -> 3 normieren
     * -> 4 schreiben, danach Geraete-Status, State und als Letztes der Snapshot-Marker.
     */
    public function Collect(): void
    {
        if ($this->isTestMode()) {
            return;
        }
        $now = time();
        $this->runStart = microtime(true);
        $this->testLog = null;
        $oldState = json_decode($this->ReadAttributeString('State'), true);
        if (!is_array($oldState)) {
            $oldState = [];
        }
        $state = []; // neu aufgebaut, entfallene Register fallen damit heraus
        $items = [];

        foreach ($this->loadRegisters() as $reg) {
            $name = $reg['Name'];
            $ident = $reg['Ident'];

            if ($reg['Conflict']) {
                // Name nicht eindeutig: nichts schreiben, aber im Geraete-Status sichtbar machen
                $items[] = [
                    'quality'   => CollectorLogic::Q_INVALID,
                    'mandatory' => $reg['Mandatory'],
                    'text'      => $name . ' Name doppelt oder reserviert',
                ];
                continue;
            }

            [$quality, $value] = $this->processRegister($reg);
            if ($value !== null) {
                $this->SetValue($ident, $value);
            }

            $lastOk = $quality === CollectorLogic::Q_OK ? $now : (int) ($oldState[$ident]['last_ok_ts'] ?? 0);
            $text = $name . ' ' . $this->qualityText($quality, $lastOk, $now);
            $this->logQualityChange($oldState[$ident]['quality'] ?? null, $quality, $text);

            $state[$ident] = ['last_ok_ts' => $lastOk, 'quality' => $quality];
            $items[] = ['quality' => $quality, 'mandatory' => $reg['Mandatory'], 'text' => $text];
        }

        if ($this->isTestMode()) {
            return; // waehrend des Laufs eingeschaltet: Status nicht mehr ueberschreiben
        }
        $flag = CollectorLogic::rollupStatus($items);
        $this->SetValue('StatusFlag', $flag);
        $this->SetValue('StatusInfo', $this->buildInfo($flag, $items, $now));
        $this->WriteAttributeString('State', json_encode($state));

        // Kohaerenzgrenze fuer Konsumenten: immer der letzte Schreibvorgang des Laufs
        $this->SetValue('SnapshotReady', $now);
    }

    /**
     * "Werte jetzt lesen": Lauf ohne Schreiben mit der zuletzt uebernommenen Config.
     * Jeder Schritt erscheint sofort im Formular, damit sichtbar ist, wo es haengt.
     */
    public function TestRead(): void
    {
        $this->runStart = microtime(true);
        $this->testLog = [];
        $registers = $this->loadRegisters();
        $count = count($registers);
        $this->trace('Test gestartet um ' . date('H:i:s') . ', ' . $count . ' Register. Es wird nichts geschrieben.');
        if ($count === 0) {
            $this->trace('Abbruch: keine Register konfiguriert. Neue Zeilen erst übernehmen, dann testen.');
            return;
        }

        $needsGateway = array_filter($registers, fn (array $reg) => ($reg['InputType'] ?? 'modbus') !== 'ips_variable') !== [];
        if ($needsGateway) {
            $this->trace('');
            $this->traceConnection();
        }

        $items = [];
        foreach ($registers as $index => $reg) {
            $this->trace('');
            $this->trace(sprintf('[%d/%d] %s (%s)', $index + 1, $count, $reg['Name'], $reg['Mandatory'] ? 'Pflicht' : 'optional'));
            $quality = CollectorLogic::Q_INVALID;
            $value = null;
            if ($reg['Conflict']) {
                $this->trace('Prüfe Namen ... FEHLER: doppelt oder reserviert');
            } else {
                [$quality, $value] = $this->processRegister($reg);
            }
            if ($value === null) {
                $this->trace('Abbruch: ' . $this->qualityLabel($quality) . ', der alte Wert bliebe stehen');
            } else {
                $this->trace('Ergebnis: ' . $this->qualityLabel($quality) . ', Ausgabewert ' . $value);
            }
            $items[] = ['quality' => $quality, 'mandatory' => $reg['Mandatory']];
        }

        $okCount = count(array_filter($items, fn (array $item) => $item['quality'] === CollectorLogic::Q_OK));
        $status = [CollectorLogic::S_OK => 'OK', CollectorLogic::S_WARN => 'Warnung', CollectorLogic::S_ERROR => 'Fehler'][CollectorLogic::rollupStatus($items)];
        $this->trace('');
        $this->trace(sprintf('Fertig nach %.1f s: %d von %d Registern OK, _status wäre „%s“.', microtime(true) - $this->runStart, $okCount, $count, $status));
    }

    /** Config als JSON exportieren. Rueckgabe Data-URL, der Form-Button macht daraus den Download. */
    public function ExportConfig(): string
    {
        $config = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        $properties = [];
        foreach (self::CONFIG_PROPERTIES as $name) {
            $properties[$name] = $config[$name];
        }
        $properties['Registers'] = json_decode($properties['Registers'], true) ?? []; // lesbar statt JSON im JSON
        $json = json_encode(['module' => 'ModBusCollector', 'format' => 1, 'properties' => $properties], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return 'data:application/json;base64,' . base64_encode($json);
    }

    /**
     * Config importieren. $FileContent = Base64 aus dem Dateifeld (SelectFile).
     * Erst vollstaendig pruefen, dann setzen: eine fehlerhafte Datei aendert nichts.
     */
    public function ImportConfig(string $FileContent): void
    {
        $data = json_decode((string) base64_decode($FileContent), true);
        if (!is_array($data) || ($data['module'] ?? '') !== 'ModBusCollector' || !is_array($data['properties'] ?? null)) {
            echo 'Import abgebrochen: keine Exportdatei des ModBus Collectors.';
            return;
        }
        $current = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        $new = [];
        foreach (self::CONFIG_PROPERTIES as $name) {
            if (!array_key_exists($name, $data['properties'])) {
                continue; // fehlt in der Datei: bisherigen Wert behalten
            }
            $value = $data['properties'][$name];
            if ($name === 'Registers') {
                $valid = is_array($value) && array_is_list($value) && count(array_filter($value, 'is_array')) === count($value);
                $value = $valid ? json_encode($value, JSON_UNESCAPED_UNICODE) : null;
            }
            if (gettype($value) !== gettype($current[$name])) {
                echo 'Import abgebrochen: ungueltiger Wert fuer ' . $name . '.';
                return;
            }
            $new[$name] = $value;
        }
        foreach ($new as $name => $value) {
            IPS_SetProperty($this->InstanceID, $name, $value);
        }
        IPS_ApplyChanges($this->InstanceID);
        echo 'Import uebernommen.';
    }

    // =========================================================================
    // Interne Helfer (siehe Feinkonzept)
    // =========================================================================

    /** Geraete-Status-Profil (Enum 0..3) sicherstellen. */
    private function ensureStatusProfile(): void
    {
        $name = 'MBC.DeviceStatus';
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon($name, 'Information');
        }
        // 0 STALE, 1 OK, 2 Warnung, 3 Fehler (0 = sicherer Default)
        $assoc = [
            [0, 'STALE',   0x9E9E9E],
            [1, 'OK',      0x3E8E41],
            [2, 'Warnung', 0xD98200],
            [3, 'Fehler',  0xC0392B],
        ];
        foreach ($assoc as [$value, $text, $color]) {
            IPS_SetVariableProfileAssociation($name, $value, $text, '', $color);
        }
    }

    /** Status-Flag (int, Profil), Status-Info (string) und Snapshot-Marker (int) anlegen. */
    private function ensureStatusVariables(): void
    {
        $this->RegisterVariableInteger('StatusFlag', '_status', 'MBC.DeviceStatus', 10);
        $this->RegisterVariableString('StatusInfo', '_statusinfo', '', 11);
        $this->RegisterVariableInteger('SnapshotReady', '_snapshot_ts', '~UnixTimestamp', 12);

        // Symcon benennt bestehende Variablen nicht um: alte Vorgabenamen (bis Build 16) nachziehen
        $renames = [
            'StatusFlag'    => ['Status', '_status'],
            'StatusInfo'    => ['Status-Info', '_statusinfo'],
            'SnapshotReady' => ['Snapshot', '_snapshot_ts'],
        ];
        foreach ($renames as $ident => [$old, $new]) {
            $id = $this->GetIDForIdent($ident);
            if (IPS_GetName($id) === $old) {
                IPS_SetName($id, $new);
            }
        }
    }

    /** Wert-Variable je Register anlegen (Typ aus Zieltyp), entfallene entfernen. */
    private function applyRegisterVariables(): void
    {
        $keep = self::RESERVED_IDENTS;
        $position = 20;

        foreach ($this->loadRegisters() as $reg) {
            if ($reg['Conflict']) {
                continue;
            }
            $ident = $reg['Ident'];
            $keep[] = $ident;

            $zieltyp = (string) ($reg['Zieltyp'] ?? 'float');
            if ($zieltyp === 'int') {
                $this->RegisterVariableInteger($ident, $reg['Name'], '', $position);
            } else {
                $this->RegisterVariableFloat($ident, $reg['Name'], '', $position);
            }
            $position++;
        }

        $this->removeOrphanVariables($keep);
    }

    /**
     * Registerliste aus der Config, ergaenzt um Ident, Mandatory (bool) und Conflict.
     * Conflict = Ident schon vergeben oder reserviert; das erste Register behaelt ihn.
     */
    private function loadRegisters(): array
    {
        $registers = json_decode($this->ReadPropertyString('Registers'), true);
        if (!is_array($registers)) {
            return [];
        }
        $result = [];
        $used = self::RESERVED_IDENTS;
        foreach ($registers as $reg) {
            $name = (string) ($reg['Name'] ?? '');
            if ($name === '') {
                continue;
            }
            $ident = $this->identFromName($name);
            $reg['Name'] = $name;
            $reg['Ident'] = $ident;
            $reg['Mandatory'] = (bool) ($reg['Mandatory'] ?? true);
            $reg['Conflict'] = in_array($ident, $used, true);
            $used[] = $ident;
            $result[] = $reg;
        }
        return $result;
    }

    /** Aus einem Registernamen einen gueltigen Symcon-Ident bilden. */
    private function identFromName(string $name): string
    {
        $ident = preg_replace('/[^A-Za-z0-9_]/', '_', $name);
        if ($ident === '' || !preg_match('/^[A-Za-z_]/', $ident)) {
            $ident = 'R_' . $ident;
        }
        return $ident;
    }

    /** Eigene Wert-Variablen entfernen, deren Register aus der Config verschwunden ist. */
    private function removeOrphanVariables(array $keepIdents): void
    {
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childID) {
            $object = IPS_GetObject($childID);
            if ($object['ObjectType'] !== OBJECTTYPE_VARIABLE) {
                continue;
            }
            $ident = $object['ObjectIdent'];
            if ($ident === '' || in_array($ident, $keepIdents, true)) {
                continue;
            }
            $this->UnregisterVariable($ident);
        }
    }

    /** Ein Schritt im Klartext: beim Test ins Formular, sonst bei Log-Level Debug ins Debug-Fenster. */
    private function trace(string $text): void
    {
        if ($this->testLog !== null) {
            $this->testLog[] = $text;
            $this->UpdateFormField('TestResult', 'caption', implode("\n", $this->testLog));
        }
        if ($text !== '' && $this->ReadPropertyInteger('LogLevel') >= 3) {
            $this->SendDebug($this->testLog !== null ? 'Test' : 'Zyklus', $text, 0);
        }
    }

    /** Verbindungskette Collector -> Gateway -> Schnittstelle pruefen und protokollieren (nur Test). */
    private function traceConnection(): void
    {
        $id = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($id === 0) {
            $this->trace('Verbindung zum ModBus-Gateway ... FEHLER: kein Gateway verbunden');
        }
        while ($id > 0) {
            $instance = IPS_GetInstance($id);
            $status = $instance['InstanceStatus'];
            $texts = [101 => 'wird erstellt', 102 => 'aktiv', 103 => 'wird gelöscht', 104 => 'inaktiv', 105 => 'nicht erstellt'];
            $this->trace(sprintf(
                'Verbindung über „%s“ (%d) ... %s',
                IPS_GetName($id),
                $id,
                $status === 102 ? 'erfolgreich' : 'FEHLER: Instanz ist ' . ($texts[$status] ?? 'gestört') . ' (Status ' . $status . ')'
            ));
            $id = $instance['ConnectionID'];
        }
    }

    /**
     * Stufen 1-3 fuer ein Register. Rueckgabe [Qualitaet, Ausgabewert|null].
     * Ausgabewert null = nichts schreiben, der alte Wert bleibt stehen (STALE, INVALID).
     * OUT_OF_RANGE wird geschrieben: der Collector meldet, er unterdrueckt nicht.
     */
    private function processRegister(array $reg): array
    {
        if ($this->testLog === null) {
            $this->trace($reg['Name']);
        }

        // Stufe 1: lesen
        try {
            $raw = $this->readRegister($reg);
        } catch (\UnexpectedValueException $e) {
            // Antwort passt nicht zum Datentyp oder Register falsch konfiguriert
            $this->trace('FEHLER: ' . $e->getMessage());
            return [CollectorLogic::Q_INVALID, null];
        }
        if ($raw === null) {
            return [CollectorLogic::Q_STALE, null];
        }

        // Stufe 2: Rohwert pruefen
        $quality = CollectorLogic::checkStufe2($raw, $reg);
        $regel = (string) ($reg['PruefRegel'] ?? 'aus');
        if ($regel === 'aus') {
            $this->trace('Prüfe Rohwert ... übersprungen, keine Prüfung eingestellt');
        } else {
            $names = ['bereich' => 'Wertebereich', 'wertemenge' => 'erlaubte Werte', 'php_bedingung' => 'PHP-Bedingung'];
            $this->trace(sprintf(
                'Prüfe Rohwert, %s %s ... %s',
                $names[$regel] ?? $regel,
                $reg['PruefParam'] ?? '',
                $quality === CollectorLogic::Q_OK ? 'erfolgreich' : 'FEHLER: ' . $this->qualityLabel($quality)
            ));
        }
        if ($quality === CollectorLogic::Q_INVALID) {
            return [$quality, null];
        }

        // Stufe 3: umrechnen
        $formel = trim((string) ($reg['Formel'] ?? ''));
        $zieltyp = (string) ($reg['Zieltyp'] ?? 'float');
        $norm = CollectorLogic::applyFormula($raw, $formel, $zieltyp);
        $this->trace(sprintf(
            '%s ... %s',
            $formel === '' ? 'Übernehme Rohwert als ' . $zieltyp : 'Rechne um mit ' . $formel . ' als ' . $zieltyp,
            $norm['ok'] ? 'erfolgreich: ' . $norm['value'] : 'FEHLER: ' . $norm['error']
        ));
        return $norm['ok'] ? [$quality, $norm['value']] : [CollectorLogic::Q_INVALID, null];
    }

    /**
     * Stufe 1: Rohwert beschaffen. null = kein frischer Read (STALE),
     * UnexpectedValueException = Decode- oder Config-Fehler (INVALID).
     * protected, damit Tests Rohwerte einspeisen koennen.
     */
    protected function readRegister(array $reg)
    {
        if (($reg['InputType'] ?? 'modbus') === 'ips_variable') {
            return $this->readVariable($reg);
        }
        return $this->readModbus($reg);
    }

    /** Register ueber das ModBus-Gateway lesen. */
    private function readModbus(array $reg)
    {
        $function = (int) ($reg['FC'] ?? 3);
        if ($function !== 3 && $function !== 4) {
            // nie etwas anderes senden: FC 5, 6, 15 und 16 wuerden ins Geraet schreiben
            throw new \UnexpectedValueException('nur Function Code 03 und 04 erlaubt, eingestellt ist ' . $function);
        }
        $dataType = (string) ($reg['DataType'] ?? 'UINT16');
        $quantity = CollectorLogic::wordCount($dataType);
        $address = (int) ($reg['Address'] ?? 0);
        $step = sprintf(
            'Rufe Register %d mit Function Code %02d (%s) ab, %d Register ... ',
            $address,
            $function,
            $function === 3 ? 'Holding Register' : 'Input Register',
            $quantity
        );

        if (!$this->HasActiveParent()) {
            $this->trace($step . 'nicht gesendet: ModBus-Gateway fehlt oder ist nicht aktiv');
            return null;
        }
        if (microtime(true) - $this->runStart > self::MAX_RUN_SECONDS) {
            $this->trace($step . 'nicht gesendet: Lauf dauert schon über ' . self::MAX_RUN_SECONDS . ' s');
            return null;
        }

        $start = microtime(true);
        error_clear_last();
        // @: Ausfaelle melden wir selbst ueber den Status, sonst je Lauf eine PHP-Warnung
        $response = @$this->SendDataToParent(json_encode([
            'DataID'   => self::GATEWAY_TX,
            'Function' => $function,
            'Address'  => $address,
            'Quantity' => $quantity,
            'Data'     => '',
        ]));
        $duration = (int) round((microtime(true) - $start) * 1000);
        if (!is_string($response) || $response === '') {
            $reason = error_get_last()['message'] ?? 'keine Antwort vom Gerät';
            $this->trace($step . 'FEHLER nach ' . $duration . ' ms: ' . $reason);
            return null;
        }
        $this->trace($step . 'erfolgreich nach ' . $duration . ' ms, Antwort ' . strtoupper(implode(' ', str_split(bin2hex($response), 2))));

        $byteOrder = $this->ReadPropertyString('ByteOrder');
        $wordOrder = $this->ReadPropertyString('WordOrder');
        $raw = CollectorLogic::decodeResponse($response, $dataType, $byteOrder, $wordOrder);
        $this->trace(sprintf(
            'Wandle Antwort in %s um (%s%s) ... erfolgreich: Rohwert %s dez%s',
            $dataType,
            $byteOrder === 'little' ? 'Little-Endian' : 'Big-Endian',
            $quantity === 1 ? '' : ($wordOrder === 'lohi' ? ', niedriges Wort zuerst' : ', hohes Wort zuerst'),
            $raw,
            is_int($raw) ? sprintf(' / %0' . (4 * $quantity) . 'X hex', $raw & (2 ** (16 * $quantity) - 1)) : ''
        ));
        return $raw;
    }

    /** Vorhandene Symcon-Variable als Quelle; zu alt = STALE (StaleSeconds 0 = Alter nicht pruefen). */
    private function readVariable(array $reg)
    {
        $id = (int) ($reg['SourceVarID'] ?? 0);
        if (!IPS_VariableExists($id)) {
            throw new \UnexpectedValueException('Quellvariable ' . $id . ' gibt es nicht');
        }
        if (IPS_GetParent($id) === $this->InstanceID) {
            throw new \UnexpectedValueException('Quellvariable ' . $id . ' gehört zum Collector selbst');
        }
        $step = sprintf('Lese Variable „%s“ (%d) ... ', IPS_GetName($id), $id);
        $age = time() - IPS_GetVariable($id)['VariableUpdated'];
        $staleSeconds = (int) ($reg['StaleSeconds'] ?? 180);
        if ($staleSeconds > 0 && $age > $staleSeconds) {
            $this->trace($step . sprintf('FEHLER: seit %d s nicht aktualisiert, erlaubt sind %d s', $age, $staleSeconds));
            return null;
        }
        $value = GetValue($id);
        if (is_bool($value)) {
            $value = (int) $value;
        }
        $this->trace($step . sprintf('erfolgreich: Rohwert %s, aktualisiert vor %d s', $value, $age));
        return $value;
    }

    /** Kurztext der Qualitaet. */
    private function qualityLabel(int $quality): string
    {
        switch ($quality) {
            case CollectorLogic::Q_OK:
                return 'OK';
            case CollectorLogic::Q_STALE:
                return 'keine Daten';
            case CollectorLogic::Q_OUT_OF_RANGE:
                return 'außerhalb Plausibilität';
            default:
                return 'nicht auswertbar';
        }
    }

    /** Qualitaet als Text fuer Status-Info und Meldungsliste. */
    private function qualityText(int $quality, int $lastOk, int $now): string
    {
        $text = $this->qualityLabel($quality);
        if ($quality === CollectorLogic::Q_OK) {
            return $text;
        }
        if ($lastOk === 0) {
            return $text . ' (noch nie OK)';
        }
        $sameDay = date('Ymd', $lastOk) === date('Ymd', $now);
        return $text . ' seit ' . date($sameDay ? 'H:i' : 'd.m. H:i', $lastOk);
    }

    /** Meldungsliste nur bei Wechsel OK <-> gestoert, nicht in jedem Lauf. */
    private function logQualityChange(?int $old, int $new, string $text): void
    {
        $isOk = $new === CollectorLogic::Q_OK;
        $wasOk = $old === null || $old === CollectorLogic::Q_OK; // erster Lauf: OK ist kein Ereignis
        if ($isOk === $wasOk) {
            return;
        }
        $level = $this->ReadPropertyInteger('LogLevel');
        if (!$isOk && $level >= 1) {
            $this->LogMessage($text, KL_WARNING);
        } elseif ($isOk && $level >= 2) {
            $this->LogMessage($text, KL_NOTIFY);
        }
    }

    /** Menschenlesbarer Info-Text: gestoerte Quellen, Pflicht-Register zuerst. */
    private function buildInfo(int $flag, array $items, int $now): string
    {
        if (count($items) === 0) {
            return 'Keine Register konfiguriert';
        }
        if ($flag === CollectorLogic::S_OK) {
            return 'OK: alle Quellen frisch (' . date('H:i:s', $now) . ')';
        }
        $mandatory = [];
        $optional = [];
        foreach ($items as $item) {
            if ($item['quality'] === CollectorLogic::Q_OK) {
                continue;
            }
            if ($item['mandatory']) {
                $mandatory[] = $item['text'];
            } else {
                $optional[] = $item['text'] . ' (optional)';
            }
        }
        $label = $flag === CollectorLogic::S_ERROR ? 'Fehler' : 'Warnung';
        return $label . ': ' . implode('; ', array_merge($mandatory, $optional));
    }
}

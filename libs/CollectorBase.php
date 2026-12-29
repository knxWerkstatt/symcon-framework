<?php

declare(strict_types=1);

require_once __DIR__ . '/AddOnVersion.php';
require_once __DIR__ . '/CollectorLogic.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * CollectorBase - gemeinsamer Kern aller Collector-Module (Zyklus, Pruefung, Umrechnung, Status,
 * Testmodus, Formular, Export/Import). Ein Modul liefert nur seine Quelle: readRegister(), die
 * Konstanten unten und form_source.json mit den quellenspezifischen Formularteilen.
 * Version: v2
 * Erstellt: 29.12.2026, 16:38
 * v2: CollectOnce, ein echter Lauf mit Schreiben, auch im Testmodus. Versionszeile oben im Formular
 * v1: aus ModBusCollector/module.php v7 herausgeloest
 *
 * Die oeffentlichen Methoden stehen je Modul mit dessen Prefix bereit (MBC_Collect, COC_Collect ...).
 */

abstract class CollectorBase extends IPSModule
{
    // Vom Modul festzulegen
    protected const PREFIX = '';            // wie in module.json
    protected const MODULE = '';            // Modulname, steht auch in der Exportdatei
    protected const IMPORT_MODULES = [];    // weitere Modulnamen, deren Exportdateien 1:1 passen
    protected const SOURCE_DIR = '';        // Ordner mit form_source.json
    protected const RUN_PANEL = '';         // Titel des Bereichs mit dem Intervall
    protected const DEFAULT_INTERVAL = 0;   // ms
    protected const SOURCE_PROPERTIES = []; // eigene Properties fuer Export/Import

    // Properties, die jeder Collector hat
    private const BASE_PROPERTIES = ['PollInterval', 'LogLevel', 'Registers'];

    // Idents der eigenen Variablen, fuer Werte gesperrt. Vertrag mit KachelEnergiefluss, nicht aendern
    protected const RESERVED_IDENTS = ['StatusFlag', 'StatusInfo', 'SnapshotReady'];

    // Nur waehrend eines Laufs gueltig
    protected float $runStart = 0.0;
    protected ?array $testLog = null; // Protokollzeilen von TestRead, null = normaler Zyklus

    public function Create(): void
    {
        parent::Create();

        // --- Geraeteebene (Feinkonzept Abschnitt 12) ---
        $this->RegisterPropertyInteger('PollInterval', static::DEFAULT_INTERVAL);
        $this->RegisterPropertyInteger('LogLevel', 3);

        // Registerliste als JSON-Array (Schema siehe CollectorForm.json / Feinkonzept)
        $this->RegisterPropertyString('Registers', '[]');

        // Interner State je Quelle: last_ok_ts und letzte Qualitaet
        $this->RegisterAttributeString('State', '{}');

        // Testmodus: -1 noch nicht festgelegt (siehe ApplyChanges), 0 aus, 1 an
        $this->RegisterAttributeInteger('TestMode', -1);

        // Timer fuer den zyklischen Lauf
        $this->RegisterTimer('Collect', 0, static::PREFIX . '_Collect($_IPS[\'TARGET\']);');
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
        $form = $this->loadForm();
        // Der Dialog wird je Zeile passend aufgebaut. Das Skript laeuft ausserhalb des Moduls, daher ueber den Prefix.
        $dialog = "return json_decode(" . static::PREFIX . "_UIRegisterForm(\$id, \$Registers['InputType'] ?? '', \$Registers['PruefRegel'] ?? 'aus'), true);";
        self::editFormItem($form['elements'], 'Registers', ['form' => $dialog]);
        $version = AddOnVersion::line([static::MODULE => static::SOURCE_DIR . '/module.php', 'Kern' => __FILE__]);
        self::editFormItem($form['elements'], 'VersionInfo', ['caption' => $version]);
        foreach (array_merge($this->testModeFields(), $this->sourceFormFields()) as $name => $values) {
            self::editFormItem($form['elements'], $name, $values);
            self::editFormItem($form['actions'], $name, $values);
        }
        return (string) json_encode($form);
    }

    /** Gemeinsames Formular mit den Teilen des Moduls: {"insert": "x"} wird durch den Abschnitt x ersetzt. */
    private function loadForm(): array
    {
        $read = fn (string $file) => json_decode(str_replace(
            ['{{PREFIX}}', '{{MODULE}}'],
            [static::PREFIX, static::MODULE],
            (string) file_get_contents($file)
        ), true);
        return self::insertParts($read(__DIR__ . '/CollectorForm.json'), $read(static::SOURCE_DIR . '/form_source.json'));
    }

    private static function insertParts(array $node, array $parts): array
    {
        $result = [];
        foreach ($node as $key => $value) {
            if (is_array($value) && isset($value['insert'])) {
                array_push($result, ...$parts[$value['insert']]);
            } elseif (is_int($key)) {
                $result[] = is_array($value) ? self::insertParts($value, $parts) : $value;
            } else {
                $result[$key] = is_array($value) ? self::insertParts($value, $parts) : $value;
            }
        }
        return $result;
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

    protected function isTestMode(): bool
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

    /** Anzeige des Testmodus im Bereich mit dem Intervall und im Bereich Test. */
    private function testModeFields(): array
    {
        $active = $this->isTestMode();
        $interval = $this->ReadPropertyInteger('PollInterval');
        return [
            'PanelConnection' => ['caption' => static::RUN_PANEL . ($active ? ' (🔴 TESTMODUS AN)' : '')],
            'TestModeHint'    => ['visible' => $active],
            'TestModeState'   => [
                'caption' => $active
                    ? 'Testmodus ist AN: Keine automatische Abfrage, gelesen wird nur mit „Werte jetzt lesen“.'
                    : 'Testmodus ist AUS: ' . $this->runText($interval),
                'color'   => $active ? 0xC0392B : 0x3E8E41,
            ],
            'TestModeButton'  => [
                'caption' => $active ? '🟢 Testmodus beenden, automatische Abfrage starten' : '🔴 Testmodus einschalten',
                'onClick' => static::PREFIX . '_SetTestMode($id, ' . ($active ? 'false' : 'true') . ');',
            ],
        ];
    }

    // =========================================================================
    // Bearbeiten-Dialog der Liste
    // =========================================================================

    /** Felder des Dialogs (JSON), Bereiche passend zu Quelle und Pruefregel der Zeile. */
    public function UIRegisterForm(string $InputType, string $PruefRegel): string
    {
        $form = $this->loadForm();
        $list = self::findFormItem($form['elements'], 'Registers');
        $dialog = $list['form'];
        foreach (array_merge($this->sourceDialogFields($InputType), $this->ruleFields($PruefRegel)) as $name => $values) {
            self::editFormItem($dialog, $name, $values);
        }
        return (string) json_encode($dialog);
    }

    /** onChange der Pruefregel: Parameterfeld und Erklaerung anpassen. */
    public function UIRuleChanged(string $PruefRegel): void
    {
        $this->updateFields($this->ruleFields($PruefRegel));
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
    // Vom Modul zu liefern
    // =========================================================================

    /**
     * Stufe 1: Rohwert beschaffen. null = kein frischer Read (STALE),
     * UnexpectedValueException = Decode- oder Config-Fehler (INVALID).
     */
    abstract protected function readRegister(array $reg);

    /** Satz fuer den Bereich Test: was der Collector ohne Testmodus tut. */
    abstract protected function runText(int $interval): string;

    /** Vor dem Test einmal pruefen, ob die Quelle insgesamt erreichbar ist (nur Protokoll). */
    protected function traceSource(array $registers): void
    {
    }

    /** Quellenspezifische Formularwerte: [Elementname => Parameter]. */
    protected function sourceFormFields(): array
    {
        return [];
    }

    /** Quellenspezifische Werte im Bearbeiten-Dialog: [Elementname => Parameter]. */
    protected function sourceDialogFields(string $inputType): array
    {
        return [];
    }

    /** Grund, warum eine Zeile nicht verarbeitet wird, null = in Ordnung. */
    protected function rowError(array $reg): ?string
    {
        return $reg['Conflict'] ? 'Name doppelt oder reserviert' : null;
    }

    /** Fremde Exportdatei uebersetzen: Properties fuer dieses Modul, null = Datei passt nicht. */
    protected function convertImport(string $module, array $properties): ?array
    {
        return null;
    }

    // =========================================================================
    // Lauf und Tests
    // =========================================================================

    /** Zyklischer Lauf (Timer), im Testmodus ohne Wirkung. */
    public function Collect(): void
    {
        if ($this->isTestMode()) {
            return;
        }
        $this->testLog = null;
        $this->runCycle(false);
    }

    /**
     * "Einmal lesen und schreiben": genau ein echter Lauf mit Protokoll, der Testmodus bleibt wie er ist.
     * Im Testmodus bleibt der Status dabei auf STALE: Es folgt kein weiterer Lauf, ein OK wuerde veralten.
     */
    public function CollectOnce(): void
    {
        $this->testLog = [];
        $this->trace('Einzellauf gestartet um ' . date('H:i:s') . '. Werte werden geschrieben.');
        $this->runCycle(true);
        $this->trace('');
        $this->trace(sprintf('Fertig nach %.1f s. _statusinfo: %s', microtime(true) - $this->runStart, $this->GetValue('StatusInfo')));
    }

    /**
     * Ein Lauf: je Register Stufe 1 lesen -> 2 pruefen -> 3 normieren
     * -> 4 schreiben, danach Geraete-Status, State und als Letztes der Snapshot-Marker.
     */
    private function runCycle(bool $once): void
    {
        $now = time();
        $this->runStart = microtime(true);
        $oldState = json_decode($this->ReadAttributeString('State'), true);
        if (!is_array($oldState)) {
            $oldState = [];
        }
        $state = []; // neu aufgebaut, entfallene Register fallen damit heraus
        $items = [];

        foreach ($this->loadRegisters() as $reg) {
            $name = $reg['Name'];
            $ident = $reg['Ident'];

            if ($once) {
                $this->trace('');
                $this->trace($name . ' (' . ($reg['Mandatory'] ? 'Pflicht' : 'optional') . ')');
            }
            $error = $this->rowError($reg);
            if ($error !== null) {
                $this->trace('Nicht geschrieben: ' . $error);
                // nichts schreiben, aber im Geraete-Status sichtbar machen
                $items[] = [
                    'quality'   => CollectorLogic::Q_INVALID,
                    'mandatory' => $reg['Mandatory'],
                    'text'      => $name . ' ' . $error,
                ];
                continue;
            }

            [$quality, $value] = $this->processRegister($reg);
            if ($value !== null) {
                $this->SetValue($ident, $value);
            }
            if ($once) {
                $this->trace($value === null
                    ? 'Nicht geschrieben: ' . $this->qualityLabel($quality) . ', der alte Wert bleibt stehen'
                    : 'Geschrieben: ' . $value . ' (' . $this->qualityLabel($quality) . ')');
            }

            $lastOk = $quality === CollectorLogic::Q_OK ? $now : (int) ($oldState[$ident]['last_ok_ts'] ?? 0);
            $text = $name . ' ' . $this->qualityText($quality, $lastOk, $now);
            $this->logQualityChange($oldState[$ident]['quality'] ?? null, $quality, $text);

            $state[$ident] = ['last_ok_ts' => $lastOk, 'quality' => $quality];
            $items[] = ['quality' => $quality, 'mandatory' => $reg['Mandatory'], 'text' => $text];
        }

        if ($this->isTestMode() && !$once) {
            return; // waehrend des Laufs eingeschaltet: Status nicht mehr ueberschreiben
        }
        $flag = CollectorLogic::rollupStatus($items);
        $info = $this->buildInfo($flag, $items, $now);
        if ($this->isTestMode()) {
            $flag = CollectorLogic::S_STALE;
            $info = 'Testmodus, Einzellauf um ' . date('H:i:s', $now) . ': ' . $info;
        }
        $this->SetValue('StatusFlag', $flag);
        $this->SetValue('StatusInfo', $info);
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
        $this->trace('Test gestartet um ' . date('H:i:s') . ', ' . $count . ($count === 1 ? ' Wert' : ' Werte') . '. Es wird nichts geschrieben.');
        if ($count === 0) {
            $this->trace('Abbruch: keine Werte konfiguriert. Neue Zeilen erst übernehmen, dann testen.');
            return;
        }

        $this->traceSource($registers);

        $items = [];
        foreach ($registers as $index => $reg) {
            $this->trace('');
            $this->trace(sprintf('[%d/%d] %s (%s)', $index + 1, $count, $reg['Name'], $reg['Mandatory'] ? 'Pflicht' : 'optional'));
            $quality = CollectorLogic::Q_INVALID;
            $value = null;
            $error = $this->rowError($reg);
            if ($error !== null) {
                $this->trace('Prüfe Zeile ... FEHLER: ' . $error);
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
        $this->trace(sprintf('Fertig nach %.1f s: %d von %d Werten OK, _status wäre „%s“.', microtime(true) - $this->runStart, $okCount, $count, $status));
    }

    /** Config als JSON exportieren. Rueckgabe Data-URL, der Form-Button macht daraus den Download. */
    public function ExportConfig(): string
    {
        $config = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        $properties = [];
        foreach (array_merge(self::BASE_PROPERTIES, static::SOURCE_PROPERTIES) as $name) {
            $properties[$name] = $config[$name];
        }
        $properties['Registers'] = json_decode($properties['Registers'], true) ?? []; // lesbar statt JSON im JSON
        $json = json_encode(['module' => static::MODULE, 'format' => 1, 'properties' => $properties], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return 'data:application/json;base64,' . base64_encode($json);
    }

    /**
     * Config importieren. $FileContent = Base64 aus dem Dateifeld (SelectFile).
     * Erst vollstaendig pruefen, dann setzen: eine fehlerhafte Datei aendert nichts.
     */
    public function ImportConfig(string $FileContent): void
    {
        $data = json_decode((string) base64_decode($FileContent), true);
        $module = is_string($data['module'] ?? null) ? $data['module'] : '';
        $properties = is_array($data['properties'] ?? null) ? $data['properties'] : null;
        if ($properties !== null && $module !== static::MODULE && !in_array($module, static::IMPORT_MODULES, true)) {
            $properties = $this->convertImport($module, $properties);
        }
        if ($properties === null) {
            echo 'Import abgebrochen: die Datei enthält nichts, was der ' . static::MODULE . ' übernehmen kann.';
            return;
        }
        $current = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        $new = [];
        foreach (array_merge(self::BASE_PROPERTIES, static::SOURCE_PROPERTIES) as $name) {
            if (!array_key_exists($name, $properties)) {
                continue; // fehlt in der Datei: bisherigen Wert behalten
            }
            $value = $properties[$name];
            if ($name === 'Registers') {
                $valid = is_array($value) && array_is_list($value) && count(array_filter($value, 'is_array')) === count($value);
                $value = $valid ? json_encode($value, JSON_UNESCAPED_UNICODE) : null;
            }
            if (gettype($value) !== gettype($current[$name])) {
                echo 'Import abgebrochen: ungültiger Wert für ' . $name . '.';
                return;
            }
            $new[$name] = $value;
        }
        foreach ($new as $name => $value) {
            IPS_SetProperty($this->InstanceID, $name, $value);
        }
        IPS_ApplyChanges($this->InstanceID);
        echo 'Import übernommen, Anzahl Werte: ' . count(json_decode($this->ReadPropertyString('Registers'), true)) . '.';
    }

    // =========================================================================
    // Interne Helfer (siehe Feinkonzept)
    // =========================================================================

    /** Geraete-Status-Profil (Enum 0..3) sicherstellen. Name aus dem ersten Modul, bleibt wegen vorhandener Variablen. */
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

    /** Wert-Variable je Zeile anlegen (Typ aus Zieltyp), entfallene entfernen. */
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
    protected function loadRegisters(): array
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
    protected function identFromName(string $name): string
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
    protected function trace(string $text): void
    {
        if ($this->testLog !== null) {
            $this->testLog[] = $text;
            $this->UpdateFormField('TestResult', 'caption', implode("\n", $this->testLog));
        }
        if ($text !== '' && $this->ReadPropertyInteger('LogLevel') >= 3) {
            $this->SendDebug($this->testLog !== null ? 'Test' : 'Zyklus', $text, 0);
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
            return 'Keine Werte konfiguriert';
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

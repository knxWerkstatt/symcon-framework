<?php

declare(strict_types=1);

require_once __DIR__ . '/CollectorLogic.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * ModBus Collector - Geraetemodul (Stufen 1-4 je Register, Geraete-Status, Config Export/Import)
 * Version: v5
 * Erstellt: 29.12.2026, 10:37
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

    // Idents der eigenen Variablen, fuer Register gesperrt
    private const RESERVED_IDENTS = ['StatusFlag', 'StatusInfo', 'SnapshotReady'];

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

        // Timer gemaess Poll-Intervall setzen
        $this->SetTimerInterval('Collect', $this->ReadPropertyInteger('PollInterval'));
    }

    public function GetConfigurationForm(): string
    {
        return (string) file_get_contents(__DIR__ . '/form.json');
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
        $now = time();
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

        $flag = CollectorLogic::rollupStatus($items);
        $this->SetValue('StatusFlag', $flag);
        $this->SetValue('StatusInfo', $this->buildInfo($flag, $items, $now));
        $this->WriteAttributeString('State', json_encode($state));

        // Kohaerenzgrenze fuer Konsumenten: immer der letzte Schreibvorgang des Laufs
        $this->SetValue('SnapshotReady', $now);
    }

    /** "Werte jetzt lesen": Lauf ohne Schreiben, Ergebnis ins Form-Feld (zuletzt uebernommene Config). */
    public function TestRead(): void
    {
        $lines = [];
        foreach ($this->loadRegisters() as $reg) {
            if ($reg['Conflict']) {
                $lines[] = $reg['Name'] . ': Name doppelt oder reserviert';
                continue;
            }
            [$quality, $value, $raw] = $this->processRegister($reg);
            $line = $reg['Name'] . ': ' . $this->qualityLabel($quality);
            if ($value !== null) {
                $line .= ', Wert ' . $value;
            }
            if ($raw !== null) {
                $line .= ', Rohwert ' . (is_scalar($raw) ? $raw : gettype($raw));
            }
            $lines[] = $line;
        }
        $this->UpdateFormField('TestResult', 'caption', $lines === [] ? 'Keine Register konfiguriert' : implode("\n", $lines));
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

    /**
     * Stufen 1-3 fuer ein Register. Rueckgabe [Qualitaet, Ausgabewert|null, Rohwert|null].
     * Ausgabewert null = nichts schreiben, der alte Wert bleibt stehen (STALE, INVALID).
     * OUT_OF_RANGE wird geschrieben: der Collector meldet, er unterdrueckt nicht.
     */
    private function processRegister(array $reg): array
    {
        try {
            $raw = $this->readRegister($reg);
        } catch (\UnexpectedValueException $e) {
            // Antwort passt nicht zum Datentyp oder Register falsch konfiguriert
            if ($this->ReadPropertyInteger('LogLevel') >= 1) {
                $this->SendDebug($reg['Name'], 'Fehler: ' . $e->getMessage(), 0);
            }
            return [CollectorLogic::Q_INVALID, null, null];
        }
        $stale = $raw === null;
        $check = $stale ? CollectorLogic::Q_STALE : CollectorLogic::checkStufe2($raw, $reg);
        $quality = CollectorLogic::deriveQuality($stale, $check);

        $value = null;
        if ($quality === CollectorLogic::Q_OK || $quality === CollectorLogic::Q_OUT_OF_RANGE) {
            $norm = CollectorLogic::applyFormula($raw, (string) ($reg['Formel'] ?? ''), (string) ($reg['Zieltyp'] ?? 'float'));
            if ($norm['ok']) {
                $value = $norm['value'];
            } else {
                $quality = CollectorLogic::Q_INVALID;
            }
        }

        if ($this->ReadPropertyInteger('LogLevel') >= 3) {
            $this->SendDebug($reg['Name'], sprintf('roh=%s qualitaet=%d wert=%s', var_export($raw, true), $quality, var_export($value, true)), 0);
        }
        return [$quality, $value, $raw];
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
            throw new \UnexpectedValueException('nur FC 3 und 4 erlaubt, eingestellt: ' . $function);
        }
        $dataType = (string) ($reg['DataType'] ?? 'UINT16');
        // zu kleine Anzahl in der Config auf den Datentyp anheben
        $quantity = max((int) ($reg['Quantity'] ?? 1), CollectorLogic::wordCount($dataType));

        if (!$this->HasActiveParent()) {
            return null;
        }
        // @: Timeouts melden wir selbst ueber den Status, sonst je Lauf eine PHP-Warnung
        $response = @$this->SendDataToParent(json_encode([
            'DataID'   => self::GATEWAY_TX,
            'Function' => $function,
            'Address'  => (int) ($reg['Address'] ?? 0),
            'Quantity' => $quantity,
            'Data'     => '',
        ]));
        if (!is_string($response) || $response === '') {
            return null;
        }
        return CollectorLogic::decodeResponse(
            $response,
            $dataType,
            $this->ReadPropertyString('ByteOrder'),
            $this->ReadPropertyString('WordOrder')
        );
    }

    /** Vorhandene Symcon-Variable als Quelle; zu alt = STALE (StaleSeconds 0 = Alter nicht pruefen). */
    private function readVariable(array $reg)
    {
        $id = (int) ($reg['SourceVarID'] ?? 0);
        if (!IPS_VariableExists($id)) {
            throw new \UnexpectedValueException('Quellvariable fehlt: ' . $id);
        }
        if (IPS_GetParent($id) === $this->InstanceID) {
            throw new \UnexpectedValueException('Quellvariable gehoert zum Collector selbst: ' . $id);
        }
        $staleSeconds = (int) ($reg['StaleSeconds'] ?? 180);
        if ($staleSeconds > 0 && time() - IPS_GetVariable($id)['VariableUpdated'] > $staleSeconds) {
            return null;
        }
        $value = GetValue($id);
        return is_bool($value) ? (int) $value : $value;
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

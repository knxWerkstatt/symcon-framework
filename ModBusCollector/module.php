<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * ModBus Collector - Geraetemodul (Variablenanlage; Stufen 1-4 noch Stub)
 * Version: v2
 * Erstellt: 29.12.2026, 00:15
 *
 * Siehe Feinkonzept v3 (EMS_Collector_Feinkonzept.md):
 * Stufen 1-4 je Register, Register-Qualitaet intern, Geraete-Status-Aggregat
 * (mandatory), Ausgabe je Register = nur der Wert.
 */

class ModBusCollector extends IPSModule
{
    // GUID des ModBus-Gateway-Splitters (Parent), zum automatischen Verbinden
    private const GATEWAY_GUID = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';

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

        // Interner State: last_ok_ts je Quelle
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
    // Form-Buttons (Stubs)
    // =========================================================================

    public function RequestAction($Ident, $Value): void
    {
        // TODO: ggf. Aktionen behandeln
    }

    /** Zyklischer Lauf (Timer). STUB - noch ohne Modbus-Logik. */
    public function Collect(): void
    {
        // Ablauf je Register: Stufe 1 lesen -> 2 pruefen -> 3 normieren -> 4 schreiben,
        // danach Geraete-Status-Rollup, zuletzt Snapshot-Marker.
        $this->SendDebug('Collect', 'STUB-Lauf (keine Logik)', 0);
    }

    /** "Werte jetzt lesen": Einmal-Lauf, Ergebnis ins Form-Feld. STUB. */
    public function TestRead(): void
    {
        $this->UpdateFormField('TestResult', 'caption', 'STUB - noch keine Logik');
    }

    /** Config als JSON exportieren (Data-URL-Download kommt spaeter). STUB. */
    public function ExportConfig(): void
    {
        $this->SendDebug('ExportConfig', $this->ReadPropertyString('Registers'), 0);
    }

    /** Config aus JSON importieren (pruefen + IPS_SetProperty). STUB. */
    public function ImportConfig(string $Json): void
    {
        // TODO: JSON validieren, Properties setzen, ApplyChanges
    }

    // =========================================================================
    // Interne Helfer (Stubs, siehe Feinkonzept v3)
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

    /** Status-Flag (int, Profil) und Status-Info (string) anlegen. */
    private function ensureStatusVariables(): void
    {
        $this->RegisterVariableInteger('StatusFlag', 'Status', 'MBC.DeviceStatus', 10);
        $this->RegisterVariableString('StatusInfo', 'Status-Info', '', 11);
    }

    /** Wert-Variable je Register anlegen (Typ aus Zieltyp), entfallene entfernen. */
    private function applyRegisterVariables(): void
    {
        $registers = json_decode($this->ReadPropertyString('Registers'), true);
        if (!is_array($registers)) {
            $registers = [];
        }

        $keep = ['StatusFlag', 'StatusInfo'];
        $position = 20;

        foreach ($registers as $reg) {
            $sourceName = (string) ($reg['Name'] ?? '');
            if ($sourceName === '') {
                continue;
            }
            $ident = $this->identFromName($sourceName);
            $keep[] = $ident;

            $zieltyp = (string) ($reg['Zieltyp'] ?? 'float');
            if ($zieltyp === 'int') {
                $this->RegisterVariableInteger($ident, $sourceName, '', $position);
            } else {
                $this->RegisterVariableFloat($ident, $sourceName, '', $position);
            }
            $position++;
        }

        $this->removeOrphanVariables($keep);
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

    /** Stufe 1: Register lesen (modbus: SendDataToParent + Decode / ips_variable: GetValue). STUB. */
    private function readRegister(array $reg)
    {
        return null;
    }

    /** Stufe 2: Rohwert pruefen -> Qualitaet. STUB (liefert OK). */
    private function checkStufe2($raw, array $reg): int
    {
        return 1;
    }

    /** Stufe 3: PHP-Formel + Cast. STUB (gibt Rohwert zurueck). */
    private function normalize($raw, array $reg)
    {
        return $raw;
    }

    /** Register-Qualitaet ableiten: STALE->OUT_OF_RANGE->OK->INVALID. STUB. */
    private function deriveQuality(): int
    {
        return 0;
    }

    /** Geraete-Status-Rollup aus Register-Qualitaeten + mandatory. STUB. */
    private function rollupStatus(array $qualities, array $mandatory): int
    {
        return 0;
    }

    /** Menschenlesbaren Info-Text bauen. STUB. */
    private function buildInfo(int $flag): string
    {
        return '';
    }
}

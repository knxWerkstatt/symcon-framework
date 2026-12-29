<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/CollectorLogic.php';
require_once __DIR__ . '/../libs/CollectorBase.php';
require_once __DIR__ . '/JsonPath.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * CollectorCommon - Collector fuer vorhandene Symcon-Variablen, ohne Gateway. Kern in libs/CollectorBase.php
 * Version: v2
 * Erstellt: 29.12.2026, 16:31
 * v2: Werte aus JSON-Texten ueber einen Pfad je Zeile, Auswahl im Formular
 *
 * Laeuft bei jeder Aktualisierung einer Quellvariable und zusaetzlich im Kontroll-Intervall. Ohne das
 * Intervall fiele eine verstummte Quelle nicht auf, und SnapshotReady wuerde bei Konsumenten veralten.
 */

class CollectorCommon extends CollectorBase
{
    protected const PREFIX = 'COC';
    protected const MODULE = 'CollectorCommon';
    protected const SOURCE_DIR = __DIR__;
    protected const RUN_PANEL = 'Ablauf';
    protected const DEFAULT_INTERVAL = 10000;

    // Aktualisierungen so lange sammeln: mehrere Quellen, die zugleich kommen, ergeben einen Lauf
    private const UPDATE_DELAY_MS = 250;

    // Felder, die beim Import aus einem CollectorModBus uebernommen werden
    private const ROW_FIELDS = ['Name', 'Mandatory', 'SourceVarID', 'StaleSeconds', 'PruefRegel', 'PruefParam', 'Formel', 'Zieltyp'];

    // Mehr gefundene Pfade zeigt die Auswahl nicht, sonst wird das Formular zaeh
    private const MAX_JSON_PATHS = 500;

    public function Create(): void
    {
        parent::Create();

        // Zuletzt gelieferter Wert je JSON-Pfad: [Variable|Pfad => ['value', 'ts']]. Noetig, weil Geraete
        // in einer Nachricht oft nur einen Teil der Werte schicken.
        $this->RegisterAttributeString('JsonSeen', '{}');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $senderID => $messages) {
            if (in_array(VM_UPDATE, $messages, true)) {
                $this->UnregisterMessage($senderID, VM_UPDATE);
            }
        }
        foreach (array_unique(array_column($this->loadRegisters(), 'SourceVarID')) as $id) {
            // eigene Variablen nicht: der Collector wuerde sich selbst ausloesen
            if (IPS_VariableExists((int) $id) && IPS_GetParent((int) $id) !== $this->InstanceID) {
                $this->RegisterMessage((int) $id, VM_UPDATE);
            }
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === VM_UPDATE) {
            $this->rememberJson($SenderID, $Data[0] ?? null);
        }
        // Laeuft die Sammelzeit schon, nicht neu starten: sonst kaeme bei schnellen Quellen nie ein Lauf
        if ($Message === VM_UPDATE && !$this->isTestMode() && $this->GetTimerInterval('Collect') !== self::UPDATE_DELAY_MS) {
            $this->SetTimerInterval('Collect', self::UPDATE_DELAY_MS);
        }
    }

    public function Collect(): void
    {
        if (!$this->isTestMode()) {
            // vor dem Lauf: Aktualisierungen waehrend des Laufs loesen den naechsten aus
            $this->SetTimerInterval('Collect', $this->ReadPropertyInteger('PollInterval'));
        }
        parent::Collect();
    }

    protected function runText(int $interval): string
    {
        return 'Der Collector verarbeitet jede Aktualisierung der Quellvariablen, spätestens alle ' . $interval . ' ms, und schreibt die Werte.';
    }

    /** Aus einem CollectorModBus nur die Zeilen mit Symcon-Variable uebernehmen. */
    protected function convertImport(string $module, array $properties): ?array
    {
        if (!in_array($module, ['CollectorModBus', 'ModBusCollector'], true) || !is_array($properties['Registers'] ?? null)) {
            return null;
        }
        $rows = [];
        foreach ($properties['Registers'] as $reg) {
            if (is_array($reg) && ($reg['InputType'] ?? '') === 'ips_variable') {
                $rows[] = array_intersect_key($reg, array_flip(self::ROW_FIELDS));
            }
        }
        return $rows === [] ? null : ['Registers' => $rows];
    }

    // =========================================================================
    // Quelle: Symcon-Variable, auf Wunsch ein Wert aus JSON
    // =========================================================================

    /** Rohwert aus der Quellvariable; zu alt = STALE (StaleSeconds 0 = Alter nicht pruefen). */
    protected function readRegister(array $reg)
    {
        $id = (int) ($reg['SourceVarID'] ?? 0);
        if (!IPS_VariableExists($id)) {
            throw new \UnexpectedValueException('Quellvariable ' . $id . ' gibt es nicht');
        }
        if (IPS_GetParent($id) === $this->InstanceID) {
            throw new \UnexpectedValueException('Quellvariable ' . $id . ' gehört zum Collector selbst');
        }
        $path = self::jsonPathOf($reg);
        $step = sprintf('Lese Variable „%s“ (%d)%s ... ', IPS_GetName($id), $id, $path === '' ? '' : ', JSON-Pfad ' . $path);
        $value = GetValue($id);
        $updated = IPS_GetVariable($id)['VariableUpdated'];
        $missing = '';
        if ($path !== '') {
            $value = is_string($value) ? JsonPath::read($value, $path) : null;
            if ($value === null) {
                $seen = $this->jsonSeen()[$id . '|' . $path] ?? null;
                if ($seen === null) {
                    $this->trace($step . 'FEHLER: Pfad in der Nachricht nicht vorhanden, auch früher noch nie');
                    return null;
                }
                ['value' => $value, 'ts' => $updated] = $seen;
                $missing = ', in der letzten Nachricht nicht enthalten';
            }
        } elseif (is_string($value) && is_array(json_decode($value, true))) {
            throw new \UnexpectedValueException('Variable enthält JSON, bitte einen JSON-Pfad eintragen');
        }

        $age = time() - $updated;
        $staleSeconds = (int) ($reg['StaleSeconds'] ?? 180);
        if ($staleSeconds > 0 && $age > $staleSeconds) {
            $this->trace($step . sprintf('FEHLER: seit %d s nicht aktualisiert, erlaubt sind %d s', $age, $staleSeconds));
            return null;
        }
        if (is_bool($value)) {
            $value = (int) $value;
        }
        $this->trace($step . sprintf('erfolgreich: Rohwert %s, aktualisiert vor %d s%s', $value, $age, $missing));
        return $value;
    }

    private static function jsonPathOf(array $reg): string
    {
        return trim((string) ($reg['JsonPath'] ?? ''));
    }

    private function jsonSeen(): array
    {
        return json_decode($this->ReadAttributeString('JsonSeen'), true) ?: [];
    }

    /** Eingestellte Pfade dieser Nachricht merken, bevor die naechste sie ueberschreibt. */
    private function rememberJson(int $id, $content): void
    {
        $found = [];
        foreach ($this->loadRegisters() as $reg) {
            $path = self::jsonPathOf($reg);
            if ($path === '' || (int) ($reg['SourceVarID'] ?? 0) !== $id || !is_string($content)) {
                continue;
            }
            $value = JsonPath::read($content, $path);
            if ($value !== null) {
                $found[$id . '|' . $path] = ['value' => $value, 'ts' => time()];
            }
        }
        // Sperre: zwei gleichzeitige Nachrichten duerfen sich nicht gegenseitig ueberschreiben
        $lock = 'CollectorCommon.' . $this->InstanceID;
        if ($found !== [] && IPS_SemaphoreEnter($lock, 1000)) {
            $this->WriteAttributeString('JsonSeen', json_encode($found + $this->jsonSeen()));
            IPS_SemaphoreLeave($lock);
        }
    }

    // =========================================================================
    // Auswahl im Formular: Werte im JSON suchen und uebernehmen
    // =========================================================================

    /** "Werte im JSON suchen": Auswahlliste mit allen Pfaden der letzten Nachricht fuellen. */
    public function FindJsonValues(int $VariableID): void
    {
        $content = IPS_VariableExists($VariableID) ? GetValue($VariableID) : null;
        $values = is_string($content) ? JsonPath::all($content) : [];
        $taken = array_map([$this, 'rowKey'], $this->loadRegisters());
        $rows = [];
        foreach (array_slice($values, 0, self::MAX_JSON_PATHS, true) as $path => $value) {
            $isTaken = in_array($VariableID . '|' . $path, $taken, true);
            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $rows[] = [
                'Use'      => false,
                'Path'     => (string) $path,
                'Value'    => strlen($text) > 80 ? mb_substr($text, 0, 80) . ' …' : $text,
                'State'    => $isTaken ? 'schon übernommen' : (is_numeric($value) || is_bool($value) ? '' : 'Text, braucht eine Formel'),
                'editable' => !$isTaken,
            ];
        }
        $this->UpdateFormField('JsonValues', 'values', json_encode($rows));
        if ($rows === []) {
            $hint = 'Kein JSON gefunden. Die Variable muss eine Textvariable sein und schon eine Nachricht enthalten.';
        } else {
            $hint = count($values) . ' Werte gefunden. Fehlt etwas, war es in der letzten Nachricht nicht enthalten: später erneut suchen oder den Pfad im Bereich Werte von Hand eintragen.';
            if (count($values) > self::MAX_JSON_PATHS) {
                $hint .= ' Angezeigt werden die ersten ' . self::MAX_JSON_PATHS . '.';
            }
        }
        $this->UpdateFormField('JsonHint', 'caption', $hint);
    }

    /** "Angehakte Werte uebernehmen": $Rows = Auswahlliste als JSON. Vorhandene Zeilen bleiben unveraendert. */
    public function AddJsonValues(int $VariableID, string $Rows): void
    {
        $registers = json_decode($this->ReadPropertyString('Registers'), true) ?: [];
        $loaded = $this->loadRegisters();
        $keys = array_map([$this, 'rowKey'], $loaded);
        $idents = array_merge(self::RESERVED_IDENTS, array_column($loaded, 'Ident'));
        $content = IPS_VariableExists($VariableID) ? GetValue($VariableID) : null;
        $added = 0;
        foreach (json_decode($Rows, true) ?: [] as $row) {
            $path = (string) ($row['Path'] ?? '');
            $key = $VariableID . '|' . $path;
            if (empty($row['Use']) || $path === '' || in_array($key, $keys, true)) {
                continue;
            }
            // Gleiche Pfade kommen bei mehreren gleichen Geraeten vor: Namen eindeutig machen
            $name = $path;
            for ($i = 2; in_array($this->identFromName($name), $idents, true); $i++) {
                $name = $path . ' ' . $i;
            }
            $keys[] = $key;
            $idents[] = $this->identFromName($name);
            $registers[] = [
                'Name'         => $name,
                'Mandatory'    => true,
                'SourceVarID'  => $VariableID,
                'JsonPath'     => $path,
                'StaleSeconds' => 180,
                'PruefRegel'   => 'aus',
                'PruefParam'   => '',
                'Formel'       => '',
                'Zieltyp'      => is_string($content) && is_bool(JsonPath::read($content, $path)) ? 'int' : 'float',
            ];
            $added++;
        }
        if ($added === 0) {
            echo 'Nichts übernommen: kein neuer Wert angehakt.';
            return;
        }
        IPS_SetProperty($this->InstanceID, 'Registers', json_encode($registers, JSON_UNESCAPED_UNICODE));
        IPS_ApplyChanges($this->InstanceID);
        $this->ReloadForm();
        echo $added === 1 ? '1 Wert übernommen.' : $added . ' Werte übernommen.';
    }

    private function rowKey(array $reg): string
    {
        return (int) ($reg['SourceVarID'] ?? 0) . '|' . self::jsonPathOf($reg);
    }
}

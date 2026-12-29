<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/CollectorLogic.php';
require_once __DIR__ . '/../libs/CollectorBase.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * CollectorCommon - Collector fuer vorhandene Symcon-Variablen, ohne Gateway. Kern in libs/CollectorBase.php
 * Version: v1
 * Erstellt: 29.12.2026, 16:40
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

    /** Quellvariable lesen; zu alt = STALE (StaleSeconds 0 = Alter nicht pruefen). */
    protected function readRegister(array $reg)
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
}

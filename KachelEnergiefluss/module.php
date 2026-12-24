<?php

declare(strict_types=1);

/**
 * KachelEnergiefluss - HTML-SDK-Kachel Energiefluss (Framework-Baustein)
 * Vier Blöcke: Erzeuger oben, Gebäude links, Verbraucher rechts, Hybride (Akku, Netz) unten.
 * Teilnehmer frei konfigurierbar (Liste im Instanzformular), keine IDs im Code. Das Modul schreibt nie.
 *
 * Hannes Hacker - KNX Werkstatt
 * Version: v1
 * Erstellt: 24.12.2026, 08:43
 *
 * Grundlage: energiefluss_mockup_v3.html, energiefluss_nachrichtenvertrag_v2.md, energiefluss_variablenliste_v4.md
 * - Vorzeichen: Konvention wie Symcon-Energieverteilung (Invert-Häkchen 1:1 übertragbar), das Modul
 *   normiert auf "+ = ins Gebäude".
 * - Anzeigetexte 1:1 per GetValueFormatted; das Modul formatiert nur den Netzzustand am Gebäude.
 * - Ampel (ok / late / fail / none) wird nur hier bestimmt.
 * - Fehlende Werte werden als null geschickt, die Kachel zeigt "–".
 */
class KachelEnergiefluss extends IPSModule
{
    // Ampelgrundlagen je Teilnehmer
    private const STATUS_NONE = 'none';
    private const STATUS_AGE = 'age';
    private const STATUS_INSTANCE = 'instance';
    private const STATUS_BOOL = 'bool';

    // Zeitgeber für die Ampel "age": Alter wächst auch ohne Aktualisierung
    private const AGE_TIMER_SECONDS = 30;

    public function Create()
    {
        // Diese Zeile nicht löschen
        parent::Create();

        // Teilnehmerliste (JSON), Spalten siehe form.json
        $this->RegisterPropertyString('Participants', '[]');

        // Gebäude
        $this->RegisterPropertyInteger('HouseVariable', 0);
        $this->RegisterPropertyString('BuildingMode', 'einsp');      // einsp | eigen
        $this->RegisterPropertyFloat('BalancedThresholdW', 50);

        // Darstellung
        $this->RegisterPropertyFloat('RunThresholdW', 10);
        $this->RegisterPropertyString('LinesGen', 'bus');           // bus | stair
        $this->RegisterPropertyString('LinesHyb', 'bus');

        $this->RegisterTimer('AgeTimer', 0, 'KEF_Refresh($_IPS[\'TARGET\']);');

        // Visualisierungstyp 1 = HTML-SDK
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        // Diese Zeile nicht löschen
        parent::ApplyChanges();

        // Alte Registrierungen entfernen
        foreach ($this->GetMessageList() as $senderID => $messageIDs) {
            foreach ($messageIDs as $messageID) {
                $this->UnregisterMessage($senderID, $messageID);
            }
        }

        // Auf alle verwendeten Variablen anmelden
        $useAge = false;
        $watched = [$this->ReadPropertyInteger('HouseVariable')];
        foreach ($this->GetParticipants() as $p) {
            $watched = array_merge($watched, [$p['PowerVariable'], $p['PowerVariable2'], $p['InfoVariable'], $p['SocVariable']]);
            if ($p['StatusMode'] === self::STATUS_BOOL) {
                $watched[] = $p['StatusObject'];
            }
            if ($p['StatusMode'] === self::STATUS_INSTANCE && $this->ObjectID($p['StatusObject'])) {
                $this->RegisterMessage($p['StatusObject'], IM_CHANGESTATUS);
            }
            $useAge = $useAge || $p['StatusMode'] === self::STATUS_AGE;
        }
        foreach (array_unique($watched) as $variableID) {
            if ($this->VariableID($variableID)) {
                $this->RegisterMessage($variableID, VM_UPDATE);
            }
        }

        $this->SetTimerInterval('AgeTimer', $useAge ? self::AGE_TIMER_SECONDS * 1000 : 0);
        $this->SetStatus(102);

        // Einstellungen können sich geändert haben: kompletten Zustand schicken
        $this->Refresh();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE || $Message === IM_CHANGESTATUS) {
            $this->Refresh();
        }
    }

    /**
     * Kompletten Zustand an die Kachel schicken (auch vom Zeitgeber aufgerufen).
     */
    public function Refresh(): void
    {
        $this->UpdateVisualizationValue($this->GetFullUpdateMessage());
    }

    public function GetVisualizationTile()
    {
        // Erste Anzeige: dieselbe Nachricht wie bei Updates; json_encode auf den JSON-String,
        // damit er als JS-String sauber escaped wird. Muss hinter module.html stehen.
        $initialHandling = '<script>handleMessage(' . json_encode($this->GetFullUpdateMessage()) . ');</script>';
        return file_get_contents(__DIR__ . '/module.html') . $initialHandling;
    }

    /**
     * Kompletter Zustand nach Nachrichtenvertrag energiefluss v2.
     */
    private function GetFullUpdateMessage(): string
    {
        $blocks = ['gen' => [], 'con' => [], 'hyb' => []];
        $grid = null;
        $newest = [];
        foreach ($this->GetParticipants() as $p) {
            $row = $this->Row($p);
            $blocks[$p['Block']][] = $row;
            if ($row['kind'] === 'grid' && $grid === null) {
                $grid = $row;
            }
            if ($row['ts'] !== null) {
                $newest[] = $row['ts'];
            }
        }

        $all = array_merge($blocks['gen'], $blocks['con'], $blocks['hyb']);
        $complete = true;
        foreach ($all as $row) {
            if ($row['st'] === 'late' || $row['st'] === 'fail') {
                $complete = false;
            }
        }

        $message = [
            'ui'  => [
                'thr'   => $this->ReadPropertyFloat('RunThresholdW'),
                'lines' => [
                    'gen' => $this->ReadPropertyString('LinesGen') === 'stair' ? 'stair' : 'bus',
                    'hyb' => $this->ReadPropertyString('LinesHyb') === 'stair' ? 'stair' : 'bus'
                ]
            ],
            'gen' => $blocks['gen'],
            'con' => $blocks['con'],
            'hyb' => $blocks['hyb'],
            'bld' => $this->Building($grid, $complete),
            'ts'  => count($newest) ? max($newest) : null
        ];
        return json_encode($message);
    }

    // ---------------------------------------------------------------------
    // Teilnehmer
    // ---------------------------------------------------------------------

    /**
     * Teilnehmerliste lesen und mit Vorgaben auffüllen; Zeilen ohne Leistungsvariable entfallen nicht,
     * sie werden mit "–" angezeigt (Fehlendes bleibt sichtbar).
     */
    private function GetParticipants(): array
    {
        $list = json_decode($this->ReadPropertyString('Participants'), true);
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $p) {
            $block = in_array($p['Block'] ?? '', ['gen', 'con', 'hyb'], true) ? $p['Block'] : 'con';
            $out[] = [
                'Block'          => $block,
                'Name'           => (string) ($p['Name'] ?? ''),
                'Icon'           => (string) ($p['Icon'] ?? 'plug'),
                'HybridType'     => ($p['HybridType'] ?? 'bat') === 'grid' ? 'grid' : 'bat',
                'PowerVariable'  => (int) ($p['PowerVariable'] ?? 0),
                'PowerVariable2' => (int) ($p['PowerVariable2'] ?? 0),
                'Invert'         => (bool) ($p['Invert'] ?? false),
                'InfoVariable'   => (int) ($p['InfoVariable'] ?? 0),
                'SocVariable'    => (int) ($p['SocVariable'] ?? 0),
                'StatusMode'     => in_array($p['StatusMode'] ?? '', [self::STATUS_AGE, self::STATUS_INSTANCE, self::STATUS_BOOL], true)
                    ? $p['StatusMode'] : self::STATUS_NONE,
                'LateAfter'      => max(1, (int) ($p['LateAfter'] ?? 120)),
                'FailAfter'      => max(1, (int) ($p['FailAfter'] ?? 600)),
                'StatusObject'   => (int) ($p['StatusObject'] ?? 0),
                'StatusInvert'   => (bool) ($p['StatusInvert'] ?? false)
            ];
        }
        return $out;
    }

    private function Row(array $p): array
    {
        $kind = $p['Block'] === 'gen' ? 'src' : ($p['Block'] === 'con' ? 'load' : $p['HybridType']);
        $v1 = $this->ReadFloat($p['PowerVariable']);
        $v2 = $this->ReadFloat($p['PowerVariable2']);
        $ts = $this->Newest([$this->ReadUpdated($p['PowerVariable']), $this->ReadUpdated($p['PowerVariable2'])]);

        // Rohwert wie Symcon-Energieverteilung: zweite Variable (Netz: Überschuss, Akku: Entladen) wird abgezogen
        $raw = null;
        $txt = null;
        if ($v1 !== null || $v2 !== null) {
            $raw = ($v1 ?? 0.0) - ($v2 ?? 0.0);
            // Text der Variable mit dem größeren Betrag (bei zwei Variablen ist meist eine 0)
            $txt = ($v2 !== null && abs($v2) > abs($v1 ?? 0.0))
                ? $this->ReadFormatted($p['PowerVariable2'])
                : $this->ReadFormatted($p['PowerVariable']);
        }
        if ($raw !== null && $p['Invert']) {
            $raw = -$raw;
        }

        // Normierung auf "+ = ins Gebäude"
        // Erzeuger: positiv = Erzeugung; Verbraucher: positiv = Verbrauch;
        // Speicher: positiv = Laden; Netz: positiv = Bezug (Konvention Energieverteilung)
        $power = null;
        if ($raw !== null) {
            $power = ($kind === 'load' || $kind === 'bat') ? -$raw : $raw;
            $power = $power == 0 ? 0.0 : $power;   // -0 vermeiden
        }

        $row = [
            'name' => $p['Name'],
            'icon' => $p['Icon'],
            'kind' => $kind,
            'st'   => $this->Status($p, $ts),
            'ts'   => $ts,
            'txt'  => $txt,
            'p'    => $power,
            'inf'  => $this->ReadFormatted($p['InfoVariable'])
        ];
        if ($kind === 'bat') {
            $row['soc'] = $this->VariableID($p['SocVariable'])
                ? ['txt' => $this->ReadFormatted($p['SocVariable']), 'raw' => $this->ReadFloat($p['SocVariable'])]
                : null;
        }
        return $row;
    }

    private function Status(array $p, ?int $ts): string
    {
        switch ($p['StatusMode']) {
            case self::STATUS_AGE:
                if ($ts === null) {
                    return 'fail';
                }
                $age = time() - $ts;
                if ($age > $p['FailAfter']) {
                    return 'fail';
                }
                return $age > $p['LateAfter'] ? 'late' : 'ok';
            case self::STATUS_INSTANCE:
                $id = $p['StatusObject'];
                if (!$this->ObjectID($id) || !IPS_InstanceExists($id)) {
                    return 'none';
                }
                return IPS_GetInstance($id)['InstanceStatus'] === 102 ? 'ok' : 'fail';
            case self::STATUS_BOOL:
                // true = in Ordnung; Invertieren für Watchdog-"Alarm" (true = Störung)
                $value = $this->ReadValue($p['StatusObject']);
                if ($value === null) {
                    return 'none';
                }
                $ok = $p['StatusInvert'] ? !$value : (bool) $value;
                return $ok ? 'ok' : 'fail';
            default:
                return 'none';
        }
    }

    // ---------------------------------------------------------------------
    // Gebäude
    // ---------------------------------------------------------------------

    private function Building(?array $grid, bool $complete): array
    {
        $house = $this->ReadPropertyInteger('HouseVariable');
        $building = ['txt' => $this->ReadFormatted($house), 'sub' => null, 'c' => 'unsure'];
        if ($grid === null || $grid['p'] === null) {
            return $building;
        }

        // Netzzustand: p > 0 Bezug, p < 0 Einspeisung, innerhalb der Schwelle ausgeglichen
        $limit = $this->ReadPropertyFloat('BalancedThresholdW');
        if ($grid['p'] > $limit) {
            $state = 'bezug';
            $building['sub'] = 'Bezug ' . $this->FormatPower($grid['p']);
        } elseif ($grid['p'] < -$limit) {
            $state = 'einsp';
            $building['sub'] = 'Einspeisung ' . $this->FormatPower($grid['p']);
        } else {
            $state = 'aut';
            $building['sub'] = 'ausgeglichen';
        }

        $map = [
            'einsp' => ['einsp' => 'good', 'aut' => 'warn', 'bezug' => 'crit'],
            'eigen' => ['einsp' => 'warn', 'aut' => 'good', 'bezug' => 'crit']
        ];
        $mode = $this->ReadPropertyString('BuildingMode') === 'eigen' ? 'eigen' : 'einsp';
        $building['c'] = $complete ? $map[$mode][$state] : 'unsure';
        return $building;
    }

    /**
     * Netzzustand hat keine eigene Variable: |W| < 1000 -> "123 W", sonst "1,23 kW" (Betrag).
     */
    private function FormatPower(float $watt): string
    {
        $watt = abs($watt);
        if ($watt < 1000) {
            return (string) (int) round($watt) . ' W';
        }
        return number_format($watt / 1000, 2, ',', '') . ' kW';
    }

    // ---------------------------------------------------------------------
    // Hilfsfunktionen: lesen ausschließlich, schreiben nie
    // ---------------------------------------------------------------------

    private function VariableID(int $variableID): int
    {
        return ($variableID > 0 && IPS_VariableExists($variableID)) ? $variableID : 0;
    }

    private function ObjectID(int $objectID): int
    {
        return ($objectID > 0 && IPS_ObjectExists($objectID)) ? $objectID : 0;
    }

    private function ReadValue(int $variableID)
    {
        return $this->VariableID($variableID) ? GetValue($variableID) : null;
    }

    private function ReadFloat(int $variableID): ?float
    {
        $value = $this->ReadValue($variableID);
        return $value === null ? null : (float) $value;
    }

    private function ReadFormatted(int $variableID): ?string
    {
        return $this->VariableID($variableID) ? GetValueFormatted($variableID) : null;
    }

    private function ReadUpdated(int $variableID): ?int
    {
        if (!$this->VariableID($variableID)) {
            return null;
        }
        $updated = IPS_GetVariable($variableID)['VariableUpdated'];
        return $updated > 0 ? $updated : null;
    }

    private function Newest(array $times): ?int
    {
        $times = array_filter($times, function ($t) {
            return $t !== null;
        });
        return count($times) ? max($times) : null;
    }
}

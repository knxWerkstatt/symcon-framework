<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/AddOnVersion.php';

/**
 * KachelEnergiefluss - HTML-SDK-Kachel Energiefluss (Symcon AddOns)
 * Vier Blöcke: Erzeuger oben, Gebäude links, Verbraucher rechts, Hybride (Akku, Netz) unten.
 * Teilnehmer frei konfigurierbar (Liste im Instanzformular), keine IDs im Code. Das Modul schreibt nie.
 *
 * Hannes Hacker - KNX Werkstatt
 * Version: v8
 * Erstellt: 02.01.2027, 13:36
 * v8: Versionszeile oben im Formular
 * v7: Ampel "Automatisch (vom Collector)": Status, Meldung und Stillstand kommen vom Collector, zu dem die
 *     Leistungsvariable gehört. Alle anderen Ampelgrundlagen unverändert. Ampelprüfung im Formular.
 * v6: nur Kopfkommentar, Bibliothek heißt jetzt Symcon AddOns
 * v5: ab Symcon 9.1 Visualisierungstyp 2 (HTML-SDK auch in der Vollansicht), darunter weiter 1
 * v4: Dezimalkomma: reine Zahl+Einheit-Texte aus GetValueFormatted mit Punkt werden auf Komma umgestellt
 * v3: Vorgabe Abstand Kachelüberschrift 50 px (28 px war zu knapp)
 * v2: Netz als Basiskomponente (eigene Einstellungen, Anzeige im Gebäude, Inselbetrieb = n/a), nicht mehr in der
 *     Teilnehmerliste; Einheit W/kW je Teilnehmer und für Netz; Platz für die Kachelüberschrift (ui.top).
 *
 * Grundlage: energiefluss_mockup_v3.html, energiefluss_nachrichtenvertrag_v3.md, energiefluss_variablenliste_v4.md
 * - Vorzeichen: Konvention wie Symcon-Energieverteilung (Invert-Häkchen 1:1 übertragbar), das Modul
 *   normiert auf "+ = ins Gebäude".
 * - Anzeigetexte per GetValueFormatted (nur Dezimalpunkt → Komma bei reinen Zahlentexten); das Modul formatiert nur den Netzzustand am Gebäude.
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
    private const STATUS_COLLECTOR = 'collector';
    private const STATUS_MODES = [self::STATUS_AGE, self::STATUS_INSTANCE, self::STATUS_BOOL, self::STATUS_COLLECTOR];

    // Vertrag mit dem Collector: Idents der drei Statusvariablen neben der Leistungsvariable. Jedes Modul, das
    // diese drei anlegt, wird erkannt. Werte von StatusFlag: 0 noch nichts gelesen, 1 OK, 2 Warnung, 3 Fehler
    private const COLLECTOR_IDENTS = ['flag' => 'StatusFlag', 'info' => 'StatusInfo', 'snapshot' => 'SnapshotReady'];

    // Zeitgeber für die Ampeln "age" und "collector": Alter wächst auch ohne Aktualisierung
    private const AGE_TIMER_SECONDS = 30;

    public function Create()
    {
        // Diese Zeile nicht löschen
        parent::Create();

        // Teilnehmerliste (JSON), Spalten siehe form.json
        $this->RegisterPropertyString('Participants', '[]');

        // Gebäude
        $this->RegisterPropertyInteger('HouseVariable', 0);

        // Netz als Basiskomponente; GridConnected false = Inselbetrieb (Anzeige n/a)
        $this->RegisterPropertyBoolean('GridConnected', true);
        $this->RegisterPropertyInteger('GridVariable', 0);       // + = Bezug
        $this->RegisterPropertyInteger('GridVariable2', 0);      // optional Überschuss, wird abgezogen
        $this->RegisterPropertyBoolean('GridInvert', false);
        $this->RegisterPropertyString('GridUnit', 'W');          // W | kW
        $this->RegisterPropertyString('GridStatusMode', self::STATUS_NONE);
        $this->RegisterPropertyInteger('GridLateAfter', 120);
        $this->RegisterPropertyInteger('GridFailAfter', 600);
        $this->RegisterPropertyInteger('GridStatusObject', 0);
        $this->RegisterPropertyBoolean('GridStatusInvert', false);
        $this->RegisterPropertyString('BuildingMode', 'einsp');      // einsp | eigen
        $this->RegisterPropertyFloat('BalancedThresholdW', 50);

        // Darstellung
        $this->RegisterPropertyFloat('RunThresholdW', 10);
        $this->RegisterPropertyString('LinesGen', 'bus');           // bus | stair
        $this->RegisterPropertyString('LinesHyb', 'bus');
        $this->RegisterPropertyInteger('TitleSpace', 50);         // px oben frei für die Symcon-Kachelüberschrift

        $this->RegisterTimer('AgeTimer', 0, 'KEF_Refresh($_IPS[\'TARGET\']);');

        // 1 = HTML-SDK nur in der Kachel; 2 = auch in der Vollansicht (ab Symcon 9.1). Ohne 2 zeigt die
        // Vollansicht nur die (leere) Objektliste.
        $this->SetVisualizationType(version_compare(IPS_GetKernelVersion(), '9.1', '>=') ? 2 : 1);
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
        foreach (array_merge($this->GetParticipants(), $this->GetGrid() ? [$this->GetGrid()] : []) as $p) {
            $watched = array_merge($watched, [$p['PowerVariable'], $p['PowerVariable2'], $p['InfoVariable'], $p['SocVariable']]);
            if ($p['StatusMode'] === self::STATUS_BOOL) {
                $watched[] = $p['StatusObject'];
            }
            if ($p['StatusMode'] === self::STATUS_INSTANCE && $this->ObjectID($p['StatusObject'])) {
                $this->RegisterMessage($p['StatusObject'], IM_CHANGESTATUS);
            }
            if ($p['StatusMode'] === self::STATUS_COLLECTOR) {
                // StatusInfo kommt in jedem Lauf nach StatusFlag, auch beim Umschalten in den Testmodus
                foreach ($this->Collectors($p) as $collector) {
                    array_push($watched, $collector['info'], $collector['snapshot']);
                }
            }
            $useAge = $useAge || in_array($p['StatusMode'], [self::STATUS_AGE, self::STATUS_COLLECTOR], true);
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

    /**
     * Formular "Ampel prüfen": je Teilnehmer eine Zeile, woher die Ampel kommt und was sie gerade zeigt.
     */
    public function CheckStatus(): string
    {
        $labels = ['ok' => 'grün', 'late' => 'gelb', 'fail' => 'rot', 'none' => 'keine Ampel'];
        $lines = [];
        foreach (array_merge($this->GetParticipants(), $this->GetGrid() ? [$this->GetGrid()] : []) as $p) {
            $source = 'manuell eingestellt';
            if ($p['StatusMode'] === self::STATUS_NONE) {
                $source = 'keine Grundlage gewählt';
            } elseif ($p['StatusMode'] === self::STATUS_COLLECTOR) {
                $names = array_map(function ($id) {
                    return '„' . IPS_GetName($id) . '“';
                }, array_keys($this->Collectors($p)));
                $source = count($names) ? 'Collector ' . implode(' und ', $names) . ' erkannt' : 'kein Collector gefunden';
            }
            $row = $this->Row($p);
            $lines[] = $p['Name'] . ': ' . $source . ', Ampel: ' . $labels[$row['st']] . ($row['msg'] !== null ? ' (' . $row['msg'] . ')' : '');
        }
        return count($lines) ? implode("\n", $lines) : 'Keine Teilnehmer eingetragen.';
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        // Erstes Element ist die Versionszeile
        $form['elements'][0]['caption'] = AddOnVersion::line(['KachelEnergiefluss' => __FILE__]);
        return (string) json_encode($form);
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
        $newest = [];
        foreach ($this->GetParticipants() as $p) {
            $row = $this->Row($p);
            $blocks[$p['Block']][] = $row;
            if ($row['ts'] !== null) {
                $newest[] = $row['ts'];
            }
        }

        // Netz: Basiskomponente, keine Zeile; Inselbetrieb ohne Werte
        $gridConfig = $this->GetGrid();
        $grid = ['island' => true, 'st' => 'none', 'msg' => null, 'ts' => null, 'p' => null];
        if ($gridConfig !== null) {
            $g = $this->Row($gridConfig);
            $grid = ['island' => false, 'st' => $g['st'], 'msg' => $g['msg'], 'ts' => $g['ts'], 'p' => $g['p']];
            if ($g['ts'] !== null) {
                $newest[] = $g['ts'];
            }
        }

        $all = array_merge($blocks['gen'], $blocks['con'], $blocks['hyb'], [$grid]);
        $complete = true;
        foreach ($all as $row) {
            if ($row['st'] === 'late' || $row['st'] === 'fail') {
                $complete = false;
            }
        }

        $message = [
            'ui'  => [
                'thr'   => $this->ReadPropertyFloat('RunThresholdW'),
                'top'   => max(0, $this->ReadPropertyInteger('TitleSpace')),
                'lines' => [
                    'gen' => $this->ReadPropertyString('LinesGen') === 'stair' ? 'stair' : 'bus',
                    'hyb' => $this->ReadPropertyString('LinesHyb') === 'stair' ? 'stair' : 'bus'
                ]
            ],
            'gen' => $blocks['gen'],
            'con' => $blocks['con'],
            'hyb' => $blocks['hyb'],
            'grid' => $grid,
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
                'Kind'           => $block === 'gen' ? 'src' : ($block === 'con' ? 'load' : 'bat'),
                'Factor'         => ($p['Unit'] ?? 'W') === 'kW' ? 1000.0 : 1.0,
                'PowerVariable'  => (int) ($p['PowerVariable'] ?? 0),
                'PowerVariable2' => (int) ($p['PowerVariable2'] ?? 0),
                'Invert'         => (bool) ($p['Invert'] ?? false),
                'InfoVariable'   => (int) ($p['InfoVariable'] ?? 0),
                'SocVariable'    => (int) ($p['SocVariable'] ?? 0),
                'StatusMode'     => in_array($p['StatusMode'] ?? '', self::STATUS_MODES, true)
                    ? $p['StatusMode'] : self::STATUS_NONE,
                'LateAfter'      => max(1, (int) ($p['LateAfter'] ?? 120)),
                'FailAfter'      => max(1, (int) ($p['FailAfter'] ?? 600)),
                'StatusObject'   => (int) ($p['StatusObject'] ?? 0),
                'StatusInvert'   => (bool) ($p['StatusInvert'] ?? false)
            ];
        }
        return $out;
    }

    /**
     * Netz-Einstellungen in derselben Form wie ein Teilnehmer; null = Inselbetrieb.
     */
    private function GetGrid(): ?array
    {
        if (!$this->ReadPropertyBoolean('GridConnected')) {
            return null;
        }
        $mode = $this->ReadPropertyString('GridStatusMode');
        return [
            'Block'          => 'grid',
            'Name'           => 'Netz',
            'Icon'           => 'grid',
            'Kind'           => 'grid',
            'Factor'         => $this->ReadPropertyString('GridUnit') === 'kW' ? 1000.0 : 1.0,
            'PowerVariable'  => $this->ReadPropertyInteger('GridVariable'),
            'PowerVariable2' => $this->ReadPropertyInteger('GridVariable2'),
            'Invert'         => $this->ReadPropertyBoolean('GridInvert'),
            'InfoVariable'   => 0,
            'SocVariable'    => 0,
            'StatusMode'     => in_array($mode, self::STATUS_MODES, true) ? $mode : self::STATUS_NONE,
            'LateAfter'      => max(1, $this->ReadPropertyInteger('GridLateAfter')),
            'FailAfter'      => max(1, $this->ReadPropertyInteger('GridFailAfter')),
            'StatusObject'   => $this->ReadPropertyInteger('GridStatusObject'),
            'StatusInvert'   => $this->ReadPropertyBoolean('GridStatusInvert')
        ];
    }

    private function Row(array $p): array
    {
        $kind = $p['Kind'];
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
        if ($raw !== null) {
            // Einheit: Variablen in kW werden auf W umgerechnet (Schwellen und Netzzustand rechnen in W)
            $raw *= $p['Factor'];
            if ($p['Invert']) {
                $raw = -$raw;
            }
        }

        // Normierung auf "+ = ins Gebäude"
        // Erzeuger: positiv = Erzeugung; Verbraucher: positiv = Verbrauch;
        // Speicher: positiv = Laden; Netz: positiv = Bezug (Konvention Energieverteilung)
        $power = null;
        if ($raw !== null) {
            $power = ($kind === 'load' || $kind === 'bat') ? -$raw : $raw;
            $power = $power == 0 ? 0.0 : $power;   // -0 vermeiden
        }

        [$status, $message] = $p['StatusMode'] === self::STATUS_COLLECTOR
            ? $this->CollectorStatus($p)
            : [$this->Status($p, $ts), null];

        $row = [
            'name' => $p['Name'],
            'icon' => $p['Icon'],
            'kind' => $kind,
            'st'   => $status,
            'msg'  => $message,   // Klartext vom Collector, null = Kachel bildet den Statustext selbst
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

    /**
     * Collector zu den Leistungsvariablen: [Instanz-ID => Variablen-IDs nach COLLECTOR_IDENTS].
     * Leer, wenn neben keiner Leistungsvariable alle drei Statusvariablen liegen.
     */
    private function Collectors(array $p): array
    {
        $collectors = [];
        foreach ([$p['PowerVariable'], $p['PowerVariable2']] as $variableID) {
            if (!$this->VariableID($variableID)) {
                continue;
            }
            $parentID = IPS_GetParent($variableID);
            $ids = [];
            foreach (self::COLLECTOR_IDENTS as $key => $ident) {
                // @: Symcon warnt, wenn es den Ident nicht gibt; das ist hier der Normalfall ohne Collector
                $ids[$key] = $this->VariableID((int) @IPS_GetObjectIDByIdent($ident, $parentID));
            }
            if (!in_array(0, $ids, true)) {
                $collectors[$parentID] = $ids;
            }
        }
        return $collectors;
    }

    /**
     * Bewertung des Collectors übernehmen: [Ampel, Klartext]. Selbst geprüft wird nur, ob der Collector noch
     * läuft, denn das kann er nicht melden. Bei zwei Collectoren (2. Variable) zählt der schlechtere.
     */
    private function CollectorStatus(array $p): array
    {
        $rank = ['none' => 0, 'ok' => 1, 'late' => 2, 'fail' => 3];
        $result = ['none', null];
        foreach ($this->Collectors($p) as $ids) {
            $flag = (int) GetValue($ids['flag']);
            $current = [[1 => 'ok', 2 => 'late'][$flag] ?? 'fail', (string) GetValue($ids['info'])];

            $snapshot = (int) GetValue($ids['snapshot']);
            $age = time() - $snapshot;
            $running = $age > $p['FailAfter'] ? 'fail' : ($age > $p['LateAfter'] ? 'late' : 'ok');
            if ($rank[$running] > $rank[$current[0]]) {
                $current = [$running, 'Collector steht seit ' . date($age < 86400 ? 'H:i' : 'd.m. H:i', $snapshot)];
            }
            if ($current[0] === 'ok') {
                $current[1] = null;
            }
            if ($rank[$current[0]] > $rank[$result[0]]) {
                $result = $current;
            }
        }
        return $result;
    }

    // ---------------------------------------------------------------------
    // Gebäude
    // ---------------------------------------------------------------------

    private function Building(array $grid, bool $complete): array
    {
        $house = $this->ReadPropertyInteger('HouseVariable');
        $building = ['txt' => $this->ReadFormatted($house), 'sub' => null, 'c' => 'unsure'];
        if ($grid['island']) {
            // Inselbetrieb: kein Netzzustand, Gebäudefarbe nur nach Vollständigkeit
            $building['sub'] = 'n/a';
            $building['c'] = $complete ? 'good' : 'unsure';
            return $building;
        }
        if ($grid['p'] === null) {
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
        return $this->VariableID($variableID) ? self::DecimalComma(GetValueFormatted($variableID)) : null;
    }

    /**
     * Europäische Schreibweise: "0.65 kW" → "0,65 kW". Nur wenn der Text genau eine Zahl mit Einheit ist,
     * damit Datumsangaben oder Versionsnummern ("25.12.2026", "1.2.3") unverändert bleiben.
     */
    public static function DecimalComma(string $text): string
    {
        return preg_replace('/^(\s*[-+]?\d+)\.(\d+)(\s*[^\d.,]*)$/u', '$1,$2$3', $text) ?? $text;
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

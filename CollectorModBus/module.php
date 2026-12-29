<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/CollectorLogic.php';
require_once __DIR__ . '/../libs/CollectorBase.php';
require_once __DIR__ . '/ModBusDecode.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * CollectorModBus - Collector fuer Modbus-Register (Kind des ModBus-Gateways), Kern in libs/CollectorBase.php
 * Version: v8
 * Erstellt: 29.12.2026, 16:40
 * v8: hiess bis v7 ModBusCollector (gleiche GUID, gleicher Prefix). Kern nach libs verschoben.
 *     Symcon-Variablen als Quelle verarbeitet jetzt CollectorCommon; vorhandene Zeilen bleiben stehen und werden gemeldet.
 */

class CollectorModBus extends CollectorBase
{
    protected const PREFIX = 'MBC';
    protected const MODULE = 'CollectorModBus';
    protected const IMPORT_MODULES = ['ModBusCollector']; // Name bis v7
    protected const SOURCE_DIR = __DIR__;
    protected const RUN_PANEL = 'Verbindung';
    protected const DEFAULT_INTERVAL = 2000;
    protected const SOURCE_PROPERTIES = ['ByteOrder', 'WordOrder', 'WarnSeconds', 'ErrorSeconds', 'ReconnectEnable'];

    // GUID des ModBus-Gateway-Splitters (Parent), zum automatischen Verbinden
    private const GATEWAY_GUID = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';

    // Datentyp fuer Anfragen an das ModBus-Gateway (siehe parentRequirements in module.json)
    private const GATEWAY_TX = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';

    // Laenger darf ein Lauf nicht auf stumme Geraete warten, sonst bricht PHP ihn ohne Status ab
    private const MAX_RUN_SECONDS = 20;

    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString('ByteOrder', 'big');
        $this->RegisterPropertyString('WordOrder', 'hilo');
        $this->RegisterPropertyInteger('WarnSeconds', 20);
        $this->RegisterPropertyInteger('ErrorSeconds', 120);
        $this->RegisterPropertyBoolean('ReconnectEnable', false); // V2

        // Als Kind des ModBus-Gateways verbinden
        $this->ConnectParent(self::GATEWAY_GUID);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $names = $this->legacyNames();
        if ($names !== []) {
            $this->LogMessage('Nicht mehr gelesen, bitte in einen CollectorCommon übernehmen: ' . implode(', ', $names), KL_WARNING);
        }
    }

    protected function runText(int $interval): string
    {
        return 'Der Collector fragt alle ' . $interval . ' ms ab und schreibt die Werte.';
    }

    // =========================================================================
    // Altbestand: Zeilen mit Symcon-Variable als Quelle (bis v7)
    // =========================================================================

    private static function isLegacy(array $reg): bool
    {
        return ($reg['InputType'] ?? '') === 'ips_variable';
    }

    private function legacyNames(): array
    {
        return array_column(array_filter($this->loadRegisters(), [self::class, 'isLegacy']), 'Name');
    }

    protected function rowError(array $reg): ?string
    {
        return self::isLegacy($reg)
            ? 'wird nicht mehr gelesen (Symcon-Variable, bitte in einen CollectorCommon übernehmen)'
            : parent::rowError($reg);
    }

    protected function sourceFormFields(): array
    {
        $names = $this->legacyNames();
        return ['LegacyHint' => [
            'visible' => $names !== [],
            'caption' => 'Nicht mehr gelesen, weil die Quelle eine Symcon-Variable ist: ' . implode(', ', $names) . ".\n"
                . 'Die Zeilen und ihre Variablen samt Daten bleiben erhalten. So ziehen sie um: unten „Config exportieren“, '
                . 'eine Instanz „CollectorCommon“ anlegen, dort die Datei importieren, danach die Zeilen hier löschen. '
                . 'Der CollectorCommon legt neue Variablen an. Kacheln und Skripte darauf umstellen, bevor hier gelöscht wird.',
        ]];
    }

    protected function sourceDialogFields(string $inputType): array
    {
        $legacy = self::isLegacy(['InputType' => $inputType]);
        return ['PanelModbus' => ['visible' => !$legacy], 'PanelLegacy' => ['visible' => $legacy]];
    }

    // =========================================================================
    // Quelle: Modbus-Register
    // =========================================================================

    protected function traceSource(array $registers): void
    {
        $this->trace('');
        $this->traceConnection();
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

    /** Register ueber das ModBus-Gateway lesen. */
    protected function readRegister(array $reg)
    {
        $function = (int) ($reg['FC'] ?? 3);
        if ($function !== 3 && $function !== 4) {
            // nie etwas anderes senden: FC 5, 6, 15 und 16 wuerden ins Geraet schreiben
            throw new \UnexpectedValueException('nur Function Code 03 und 04 erlaubt, eingestellt ist ' . $function);
        }
        $dataType = (string) ($reg['DataType'] ?? 'UINT16');
        $quantity = ModBusDecode::wordCount($dataType);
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
        $raw = ModBusDecode::decodeResponse($response, $dataType, $byteOrder, $wordOrder);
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
}

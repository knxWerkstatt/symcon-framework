<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/AddOnVersion.php';

/**
 * Hannes Hacker - KNX Werkstatt
 * LoggerVariablen - zeichnet jede Aktualisierung gewaehlter Variablen als CSV auf (Fehlersuche)
 * Version: v1
 * Erstellt: 30.12.2026, 08:36
 */

class LoggerVariablen extends IPSModule
{
    private const HEADER = "\xEF\xBB\xBFZeit;ID;Name;Wert;Ereignis\r\n";

    // Zeilen gesammelt schreiben: spaetestens nach diesem Intervall oder ab dieser Puffergroesse
    private const FLUSH_MS = 10000;
    private const FLUSH_BYTES = 32768;

    // Symcon bricht Skriptausgaben ueber 1 MB ab (ScriptOutputBufferLimit). Die Data-URL muss darunter
    // bleiben, darum Teile: gezippt darf ein Teil groesser sein als ungezippt.
    private const PART_BYTES_ZIP = 1400000;
    private const PART_BYTES_PLAIN = 700000;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Variables', '[]');
        $this->RegisterPropertyInteger('MaxHours', 24);
        $this->RegisterPropertyInteger('MaxSizeMB', 5);

        $this->RegisterAttributeInteger('Running', 0);
        $this->RegisterAttributeInteger('Started', 0);
        $this->RegisterAttributeInteger('EndsAt', 0);

        $this->RegisterTimer('Flush', 0, 'LGV_Flush($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // nach Neustart oder geaenderter Liste laeuft eine aktive Aufzeichnung weiter
        $this->unwatch();
        if ($this->isRunning()) {
            $this->watch();
            $this->SetTimerInterval('Flush', self::FLUSH_MS);
        } else {
            $this->SetTimerInterval('Flush', 0);
        }
        $this->SetStatus($this->variableIDs() === [] ? 104 : 102);
    }

    public function Destroy()
    {
        // Destroy laeuft auch beim Entladen des Moduls: Datei nur loeschen, wenn die Instanz weg ist
        if (!IPS_InstanceExists($this->InstanceID) && is_file($this->path())) {
            unlink($this->path());
        }
        parent::Destroy();
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'][0]['caption'] = AddOnVersion::line(['LoggerVariablen' => __FILE__]);
        $form['actions'][0]['caption'] = $this->stateText(true);
        if (!class_exists('ZipArchive')) {
            $form['actions'][3]['items'][1]['download'] = 'Variablen_Log.csv';
        }
        return json_encode($form);
    }

    /** Neue Aufzeichnung beginnen, eine vorhandene wird ersetzt. */
    public function Start(): void
    {
        $ids = $this->variableIDs();
        if ($ids === []) {
            echo 'Keine Variable gewählt. Zuerst Variablen eintragen und übernehmen.';
            return;
        }
        if (!is_dir(dirname($this->path())) && !@mkdir(dirname($this->path()), 0775, true)) {
            echo 'Ordner für die Aufzeichnung lässt sich nicht anlegen: ' . dirname($this->path());
            return;
        }

        if (!$this->lock()) {
            echo 'Aufzeichnung ist gerade beschäftigt, bitte nochmal versuchen.';
            return;
        }
        $rows = '';
        foreach ($ids as $id) {
            $rows .= $this->row($id, GetValue($id), 'Start');
        }
        $ok = @file_put_contents($this->path(), self::HEADER . $rows) !== false;
        $this->SetBuffer('Lines', '');
        if ($ok) {
            $this->WriteAttributeInteger('Started', time());
            $this->WriteAttributeInteger('EndsAt', time() + max(1, $this->ReadPropertyInteger('MaxHours')) * 3600);
            $this->WriteAttributeInteger('Running', 1);
        }
        $this->unlock();

        if (!$ok) {
            echo 'Datei lässt sich nicht schreiben: ' . $this->path();
            return;
        }
        $this->unwatch();
        $this->watch();
        $this->SetTimerInterval('Flush', self::FLUSH_MS);
        $this->showState();
    }

    public function Stop(): void
    {
        if ($this->lock()) {
            $this->finish('von Hand gestoppt');
            $this->unlock();
        }
        $this->showState();
    }

    /** Zeitgeber: Puffer schreiben und das automatische Ende pruefen. */
    public function Flush(): void
    {
        if (!$this->lock()) {
            return;
        }
        if ($this->isRunning() && time() >= $this->ReadAttributeInteger('EndsAt')) {
            $this->finish('Zeitlimit erreicht');
        } else {
            $this->writeBuffer();
        }
        $this->unlock();
        $this->showState();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message !== VM_UPDATE || !$this->isRunning() || !$this->lock()) {
            return;
        }
        // $Data: [0] neuer Wert, [1] geaendert
        if ($this->isRunning()) {
            if (time() >= $this->ReadAttributeInteger('EndsAt')) {
                $this->finish('Zeitlimit erreicht');
            } else {
                $row = $this->row($SenderID, $Data[0], $Data[1] ? 'geändert' : 'gleich');
                $buffer = $this->GetBuffer('Lines') . $row;
                clearstatcache(true, $this->path());
                $size = (int) @filesize($this->path()) + strlen($buffer);
                if ($size > $this->ReadPropertyInteger('MaxSizeMB') * 1048576) {
                    $this->finish('maximale Dateigröße erreicht');
                } elseif (strlen($buffer) >= self::FLUSH_BYTES) {
                    $this->append($buffer);
                } else {
                    $this->SetBuffer('Lines', $buffer);
                }
            }
        }
        $this->unlock();
    }

    /** Ein Teil der Aufzeichnung als Data-URL (ZIP mit CSV), der Form-Button macht daraus den Download. */
    public function Download(int $Part): string
    {
        if (!$this->lock()) {
            return 'Aufzeichnung ist gerade beschäftigt, bitte nochmal versuchen.';
        }
        $this->writeBuffer();
        [$parts, $csv] = $this->readPart($Part);
        $this->unlock();

        if ($parts === 0) {
            return 'Es gibt noch keine Aufzeichnung.';
        }
        if ($Part < 1 || $Part > $parts) {
            return 'Teil ' . $Part . ' gibt es nicht. Die Aufzeichnung hat ' . $parts . ' Teil(e).';
        }
        $url = 'data:text/csv;base64,' . base64_encode($csv);
        if (class_exists('ZipArchive')) {
            $name = 'Variablen_Log_' . date('Ymd_Hi', $this->ReadAttributeInteger('Started')) . '_Teil' . $Part . '.csv';
            $file = tempnam(sys_get_temp_dir(), 'lgv');
            $zip = new ZipArchive();
            $zip->open($file, ZipArchive::OVERWRITE);
            $zip->addFromString($name, $csv);
            $zip->close();
            $url = 'data:application/zip;base64,' . base64_encode((string) file_get_contents($file));
            unlink($file);
        }
        return $url;
    }

    // =========================================================================

    private function isRunning(): bool
    {
        return $this->ReadAttributeInteger('Running') === 1;
    }

    private function variableIDs(): array
    {
        $rows = json_decode($this->ReadPropertyString('Variables'), true) ?: [];
        $ids = array_unique(array_map('intval', array_column($rows, 'VariableID')));
        return array_values(array_filter($ids, fn (int $id) => $id > 0 && IPS_VariableExists($id)));
    }

    private function watch(): void
    {
        foreach ($this->variableIDs() as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }
    }

    private function unwatch(): void
    {
        foreach ($this->GetMessageList() as $senderID => $messages) {
            if (in_array(VM_UPDATE, $messages, true)) {
                $this->UnregisterMessage($senderID, VM_UPDATE);
            }
        }
    }

    private function path(): string
    {
        // nicht unter user/ oder webfront/, die liefert der Webserver aus
        return rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . 'logger_variablen' . DIRECTORY_SEPARATOR . $this->InstanceID . '.csv';
    }

    private function row(int $id, $value, string $event): string
    {
        $now = microtime(true);
        $time = date('Y-m-d H:i:s', (int) $now) . sprintf('.%03d', (int) (($now - (int) $now) * 1000));
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        return implode(';', [$time, $id, self::cell(IPS_GetLocation($id)), self::cell((string) $value), $event]) . "\r\n";
    }

    // Eine Zeile je Ereignis: Umbrueche ersetzen, Trennzeichen und Anfuehrungszeichen maskieren
    private static function cell(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\n"], ' ', $text);
        return strpbrk($text, ';"') === false ? $text : '"' . str_replace('"', '""', $text) . '"';
    }

    private function writeBuffer(): void
    {
        $buffer = $this->GetBuffer('Lines');
        if ($buffer !== '') {
            $this->append($buffer);
        }
    }

    private function append(string $rows): void
    {
        $this->SetBuffer('Lines', '');
        if (@file_put_contents($this->path(), $rows, FILE_APPEND) === false) {
            $this->LogMessage('Aufzeichnung gestoppt, Datei lässt sich nicht schreiben: ' . $this->path(), KL_WARNING);
            $this->halt();
        }
    }

    // Aufzeichnung beenden und den Grund als letzte Zeile festhalten (Sperre haelt der Aufrufer)
    private function finish(string $reason): void
    {
        if (!$this->isRunning()) {
            return;
        }
        $time = date('Y-m-d H:i:s') . '.000';
        $this->append($this->GetBuffer('Lines') . $time . ';;' . self::cell($reason) . ";;Ende\r\n");
        $this->halt();
    }

    private function halt(): void
    {
        $this->WriteAttributeInteger('Running', 0);
        $this->unwatch();
        $this->SetTimerInterval('Flush', 0);
    }

    // [Anzahl Teile, Inhalt des gewuenschten Teils]; zeilenweise gelesen, damit der Speicher reicht
    private function readPart(int $part): array
    {
        $handle = @fopen($this->path(), 'rb');
        if ($handle === false) {
            return [0, ''];
        }
        $limit = class_exists('ZipArchive') ? self::PART_BYTES_ZIP : self::PART_BYTES_PLAIN;
        $header = (string) fgets($handle);
        $parts = 1;
        $size = 0;
        $csv = $header;
        while (($line = fgets($handle)) !== false) {
            if ($size > 0 && $size + strlen($line) > $limit) {
                $parts++;
                $size = 0;
            }
            $size += strlen($line);
            if ($parts === $part) {
                $csv .= $line;
            }
        }
        fclose($handle);
        return [$parts, $csv];
    }

    private function stateText(bool $withParts = false): string
    {
        clearstatcache(true, $this->path());
        if (!is_file($this->path())) {
            return 'Noch keine Aufzeichnung.';
        }
        $size = number_format((filesize($this->path()) + strlen($this->GetBuffer('Lines'))) / 1024, 0, ',', '.') . ' KB';
        $text = $this->isRunning()
            ? '🔴 Aufzeichnung läuft seit ' . date('d.m.Y H:i', $this->ReadAttributeInteger('Started'))
                . ', endet spätestens ' . date('d.m.Y H:i', $this->ReadAttributeInteger('EndsAt'))
            : 'Aufzeichnung vom ' . date('d.m.Y H:i', $this->ReadAttributeInteger('Started')) . ' ist beendet';
        $text .= ' · ' . $size;
        if ($withParts) {
            $text .= ' · Download in ' . $this->readPart(0)[0] . ' Teil(en)';
        }
        return $text;
    }

    private function showState(): void
    {
        $this->UpdateFormField('State', 'caption', $this->stateText(true));
    }

    private function lock(): bool
    {
        $ok = IPS_SemaphoreEnter('LGV_' . $this->InstanceID, 2000);
        if (!$ok) {
            $this->LogMessage('Aufzeichnung war blockiert, eine Aktualisierung oder Aktion ging verloren', KL_WARNING);
        }
        return $ok;
    }

    private function unlock(): void
    {
        IPS_SemaphoreLeave('LGV_' . $this->InstanceID);
    }
}

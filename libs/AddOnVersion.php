<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * AddOnVersion - Versionszeile fuer die Formulare aller Module dieser Bibliothek
 * Version: v1
 * Erstellt: 29.12.2026, 16:38
 *
 * Liest die Angaben aus den Dateikoepfen und library.json, damit sie nirgends doppelt gepflegt werden.
 */

class AddOnVersion
{
    /**
     * $files: [Anzeigename => Datei mit Kopf "Version: vN" und "Erstellt: ..."].
     * Ergebnis zum Beispiel: "CollectorModBus v8 · 29.12.2026, 16:27 · Symcon AddOns 0.2, Build 22".
     */
    public static function line(array $files): string
    {
        $parts = [];
        foreach ($files as $name => $file) {
            $head = (string) @file_get_contents($file, false, null, 0, 4096);
            $version = preg_match('/^ \* Version: (v\d+)/m', $head, $m) ? $m[1] : 'Version unbekannt';
            $created = preg_match('/^ \* Erstellt: (.+?)\s*$/m', $head, $m) ? ' · ' . $m[1] : '';
            $parts[] = $name . ' ' . $version . $created;
        }
        $library = json_decode((string) @file_get_contents(__DIR__ . '/../library.json'), true);
        if (is_array($library)) {
            $parts[] = $library['name'] . ' ' . $library['version'] . ', Build ' . $library['build'];
        }
        return implode(' · ', $parts);
    }
}

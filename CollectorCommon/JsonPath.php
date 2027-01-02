<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * JsonPath - einzelne Werte in einem JSON-Text finden und lesen (Quelle des CollectorCommon)
 * Version: v1
 * Erstellt: 29.12.2026, 16:31
 *
 * Pfad = Schluessel mit Punkt getrennt, bei Listen die Position ab 0: params.switch:0.apower, emeters.1.power
 * Ein Punkt im Schluessel selbst steht als \. im Pfad.
 */

class JsonPath
{
    /** Wert zum Pfad. null = kein JSON, Pfad fehlt, Wert ist null oder kein Einzelwert. */
    public static function read(string $json, string $path)
    {
        $node = json_decode($json, true);
        foreach (preg_split('/(?<!\\\\)\./', $path) as $key) {
            $key = str_replace('\.', '.', $key);
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }
        return is_array($node) ? null : $node;
    }

    /** Alle Einzelwerte: [Pfad => Wert], null wird ausgelassen. Leer, wenn der Text kein JSON-Objekt ist. */
    public static function all(string $json): array
    {
        $node = json_decode($json, true);
        return is_array($node) ? self::flatten($node, '') : [];
    }

    private static function flatten(array $node, string $prefix): array
    {
        $result = [];
        foreach ($node as $key => $value) {
            $path = $prefix . str_replace('.', '\.', (string) $key);
            if (is_array($value)) {
                $result += self::flatten($value, $path . '.');
            } elseif ($value !== null) {
                $result[$path] = $value;
            }
        }
        return $result;
    }
}

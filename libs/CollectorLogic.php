<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * CollectorLogic - reine Pruef-/Normier-/Rollup-Logik, gemeinsamer Kern aller Collector-Module
 * Version: v6
 * Erstellt: 29.12.2026, 16:40
 * v6: liegt in libs, Decode der Modbus-Antwort ist jetzt in CollectorModBus/ModBusDecode.php
 * v2: nicht endliche Ergebnisse (NaN/INF) sind INVALID
 *
 * Bewusst OHNE IPS-Abhaengigkeiten, damit in reinem PHP (bzw. mit ips_stubs)
 * testbar. Siehe Feinkonzept v3:
 *   Register-Qualitaet (intern):  0 STALE, 1 OK, 2 INVALID, 3 OUT_OF_RANGE  (Abschnitt 7)
 *   Geraete-Status (aggregiert):  0 STALE, 1 OK, 2 Warnung, 3 Fehler        (Abschnitt 8)
 */

class CollectorLogic
{
    // Register-Qualitaet (intern)
    public const Q_STALE        = 0;
    public const Q_OK           = 1;
    public const Q_INVALID      = 2;
    public const Q_OUT_OF_RANGE = 3;

    // Geraete-Status (aggregiert)
    public const S_STALE = 0;
    public const S_OK    = 1;
    public const S_WARN  = 2;
    public const S_ERROR = 3;

    /**
     * Stufe 2: Rohwert pruefen. Liefert Q_OK | Q_INVALID | Q_OUT_OF_RANGE.
     * $reg: PruefRegel (aus|bereich|wertemenge|php_bedingung) + PruefParam.
     */
    public static function checkStufe2($raw, array $reg): int
    {
        $regel = (string) ($reg['PruefRegel'] ?? 'aus');
        switch ($regel) {
            case 'bereich':
                return self::checkBereich($raw, $reg['PruefParam'] ?? '');
            case 'wertemenge':
                return self::checkWertemenge($raw, $reg['PruefParam'] ?? '');
            case 'php_bedingung':
                return self::checkPhpBedingung($raw, (string) ($reg['PruefParam'] ?? ''));
            case 'aus':
            default:
                return self::Q_OK;
        }
    }

    /** regel = bereich. Grenzen als "min,max" oder [min,max]. */
    public static function checkBereich($raw, $param): int
    {
        if (!is_numeric($raw) || !is_finite((float) $raw)) {
            return self::Q_INVALID;
        }
        [$min, $max] = self::parseGrenzen($param);
        if ($min === null || $max === null) {
            return self::Q_OK; // keine Grenzen -> nur Numerik-Gate
        }
        $v = (float) $raw;
        if ($v < $min || $v > $max) {
            return self::Q_OUT_OF_RANGE;
        }
        return self::Q_OK;
    }

    /** regel = wertemenge. Erlaubte Werte als "a,b,c" oder Array. */
    public static function checkWertemenge($raw, $param): int
    {
        if ($raw === null) {
            return self::Q_INVALID;
        }
        foreach (self::parseListe($param) as $w) {
            if (is_numeric($raw) && is_numeric($w)) {
                if ((float) $raw === (float) $w) {
                    return self::Q_OK;
                }
            } elseif ((string) $raw === (string) $w) {
                return self::Q_OK;
            }
        }
        return self::Q_OUT_OF_RANGE;
    }

    /** regel = php_bedingung. Ausdruck ueber $v; true=OK, false=OUT_OF_RANGE, Fehler=INVALID. */
    public static function checkPhpBedingung($raw, string $expr): int
    {
        $expr = trim($expr);
        if ($expr === '') {
            return self::Q_OK; // leer = keine Pruefung
        }
        try {
            $v = $raw; // im eval-Scope verfuegbar
            $result = @eval('return (' . $expr . ');');
        } catch (\Throwable $e) {
            return self::Q_INVALID;
        }
        return $result ? self::Q_OK : self::Q_OUT_OF_RANGE;
    }

    /** Qualitaet ableiten: STALE schlaegt alles, sonst das Stufe-2-Ergebnis. */
    public static function deriveQuality(bool $stale, int $check): int
    {
        return $stale ? self::Q_STALE : $check;
    }

    /**
     * Stufe 3: PHP-Formel ueber $v + Cast auf zieltyp.
     * Rueckgabe ['ok'=>bool, 'value'=>mixed], bei ok=false (-> INVALID) zusaetzlich 'error' mit dem Grund.
     * Leere Formel = Rohwert durchreichen.
     */
    public static function applyFormula($raw, string $formel, string $zieltyp): array
    {
        $formel = trim($formel);
        if ($formel === '') {
            $value = $raw;
        } else {
            try {
                $v = $raw;
                $value = @eval('return (' . $formel . ');');
            } catch (\Throwable $e) {
                return ['ok' => false, 'value' => null, 'error' => $e->getMessage()];
            }
            if (!is_numeric($value)) {
                return ['ok' => false, 'value' => null, 'error' => 'Formel liefert keine Zahl'];
            }
        }
        if (!is_numeric($value) || !is_finite((float) $value)) {
            // nicht-numerischer Rohwert (leere Formel) oder NaN/INF: nicht castbar
            return ['ok' => false, 'value' => null, 'error' => 'keine gültige Zahl'];
        }
        if ($zieltyp === 'int') {
            return ['ok' => true, 'value' => (int) round((float) $value)];
        }
        return ['ok' => true, 'value' => (float) $value];
    }

    /**
     * Geraete-Status-Rollup. $items: [['quality'=>int, 'mandatory'=>bool], ...].
     * Regel (erster Treffer): Pflicht nicht OK -> Fehler; sonst optional nicht OK -> Warnung;
     * sonst OK. Keine Register -> STALE.
     */
    public static function rollupStatus(array $items): int
    {
        if (count($items) === 0) {
            return self::S_STALE;
        }
        $mandatoryBad = false;
        $optionalBad  = false;
        foreach ($items as $it) {
            $ok = ((int) ($it['quality'] ?? self::Q_STALE)) === self::Q_OK;
            if ($ok) {
                continue;
            }
            if (!empty($it['mandatory'])) {
                $mandatoryBad = true;
            } else {
                $optionalBad = true;
            }
        }
        if ($mandatoryBad) {
            return self::S_ERROR;
        }
        if ($optionalBad) {
            return self::S_WARN;
        }
        return self::S_OK;
    }

    // ---- Helfer ----

    /** "min,max" oder [min,max] -> [float|null, float|null]. */
    private static function parseGrenzen($param): array
    {
        if (is_array($param)) {
            $a = array_values($param);
            if (count($a) >= 2 && is_numeric($a[0]) && is_numeric($a[1])) {
                return [(float) $a[0], (float) $a[1]];
            }
            return [null, null];
        }
        $parts = array_map('trim', explode(',', (string) $param));
        if (count($parts) >= 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
            return [(float) $parts[0], (float) $parts[1]];
        }
        return [null, null];
    }

    /** "a,b,c" oder Array -> Liste getrimmter Werte. */
    private static function parseListe($param): array
    {
        if (is_array($param)) {
            return $param;
        }
        $param = trim((string) $param);
        if ($param === '') {
            return [];
        }
        return array_map('trim', explode(',', $param));
    }
}

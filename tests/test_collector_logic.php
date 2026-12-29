<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * Logiktest fuer CollectorLogic (reines PHP, kein IPS noetig)
 * Version: v2
 * Erstellt: 29.12.2026, 09:19
 *
 * Aufruf:  php tests/test_collector_logic.php
 */

require_once __DIR__ . '/../ModBusCollector/CollectorLogic.php';

$pass = 0;
$fail = 0;
function check(string $msg, $got, $exp): void
{
    global $pass, $fail;
    if ($got === $exp) {
        $pass++;
    } else {
        $fail++;
        echo "FAIL: $msg | got=" . var_export($got, true) . " exp=" . var_export($exp, true) . "\n";
    }
}

$L = 'CollectorLogic';

// ---- Stufe 2: bereich ----
check('bereich: im Bereich', $L::checkBereich(50, '0,100'), CollectorLogic::Q_OK);
check('bereich: ueber max', $L::checkBereich(150, '0,100'), CollectorLogic::Q_OUT_OF_RANGE);
check('bereich: unter min', $L::checkBereich(-5, '0,100'), CollectorLogic::Q_OUT_OF_RANGE);
check('bereich: nicht numerisch', $L::checkBereich('abc', '0,100'), CollectorLogic::Q_INVALID);
check('bereich: ohne Grenzen nur Numerik-Gate', $L::checkBereich(999, ''), CollectorLogic::Q_OK);
check('bereich: Array-Grenzen', $L::checkBereich(5, [0, 10]), CollectorLogic::Q_OK);

// ---- Stufe 2: wertemenge ----
check('wertemenge: enthalten (int)', $L::checkWertemenge(4, '0,1,2,4'), CollectorLogic::Q_OK);
check('wertemenge: nicht enthalten', $L::checkWertemenge(3, '0,1,2,4'), CollectorLogic::Q_OUT_OF_RANGE);
check('wertemenge: null', $L::checkWertemenge(null, '0,1,2,4'), CollectorLogic::Q_INVALID);
check('wertemenge: String-Code', $L::checkWertemenge('run', 'run,stop,idle'), CollectorLogic::Q_OK);

// ---- Stufe 2: php_bedingung ----
check('php: wahr', $L::checkPhpBedingung(5, '$v > 0 && $v < 100'), CollectorLogic::Q_OK);
check('php: falsch', $L::checkPhpBedingung(-1, '$v > 0'), CollectorLogic::Q_OUT_OF_RANGE);
check('php: leer = aus', $L::checkPhpBedingung(5, ''), CollectorLogic::Q_OK);
check('php: Syntaxfehler -> INVALID', $L::checkPhpBedingung(5, '$v >'), CollectorLogic::Q_INVALID);

// ---- Stufe 2: Dispatch ----
check('stufe2: regel aus', $L::checkStufe2(123, ['PruefRegel' => 'aus']), CollectorLogic::Q_OK);
check('stufe2: bereich', $L::checkStufe2(150, ['PruefRegel' => 'bereich', 'PruefParam' => '0,100']), CollectorLogic::Q_OUT_OF_RANGE);

// ---- deriveQuality ----
check('derive: stale schlaegt alles', $L::deriveQuality(true, CollectorLogic::Q_OK), CollectorLogic::Q_STALE);
check('derive: nicht stale -> check', $L::deriveQuality(false, CollectorLogic::Q_OUT_OF_RANGE), CollectorLogic::Q_OUT_OF_RANGE);

// ---- Stufe 3: Formel ----
check('formel: leer -> durchgereicht (float)', $L::applyFormula(42, '', 'float'), ['ok' => true, 'value' => 42.0]);
check('formel: Offset + kW', $L::applyFormula(34768, '($v - 32768) / 1000', 'float'), ['ok' => true, 'value' => 2.0]);
check('formel: Sentinel auf 0', $L::applyFormula(-2147483647, '$v == -2147483647 ? 0 : $v', 'int'), ['ok' => true, 'value' => 0]);
check('formel: int-Cast rundet', $L::applyFormula(5, '$v / 2', 'int'), ['ok' => true, 'value' => 3]);
check('formel: Syntaxfehler -> ok=false', $L::applyFormula(5, '$v /', 'float')['ok'], false);
check('formel: nicht-numerisch -> ok=false', $L::applyFormula('x', '', 'float')['ok'], false);
check('formel: NaN -> ok=false', $L::applyFormula(NAN, '', 'float')['ok'], false);
check('formel: INF -> ok=false', $L::applyFormula(INF, '$v * 2', 'int')['ok'], false);
check('formel: Division durch 0 -> ok=false', $L::applyFormula(5, '$v / 0', 'float')['ok'], false);

// ---- Rollup ----
$ok = CollectorLogic::Q_OK;
$bad = CollectorLogic::Q_STALE;
check('rollup: leer -> STALE', $L::rollupStatus([]), CollectorLogic::S_STALE);
check('rollup: alle OK -> OK', $L::rollupStatus([
    ['quality' => $ok, 'mandatory' => true],
    ['quality' => $ok, 'mandatory' => false],
]), CollectorLogic::S_OK);
check('rollup: Pflicht schlecht -> Fehler', $L::rollupStatus([
    ['quality' => $bad, 'mandatory' => true],
    ['quality' => $ok,  'mandatory' => false],
]), CollectorLogic::S_ERROR);
check('rollup: nur optional schlecht -> Warnung', $L::rollupStatus([
    ['quality' => $ok,  'mandatory' => true],
    ['quality' => $bad, 'mandatory' => false],
]), CollectorLogic::S_WARN);

echo "\n" . ($fail === 0 ? 'ALLE TESTS OK' : 'TESTS FEHLGESCHLAGEN') . ": $pass pass, $fail fail\n";
exit($fail === 0 ? 0 : 1);

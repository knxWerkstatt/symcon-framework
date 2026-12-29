<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * Logiktest fuer CollectorLogic (reines PHP, kein IPS noetig)
 * Version: v4
 * Erstellt: 29.12.2026, 16:40
 *
 * Aufruf:  php tests/test_collector_logic.php
 */

require_once __DIR__ . '/../libs/CollectorLogic.php';
require_once __DIR__ . '/../CollectorModBus/ModBusDecode.php';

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

// ---- Stufe 1: Decode. Antwort als Hex: FC, Byte-Count, Daten ----
function decode(string $hex, string $type, string $byte = 'big', string $word = 'hilo')
{
    try {
        return ModBusDecode::decodeResponse(hex2bin($hex), $type, $byte, $word);
    } catch (UnexpectedValueException $e) {
        return 'FEHLER';
    }
}
check('decode: UINT16', decode('0302ffff', 'UINT16'), 65535);
check('decode: INT16 negativ', decode('0302ffff', 'INT16'), -1);
check('decode: INT16 Minimum', decode('03028000', 'INT16'), -32768);
check('decode: INT16 Maximum', decode('03027fff', 'INT16'), 32767);
check('decode: UINT32 Maximum', decode('0304ffffffff', 'UINT32'), 4294967295);
check('decode: INT32 Minimum (SMA-Sentinel)', decode('030480000000', 'INT32'), -2147483648);
check('decode: INT32 negativ', decode('0304fffffffe', 'INT32'), -2);
check('decode: FLOAT32', decode('030441480000', 'FLOAT32'), 12.5);
check('decode: FC 4', decode('04020010', 'UINT16'), 16);
// 0x12345678 = 305419896 in allen vier Reihenfolgen
check('decode: big, hi-lo', decode('030412345678', 'UINT32', 'big', 'hilo'), 305419896);
check('decode: big, lo-hi', decode('030456781234', 'UINT32', 'big', 'lohi'), 305419896);
check('decode: little, hi-lo', decode('030434127856', 'UINT32', 'little', 'hilo'), 305419896);
check('decode: little, lo-hi', decode('030478563412', 'UINT32', 'little', 'lohi'), 305419896);
check('decode: 16 bit little', decode('03023412', 'UINT16', 'little'), 0x1234);
check('decode: 16 bit ohne Wirkung der Wort-Reihenfolge', decode('03021234', 'UINT16', 'big', 'lohi'), 0x1234);
check('decode: FLOAT32 lo-hi', decode('030400004148', 'FLOAT32', 'big', 'lohi'), 12.5);
check('decode: mehr Register als noetig', decode('030400050006', 'UINT16'), 5);
check('decode: leer', decode('', 'UINT16'), 'FEHLER');
check('decode: zu kurz fuer 32 bit', decode('03021234', 'UINT32'), 'FEHLER');
check('decode: Byte-Count passt nicht', decode('030412', 'UINT16'), 'FEHLER');
check('decode: Exception-Antwort', decode('8302', 'UINT16'), 'FEHLER');
check('decode: Typ unbekannt', decode('03021234', 'STRING'), 'FEHLER');
check('decode: FLOAT32 NaN wird INVALID', $L::applyFormula(decode('03047fc00000', 'FLOAT32'), '', 'float')['ok'], false);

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

<?php

declare(strict_types=1);

/**
 * Hannes Hacker - KNX Werkstatt
 * ModBusDecode - Antwort des ModBus-Gateways in einen Rohwert wandeln (Stufe 1 des CollectorModBus)
 * Version: v1
 * Erstellt: 29.12.2026, 16:40
 * v1: unveraendert aus CollectorLogic v5 uebernommen
 */

class ModBusDecode
{
    // Registeranzahl (16-bit-Worte) je Datentyp
    private const WORDS = ['UINT16' => 1, 'INT16' => 1, 'UINT32' => 2, 'INT32' => 2, 'FLOAT32' => 2];

    /** Benoetigte Registeranzahl eines Datentyps; unbekannter Typ -> UnexpectedValueException. */
    public static function wordCount(string $dataType): int
    {
        if (!isset(self::WORDS[$dataType])) {
            throw new \UnexpectedValueException('Datentyp unbekannt: ' . $dataType);
        }
        return self::WORDS[$dataType];
    }

    /**
     * Stufe 1, Decode: Antwort des ModBus-Gateways (FC, Byte-Count, Daten) in einen Rohwert wandeln.
     * $byteOrder: big|little (Bytes im Wort), $wordOrder: hilo|lohi (Worte bei 32 bit).
     * Mehr gelesene Register als noetig sind erlaubt, es zaehlen die ersten.
     * Wirft UnexpectedValueException, wenn die Antwort nicht zum Datentyp passt (-> INVALID).
     */
    public static function decodeResponse(string $response, string $dataType, string $byteOrder = 'big', string $wordOrder = 'hilo')
    {
        $need = 2 * self::wordCount($dataType);
        if (strlen($response) < 2 || (ord($response[0]) & 0x80) !== 0) {
            throw new \UnexpectedValueException('keine gültige Modbus-Antwort: ' . bin2hex($response));
        }
        $data = substr($response, 2);
        if (strlen($data) !== ord($response[1]) || strlen($data) < $need) {
            throw new \UnexpectedValueException('Antwortlänge passt nicht zu ' . $dataType . ': ' . bin2hex($response));
        }

        // Auf Big-Endian mit hohem Wort zuerst normalisieren
        $words = str_split(substr($data, 0, $need), 2);
        if ($byteOrder === 'little') {
            $words = array_map('strrev', $words);
        }
        if ($wordOrder === 'lohi') {
            $words = array_reverse($words);
        }
        $bytes = implode('', $words);

        switch ($dataType) {
            case 'UINT16':
                return unpack('n', $bytes)[1];
            case 'INT16':
                $v = unpack('n', $bytes)[1];
                return $v >= 0x8000 ? $v - 0x10000 : $v;
            case 'UINT32':
                return unpack('N', $bytes)[1];
            case 'INT32':
                $v = unpack('N', $bytes)[1];
                return $v >= 0x80000000 ? $v - 0x100000000 : $v;
            default: // FLOAT32
                return unpack('G', $bytes)[1];
        }
    }
}

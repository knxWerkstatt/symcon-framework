<?php

declare(strict_types=1);

/**
 * Minimale Symcon-Stubs für Tests außerhalb von Symcon (nur was die Module hier nutzen)
 * Hannes Hacker - KNX Werkstatt
 * Version: v11
 * Erstellt: 02.01.2027, 13:36
 * v11: Zusammenführung: IPS_GetObjectIDByIdent und Ident je Testvariable (KachelEnergiefluss)
 * v10: Buffer, Destroy, IPS_GetKernelDir, IPS_GetLocation (LoggerVariablen)
 * v9: GetValue der Instanz
 * v8: GetTimerInterval, Semaphore, ReloadForm (CollectorCommon)
 * v3: IPS_GetKernelVersion, SetVisualizationType merkt sich den Typ (KachelEnergiefluss)
 * v2: Variablen, Attribute, Profile, Debug/Log fuer ModBusCollector
 */

const VM_UPDATE = 10603;
const IM_CHANGESTATUS = 10505;
const KL_NOTIFY = 10203;
const KL_WARNING = 10204;
const VARIABLETYPE_INTEGER = 1;
const OBJECTTYPE_VARIABLE = 2;

// Testwelt: Variablen [id => ['value' => ..., 'text' => ..., 'updated' => ts]], Instanzen [id => status]
$GLOBALS['IPS_VARS'] = [];
$GLOBALS['IPS_INSTANCES'] = [];

function IPS_VariableExists(int $id): bool { return isset($GLOBALS['IPS_VARS'][$id]); }
function IPS_InstanceExists(int $id): bool { return isset($GLOBALS['IPS_INSTANCES'][$id]); }
function IPS_ObjectExists(int $id): bool { return IPS_VariableExists($id) || IPS_InstanceExists($id); }
function GetValue(int $id) { return $GLOBALS['IPS_VARS'][$id]['value']; }
function GetValueFormatted(int $id): string { return $GLOBALS['IPS_VARS'][$id]['text']; }
function IPS_GetVariable(int $id): array { return ['VariableUpdated' => $GLOBALS['IPS_VARS'][$id]['updated']]; }
function IPS_GetInstance(int $id): array { return ['InstanceStatus' => $GLOBALS['IPS_INSTANCES'][$id] ?? 102, 'ConnectionID' => $GLOBALS['IPS_CONNECTIONS'][$id] ?? 0]; }
function IPS_VariableProfileExists(string $n): bool { return false; }
function IPS_CreateVariableProfile(string $n, int $t) {}
function IPS_SetVariableProfileIcon(string $n, string $i) {}
function IPS_SetVariableProfileAssociation(string $n, $v, string $t, string $i, int $c) {}

// Eigene Variablen der Modulinstanz in $IPS_MODULE: Objekt-ID = crc32 des Idents
function IPS_GetChildrenIDs(int $id): array { return array_map('crc32', array_keys($GLOBALS['IPS_MODULE']->vars)); }
function IPS_GetObject(int $id): array { return ['ObjectType' => OBJECTTYPE_VARIABLE, 'ObjectIdent' => array_column(array_map(fn ($i) => [crc32($i), $i], array_keys($GLOBALS['IPS_MODULE']->vars)), 1, 0)[$id]]; }
function IPS_GetKernelDir(): string { return $GLOBALS['IPS_KERNELDIR']; }
function IPS_GetLocation(int $id): string { return $GLOBALS['IPS_VARS'][$id]['location'] ?? 'Objekt ' . $id; }
function IPS_GetName(int $id): string { return $GLOBALS['IPS_MODULE']->names[$id] ?? 'Objekt ' . $id; }
function IPS_SetName(int $id, string $n) { $GLOBALS['IPS_MODULE']->names[$id] = $n; }
function IPS_GetParent(int $id): int { return $GLOBALS['IPS_VARS'][$id]['parent'] ?? 0; }
function IPS_GetObjectIDByIdent(string $ident, int $parent)
{
    foreach ($GLOBALS['IPS_VARS'] as $id => $var) {
        if (($var['ident'] ?? '') === $ident && ($var['parent'] ?? 0) === $parent) {
            return $id;
        }
    }
    // wie Symcon: Warnung und false
    trigger_error("Objekt mit Ident $ident nicht gefunden", E_USER_WARNING);
    return false;
}
function IPS_GetConfiguration(int $id): string { return json_encode($GLOBALS['IPS_MODULE']->props); }
function IPS_SetProperty(int $id, string $n, $v) { $GLOBALS['IPS_MODULE']->props[$n] = $v; }
function IPS_ApplyChanges(int $id) { $GLOBALS['IPS_MODULE']->ApplyChanges(); }

function IPS_SemaphoreEnter(string $n, int $ms): bool { return true; }
function IPS_SemaphoreLeave(string $n): bool { return true; }

class IPSModule
{
    public array $names = [];       // Objekt-ID => Name
    public bool $parentActive = false;
    public array $requests = [];    // Anfragen an das Gateway
    public array $responses = [];   // Adresse => Antwort-Bytes, fehlt = false (Timeout)
    public array $form = [];        // UpdateFormField
    public int $InstanceID = 1;
    public array $attributes = [];
    public array $vars = [];    // Ident => ['type' => ..., 'value' => ...]
    public array $writes = [];  // Idents in Schreibreihenfolge
    public array $log = [];     // [Text, Typ]

    public array $props = [];
    public array $sent = [];
    public array $messages = [];
    public array $timers = [];
    public int $status = 0;

    public function Create() {}
    public function ApplyChanges() {}
    public function MessageSink($TimeStamp, $SenderID, $Message, $Data) {}
    public function Destroy() {}
    public array $buffers = [];
    protected function GetBuffer(string $n): string { return $this->buffers[$n] ?? ''; }
    protected function SetBuffer(string $n, string $v) { $this->buffers[$n] = $v; }
    protected function RegisterPropertyString(string $n, string $v) { $this->props[$n] ??= $v; }
    protected function RegisterPropertyInteger(string $n, int $v) { $this->props[$n] ??= $v; }
    protected function RegisterPropertyFloat(string $n, float $v) { $this->props[$n] ??= $v; }
    protected function RegisterPropertyBoolean(string $n, bool $v) { $this->props[$n] ??= $v; }
    protected function ReadPropertyString(string $n): string { return (string) $this->props[$n]; }
    protected function ReadPropertyInteger(string $n): int { return (int) $this->props[$n]; }
    protected function ReadPropertyFloat(string $n): float { return (float) $this->props[$n]; }
    protected function ReadPropertyBoolean(string $n): bool { return (bool) $this->props[$n]; }
    protected function RegisterTimer(string $n, int $ms, string $script) { $this->timers[$n] = $ms; }
    protected function SetTimerInterval(string $n, int $ms) { $this->timers[$n] = $ms; }
    protected function GetTimerInterval(string $n): int { return $this->timers[$n]; }
    public $visType = null;
    protected function SetVisualizationType(int $t) { $this->visType = $t; }
    protected function SetStatus(int $s) { $this->status = $s; }
    protected function UpdateVisualizationValue(string $v) { $this->sent[] = $v; }
    protected function GetMessageList(): array { return $this->messages; }
    protected function RegisterMessage(int $id, int $msg) { $this->messages[$id][] = $msg; }
    protected function UnregisterMessage(int $id, int $msg) { unset($this->messages[$id]); }
    protected function RegisterAttributeString(string $n, string $v) { $this->attributes[$n] ??= $v; }
    protected function ReadAttributeString(string $n): string { return $this->attributes[$n]; }
    protected function WriteAttributeString(string $n, string $v) { $this->attributes[$n] = $v; }
    protected function RegisterAttributeInteger(string $n, int $v) { $this->attributes[$n] ??= $v; }
    protected function ReadAttributeInteger(string $n): int { return $this->attributes[$n]; }
    protected function WriteAttributeInteger(string $n, int $v) { $this->attributes[$n] = $v; }
    protected function ConnectParent(string $guid) {}
    protected function RegisterVariableInteger(string $i, string $n, string $p = '', int $pos = 0) { $this->vars[$i] ??= ['type' => 'int', 'value' => 0]; $this->names[crc32($i)] ??= $n; }
    protected function RegisterVariableFloat(string $i, string $n, string $p = '', int $pos = 0) { $this->vars[$i] ??= ['type' => 'float', 'value' => 0.0]; $this->names[crc32($i)] ??= $n; }
    protected function RegisterVariableString(string $i, string $n, string $p = '', int $pos = 0) { $this->vars[$i] ??= ['type' => 'string', 'value' => '']; $this->names[crc32($i)] ??= $n; }
    protected function UnregisterVariable(string $i) { unset($this->vars[$i]); }
    protected function SetValue(string $i, $v)
    {
        // wie Symcon: unbekannter Ident oder falscher Typ ist ein Fehler
        if (!isset($this->vars[$i]) || get_debug_type($v) !== $this->vars[$i]['type']) {
            throw new RuntimeException("SetValue: $i");
        }
        $this->vars[$i]['value'] = $v;
        $this->writes[] = $i;
    }
    protected function GetValue(string $i) { return $this->vars[$i]['value']; }
    protected function SendDebug(string $m, string $d, int $f) {}
    protected function LogMessage(string $t, int $type) { $this->log[] = [$t, $type]; }
    protected function GetIDForIdent(string $i): int { return crc32($i); }
    protected function HasActiveParent(): bool { return $this->parentActive; }
    protected function SendDataToParent(string $json)
    {
        $request = json_decode($json, true);
        $this->requests[] = $request;
        return $this->responses[$request['Address']] ?? false;
    }
    protected function ReloadForm() { $this->form = []; }
    protected function UpdateFormField(string $n, string $p, $v) { $this->form[$n][$p] = $v; }
}

function IPS_GetKernelVersion() { return $GLOBALS['IPS_KERNEL'] ?? '9.1'; }

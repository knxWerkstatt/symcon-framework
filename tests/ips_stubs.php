<?php

declare(strict_types=1);

/**
 * Minimale Symcon-Stubs für Tests außerhalb von Symcon (nur was KachelEnergiefluss nutzt)
 * Hannes Hacker - KNX Werkstatt
 * Version: v1
 * Erstellt: 24.12.2026, 08:43
 */

const VM_UPDATE = 10603;
const IM_CHANGESTATUS = 10505;

// Testwelt: Variablen [id => ['value' => ..., 'text' => ..., 'updated' => ts]], Instanzen [id => status]
$GLOBALS['IPS_VARS'] = [];
$GLOBALS['IPS_INSTANCES'] = [];

function IPS_VariableExists(int $id): bool { return isset($GLOBALS['IPS_VARS'][$id]); }
function IPS_InstanceExists(int $id): bool { return isset($GLOBALS['IPS_INSTANCES'][$id]); }
function IPS_ObjectExists(int $id): bool { return IPS_VariableExists($id) || IPS_InstanceExists($id); }
function GetValue(int $id) { return $GLOBALS['IPS_VARS'][$id]['value']; }
function GetValueFormatted(int $id): string { return $GLOBALS['IPS_VARS'][$id]['text']; }
function IPS_GetVariable(int $id): array { return ['VariableUpdated' => $GLOBALS['IPS_VARS'][$id]['updated']]; }
function IPS_GetInstance(int $id): array { return ['InstanceStatus' => $GLOBALS['IPS_INSTANCES'][$id]]; }

class IPSModule
{
    public array $props = [];
    public array $sent = [];
    public array $messages = [];
    public array $timers = [];
    public int $status = 0;

    public function Create() {}
    public function ApplyChanges() {}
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
    protected function SetVisualizationType(int $t) {}
    protected function SetStatus(int $s) { $this->status = $s; }
    protected function UpdateVisualizationValue(string $v) { $this->sent[] = $v; }
    protected function GetMessageList(): array { return $this->messages; }
    protected function RegisterMessage(int $id, int $msg) { $this->messages[$id][] = $msg; }
    protected function UnregisterMessage(int $id, int $msg) { unset($this->messages[$id]); }
}

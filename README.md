# Symcon AddOns

v3 · 29.12.2026, 10:01 · Hannes Hacker - KNX Werkstatt

Wiederverwendbare AddOns für IP-Symcon (KNX Werkstatt). Installation über Module Control mit der URL dieses Repos.

| Modul | Zweck | Stand |
|---|---|---|
| KachelEnergiefluss | HTML-Kachel Energiefluss: Erzeuger oben, Gebäude links, Verbraucher rechts, Speicher/Netz unten; Ampel je Quelle | v1 |
| ModBusCollector | EMS-Collector als ModBus-Geräte-Device (Kind des ModBus-Gateways): lesen, prüfen, PHP-Formel, Qualität je Register, Geräte-Status (mandatory) | Entwicklung: Zyklus läuft, Modbus-Lesen fehlt noch |

Konzept, Nachrichtenvertrag und anlagenbezogene Variablenlisten liegen nicht im Repo, sondern im Konzeptordner (`05_Entwicklung\Symcon\AddOns\Kachel_Energiefluss`).

## Test ohne Symcon

```
php tests/test_energiefluss.php
php tests/test_collector_logic.php
php tests/test_collector_module.php
```

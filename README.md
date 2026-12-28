# Symcon Framework

v1 · 24.12.2026, 08:43 · Hannes Hacker - KNX Werkstatt

Wiederverwendbare Bausteine für IP-Symcon (KNX Werkstatt). Installation über Module Control mit der URL dieses Repos.

| Modul | Zweck | Stand |
|---|---|---|
| KachelEnergiefluss | HTML-Kachel Energiefluss: Erzeuger oben, Gebäude links, Verbraucher rechts, Speicher/Netz unten; Ampel je Quelle | v1 |
| ModBusCollector | EMS-Collector als ModBus-Geräte-Device (Kind des ModBus-Gateways): lesen, prüfen, PHP-Formel, Qualität je Register, Geräte-Status (mandatory) | Gerüst |

Konzept, Nachrichtenvertrag und anlagenbezogene Variablenlisten liegen nicht im Repo, sondern im Konzeptordner (`05_Entwicklung\Symcon\framework\Kachel_Energiefluss`).

## Test ohne Symcon

```
php tests/test_energiefluss.php
```

# Symcon AddOns

v9 · 02.01.2027, 13:36 · Hannes Hacker - KNX Werkstatt

Wiederverwendbare AddOns für IP-Symcon (KNX Werkstatt). Installation über Module Control mit der URL dieses Repos.

| Modul | Zweck | Stand |
|---|---|---|
| KachelEnergiefluss | HTML-Kachel Energiefluss: Erzeuger oben, Gebäude links, Verbraucher rechts, Speicher/Netz unten; Ampel je Quelle, auf Wunsch automatisch vom Collector | v1 |
| CollectorModBus (bis Build 19 ModBusCollector) | Collector für Modbus-Register, Kind des ModBus-Gateways: lesen, prüfen, umrechnen, Status für das ganze Gerät | Entwicklung: Modbus-Lesen am Gerät noch ungeprüft |
| CollectorCommon | Collector für vorhandene Symcon-Variablen, ohne Gateway, auch einzelne Werte aus JSON-Texten (MQTT-Geräte): läuft bei jeder Aktualisierung und im Kontroll-Intervall, sonst gleich | Entwicklung: in Symcon noch ungeprüft |
| LoggerVariablen | Fehlersuche: zeichnet jede Aktualisierung gewählter Variablen auf, Download als CSV (ZIP) im Formular, endet von selbst (Zeit, Dateigröße) | Entwicklung: in Symcon noch ungeprüft |

Beide Collectoren nutzen denselben Kern in `libs/` (`CollectorBase.php`, `CollectorLogic.php`, `CollectorForm.json`). Ein Modul liefert nur seine Quelle: `readRegister()` und `form_source.json`.

Umzug: Zeilen mit Symcon-Variable als Quelle liest der CollectorModBus nicht mehr, er meldet sie. Dort exportieren, die Datei in einen CollectorCommon importieren, danach die Zeilen löschen.

Konzept, Nachrichtenvertrag und anlagenbezogene Variablenlisten liegen nicht im Repo, sondern im Konzeptordner (`05_Entwicklung\Symcon\AddOns\Kachel_Energiefluss`).

## Test ohne Symcon

```
php tests/test_energiefluss.php
php tests/test_collector_logic.php
php tests/test_collector_module.php
php tests/test_logger_variablen.php
```

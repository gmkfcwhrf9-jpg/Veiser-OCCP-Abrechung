# OCPP Abrechnung – 0.3 (Testversion)

Erweiterung für IP-Symcon ab 9.0 und die bestehende OCPP-Integration von Symcon. Keine eigene OCPP-Zentrale, kein Eingriff in Ladefreigabe, Ladeleistung oder PV-Regelung. Keine festen Objekt-IDs, IP-Adressen oder E-Mail-Adressen im Modul.

## Update 0.3

Auch mehrfach vergebene reguläre Lade-IDs (z. B. `0626-0012`) werden übernommen, sofern unterschiedliche Ladepunkte oder Startzeitpunkte eindeutig unterschiedliche Ladevorgänge belegen. Die erste freie reguläre ID bleibt erhalten; weitere Ladungen mit derselben Nummer erhalten stabile `ALT-MMJJ-…`-IDs. Numerische und fehlende IDs werden wie in 0.2 ersetzt. Die ursprüngliche Nummer bleibt als `legacy_id` gespeichert, und der Monatszähler berücksichtigt auch die ursprüngliche Nummer. Identische Datensätze werden nicht erneut importiert; erneuter Import in anderer Reihenfolge ist ebenfalls idempotent. Bei widersprüchlichen Angaben zur gleichen ursprünglichen ID, Wallbox und Startzeit wird der Import weiterhin vollständig abgebrochen und der betroffene Start angezeigt. Aktive und abgeschlossene Ladungen mit gleicher alter Nummer, aber unterschiedlichen Starts werden getrennt übernommen. Bereits in 0.1 erfolgreich importierte numerische IDs werden nicht automatisch migriert. Die Originalvariablen bleiben unverändert. Der Prüfbericht zeigt die Anzahl ersetzter numerischer/fehlender und mehrfach vergebener regulärer IDs getrennt an.

Die Layoutkorrekturen aus 0.2 bleiben unverändert. Lokale Regressionstests decken zusätzlich reguläre ID-Duplikate, identische Zeilen, umgekehrte Importreihenfolge, abweichende RFID/Endwerte und Kollisionen mit aktiven Ladungen ab.

## Installation

1. ZIP entpacken. `library.json`, `README.md` und den Ordner `OCPP Abrechnung` mit allen enthaltenen Dateien in die oberste Ebene eines GitHub-Repositories hochladen. Die Modul-GUIDs bei späteren Updates unverändert lassen.
2. Repository-URL unter **Module Control** in der Symcon-Konsole hinzufügen (Repository muss für Symcon erreichbar sein).
3. Instanz **OCPP Abrechnung** anlegen. OCPP-Zentralinstanz auswählen oder bei genau einer passenden Zentrale automatisch ermitteln lassen. Konfiguration übernehmen und „Diagnose anzeigen“ ausführen. Anzahl, Namen und Zuordnung sämtlicher Ladeanschlüsse gegen die Anlage prüfen.
4. Instanz in die Kachelvisualisierung einfügen. Unter 9.0 die Kachel groß anlegen; ab 9.1 wird auch HTML-SDK im Vollbild aktiviert. Die sechs Register sind Übersicht, Ladungen, RFID, Gruppen, Abrechnung und Diagnose.
5. Erfassung, Bearbeitung und automatischer Mailversand sind bei der Installation bewusst deaktiviert. Die alte Abrechnung läuft zunächst weiter. Das neue Modul liest in diesem Zustand die Ladepunkte und Whitelist, verändert aber keine Ladungen, Gruppen oder OCPP-Einstellungen.

## Sichere Umstellung / Altdaten

- Vollständiges Symcon-Backup erstellen. Möglichst zu einer Zeit umstellen, in der keine Ladungen aktiv sind.
- Die vier alten String-Variablen für abgeschlossene Ladungen, aktive Ladungen, Exportgruppen und Monatszähler auswählen. Die Daten bleiben in den alten Variablen erhalten.
- „Altdaten prüfen“ ausführen und Anzahl sowie Meldungen kontrollieren. Bei Konflikten oder ungültigem JSON wird nichts importiert. Aktive Ladungen werden über eindeutige Wallbox-Namen zugeordnet (LP-Nummern mit führender Null sowie Suffix MASTER werden beim Vergleich normalisiert).
- Alte Erfassungs-, Mail- und Verwaltungsautomationen kurz vor der endgültigen Übernahme deaktivieren. Keine Ladungen in diesem Zeitraum neu starten. Die bestehende OCPP-Integration selbst bleibt aktiv.
- „Altdaten übernehmen“ ausführen. Wiederholter identischer Import fügt keine Ladungen doppelt hinzu. Danach die Erfassung einschalten. Mit einer Testladung Start, Pause, Fortsetzung, Ende, gemessene kWh und Lade-ID prüfen, bevor die Abrechnung produktiv benutzt wird.
- Bei Bedarf die Bearbeitung in der Kachel separat freigeben. Nur berechtigten Benutzern Zugang zu dieser Kachel geben; sie enthält Namen, RFID-IDs, Verbrauch und E-Mail-Adressen. Whitelist-Änderungen werden direkt auf die bestehende zentrale `ValidIdTagList` angewendet; weitere Felder vorhandener Einträge bleiben erhalten.
- SMTP-Instanz und Buchhaltungsadresse konfigurieren. Erst nach Prüfung einer CSV und einem kontrollierten Test des Versandwegs die Automatik einschalten. Bereits versandte Abrechnungen aus dem Altsystem sind im neuen Versandprotokoll nicht enthalten. Den ersten automatischen Abrechnungsmonat entsprechend festlegen.

## Ladeerfassung

- Nur **Charging** eröffnet einen Datensatz. Ladepausen behalten dieselbe Lade-ID. **Available** markiert das Ende; ein verspätet eintreffender, plausibler Endzähler wird nachgeprüft. Anschluss 0 wird nicht abgerechnet.
- Wh werden durch 1000 in kWh umgerechnet. Negative oder zweifelhafte Endwerte werden nicht als Nullverbrauch abgerechnet, sondern bleiben zur manuellen Prüfung offen.
- Fortlaufende Lade-ID `MMJJ-0001`, je Startmonat, einschließlich manueller Nachträge. Alte manuelle IDs bleiben beim Import erhalten. Der Name wird beim Start gespeichert; bei alten Datensätzen ohne Namen wird der Name aus der aktuellen Whitelist übernommen, da der historische Name nicht rekonstruierbar ist.
- Statusänderungen werden via VM_UPDATE verarbeitet, ein Timer überprüft die vorhandenen Zustände zusätzlich alle fünf Sekunden und erneuert die automatische Erkennung etwa jede Minute. Neu angelegte Anschlussvariablen werden bei der nächsten Erkennung berücksichtigt.
- Während eines vollständigen Systemausfalls abgelaufene Ladevorgänge, deren Zustandswechsel nicht mehr vorliegen, lassen sich nicht sicher rekonstruieren. Nachträglich erkannte Starts erhalten einen Prüfhinweis. Fehlende Daten über die Nachtragsfunktion ergänzen. Nicht direkt auf einen neu gestarteten Vorgang einen ungeklärten älteren Start oder Endwert übertragen.

## Abrechnung und Versand

Standard: 3. des Folgemonats, 08:00 Uhr, in der Zeitzone des Symcon-Servers. Tag, Stunde und Minute konfigurierbar; zu große Tagesnummern werden auf den letzten gültigen Kalendertag begrenzt. Leer gelassener erster Abrechnungsmonat bedeutet den laufenden Monat bei erstmaligem Einschalten. Ein expliziter Monat im Format `YYYY-MM` erlaubt ein früheres oder späteres Startdatum. Es werden maximal 120 Monate ab diesem Startmonat automatisch berücksichtigt; bei Bedarf Startmonat später setzen.

Wie im vorhandenen CSV-Skript zählt die gesamte Ladung zu dem Monat, in dem sie begonnen hat, auch bei einem Monatswechsel während des Ladens. Die aktuelle Gruppenmitgliedschaft gilt für die Erstellung des CSV. Gruppenänderungen vor Monatsabschluss deshalb sorgfältig prüfen. Historische Namen bleiben gespeichert. Ein RFID darf neu nur einer Gruppe zugeordnet sein; vorhandene Überschneidungen beim Import werden angezeigt und sperren den Versand bis zur Korrektur. Nicht zugeordnete RFID, offene Ladungen, ungeklärte relevante Prüfhinweise und unvollständige Ladepunkterkennung blockieren den automatischen Monatsversand. Gruppen mit ausgeschaltetem Versand bleiben exportierbar.

CSV: Semikolon, Dezimalkomma, drei Nachkommastellen, UTF-8 mit BOM, Spalten wie im bisherigen Export. Die Kachel bietet Vorschau und Download ohne E-Mail-Versand. Wenn der Browser den Download im eingebetteten Frame einschränkt, bleibt der CSV-Text zum Kopieren verfügbar. Nachträge oder geänderte Gruppenzuordnungen nach Erstellung einer Abrechnung werden nicht automatisch erneut versandt. Über die Vorschau eine aktualisierte CSV erzeugen und bei Bedarf kontrolliert als Korrektur außerhalb der Versandautomatik versenden.

Versand: pro Gruppe an Buchhaltung sowie optional an die Kundenadresse. Bei gleicher Adresse nur eine E-Mail. Ein bereits erstellter Auftrag speichert die Original-CSV, Empfänger und Status. Ein Empfänger im Status „Gesendet“ wird nicht erneut eingeplant; bei Fehler oder unklarem Versand nach einem Neustart erfolgt keine blinde Wiederholung. Postausgang prüfen und erst dann den einzelnen Empfänger manuell wiederholen. „Gesendet“ bedeutet SMTP-Funktionsrückgabe true, keine Zustellbestätigung des Empfängers. Ausstehende automatische Aufträge pausieren bei deaktivierter Mailautomatik, gesamte Versandverarbeitung pausiert bei deaktivierter Erfassung. Manuelle Sendebefehle bedürfen einer Bestätigung und funktionieren für abgeschlossene Monate auch bei deaktivierter Automatik.

## Manuelle Variablenzuordnung (nur wenn nötig)

Die automatische Zuordnung prüft die OCPP-Verbindung zur Zentrale und die dokumentierten deutschen/englischen Variablennamen inklusive Anschlussnummer. Zusätzlich werden verbreitete Ident-Muster versucht; die exakten internen Idents deiner installierten OCPP-Version waren bei der Entwicklung nicht verfügbar. Diagnose zeigt die erkannten IDs und tatsächlichen Idents. Manuelle Zuordnung kann einzelne Anschlüsse ergänzen oder ihre Erkennung überschreiben. Beispiel (alle Zahlen sind Platzhalter und müssen durch echte Objekt-IDs ersetzt werden):

```json
[{"instance":12345,"connector":1,"name":"Ladepunkt 1","status":12346,"rfid":12347,"tx":12348,"start":12349,"end":12350,"transaction":12351}]
```

`tx` und `transaction` sind optional (0 = nicht vorhanden). Status, RFID, Start- und Endzähler müssen vorhanden sein. Zähler-IDs erwarten die OCPP-Integerwerte in Wh. Jede Variable muss direkt unter der angegebenen Ladepunktinstanz liegen. `instance` muss mit der ausgewählten OCPP-Zentrale verbunden sein.

## Datenhaltung und Updates

Daten, Monatszähler, aktive/abgeschlossene Ladungen, Gruppen und Versandprotokoll werden gemeinsam in einem persistenten Instanzattribut gehalten. Eine Semaphore schützt die Änderungen, SMTP-Aufrufe verwenden zusätzlich einen separaten Versand-Lock. Keine externen Dienste oder Abhängigkeiten. Daten bleiben bei normalem Modulupdate mit gleicher Instanz und GUID erhalten; Instanzlöschung kann sie entfernen. Vor Updates sichern, nicht die Instanz löschen. Nur eine erfassende Abrechnungsinstanz je Zentrale verwenden. Für sehr große mehrjährige Bestände muss die Größe der JSON-Daten und Visualisierungsnachrichten im realen Betrieb beobachtet werden; die erste Version lädt den Bestand in die Kachel und teilt die Tabellen in Seiten mit 100 Datensätzen.

## Prüfstand

PHP-Syntax und JS-Syntax geprüft. Lokaler Test mit simulierten Symcon-Funktionen: automatische Erkennung zweier Anschlüsse (Anschluss 0 ignoriert), Charging/Pause/Ende, verspäteter Endzähler, Umrechnung, eindeutige Lade-ID, RFID-Bearbeitung, Gruppenüberschneidung, Nachtrag, CSV, Mail-Deduplizierung, Kalendergrenze, Testimport ohne Änderungen, wiederholter Import, persistente Zähler. Browserprüfung der Kachel mit Beispieldaten einschließlich Monatsfilter und CSV-Vorschau. Kein Test gegen eine echte Symcon-9-Installation und keinen echten SMTP-Mailversand. Insbesondere die Erkennung, OCPP-Ereignisreihenfolge, SDK-Kachel und Browserdownloads müssen in der Zielinstallation geprüft werden.

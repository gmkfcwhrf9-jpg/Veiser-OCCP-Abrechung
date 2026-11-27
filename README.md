# Veiser-OCPP-Abrechnung – 0.7 (Testversion)

Erweiterung für IP-Symcon ab 9.0 und die bestehende OCPP-Integration von Symcon. Keine eigene OCPP-Zentrale, kein Eingriff in Ladefreigabe, Ladeleistung oder PV-Regelung. Keine festen Objekt-IDs, IP-Adressen oder E-Mail-Adressen im Modul.

## Update 0.7 – Einzelabrechnung und Jahresarchiv

Bei „Instanz hinzufügen“ unter Hersteller Veiser den Alias **Veiser-OCPP-Abrechnung** auswählen. Die technische Modulkennung, GUIDs, PHP-Klasse, Ordnerstruktur und Funktionspräfix `OAB` bleiben unverändert. Die vorhandene Instanz nicht löschen; bei Bedarf ihren Objektnamen einmal in der Verwaltungskonsole auf `Veiser-OCPP-Abrechnung` ändern. Das Update überschreibt keine individuell vergebenen Objektnamen.

- Unter RFID → Einzelabrechnung pro RFID den Chip und die Empfänger (Whitelist-Adresse, Buchhaltung oder beide) einstellen. Einzelautomatik ist standardmäßig aus und beginnt beim Aktivieren frühestens mit dem laufenden Abrechnungsmonat. Die Gruppenautomatik hat Vorrang: ein gruppenzugeordneter Chip kann nicht zusätzlich automatisch einzeln abgerechnet werden. Manuelle Einzelabrechnung unter Abrechnung → Abrechnungsart → Einzelner RFID-Chip. Überschneidende Ladevorgänge an denselben Empfänger werden blockiert, auch zwischen Gruppen- und Einzelabrechnung. Die regulären Versandfreigaben gelten auch für Einzelabrechnungen. Manuell mit Bestätigung, automatisch ohne Bestätigung.
- In der Instanzkonfiguration „Sichtbare Kalenderjahre“ wählen: standardmäßig aktuelles und vorheriges Kalenderjahr, alternativ drei, fünf oder unbegrenzt. Mindestens zwei Kalenderjahre lassen die Dezemberabrechnung im Januar verfügbar. Ältere abgeschlossene Ladungen und Versandaufträge werden nach Start-/Abrechnungsjahr gruppiert archiviert. Offene Ladevorgänge und Prüffälle bleiben zugänglich. Archivierte Original-CSV, Versandstatus und Lade-IDs bleiben erhalten. Ausstehende alte Aufträge werden pausiert; Erweiterung des sichtbaren Zeitraums reaktiviert keine alte Versandautomatik. Ein Jahresarchiv kann in der Abrechnungsansicht als JSON gesichert werden. Der Archivbereich bleibt im persistenten Instanzattribut; er reduziert die übertragene Detailmenge der Visualisierung, nicht den dauerhaft belegten Speicherplatz.
- Versandprotokoll: Filter nach Jahr, Monat, Gruppe/RFID/Empfänger und Status, 25 Empfängereinträge pro Seite; manuelle und automatische Aufträge werden protokolliert. Original-CSV bleibt erhalten. Kein physisches Löschen von Abrechnungsdaten durch dieses Update.
- Vor dem Update Datensicherung erstellen und im Parallelbetrieb die regulären Versandfreigaben ausgeschaltet lassen. Die vorhandene Instanz und ihre Daten bleiben erhalten. Automatische Abrechnungen des Altsystems sind weiterhin nicht im neuen Versandprotokoll bekannt.

## Update 0.6 – Empfänger und SMTP-Test

Vor dem Update regulären und automatischen Versand deaktivieren. Alte wartende Empfängeraufträge werden pausiert, bestehende Versandhistorie bleibt erhalten. Pro Exportgruppe ist „CSV auch an Buchhaltung senden“ einstellbar (für vorhandene Gruppen standardmäßig an). Kundenadresse leer = kein Kundenversand. Buchhaltung aus + Kundenadresse = nur Kunde; Buchhaltung aus + Kundenadresse leer = kein Versand. Eine Buchhaltungsadresse ist nur für Gruppen erforderlich, die sie nutzen. Die Automatik pro Gruppe bleibt separat einstellbar. Manuelle Abrechnung funktioniert auch ohne aktive Ladeerfassung; alle fachlichen Prüfungen und die Hauptfreigabe bleiben erhalten. Keine erneute automatische Zustellung bereits erstellter Aufträge. Ein neuer Empfänger kann manuell ergänzt werden, wenn die Original-CSV unverändert ist; alte Empfänger bleiben im Protokoll. Pausierte Empfänger nur nach Prüfung der bisherigen Zustellung gezielt freigeben. Nicht mehr konfigurierte Empfänger können nicht freigegeben werden.

SMTP-Test: in der Instanzkonfiguration SMTP-Instanz und eigene Test-E-Mail-Adresse einstellen, beide regulären Versandfreigaben ausschalten, Änderungen übernehmen, „SMTP-Test mit CSV-Anhang senden“ anklicken. Es wird ausschließlich eine harmlose Test-CSV (keine Lade- oder Kundendaten) versendet, über denselben SMTP-Aufruf wie die Abrechnung. Der Test verändert keine Versandaufträge und erfordert keine aktive Ladeerfassung oder Buchhaltungsadresse. Der Dialog zeigt TRUE oder die konkrete Fehlermeldung. TRUE bestätigt den Symcon-Aufruf, nicht den Empfang. Echte Zustellung im Postfach prüfen.

## Update 0.5 – sicherer Parallelbetrieb und Versand

Neue Instanzoption **E-Mail-Versand freigeben** (standardmäßig aus). Sie sperrt manuelle und automatische SMTP-Aufträge unabhängig von der Erfassung. Im Parallelbetrieb aus lassen; CSV-Vorschau und Download bleiben möglich. Bereits wartende Aufträge aus Version 0.4 und älter werden pausiert, unterbrochene Aufträge als unklar markiert. Keine automatische Wiederfreigabe. Unter Abrechnung können wartende/pausierte Empfängeraufträge einzeln storniert werden; Original-CSV und Protokoll bleiben erhalten. Freigabe oder Wiederholung nur nach Prüfung des bisherigen Versands und bei aktivierter Versandfreigabe. Bereits gesendete Aufträge bleiben unverändert. SMTP und Empfänger werden vor Versand erneut geprüft.

Der erste automatische Abrechnungsmonat wird separat geprüft (JJJJ-MM oder leer). Eine falsche Einstellung verhindert nicht mehr die Speicherung der Ladeerfassung. Die Meldung benennt das betroffene Konfigurationsfeld. Automatische Aufträge bleiben bei fehlerhafter Einstellung gesperrt. Das Feld nicht auf einen bereits durch das Altsystem abgerechneten Monat setzen.

## Update 0.4 – robuste Altdatenübernahme

Gültige Datensätze werden übernommen, auch wenn andere Datensätze fehlerhaft sind. Numerische/fehlende und mehrfach vergebene Lade-IDs erhalten bei Bedarf stabile Ersatz-IDs; identische physische Ladungen (auch mit unterschiedlichen IDs) werden nicht doppelt übernommen. Original-IDs werden für umbenannte Ladungen gespeichert. Bereits vorhandene Daten werden nicht überschrieben. Die alten Variablen bleiben unverändert.

Rückläufige Zähler, ungültige oder fehlende Felder, unplausible Zeiten, abweichende gespeicherte Verbrauchswerte, widersprüchliche Ladungen, ungültige Gruppen/Zähler und nicht eindeutig zuordenbare aktive Ladungen werden mit unveränderten Originaldaten als separate Prüffälle gespeichert. Sie zählen nicht zu den normalen Ladungen oder zum CSV. Der Importbericht zeigt Anzahl und die ersten 20 Hinweise; die vollständige Liste steht in der Kachel unter Diagnose, mit JSON-Sicherung. Erneuter Import erzeugt keine doppelten Prüffälle. Ein nicht lesbares JSON einer ausgewählten Quelle oder ein beschädigter interner Datenbestand bleibt ein globaler Abbruch ohne Änderungen.

Offene Prüffälle sperren den Mailversand des jeweiligen Startmonats, bei unbekanntem Monat oder fehlerhafter Gruppe/Zähler alle Monate. Auch bereits wartende Versandaufträge werden geprüft. CSV-Vorschau und Download enthalten nur reguläre Ladungen und zeigen einen Warnhinweis. Prüffälle erst nach sachlicher Prüfung mit Begründung als geklärt markieren. Falls nötig einen korrigierten Ladevorgang als Nachtrag erfassen; bei Konflikten mit bereits vorhandenen Ladungen nicht blind einen Nachtrag anlegen. Die Markierung ändert keine Zählerwerte, löscht keine Originaldaten und erstellt keine Abrechnung. Eine automatische Korrektur widersprüchlicher historischer Messwerte findet nicht statt. Die Layoutkorrekturen aus 0.2 bleiben erhalten.

## Installation

1. ZIP entpacken. `library.json`, `README.md` und den Ordner `OCPP Abrechnung` mit allen enthaltenen Dateien in die oberste Ebene eines GitHub-Repositories hochladen. Die Modul-GUIDs bei späteren Updates unverändert lassen.
2. Repository-URL unter **Module Control** in der Symcon-Konsole hinzufügen (Repository muss für Symcon erreichbar sein).
3. Instanz **Veiser-OCPP-Abrechnung** (Hersteller Veiser) anlegen. OCPP-Zentralinstanz auswählen oder bei genau einer passenden Zentrale automatisch ermitteln lassen. Konfiguration übernehmen und „Diagnose anzeigen“ ausführen. Anzahl, Namen und Zuordnung sämtlicher Ladeanschlüsse gegen die Anlage prüfen.
4. Instanz in die Kachelvisualisierung einfügen. Unter 9.0 die Kachel groß anlegen; ab 9.1 wird auch HTML-SDK im Vollbild aktiviert. Die sechs Register sind Übersicht, Ladungen, RFID, Gruppen, Abrechnung und Diagnose.
5. Erfassung, Bearbeitung und automatischer Mailversand sind bei der Installation bewusst deaktiviert. Die alte Abrechnung läuft zunächst weiter. Das neue Modul liest in diesem Zustand die Ladepunkte und Whitelist, verändert aber keine Ladungen, Gruppen oder OCPP-Einstellungen.

## Sichere Umstellung / Altdaten

- Vollständiges Symcon-Backup erstellen. Möglichst zu einer Zeit umstellen, in der keine Ladungen aktiv sind.
- Die vier alten String-Variablen für abgeschlossene Ladungen, aktive Ladungen, Exportgruppen und Monatszähler auswählen. Die Daten bleiben in den alten Variablen erhalten.
- „Altdaten prüfen“ ausführen und Anzahl sowie Meldungen kontrollieren. Einzelfehler werden separat gespeichert; bei nicht lesbarem JSON wird nichts importiert. Aktive Ladungen werden über eindeutige Wallbox-Namen zugeordnet (LP-Nummern mit führender Null sowie Suffix MASTER werden beim Vergleich normalisiert).
- Alte Erfassungs-, Mail- und Verwaltungsautomationen kurz vor der endgültigen Übernahme deaktivieren. Keine Ladungen in diesem Zeitraum neu starten. Die bestehende OCPP-Integration selbst bleibt aktiv.
- „Altdaten übernehmen“ ausführen. Wiederholter identischer Import fügt keine Ladungen doppelt hinzu. Prüffälle unter Diagnose kontrollieren und aktive Ladungen eindeutig zuordnen. Danach die Erfassung einschalten. Mit einer Testladung Start, Pause, Fortsetzung, Ende, gemessene kWh und Lade-ID prüfen, bevor die Abrechnung produktiv benutzt wird.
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

Versand: pro Gruppe optional an Buchhaltung sowie optional an die Kundenadresse (siehe Update 0.6). Bei gleicher Adresse nur eine E-Mail. Ein bereits erstellter Auftrag speichert die Original-CSV, Empfänger und Status. Ein Empfänger im Status „Gesendet“ wird nicht erneut eingeplant; bei Fehler oder unklarem Versand nach einem Neustart erfolgt keine blinde Wiederholung. Postausgang prüfen und erst dann den einzelnen Empfänger manuell wiederholen. „Gesendet“ bedeutet SMTP-Funktionsrückgabe true, keine Zustellbestätigung des Empfängers. Ausstehende automatische Aufträge pausieren bei deaktivierter Mailautomatik, automatische Versandverarbeitung pausiert bei deaktivierter Erfassung; manueller Versand bleibt bei freigegebenem Hauptschalter möglich. Manuelle Sendebefehle bedürfen einer Bestätigung und der separaten E-Mail-Versandfreigabe. Sie funktionieren für abgeschlossene Monate auch bei deaktivierter Automatik, sofern die Versandfreigabe aktiv ist.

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

### Regressionstests 0.4

Zusätzlich geprüft: gemischter Import mit 12 fehlerhaften Einträgen und gültigen Ladungen/Gruppen/Zählern, unveränderte Originaldaten, wiederholter Import, Duplikate mit unterschiedlichen IDs, Prüfbegründung und Versandblockade, mehrere gleichzeitig nicht lesbare Quellen.

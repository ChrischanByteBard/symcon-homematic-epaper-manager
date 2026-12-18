# Homematic ePaper Manager – Version 0.1.3

Erster Testprototyp für IP-Symcon 9.0 und HM-Dis-EP-WM55 mit OpenCCU.
Das Modul verwendet die bereits vorhandene Homematic-Extended-Instanz; keine separate CCU-Verbindung, keine Änderung an Homematic Extended, keine Heizungssteuerung.

## Installation über Symcon Module Control

1. Unter **Kerninstanzen → Modules** die Repository-URL `https://github.com/ChrischanByteBard/symcon-homematic-epaper-manager.git` hinzufügen.
2. Für den Testbetrieb den Branch **develop** auswählen. Der Stand 0.1.3 ist ein Prototyp, noch keine getestete stabile Veröffentlichung.
3. Anschließend eine Instanz **Homematic ePaper Manager** anlegen und die Homematic-Extended-Instanz des Displays (Kanal 3) zuordnen. Die automatische Aktualisierung bleibt beim ersten Test deaktiviert.

## Alternative: lokale Installation

1. Sichere die Symcon-Konfiguration vor der Installation. ZIP in ein temporäres Verzeichnis entpacken.
2. **Den äußeren Ordner HomematicEpaperManager** (mit library.json) als neuen Ordner nach /var/lib/symcon/modules/ kopieren. Die Bibliothek muss direkt unter diesem Ordner liegen. Nicht in .store und nicht in die HomeMaticExtended-Bibliothek kopieren. Falls ein gleichnamiger Ordner vorhanden ist, nicht überschreiben, bevor die Version geklärt wurde.
3. Sofern Symcon die neue Bibliothek nicht ohne Neustart erkennt, den Symcon-Dienst bei einem geeigneten Wartungszeitpunkt neu starten (auf einem üblichen Linux-System: systemctl restart symcon; Dienstname und Installation prüfen). Alternativ kann die Bibliothek als eigenes Git-Repository über Module Control eingebunden werden.
4. Über „Instanz hinzufügen“ nach **Homematic ePaper Manager** suchen und eine Instanz anlegen. Nur eine Manager-Instanz pro physischem Display betreiben.
5. Die vorhandene Extended-Instanz (Kanal 3) auswählen. Änderungen übernehmen. Status muss „Konfiguration gültig“ sein. Die Automatik bleibt zunächst aus.

Das Gerät muss funktionieren, wenn es mit HM_WriteValueDisplay direkt angesprochen wird. Die direkte Anzeigeübertragung wurde vorab an einem HM-Dis-EP-WM55 mit Firmware 1.2 bestätigt. Manuelle Übertragungen und Seitenwechsel wurden auf einer realen Installation im Rahmen der vorherigen Testversionen erprobt. Die neue Funkschutzfunktion muss noch am Zielsystem geprüft werden.

## Firmware

In der OpenCCU den Firmwarestand des Displays prüfen. Ab 1.1 ist der Text XXX/xxx für das explizite Löschen einer Statuszeile reserviert. In diesem Fall **Firmware ab 1.1: leere Zeilen explizit löschen (XXX)** aktivieren. Vor 1.1 ausgeschaltet lassen. V0.1 sendet immer drei Zeilen in einem Auftrag – nicht zeilenweise. Auch bei einer einzelnen Änderung kann das Display weiterhin vollständig auffrischen. Eine leere Zeile löscht auch das konfigurierte Symbol; Symbol-only ist in v0.1 daher nicht vorgesehen. Bei älterer Firmware wird statt XXX eine leere Zeichenkette gesendet (Verhalten prüfen).

Quelle: https://openccu.github.io/HMDeviceFirmware/changelogs/changelog_hm_dis_ep_wm55_update_V1_2_170129.html

## Tasterbelegung

| Funktion | Ereignisvariable | Standardaktion |
|---|---|---|
| Oben kurz | PRESS_SHORT, Kanal 2 | Aktualisieren |
| Unten kurz | PRESS_SHORT, Kanal 1 | Nächste Seite |
| Oben lang | PRESS_LONG_RELEASE, Kanal 2 | Startseite |
| Unten lang | PRESS_LONG_RELEASE, Kanal 1 | Vorherige Seite |

Zunächst nur die beiden kurzen Taster konfigurieren. Die langen Taster getrennt prüfen: bewusst PRESS_LONG_RELEASE statt PRESS_LONG, damit ein Langdruck nicht mehrfach Aktionen auslöst. Falls die Firmware/CCU kein Release liefert, die Langfunktion vorerst deaktiviert lassen. Ausgelöst wird bei VM_UPDATE=true, auch wenn der gespeicherte Wert schon true ist.

Wichtig: Bestehende Homematic-Direktverknüpfungen und CCU-Programme können weiterhin auf die Tasten reagieren. Vor der dauerhaften Nutzung prüfen und ggf. bewusst entfernen. Das Modul ändert weder Verknüpfungen noch Tastenbeschriftungen. Letztere werden in OpenCCU konfiguriert.

## Anzeige konfigurieren

Es gibt zwei statische Testseiten. Jede Tabellenzeile entspricht einer der drei mittleren Displayzeilen; Kombination aus Seite (1–20) und Zeile (1–3) muss eindeutig sein. Fehlende Zeilen werden als leer gesendet. Die tatsächlich vorhandenen Seiten werden numerisch durchblättert. Startseite ist die kleinste Seitenzahl.
 
- Text/Präfix: fester Text, bei Variablen optional vorangestellt, z. B. „Ist: “.
- Variable: frei wählbare Symcon-Variable, optional.
- Format: Rohwert, bereits formatiertes Variablenprofil, oder 0–2 Nachkommastellen (Dezimalkomma).
- Einheit/Suffix: z. B. „ C“. Für Profilwerte mit eigener Einheit meist leer lassen.
- Symbol: eines der Hardware-Symbole.
- Mindeständerung: nur für automatische Sendungen numerischer Variablen; z. B. 0,5 bei Raumtemperatur. 0 = jede sichtbare Änderung. Bezugswert ist der Wert der zuletzt angenommenen Nachricht; eine Übertragung aufgrund einer anderen Zeile enthält die aktuellen Werte ALLER Zeilen.

Texte werden auf zwölf Zeichen gekürzt; Kürzung wird in der Textvorschau markiert. Nicht unterstützte Sonderzeichen werden ersetzt (Gradzeichen wird entfernt). Bitte die Lesbarkeit mit Symbolen am echten Display prüfen. Eine nicht vorhandene Quelle wird als ? angezeigt. Keine automatische Altersprüfung vorhandener Variablen in dieser Version.

## Aktualisierungslogik

- Übernehmen der Konfiguration sendet nicht automatisch einen Funkbefehl.
- Automatik standardmäßig deaktiviert. Aktivierung erzeugt frühestens beim nächsten 30-s-Prüfzyklus einen Auftrag, wenn ein relevanter Inhalt anders ist und das Mindestintervall (Standard 30 min) abgelaufen ist.
- Nach einem physischen Tastendruck wird standardmäßig fünf Sekunden gewartet (einstellbar 0–30 Sekunden). Jeder weitere Tastendruck startet diese Wartezeit erneut. Die gewählte Seite wird sofort intern geändert; die Funkübertragung erfolgt erst nach Ablauf der Wartezeit und der normalen Sendesperre.
- Zwischen allen Sendeversuchen gilt eine Sperre (mindestens fünf Sekunden, einstellbar). Schnelle Seitenwechsel werden auf den zuletzt gewünschten Auftrag zusammengefasst; kein blockierendes Warten im Taster-Handler.
- Identische Anzeigeinhalte werden nicht erneut gesendet, außer bei ausdrücklich erzwungener Übertragung. Die Tasteraktion „Aktualisieren“ verwendet immer die aktuellen Werte, sendet aber nur bei verändertem sichtbarem Inhalt.
- Die Zähler „Sendeversuche“ und „Von CCU angenommen“ unterscheiden Aufträge und Annahmen. Die Annahme durch die CCU ist keine Quittierung des physischen Displayinhalts.
- Bei Fehlern kein sofortiger Wiederholungsversuch; das letzte Bild wird als unbekannt behandelt. Erneut manuell senden oder bei aktivierter Automatik das Intervall abwarten.
- Bei externem Beschreiben des Displays stimmt der Cache unter Umständen nicht mehr: „Erneut übertragen (erzwingen)“ benutzen. Keine parallelen Display-Skripte im Dauerbetrieb.
- Weder LED noch Summer werden in v0.1 zusätzlich angesteuert. Warnmeldungen, individuelle Skripte und priorisierte Aktualisierungen sind spätere Erweiterungen.

## Erster Integrationstest

1. Vorschau öffnen – kein Funktelegramm. Die zwei Beispielseiten sollten konfiguriert sein.
2. Auf „Aktuelle Seite senden“ klicken. Sendeversuche +1; Annahmen +1 und Displayinhalt visuell prüfen.
3. Noch einmal klicken. Unveränderte Daten müssen keinen zusätzlichen Sendeversuch auslösen (ggf. Mindestabstand abwarten).
4. „Nächste Seite“ und danach „Startseite“ klicken. Jeweils den Mindestabstand und die tatsächliche Seite prüfen.
5. Aktivierte kurze Taster am Gerät testen (oben aktualisieren; unten blättern). Dieselbe Taste wiederholt benutzen.
6. Firmwareoption prüfen. Eine konfigurierte Zeile entfernen oder als leer einstellen; Seite erneut senden; alte Zeile darf nicht stehen bleiben. Danach Zeile wiederherstellen.
7. Eine vorhandene Raumtemperaturvariable hinzufügen, z. B. Seite 1 Zeile 1: „Ist: “ + Variable + Format „1 Nachkommastelle“ + „ C“. Drei Zeilen in einem Sendeschritt prüfen.
8. Nach Prüfung des Funkschutzes die Automatik mit Mindeständerung 0,5 und zunächst 30 Minuten Mindestabstand testen. Duty Cycle und Sendeversuche beobachten; keine schnellen Testintervalle verwenden.

Eine reine Textvorschau (keine grafische 1:1-Vorschau) und Debug-Ausgaben sind bereits enthalten. Keine Aktion in diesem Prototyp steuert einen Heizungsaktor. Die Anzeigeseiten lassen sich frei mit Variablen aus beliebigen Symcon-Instanzen konfigurieren.

## Funkschutz (ab 0.1.3)

- Standard: maximal 15 Sendeversuche des Managers in einem gleitenden Zeitfenster von 60 Minuten. Jeder Aufruf des Treibers zählt, unabhängig vom Ergebnis. Die Historie beginnt mit Installation dieser Version und bleibt über übliche Neustarts erhalten.
- Optional eine vorhandene Integer- oder Float-Variable mit dem Duty Cycle der zuständigen CCU-Funkschnittstelle auswählen. Der Rohwert muss ein Prozentwert von 0 bis 100 sein (nicht 0 bis 1). Standard: Sperre ab 80 %, Freigabe erst unter 60 %. Eine nicht vorhandene, ungültige oder (bei aktivierter Altersprüfung) zu alte Quelle sperrt den Versand. Ohne ausgewählte Quelle wirkt ausschließlich das Stundenlimit.
- Die Messwert-Altersprüfung ist standardmäßig deaktiviert (0 Minuten), da manche Quellen nur Änderungen melden. Bei regelmäßig aktualisierter Quelle ein passendes maximales Alter einstellen. Ohne Altersprüfung können stehengebliebene Messwerte nicht erkannt werden.
- Die Sperre gilt für automatische Aktualisierung, Tastendrücke und erzwungene Übertragung. Bei einer Sperre werden keine Treiberaufrufe ausgeführt. Nur die aktuell gewählte Seite wird nach Freigabe mit den dann aktuellen Werten neu beurteilt. Identische bzw. bei Automatik nicht relevante Inhalte werden nicht gesendet. Ein vorgemerkter erzwungener Auftrag kann nach Freigabe gesendet werden.
- Die Variablen „Sendeversuche letzte 60 Minuten“, „Funkschutz: Sendesperre“ und „Funkschutz: Status“ werden lokal alle 30 Sekunden und bei Sendeversuchen ausgewertet. Das Stundenlimit zählt keine Funktelegramme anderer Module, keine direkten Treiberaufrufe und keine möglichen internen Funkwiederholungen der CCU. Es ersetzt keine Duty-Cycle-Messung.
- „Übernehmen“ verwirft einen vorgemerkten Auftrag. Zum ersten Test Automatik aus lassen; eine Testvariable auf 85 %, dann 70 %, dann 59 % setzen und die Sperre beobachten. Die tatsächliche CCU-Duty-Cycle-Quelle anschließend wieder auswählen. Keine absichtliche Erhöhung der realen Funkauslastung zum Testen.

## PHP-Funktionen

Beispiel mit der **neuen Manager-Instanz-ID**, nicht der Extended-ID:

```php
HEPM_Preview(12345);          // Nur Textvorschau
HEPM_ShowPage(12345, 2);      // Seite auswählen und bei Bedarf senden
HEPM_Home(12345);             // Erste Seite
HEPM_NextPage(12345);
HEPM_PreviousPage(12345);
HEPM_Refresh(12345, false);   // Nur geänderte Inhalte
HEPM_Refresh(12345, true);    // Erzwungene Übertragung
```

Die Sendefunktionen melden zunächst nur, dass der Auftrag vorgemerkt ist. Das Ergebnis kommt im Status/Debug asynchron.

## Stand der Prüfung

- Bibliotheks- und Formularstruktur sowie JSON-Dateien lokal geprüft.
- Keine reale Symcon/OpenCCU-Laufzeit in der Entwicklungsumgebung; Der neue Funkschutz, PHP-Lint und Formulardarstellung müssen noch auf Zielsystem bzw. mit PHP-CLI verifiziert werden.
- Verwendete API: https://github.com/Nall-chan/HomematicExtended/blob/master/ePaperStatusAnzeige/README.md
- Symcon SDK: https://www.symcon.de/de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/


## Änderungsverlauf

- 0.1.3: Optionaler Duty-Cycle-Funkschutz mit Hysterese, gleitendem Stundenlimit für alle Sendeversuche, lokaler Statusdiagnose und aufgeschobener Anzeigeübertragung. Automatik standardmäßig deaktiviert.

- 0.1.2: Konfigurierbare Wartezeit nach physischem Tastendruck, um Übertragungsfehler direkt nach Tastentelegrammen zu reduzieren. Test am Zielgerät erforderlich.
- 0.1.1: ePaper-Instanz anhand der Modul-GUID identifizieren (statt des Modulnamens). Auswahl auf passende Instanzen beschränkt; Funktionsaufruf erst bei der Übertragung prüfen.
- 0.1.0: Erster Prototyp.

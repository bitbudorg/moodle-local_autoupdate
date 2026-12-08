# local_autoupdate – Automatische Aktualisierung für Moodle 4.5 bis 5.3

Autor: bitbud (info@bitbud.org) · Lizenz: GNU GPL v3 oder später · [English version](README.md)

Das Plugin aktualisiert eine Moodle-Installation **manuell oder automatisch** – den Moodle-Core und alle Zusatz-Plugins. Vor jedem Update sichert es **Datenbank und Moodle-Code** als *Rollbackpunkt* (optional auch moodledata). Schlägt ein Schritt fehl, wird der Rollbackpunkt **automatisch wiederhergestellt**. Scheitert selbst das, bleibt die Website im Wartungsmodus, und die Administratoren erhalten eine genaue Anleitung zur manuellen Wiederherstellung. Nach jedem Lauf geht ein Bericht per E-Mail an die eingetragenen Adressen. Die Pro-Version erstellt zusätzlich geplant **vollständige, konsistente Sicherungen der laufenden Website**.

Sprachen: Deutsch, Englisch, Französisch, Italienisch, Japanisch, Spanisch, vereinfachtes Chinesisch (`lang/<code>/local_autoupdate.php`; weitere Sprachen über AMOS bzw. ein Sprachpaket).

## Installation

1. ZIP unter *Website-Administration › Plugins › Plugin installieren* hochladen oder den Ordner `autoupdate` nach `local/autoupdate` kopieren (ab Moodle 5.1: `public/local/autoupdate`).
2. Upgrade bestätigen.
3. *Website-Administration › Plugins › Lokale Plugins › Automatische Aktualisierung* öffnen. Es erscheint die Übersicht; die Reiter *Übersicht · Updateplanung · Rollback · Sicherungen · Voraussetzungen · Einstellungen* führen durch das Plugin.

**Nach der Installation passiert nichts automatisch:** Das Plugin startet im Modus *Manuell*, seine geplante Aufgabe ist deaktiviert. Die Übersicht zeigt die ersten Schritte – Voraussetzungen prüfen, Rollback-Einstellungen ansehen (am besten eine Wiederherstellung an einer Kopie der Website testen) und dann unter *Updateplanung* automatische Updates einschalten. Ab dann spielt das Plugin **Minor- und Plugin-Updates jede Nacht um 03:00 Uhr (Zeitzone der Website) automatisch** über Moodles eigenen Cron ein – auch in der kostenfreien Basisversion; die geplante Aufgabe ist nur aktiv, solange automatische Updates oder geplante Sicherungen eingeschaltet sind. Es braucht keine Zusatzprogramme und funktioniert mit den Rechten des Webserver-Benutzers und einer Standard-Moodle-Installation (siehe *Programme: genutzt, wenn vorhanden – sonst integriert*).

Optional die Voraussetzungen als **Cron-Benutzer** prüfen: `sudo -u www-data php local/autoupdate/cli/update.php --check`

## Die Übersicht

- Ein **Statuskasten** zeigt auf einen Blick, ob die Website aktuell ist, welches Update verfügbar ist („Jetzt aktualisieren“), ob gerade ein Update läuft (mit Link zum Fortschritt) oder was Updates verhindert.
- Vier **Karten**: automatische Updates (Zeitplan und nächster Lauf), Updatemodus, Rollbackpunkte bzw. Sicherungen, Voraussetzungen – jede führt zur Seite, auf der sie sich ändern lässt.
- **Verfügbare Updates** von Moodle und den Plugins; vor einem Update auf eine neue Moodle-Version zusätzlich die **Kompatibilität jedes Zusatz-Plugins** und was mit ihm geschieht.
- **Deaktivierte Plugins** (falls ein Update inkompatible Plugins herausnehmen musste) und der **Verlauf** aller Läufe mit Link zu den Details.

Die Seite wartet nie auf moodle.org: Sind die Update-Informationen älter als 6 Stunden, werden sie **im Hintergrund** geholt („Nach Aktualisierungen wird im Hintergrund gesucht …“), und die Seite aktualisiert sich selbst. Alle Seiten und Einstellungen sind währenddessen nutzbar.

## Updateplanung (Reiter)

**Was wird aktualisiert?** Fehlerbehebungen (Voreinstellung, z. B. 5.3.1 → 5.3.2) · Fehlerbehebungen inkl. Wochen-Builds (5.3.2 → 5.3.2+) · neue Moodle-Versionen (Pro, z. B. 5.2 → 5.3, mit Kompatibilitätsprüfung aller Plugins) · nur Plugins. Dazu Plugin-Updates ein/aus und der Umgang mit inkompatiblen Plugins.

**Mehrere Moodle-Updates verfügbar** (z. B. 5.2.4 installiert, 5.2.6 und 5.3.1 verfügbar):

| Option | Wirkung |
|---|---|
| **Schrittweise** (Voreinstellung) | Zuerst das neueste Release der installierten Version (5.2.6), die nächste Moodle-Version (5.3.1) beim folgenden Lauf. Jeder Schritt hat seinen eigenen Rollbackpunkt. |
| Direkt auf die neueste Version | Ein Update auf die neueste erlaubte Version. Schneller, aber ein größerer Sprung. |
| Höchste Moodle-Version (Pro) | Obergrenze für neue Versionen, z. B. „höchstens 5.2“ (Minor-Updates des Grenz-Zweigs laufen weiter). |
| Wartezeit nach einem Release | Automatische Updates spielen ein Release erst ein, wenn es 1–30 Tage verfügbar ist (Build-Datum). Manuelle Updates sind nicht betroffen. |

**Wann?** *Manuell* (Voreinstellung nach der Installation) oder *Automatisch*. Bei *Automatisch* zeigt die Seite, was passiert: Zu den gewählten Zeiten schaltet die Website ohne weitere Rückfrage in den Wartungsmodus, legt einen Rollbackpunkt an und ersetzt ihren Code.

- **Basis:** fest täglich um **03:00 Uhr in der Zeitzone der Website** (*Website-Administration › Standort › Zeitzone*); die Seite zeigt das an, ändern lässt es sich nicht.
- **Pro:** frei wählbare Zeiten mit Mustern: täglich, werktags (Mo–Fr), wöchentlich an gewählten Wochentagen (z. B. *jeden Sonntag um 01:00 Uhr*), monatlich (z. B. *am letzten Samstag im Monat um 02:30 Uhr*). Plugin-Updates laufen **zusammen mit den Moodle-Updates** oder nach **eigenem Zeitplan** (z. B. Plugins täglich, Moodle wöchentlich).
- Die Seite zeigt eine **Vorschau der nächsten Läufe** und wann Moodles Cron zuletzt lief.

Die geplante Aufgabe `\local_autoupdate\task\scheduled_update` läuft jede Minute und prüft nur, ob ein Zeitpunkt fällig ist; geänderte Zeiten erfordern daher keine Anpassung der Aufgabe. Ein verpasster Zeitpunkt (Cron lief nicht) wird innerhalb von 6 Stunden nachgeholt („mit dem nächsten Cron-Lauf“), danach übersprungen. Läuft gerade ein Update oder eine Sicherung, wartet ein fälliger Zeitpunkt. Statt der geplanten Aufgabe kann ein System-Cronjob das Update starten (*Auslöser › System-Cronjob*, siehe *Auslösen*).

Die Zeitzone der Website muss zur Zeitzone des Servers passen (der Reiter *Voraussetzungen* warnt sonst). Das Testskript `reset.sh` setzt sie aus der Zeitzone des Servers.

## Rollback (Reiter)

Jedes Update läuft so ab:

1. Voraussetzungen prüfen
2. Wartungsmodus einschalten
3. Datenbanktabellen und Moodle-Code als **Rollbackpunkt** in `moodledata/local_autoupdate/rollback/` sichern
4. Update durchführen
5. Bei einem Fehler: Rollbackpunkt automatisch wiederherstellen, Website prüfen, Wartungsmodus beenden

**Scheitert die Wiederherstellung oder ihre Prüfung, wird der Wartungsmodus nie beendet** – sonst könnten moodledata, Datenbank und Code inkonsistent werden. Der Rollbackpunkt bleibt erhalten, und die Administratoren erhalten eine Schritt-für-Schritt-Anleitung (auch als `RESTORE.txt` im Rollbackpunkt).

| Einstellung | Werte (Voreinstellung fett) |
|---|---|
| moodledata in den Rollbackpunkt aufnehmen | **Nein** / Ja – meist nicht nötig: Ein Upgrade ändert Datenbank und Code, die Dateien in moodledata bleiben gültig |
| Vorsicherung (Pro) | **An** – moodledata wird gespiegelt, solange die Website noch online ist; im Wartungsmodus werden nur die Änderungen kopiert (mit rsync, falls installiert, sonst mit dem integrierten Abgleich in PHP). Ohne Vorsicherung wird moodledata im Wartungsmodus vollständig archiviert, was das Update bei großen Websites **deutlich verlangsamt** (die Seite weist darauf hin). |
| Von der moodledata-Sicherung ausschließen | Pfade relativ zu moodledata, einer pro Zeile (z. B. `repository/videos`); in beiden Versionen; gilt auch für Sicherungen |
| Nach erfolgreichem Update aufbewahren | **7 Tage** (0–30) |

Caches, Sitzungen, temporäre Dateien, Sperren und das Verzeichnis des Plugins (`local_autoupdate` mit Rollbackpunkten und Sicherungen) werden nie mitgesichert; `trashdir` schon.

**Aufbewahrung:** Manche Probleme zeigen sich erst nach einem Update. Der Rollbackpunkt des letzten erfolgreichen Updates bleibt daher die gewählte Zahl an Tagen erhalten und wird vom nächsten ersetzt. Rollbackpunkte fehlgeschlagener Läufe und geschützte bleiben, bis Sie sie löschen. Wer einen alten Rollbackpunkt wiederherstellt, verliert alle seitdem eingegebenen Daten; vor einer manuellen Wiederherstellung legt das Plugin einen Rollbackpunkt des aktuellen Stands an.

Mit Vorsicherung bleibt der Spiegel (`rollback/moodledata-mirror`) bestehen, sodass der nächste Lauf nur die Änderungen kopiert. Eine Wiederherstellung aus dem Spiegel ist exakt (wie `rsync --delete`: Dateien, die das fehlgeschlagene Update angelegt hat, werden entfernt); eine Wiederherstellung aus einem Archiv überschreibt die gesicherten Dateien und lässt neuere Dateien stehen.

## Sicherungen (Reiter, Pro)

Vollständige Sicherungen der **laufenden Website** – unabhängig von Updates und ohne Wartungsmodus:

- Datenbank, Moodle-Code und (optional, voreingestellt) moodledata in **einem konsistenten Stand**: moodledata wird vor und nach einem Schnappschuss der Datenbank kopiert, sodass jede Datei enthalten ist, auf die die Datenbank verweist (Moodles Dateiablage fügt nur Dateien hinzu; gelöschte Dateien landen in `trashdir`, das mitgesichert wird).
- Jede Sicherung ist eine vollständige Kopie, deren unveränderte Dateien **Hardlinks** auf die vorherige Sicherung sind (schnell, platzsparend, jede Sicherung einzeln wiederherstellbar) – mit rsync oder, falls rsync fehlt, mit dem integrierten Abgleich in PHP.
- Geplant (eigener Zeitplan wie in der *Updateplanung*, beim Einschalten 01:00 Uhr) oder per **Jetzt sichern**.
- Speicherort: voreingestellt `moodledata/local_autoupdate/backups` oder ein beliebiges absolutes Verzeichnis außerhalb des Moodle-Codes (z. B. eine andere Platte). **Sicherungen enthalten nie andere Sicherungen** (Sicherungs- und Rollback-Verzeichnis sind immer ausgeschlossen).
- Aufbewahrung: **Großvater-Vater-Sohn** (Voreinstellung: 7 tägliche, 4 wöchentliche, 6 monatliche) / letzte N Sicherungen / N Tage. Die neueste und geschützte Sicherungen bleiben immer erhalten.
- Jede Sicherung aus der Liste wiederherstellen (Wartungsmodus während der Wiederherstellung; vorher wird ein Rollbackpunkt des aktuellen Stands angelegt), schützen, löschen.

## Einstellungen (Reiter)

| Einstellung | Werte (Voreinstellung fett) |
|---|---|
| Benachrichtigung per E-Mail | **Aktiviert** / Deaktiviert; Adressen (voreingetragen: Adresse des primären Administrators; bleibt das Feld leer, wird der primäre Administrator benachrichtigt) |
| Lizenzschlüssel | leer = Basisversion |
| Erweitert | zu erhaltende Dateien, Wartezeit auf Cron, PHP-Speicherlimit, HTTP-Prüfung, Programmpfade (inkl. rsync) |

In der Übersicht zeigt eine **Karte**, ob alle Voraussetzungen erfüllt sind. Die einzelnen Prüfpunkte stehen auf dem Reiter **Voraussetzungen**:

- System: Linux, `proc_open`/`exec`, PHP-CLI, PHP-Version für die Zielversion, zip, Cron, geplante Aufgabe, Zeitzone der Website passt zum Server
- Datenbank und Programme: MySQL/MariaDB/PostgreSQL; tar, mysqldump/mysql bzw. pg_dump/pg_restore, git, rsync – jeweils optional (ein fehlendes Programm erscheint als *Hinweis* mit dem integrierten Ersatz, der verwendet wird)
- Kein Moodle-Upgrade darf ausstehen (Code und Datenbank müssen zusammenpassen)
- **Composer**: nur für Git-Installationen, deren `vendor/`-Verzeichnis aktualisiert werden muss (ab 5.1 und bei vorhandenem `vendor/`); ohne Composer wird eine solche Website mit dem Download-Paket aktualisiert, das alle Bibliotheken enthält.
- Dateien: Schreibrechte für Code, Arbeits- und Backup-Verzeichnis, Git ohne lokale Änderungen, Dateien in moodledata gehören dessen Eigentümer (nur wenn moodledata gesichert wird; 6 h zwischengespeichert)
- **Speicherplatz**: Code- und Datenbankgröße (und ggf. moodledata) werden gemessen (6 h zwischengespeichert, „Größen neu berechnen“). Daraus wird der Bedarf für zwei Rollbackpunkte (Update + Sicherheitspunkt vor einer manuellen Wiederherstellung), das Staging des neuen Codes und die entpackte SQL-Datei beim Wiederherstellen berechnet – getrennt nach Dateisystem.
- Updates: Aktualität der Update-Informationen, Plugin-Installation erlaubt, Hinweise auf manuell nötige Core-Updates

**Plus-Versionen** (z. B. 5.3.2+) sind die wöchentlichen Builds eines stabilen Zweigs mit den Korrekturen seit dem letzten Release. Mit „Minor mit Plus-Versionen“ installiert das Plugin auch diese: aus dem Download-Paket `moodle-latest-<Zweig>.zip` oder bei Git-Installationen vom Stand des Zweigs `MOODLE_<Zweig>_STABLE`. Es nimmt immer den neuesten Build des installierten Zweigs, der neuer sein kann als der von der Update-Prüfung gemeldete. Die Voreinstellung „Minor ohne Plus-Versionen“ installiert nur vollständige Releases.

## Inkompatible Plugins

Vor einem Update auf eine neue Moodle-Version (z. B. 5.2 → 5.3) wird jedes installierte Zusatz-Plugin gegen die Zielversion geprüft: `$plugin->supported` und `$plugin->incompatible` aus der `version.php` des Plugins und das Moodle-Plugin-Verzeichnis (Marketplace) nach einer Plugin-Version für den Ziel-Zweig.

| Ergebnis | Bedeutung | Was das Update tut |
|---|---|---|
| Kompatibel | Das Plugin gibt Unterstützung für die Zielversion an, oder der Marketplace führt die installierte Version dafür. | Nichts Besonderes. |
| Update erforderlich | Eine neuere Version unterstützt die Zielversion. | Nimmt das Plugin vor dem Core-Upgrade heraus und installiert danach die neue Version (davon abhängige Plugins werden kurz herausgenommen und wieder eingesetzt). |
| Unbekannt | Es gibt keine Angaben; das Plugin läuft möglicherweise. | Behält es; scheitert das Upgrade daran, siehe unten. |
| Inkompatibel | Das Plugin erklärt sich als inkompatibel oder unterstützt nur ältere Versionen, und es gibt keine passende Version. | Je nach Einstellung *Inkompatible Plugins*. |

**Inkompatible Plugins** (Einstellung):

- **Inkompatible Plugins deaktivieren und aktualisieren** (Voreinstellung): Der Code des Plugins wird aus dem Code-Verzeichnis nach `moodledata/local_autoupdate/setaside/<Job>/` verschoben – Moodle führt es dann als „fehlt im Dateisystem“, seine Daten bleiben in der Datenbank. Davon abhängige Plugins werden ebenfalls deaktiviert. Die Übersicht listet deaktivierte Plugins mit dem Grund (als inkompatibel erklärt, benötigt ein neueres Moodle, offiziell nur bis zu einer älteren Version unterstützt, Upgrade gescheitert). Installieren Sie später eine kompatible Version, deinstallieren Sie sie oder **laden Sie den aufbewahrten Code als ZIP herunter** (Ordnerstruktur wie für *Plugin installieren* nötig), um ihn **auf eigene Gefahr** manuell zu installieren – hilfreich für Eigenentwicklungen, die nicht im Plugin-Verzeichnis liegen, und für Plugins, die trotz ihrer Versionsangaben funktionieren. Moodle lehnt ein Plugin ab, dessen version.php es als inkompatibel erklärt (`$plugin->incompatible`) oder ein neueres Moodle verlangt (`$plugin->requires`). Legen Sie vorher eine Sicherung an: Manuelle Installationen deckt der automatische Rollback nicht ab. Der aufbewahrte Code lässt sich in der Übersicht löschen. Zusätzlich wird ein Update, das **wegen eines Zusatz-Plugins fehlschlägt** (Moodle nennt es in der Upgrade-Ausgabe), aus der Sicherung zurückgesetzt und **ohne dieses Plugin erneut versucht** – höchstens drei Versuche. Scheitert die neue Version eines Plugins, wird das Update ohne dieses Plugin-Update wiederholt, und diese Plugin-Version wird nicht erneut angeboten.
- **Nicht auf die neue Moodle-Version aktualisieren**: Das Update auf die neue Version wird zurückgestellt; Minor-Updates der installierten Version laufen weiter. Die Administratoren erhalten einmalig eine E-Mail mit der Liste der Plugins.
- **Trotzdem versuchen**: aktualisiert mit allen Plugins; schlägt das fehl, wird automatisch die Sicherung zurückgespielt.

Ist ein Update auf ein Release fehlgeschlagen und zurückgesetzt worden, versucht das **automatische** Update dieses Release nicht jede Nacht erneut (jeder Versuch bedeutet Ausfallzeit). Die Übersicht weist darauf hin; starten Sie es nach Prüfung der Ursache manuell. Plugin-Updates laufen weiter.

**Eigene Dateien im Code-Verzeichnis.** Da ein Core-Update das Code-Verzeichnis vollständig ersetzt, vergleicht der Reiter *Voraussetzungen* es mit der Dateiliste des installierten Moodle-Releases und listet alles, was weder zu Moodle noch zu einem installierten Plugin gehört und nicht unter den zu erhaltenden Dateien steht (z. B. `robots.txt`, Verifizierungsdateien, eigene Skripte, Ordner nie installierter Plugins). Ausgewählte Einträge werden mit einem Klick unter *Zu erhaltende Dateien* eingetragen. Die Dateiliste wird nach jedem Core-Update durch das Plugin gespeichert; für die installierte Version wird sie einmalig von download.moodle.org geladen (rund 80 MB, durch die geplante Aufgabe oder mit *Dateiliste jetzt laden*). Bei einem Wochen-Build wird der passende Build verwendet, sonst das zugrunde liegende Release. Git-Installationen werden nicht geprüft: Ein Checkout lässt Dateien, die Git nicht verfolgt, stehen.

Jedes Plugin-Update wird einzeln installiert: Ein Plugin-Paket, das sich nicht laden oder prüfen lässt, wird übersprungen, die übrigen Plugins werden trotzdem aktualisiert.

## Auslösen

| Art | Wie |
|---|---|
| Manuell, GUI | Reiter *Übersicht* › *Jetzt aktualisieren* → Ad-hoc-Task → läuft beim nächsten Cron-Lauf im Hintergrund; der Browser wechselt auf die Fortschrittsseite |
| Manuell, CLI | `php local/autoupdate/cli/update.php --run` (Fortschrittsbalken auf der Konsole, `-v` für das vollständige Protokoll) |
| Automatisch, geplante Aufgabe | Voreinstellung; Zeiten im Reiter *Updateplanung* |
| Automatisch, System-Cronjob | Auslöser „System-Cronjob (CLI)“, dann in der Crontab des Cron-Benutzers z. B. `30 3 * * * php /var/www/moodle/local/autoupdate/cli/update.php --auto --background` |

Rollback: Reiter *Rollback* oder `php local/autoupdate/cli/rollback.php --list | --restore=<ID> | --delete=<ID>`. Sicherungen (Pro): Reiter *Sicherungen* oder dasselbe Skript mit `--backups` (z. B. `--backups --list`, `--backups --restore=<ID>`); `--create` startet eine Sicherung.

### Laufenden Job verfolgen

- **GUI:** Die Fortschrittsseite (*Übersicht › Fortschritt anzeigen*, öffnet sich nach *Jetzt aktualisieren* oder einer Wiederherstellung automatisch) zeigt einen Fortschrittsbalken, die Liste der Schritte mit dem aktuellen Schritt, die Laufzeit und die letzten Protokollzeilen. Sie funktioniert auch im Wartungsmodus: Die Wartungsseite, die Besucher sehen, enthält die Fortschrittsdaten, und die Seite liest sie dort aus. Eine Wiederherstellung der Datenbank beendet alle Anmeldungen; die Seite zeigt das Ergebnis trotzdem an und bittet dann um erneute Anmeldung.
- **CLI:** `cli/update.php --run` und `cli/rollback.php --restore` zeigen einen Fortschrittsbalken (`[3/7] [#######.....] 33 %  Moodle-Code austauschen`); `-v`/`--verbose` gibt stattdessen das vollständige Protokoll aus. Einen im Hintergrund gestarteten Job (`--background`, GUI, geplante Aufgabe) verfolgt `php local/autoupdate/cli/progress.php` (neuester Job) bzw. `--job=<ID>`; `--once` gibt den Stand einmal aus.

### Dateieigentümer und Aufruf als root

Das Plugin hinterlässt keine Dateien, die root gehören:

- Die CLI-Skripte starten sich als Eigentümer des Moodle-Codes neu (`runuser`), wenn sie als root aufgerufen werden. Caches, die Moodle beim Start schreibt, gehören damit dem Webserver-Benutzer. Gehört der Code selbst root, läuft das Skript als root weiter und gibt neue Dateien in moodledata am Ende an den Eigentümer von moodledata zurück.
- Der Runner liest die Eigentümer des Codes (`version.php`) und von moodledata. Neuer Code erhält den Eigentümer des bisherigen Codes und die Rechte 644/755 (`config.php` behält seine Rechte, z. B. 640). `upgrade.php`, `purge_caches.php` und die Gesundheitsprüfung laufen als Eigentümer von moodledata, git und composer als Eigentümer des Codes. Sicherungen, Protokolle und Statusdateien gehören dem Eigentümer von moodledata (Sicherungen 0750/0640).
- Die HTTP-Prüfung akzeptiert nur Statuscodes 200–399; ein 403 nach dem Update löst also einen Rollback aus.

## Robustheit: keine PHP-Timeouts, kein Speicherproblem

- Die Weboberfläche startet nie selbst ein Update. Sie legt einen Ad-hoc-Task an, der Cron startet den Runner **losgelöst im Hintergrund**. Webserver-Timeouts spielen keine Rolle.
- Ein Update ersetzt den Code, in dem das Plugin selbst liegt. Deshalb läuft die Arbeit in einem **eigenständigen Runner** (`runner/run.php` + `runner/engine.php`). Er lädt Moodle nicht und wird vor jedem Lauf nach `moodledata/local_autoupdate/runner/` kopiert.
- Alle PHP-Prozesse (Runner, `upgrade.php`, Plugin-Installation) laufen mit `max_execution_time=0` und dem eingestellten `memory_limit` (Voreinstellung 1024M).
- Dumps, Archive und Komprimierung laufen über Datei-Streams (Datenbank-Cursor, ungepufferte Abfragen) bzw. externe Programme, ohne große Daten im PHP-Speicher.
- Laufende Cron-Prozesse werden vor der Sicherung gebeten, nach ihrer aktuellen Aufgabe zu enden (SIGTERM, Moodles geordnetes Beenden).

## Programme: genutzt, wenn vorhanden – sonst integriert

Das Plugin prüft, was vorhanden ist, und nutzt die schnelleren Programme, wenn sie da sind und funktionieren; sonst seinen eigenen PHP-Ersatz. Der Reiter *Voraussetzungen* zeigt, was verwendet wird („Hinweis: mysqldump nicht gefunden – stattdessen wird die integrierte Datenbanksicherung in PHP verwendet“).

| Aufgabe | Programm (wenn vorhanden) | Integrierter Ersatz |
|---|---|---|
| Datenbanksicherung | `mysqldump` / `pg_dump` (+ `pg_restore`) | `local_autoupdate_dbdump`: SQL-Dump über mysqli/pgsql, Tabellen mit allen Indizes, Schlüsseln, Constraints und Sequenzen (`db.sql.gz`) |
| Datenbank-Wiederherstellung | `mysql` / `pg_restore` | dieselbe Klasse spielt den Dump Anweisung für Anweisung ein (PostgreSQL in einer Transaktion) |
| Archiv von Code und moodledata | `tar` | `local_autoupdate_archive`: ZIP mit Dateirechten und symbolischen Links (`code.zip`) |
| moodledata-Kopien (Vorsicherung, Sicherungen, exakte Wiederherstellung) | `rsync` | `local_autoupdate_filesync`: dasselbe in PHP (vergleicht Größe und Änderungszeit, kopiert geänderte Dateien, löscht entfernte, verlinkt unveränderte per Hardlink mit der vorigen Sicherung; bei sehr vielen Dateien langsamer) |
| Core-Update | `git` (Git-Installationen) | Download-Paket von download.moodle.org (auch für Git-Installationen, z. B. ohne Zugriff auf den Git-Server) |
| Composer | `composer` | mit dem Download-Paket nicht nötig |

Ist ein Programm vorhanden, scheitert aber (z. B. kein Zugriff auf den Datenbank-Socket), wird für diesen Lauf der integrierte Ersatz verwendet. Der integrierte Dump ist reines SQL und lässt sich auch von Hand einspielen (`gunzip -c db.sql.gz | mysql …` bzw. `| psql …`); das ZIP-Archiv lässt sich mit `unzip` entpacken.
- Zustand und Sicherungsliste liegen im Dateisystem (`jobs/*.status.json`, `manifest.json`), nicht in der Datenbank. Eine Datenbankwiederherstellung überschreibt sie dadurch nicht.

## Ablauf eines Updates

```
Voraussetzungen prüfen
→ (Pro, optional) Vorsicherung von moodledata, solange die Website noch online ist
Wartungsmodus an (climaintenance.html, stoppt auch neue Cron-Läufe)
→ warten, bis laufende Cron-Prozesse fertig sind (sonst Abbruch ohne Änderungen)
→ Rollbackpunkt: Datenbank (alle Tabellen mit dem Präfix), Code (tar.gz oder zip), optional moodledata (Änderungen in den Spiegel oder Archiv)
→ inkompatible Plugins und Plugins mit einer Version für die neue Moodle-Version aus dem Code-Verzeichnis nehmen
→ Core-Update: Paket von download.moodle.org (Prüfsumme und Version geprüft) bzw. git checkout v<Version>
     neuer Code wird in einem Arbeitsverzeichnis zusammengestellt: Paket + config.php + installierte
     Zusatz-Plugins + aus dem Core entfernte Plugins + „zu erhaltende Dateien“; danach wird das
     Code-Verzeichnis als Ganzes ersetzt (keine Dateileichen; nicht Übernommenes wird protokolliert
     und bleibt im Rollbackpunkt)
     composer install --no-dev --classmap-authoritative, falls erforderlich
→ admin/cli/upgrade.php → Plugin-Updates einzeln (Moodles eigener Mechanismus), Neuinstallation der herausgenommenen Plugins → upgrade.php
→ scheitert das wegen eines Zusatz-Plugins: Rollbackpunkt zurückspielen und ohne dieses Plugin erneut versuchen (Einstellung „Deaktivieren“)
→ Prüfung (DB, kein ausstehendes Upgrade) → Wartungsmodus aus → HTTP-Prüfung der Login-Seite
→ Aufbewahrung der Rollbackpunkte anwenden → E-Mail-Bericht
```

Bei einem Fehler nach der Sicherung wird der Code aus dem Archiv wiederhergestellt und die Datenbank auf die Sicherung zurückgesetzt:

1. Zuerst wird der Dump geprüft (vollständig und lesbar: `Dump completed` am Ende des MySQL-Dumps, vollständiges Lesen des PostgreSQL-Dumps) – bevor irgendetwas gelöscht wird.
2. Dann wird die Moodle-Datenbank **vollständig entfernt**: jede Tabelle mit dem Moodle-Präfix samt allen Indizes, Schlüsseln und Constraints, jede View und unter PostgreSQL jede Sequenz. Der Runner prüft, dass kein Moodle-Objekt übrig ist. Reste des fehlgeschlagenen Upgrades können so nie Duplicate-Fehler auslösen.
3. Danach wird der **vollständige Dump** eingespielt (MySQL: `mysql < dump`; PostgreSQL: `pg_restore --single-transaction --exit-on-error`; ohne diese Programme das integrierte Einspielen).
4. Das Ergebnis wird geprüft: Es müssen genau die Tabellen der Sicherung vorhanden sein, und die Moodle-Version in `mdl_config` muss passen.

Tabellen anderer Anwendungen in derselben Datenbank (anderes Präfix) bleiben unberührt; deshalb wird kein `DROP DATABASE` verwendet. Für Moodle ist das Ergebnis dasselbe wie eine neu angelegte Datenbank. Vor jeder Änderung prüft der Runner, ob der Datenbankbenutzer Tabellen anlegen und löschen darf.

Danach wird geprüft und der Wartungsmodus beendet. Schlägt auch das fehl, **bleibt der Wartungsmodus an**, und die E-Mail („ROLLBACK FEHLGESCHLAGEN“) enthält eine Schritt-für-Schritt-Anleitung mit den genauen Befehlen für diese Website (Pfade, Datenbank, Eigentümer) zur manuellen Wiederherstellung. Dieselbe Anleitung liegt als `RESTORE.txt` in jedem Rollbackpunkt und jeder Sicherung. Der Wartungsmodus endet nur nach einer Wiederherstellung, deren Ergebnis geprüft wurde.

Der E-Mail-Bericht enthält das Ergebnis („Erfolgreich“/„Fehlgeschlagen“), Art und Auslöser, die Zeit und Dauer, die Version vorher, nachher und als Ziel, die aktualisierten und neu installierten Plugins, deaktivierte Plugins, die Zahl der Versuche, die Sicherung, gelöschte alte Sicherungen und die Fehlermeldung. Bei Fehlern kommen die letzten 40 Protokollzeilen und ein Link zum Protokoll dazu. Funktioniert Moodle selbst nicht mehr, verschickt der Runner selbst eine Textmail – über die SMTP-Einstellungen von Moodle (PHPMailer aus dem Moodle-Kern, neben den Runner kopiert) oder, ohne SMTP, über PHP `mail()`.

## Basisversion und Pro-Version

| | Basis (kostenfrei) | Pro (Moodle Marketplace) |
|---|---|---|
| Automatische und manuelle Updates (geplante Aufgabe, System-Cronjob, Web, CLI): Minor- und Plugin-Updates | ✓ | ✓ |
| Rollbackpunkt vor jedem Update, automatischer Rollback, manuelle Wiederherstellung | ✓ | ✓ |
| moodledata im Rollbackpunkt, Ausschlüsse | ✓ | ✓ |
| Vorsicherung von moodledata (kurze Ausfallzeit) | – | ✓ |
| Integrierter Ersatz für fehlende Programme | ✓ | ✓ |
| Umgang mit inkompatiblen Plugins (deaktivieren, ohne das Plugin erneut versuchen) | ✓ | ✓ |
| Voraussetzungsprüfung, E-Mail-Bericht | ✓ (eine Adresse) | ✓ (beliebig viele Adressen) |
| Major-Updates (z. B. 5.2 → 5.3) mit Kompatibilitätsprüfung aller Plugins, höchste Version | – | ✓ |
| Update-Zeiten | täglich 03:00 Uhr (Zeitzone der Website) | frei (täglich, werktags, wöchentlich, monatlich), eigener Zeitplan für Plugins |
| Rollbackpunkte schützen | – | ✓ |
| Sicherungen der laufenden Website (geplant, konsistent, Schnappschüsse mit Hardlinks, Aufbewahrungsschemata, Wiederherstellung) | – | ✓ |

Sind in den Einstellungen Pro-Funktionen gewählt, ohne dass ein gültiger Schlüssel vorliegt, zeigt das Plugin einen Hinweis und arbeitet wie die Basisversion (Minor- statt Major-Updates, täglich 03:00 Uhr, nur die erste Adresse, keine Vorsicherung, keine geplanten Sicherungen).

Es gibt **ein** Paket. Ein Pro-Schlüssel ist ein mit Ed25519 signiertes Token und wird offline geprüft (PHP-Erweiterung sodium). Er nennt die Websites, für die er gilt (`wwwroot` ohne Schema, z. B. `moodle.example.org` oder `example.org/moodle2`); so lässt sich nach Anzahl der Instanzen bepreisen. Website-Angaben dürfen die Platzhalter `*` und `?` enthalten (z. B. `*.example.org`). Ein Schlüssel für alle Websites (`*`) muss ein Ablaufdatum haben.

### Lizenzschlüssel (Werkzeug für den Anbieter)

Das Werkzeug `vendor-tools/license_tool.php` ist **nicht** Teil des Plugin-Pakets. Jeder ausgestellte Schlüssel wird in `issued_keys.csv` neben dem Werkzeug protokolliert. `license_private.key` geheim halten.

```bash
php license_tool.php init --plugin=/pfad/zu/autoupdate        # einmalig: Schlüsselpaar, Public Key ins Plugin (erneut: schreibt nur den Public Key)
php license_tool.php sign --sites=moodle.example.org --customer="Kunde GmbH" --licence=K-0001 --expires=2027-12-31
php license_tool.php reissue --key=<alter Schlüssel> --add-sites=lms.example.org      # weitere Instanzen
php license_tool.php reissue --key=<alter Schlüssel> --expires=2028-12-31             # Verlängerung
php license_tool.php revoke --licence=K-0001 --plugin=/pfad/zu/autoupdate             # bis jetzt ausgestellte Schlüssel
php license_tool.php revoke --licence=K-0001 --before=all --plugin=/pfad/zu/autoupdate   # Lizenz vollständig
php license_tool.php verify --key=<Schlüssel> --site=moodle.example.org
```

Ein Schlüssel lässt sich nicht nachträglich ändern. Für weitere Instanzen oder eine Verlängerung wird ein neuer Schlüssel mit derselben Lizenz-ID ausgestellt, der den alten in den Einstellungen des Kunden ersetzt. Weil die Prüfung offline läuft, steht ein Widerruf im Plugin-Code (`license::REVOKED`) und wirkt, sobald der Kunde das nächste Plugin-Release installiert. Für ein verlässliches Lizenzende Schlüssel mit Ablaufdatum ausstellen (z. B. Jahresabo) und verlängern.

## Voraussetzungen und Grenzen

- Linux/Unix, PHP-CLI mit `proc_open`/`exec`, PHP-Erweiterung zip; MySQL/MariaDB oder PostgreSQL (kein MS SQL Server). Weitere Programme sind optional.
- Der **Cron-Benutzer** braucht Schreibrechte auf das Code-Verzeichnis (bei Git inkl. `.git`). Alternativ die CLI als root aufrufen: Das Plugin erhält dann die Eigentümer von Code und moodledata (siehe *Dateieigentümer und Aufruf als root*).
- Für Plugin-Updates darf `$CFG->disableupdateautodeploy` nicht gesetzt sein.
- **5.0 → 5.1+** wird nie automatisch ausgeführt, weil die Document Root auf `/public` umgestellt werden muss. Danach laufen Major-Updates (5.1 → 5.2 → 5.3) wieder automatisch. Höchste Zielversion ist 5.3; nur stabile Releases.
- Mit `$CFG->preventexecpath` werden die Programmpfade in `config.php` gesetzt, z. B. `$CFG->forced_plugin_settings['local_autoupdate']['pathtomysqldump'] = '/usr/bin/mysqldump';`
- Git-Installationen: Das Release-Tag wird ausgecheckt (detached HEAD).
- Eine Wiederherstellung setzt die Datenbank auf den Stand der Sicherung zurück; spätere Daten gehen verloren.

## Manuelle Wiederherstellung (Notfall)

Jeder Rollbackpunkt liegt in `moodledata/local_autoupdate/rollback/<ID>/`, jede Sicherung in `<Sicherungsverzeichnis>/<ID>/`: `manifest.json`, `RESTORE.txt`, `code.tar.gz` (oder `code.zip`), `db.sql.gz` (MySQL bzw. integrierter Dump) oder `db.dump` (pg_dump), optional moodledata als `dataroot.tar.gz`/`dataroot.zip`, als Kopie `moodledata/` (Sicherungen) oder im Spiegel `rollback/moodledata-mirror` (Vorsicherung). **`RESTORE.txt` enthält diese Schritte mit den genauen Pfaden, dem Datenbanknamen, dem Benutzer und den Eigentümern Ihrer Website** – nehmen Sie diese Datei statt des allgemeinen Beispiels unten. Befehle als root nacheinander ausführen und die Ausgabe jedes Schritts prüfen.

```bash
# 0. Die Website bleibt bis zum Schluss im Wartungsmodus (die Datei muss existieren)
ls -l /var/moodledata/climaintenance.html
# 1. Code
find /var/www/moodle -mindepth 1 -maxdepth 1 -exec rm -rf {} +      # Pfad prüfen!
tar -xzpf code.tar.gz -C /var/www/moodle      # oder: unzip -q -o code.zip -d /var/www/moodle
# 2. Datenbank: zuerst ALLE Moodle-Tabellen (mit Indizes) löschen, dann den Dump einspielen – keine Duplicate-Fehler
#    MySQL/MariaDB:
mysql -u moodleuser -p moodle -N -e "SELECT CONCAT('DROP TABLE ', CHAR(96), table_name, CHAR(96), ';') FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'mdl\_%'" > /tmp/moodle-drop.sql
mysql -u moodleuser -p moodle < /tmp/moodle-drop.sql
gunzip -c db.sql.gz | sed -e '/^LOCK TABLES /d' -e '/^UNLOCK TABLES;/d' | mysql -u moodleuser -p moodle
#    PostgreSQL:
psql -U moodleuser -d moodle -At -c "SELECT 'DROP TABLE IF EXISTS ' || quote_ident(tablename) || ' CASCADE;' FROM pg_tables WHERE schemaname = 'public' AND tablename LIKE 'mdl\_%'" > /tmp/moodle-drop.sql
psql -U moodleuser -d moodle -f /tmp/moodle-drop.sql
pg_restore -U moodleuser --no-owner --no-privileges --single-transaction -d moodle db.dump
# 3. moodledata, nur wenn mitgesichert: Archiv ...
tar -xzpf dataroot.tar.gz -C /var/moodledata
#    ... oder Kopie (Sicherung: <ID>/moodledata/, Vorsicherung: rollback/moodledata-mirror/); ausgeschlossene Verzeichnisse behalten
rsync -a --delete --exclude=/cache --exclude=/localcache --exclude=/temp --exclude=/sessions --exclude=/lock \
      --exclude=/local_autoupdate --exclude=/climaintenance.html <Kopie>/ /var/moodledata/
#    (ohne rsync: cp -a <Kopie>/. /var/moodledata/ - später angelegte Dateien bleiben)
# 4. Eigentümer (der Webserver muss den Code lesen und moodledata schreiben können)
chown -R www-data:www-data /var/www/moodle /var/moodledata    # inkl. Punktdateien wie .eslintrc
chmod -R u+rwX,go+rX,go-w /var/www/moodle                     # Verzeichnisse 755, Dateien 644
chmod 640 /var/www/moodle/config.php
# 5. Prüfen (admin/cli liegt im Code-Verzeichnis, auch bei Moodle 5.1+; upgrade.php muss „kein Upgrade nötig“ melden)
sudo -u www-data php /var/www/moodle/admin/cli/purge_caches.php
sudo -u www-data php /var/www/moodle/admin/cli/upgrade.php --non-interactive
# 6. Erst dann den Wartungsmodus beenden
rm /var/moodledata/climaintenance.html
```

Protokolle: `moodledata/local_autoupdate/logs/<Job-ID>.log`

## Entwicklung

- JavaScript: AMD-Module in `amd/src` (`overview`, `progress`, `formtoggles`), gebaut mit Moodles `grunt amd`.
- Webservices (`db/services.php`, aufgerufen über `core/ajax`): `local_autoupdate_check_updates` (Update-Prüfung im Hintergrund, `moodle/site:config`) und `local_autoupdate_get_job_status` (Fortschrittsseite). Letzterer akzeptiert auch das Ansichts-Token des Jobs ohne Anmeldung, weil ein Rollback die Datenbank und damit die Sitzungstabelle zurücksetzt. Im Wartungsmodus beantwortet Moodle jede Anfrage mit der Wartungsseite; der Runner bettet die Fortschrittsdaten dort ein, und die Fortschrittsseite liest sie aus.
- Seiten werden mit Mustache-Templates gerendert (`templates/`).
- Tests: `tests/` (PHPUnit); GitHub-Actions-Workflow in `.github/workflows/ci.yml` (moodle-plugin-ci).

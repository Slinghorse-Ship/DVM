# Lokale Softwareabnahme ohne GitHub-Quote

Die GitHub-Workflows werden ausschließlich manuell gestartet. Die lokale
Prüfstrecke benötigt weder GitHub-CLI noch Actions und funktioniert unabhängig
von einem gehosteten Prüfkontingent. Für Änderungen zuerst passende Gruppen
verwenden; vollständige Abnahmen besitzen einen eigenen Lauf und Ergebnisordner.

## Vorhandene Umgebung weiterverwenden

```sh
bash tools/cloud/resume-existing.sh
```

Der Helfer prüft und übernimmt die vorhandenen vorbereiteten Datenbank- und
Anwendungsdienste. Er befüllt keine Bestände neu und ersetzt keine Schlüssel.
Unbekannte belegte Ports werden nicht übernommen. Für eine wirklich neue Umgebung
gilt die [Einrichtung aus Git](CLOUD-NEUSTART-AUS-GIT.md). Die lokale Prüfstrecke
benötigt Linux/POSIX, Git, Python 3.11+, Bash sowie die dort vorbereiteten
PHP-/MySQL-/Node-/Chromium- und benötigten Dokument-/Medienlaufzeiten.

## Fortsetzbarer vollständiger Prüflauf

Zuerst neue Quellen und Dokumentation prüfen, das Inventar erneuern und den Stand
committen. Der Lauf verlangt einen unveränderten Checkout:

```sh
python3 distribution/build-source-manifest.py
python3 tools/ci/local-release.py --list
python3 tools/ci/local-release.py --artifacts /ABS/NEUER-PRUEFLAUF
```

Der Ergebnisordner muss außerhalb des Checkouts liegen. Ohne `--phase` werden alle
registrierten Phasen ausgewählt. Die Reihenfolge ist festgelegt:

| Phase | Umfang |
| --- | --- |
| `preflight` | Browserregistrierung, Auswahlverträge, Fortsetzungs-/Abbruchschutz, Quellinventar, PHP-Syntax, Laufzeitwächter sowie erzeugte App-Sprachressourcen. |
| `core` | Alle nativen Fachgruppen außer den sechs abschließenden Installations-/Wiederherstellungsgruppen. |
| `components` | Vier eigenständige echte Bild-, Fotoimport- und Editorbrowser sowie die native JavaScript-Komponente mit ausdrücklich simuliertem Gerätetransport. |
| `calendar` | Acht Kalender-/Termin-/Dokumentgruppen in eigenen Datenbanken. |
| `browsers` | Alle registrierten Fachbrowser einschließlich ihrer getrennten Aufrufvarianten. |
| `package` | Inventar, Paketverträge, ERiC-Materialisierung und vollständige Auslieferungsbytes. |
| `installation` | Die sechs Installations-/Wiederherstellungsgruppen sowie Upgrade- und Webspace-Installerbrowser. |

Die Namen werden aus den bestehenden Registern gelesen. Eine neue native
Browsergruppe ohne Eintrag im vollständigen Aufrufplan bricht die Planung ab.
Die tatsächlich registrierten Gruppen und Schrittzahlen stehen im ausgegebenen
Plan. Zahlen oder Ergebnisse älterer Commits gelten nicht als aktueller vollständiger
Nachweis. Der abschließende Installerbrowser wird gesondert ausgewählt.

`core` startet keine der sechs abschließenden Installationsgruppen. Sie werden
zur endgültigen Abnahme gesammelt in `installation` ausgeführt. Ein bereits
bestandener Schritt wird bei unveränderter Quelle und gültigem Originalprotokoll
nicht erneut ausgeführt. Geerbte Kurzdiagnosen und überspringende Backup-Flags
werden entfernt; reale Mail-, Website- und Steuertransporte sind gesperrt.

## Unterbrechung und Wiederaufnahme

```sh
python3 tools/ci/local-release.py --artifacts /ABS/PRUEFLAUF --resume
```

Commit, Git-Baum, Phasenauswahl und vollständiger Plan müssen exakt übereinstimmen.
Jeder bestandene Schritt benötigt sein unverändertes SHA-256-geprüftes Protokoll.
Bei nativen Gruppen sind zusätzlich die tatsächliche erfolgreiche Suite und ihre
abgeschlossene Bereinigung erforderlich; ein bloßer Prozessstatus null genügt
nicht. Fehlende oder veränderte Nachweise werden erneut geprüft. Die alten
Protokolle bleiben erhalten; jeder Versuch bekommt einen neuen Namen.

Ein noch laufender alter Prüfprozess verhindert einen doppelten Neustart.
Strg+C und Zeitlimit beenden ausschließlich die vom Prüflauf selbst gestartete
Prozessgruppe. Der betroffene Schritt bleibt unvollständig. Ein Neustart verwendet
keine angeblich erfolgreichen Zwischenstände dieses Schritts. Nach einer
Quelländerung einen neuen Ergebnisordner verwenden; alte erfolgreiche Ergebnisse
gehören weiterhin zu ihrem alten Commit.

`state.json` speichert die einzelnen Versuche, `result.json` den aktuellen
Gesamtstand. Ein Lauf mit Fehlern oder offenen Schritten heißt `incomplete` und
liefert einen Fehlerstatus. `passed` setzt alle ausgewählten Schritte voraus.
Bei einer eingeschränkten Phasenauswahl steht `all_phases_selected` auf `false`.

## Gezielte Prüfung während der Umsetzung

```sh
python3 tools/ci/local-release.py --phase preflight --phase components --artifacts /ABS/NEUE-TEILPRUEFUNG
bash tools/ci/local-native.sh --core native-member-excel native-social-month
bash tools/ci/local-native.sh --calendar
```

Phasen lassen sich mehrfach mit `--phase` wählen. `--keep-going` prüft nach einem
fehlgeschlagenen Schritt weitere unabhängige Schritte; der Gesamtstatus bleibt
unvollständig. Temporäre Testbestände und Browserbilder liegen im privaten Ergebnisordner.
Chromiums kurzlebige Systemdateien erhalten einen eigenen kurzen Pfad, damit
auch lange Ergebnisordner keine Unix-Socket-Grenze überschreiten. Die
eigenen synthetischen PDO-Verbindungen und die Erstellung/Löschung der Testschemata
schreiben keine wiederholten Prüfdaten in die MySQL-Binärprotokolle. Diese
Einstellung gilt nur für die jeweilige isolierte Testverbindung; Produktions-
verbindungen und der globale Datenbankserver werden nicht umkonfiguriert.

Das Zeitlimit gilt je Schritt und ist mit `--timeout SEKUNDEN`
wählbar. Einzelne `local-native.sh --core`-Aufrufe bleiben für kurze Diagnosen
verfügbar; solche Teilergebnisse sind kein vollständiger Gesamtlauf.

### Bankabgleich mit unterschiedlich großen Vereinen

```sh
bash tools/ci/local-native.sh --core native-bank-reference-matching
bash tools/ci/local-native.sh --core native-bank-mixed-load
DVM_BANK_LARGE_CLUBS=1 bash tools/ci/local-native.sh --core native-bank-mixed-load
```

Der Lasttest verteilt 1.000 gleichzeitig eingereihte Aufträge auf zwölf
PHP-Prozesse und acht Vereine. Pro Verein liegen 5.000 Belege und wahlweise 250
oder 2.500 Mitgliedschaften vor. Die Vergleichsläufe nacheinander durchführen.
`queue` erfasst die Wartezeit bis ein Prozess frei ist. `operationMs` misst den
Aufruf der Finanzfunktion und `total` die Zeit ab dem gemeinsamen Start, jeweils
in Millisekunden. Der Test prüft die tatsächlichen Zuordnungen je Verein.
Browser, Webserver und eine externe Bank sind dabei nicht beteiligt.

Die reguläre MySQL-Wartung ergänzt den nicht eindeutigen Index
`contacts_legacy_member` auf Vereinskennung und den ersten 80 Zeichen der
früheren Mitgliedsnummer. Der Abgleich funktioniert auch vor dieser Wartung.
Die Referenzprüfung kontrolliert die Nachrüstung mit vorhandenen Kontakten
und prüft widersprüchliche Nummern sowie abweichende Zeichensortierungen.

### Zugangsaufträge nach einem Mitgliederimport

```sh
bash tools/ci/local-native.sh --core native-member-access-queue native-member-accounts native-membership-preflight
bash tools/tests/run-mysql.sh mysql-member-access-restore.php
```

Der Lasttest prüft 20.000 Aufträge eines Vereins und einen zweiten Verein mit
derselben Kontaktkennung. Er vergleicht Reihenfolge und Arbeitsmenge bei leerer
Warteschlange, wenigen offenen Aufträgen und 4.000 wartenden Zugängen.
Die beiden Arten von Arbeit sind Kontoanlage und ausstehender Mailversand.
Pro Lauf bearbeitet DVM insgesamt höchstens 20 Aufträge. Bei abgeschaltetem
Mailversand bleiben fertige Einladungen für einen späteren Versand vorgemerkt.

Ab MySQL 8.0.23 legt die reguläre Datenbankwartung zwei unsichtbare, berechnete
Spalten und den Index `member_access_queue` an. Die getrennten Änderungen
verwenden `ALGORITHM=INPLACE, LOCK=NONE`. MySQL benötigt dabei kurz Metadatensperren.
Nach einer Unterbrechung kann die Wartung fortgesetzt werden. Sie verändert
weder Aufträge noch Zeitstempel. Ältere MySQL-Versionen und Installationen vor
der Wartung verwenden weiterhin die bisherige Abfrage.

Ist die gesamte erste Auswahl wegen Sperren belegt, sucht der Dienst
einmalig nach weiteren freien Zugangsaufträgen. Er schließt die bereits
geprüften Personen aus. Die Grenze von 20 bearbeiteten Aufträgen bleibt
bestehen. Ein fehlendes Postfach oder ein unklarer Versand löst keine
zweite Auswahl aus.

Der Paralleltest sperrt ein Profil und anschließend einen Zugangsauftrag.
Bei einem Sperrkonflikt vor dem Versand bleibt der Auftrag nach erfolgreichem
Rollback offen. Der nächste Lauf prüft ihn erneut. Unklarer Versand bleibt
von automatischen Wiederholungen ausgeschlossen. Die Tests verwenden
ausschließlich simulierten Versand. Der Wiederherstellungstest prüft die
gesicherten Aufträge, das Tabellenschema und die Trennung der Vereine.

## Aussagegrenze

Der Prüflauf bewertet die lokale Software und ihre synthetischen Verträge. Er
ändert keine Anbieterkennungen, verarbeitet keine echten Zahlungen und erteilt
keine steuerliche oder physische Gerätefreigabe. Die tatsächlich nachgewiesenen
iPhone-/iPad-Xcode-Ergebnisse bleiben in der [App-Dokumentation](BEDIENUNG.md)
erhalten. Android-Gerätebedienung benötigt eine arbeitsfähige eigene Laufzeit;
fehlendes KVM oder eine abgestürzte System-WebView ist kein bestandener Test.

Die qualifizierten Originalfälle für 72500/72550 und das steuerliche
Teilmonatsverfahren müssen gesondert nachgewiesen bleiben. Ein lokaler grüner
Prüflauf entfernt diese Sperren nicht.

## Zu wenig freier Speicher

Vor jedem neuen Prüfschritt müssen auf dem Quell-Dateisystem mindestens 128 MiB
und am Nachweisverzeichnis mindestens 512 MiB frei sein. Andernfalls hält der
Runner auch bei `--keep-going` an, setzt `environment_blocked` im Ergebnis und
lässt den nächsten Schritt ausstehend. Bereits vollständige Nachweise bleiben
erhalten. Nach kontrollierter Entlastung denselben Aufruf mit `--resume` starten.
Die Mindestwerte sind eine Startprüfung; große Container-/Buildkopien können
zusätzlich Platz benötigen. Bei Docker mit VFS-Treiber wird für jeden neuen
Container ein vollständiges Basisimage kopiert; die angezeigte kleine
Schreibschicht ist dafür keine ausreichende Platzabschätzung. Vorhandene Dienste,
SDKs, Geräte, Originaldaten und Schlüssel nicht zur Entlastung löschen.

### Mitgliedsanträge und erste Beitragsrechnung

```sh
bash tools/ci/local-native.sh --core native-member-access-queue native-membership-preflight
DVM_APPLICATION_CATALOGUE_BROWSER=1 bash tools/ci/local-native.sh --core native-application-catalogue
bash tools/tests/run-mysql.sh membership-welcome.php contribution-reminders.php mysql-member-access-restore.php
```

Die Wartung ergänzt ab MySQL 8.0.23 die Indizes `applications_club_status_date`
und `member_welcome_queue` mit unsichtbaren, virtuell berechneten Spalten.
Die Antragsübersicht lädt den Versandstand nur für die sechs sichtbaren
Anträge. Die genaue Trefferzahl und die Freitextsuche bleiben abhängig von
der Anzahl der passenden Anträge im Verein.

Die drei Arbeitsschritte prüfen pro Verein jeweils bis zu 20 Aufträge.
Eine ausstehende Bereinigung des Zugangs verhindert den Rechnungsversand
nicht. Bei einer gesperrten Rechnung bleibt der Auftrag für den nächsten
Durchlauf offen. Vor der Übergabe prüft DVM den aktuellen Zahlungsstand,
die E-Mail-Adresse und die gespeicherte PDF-Fassung. Bei einem Prüffehler
bleiben automatischer Versand und Mahnung gesperrt. Bei einem unklaren
Versandergebnis muss zuerst geklärt werden, ob die Mail zugestellt wurde.

Der Paralleltest verwendet getrennte MySQL-Verbindungen und lokale
Testfunktionen für die Mailübergabe. Er prüft gesperrte, bezahlte und
stornierte Forderungen, geänderte Empfänger, eine beschädigte Dateifassung
und den zweiten Versandversuch während der ersten Übergabe.

Mit vorhandenem Versandindex überspringt die Auftragsauswahl im
Autocommit-Modus gesperrte Zeilen mittels `SKIP LOCKED`. Die Sperren
dieser Auswahl enden mit der SQL-Anweisung. Vor dem Versand werden
Empfänger und Status erneut geprüft. Bei unterbrochener Indexpflege
bleibt die bisherige Auswahl verfügbar.

Der Test `native-member-access-queue` sperrt nacheinander jeweils
20 Profile, Mitgliedschaften, Anträge, Zugangsaufträge und Versandzeilen.
Er prüft die nächsten freien Aufträge, die ursprüngliche Reihenfolge
nach Freigabe und einen zweiten Verein mit gleicher Kennung.

Nach dem bestätigten Versand bereinigt der native Dienst bis zu 20
verschlüsselte Einladungskopien in einer gemeinsamen MySQL-Anweisung.
Die Löschung der Kopie und der Vermerk am zugehörigen Antrag erfolgen
gemeinsam. Vorhandene Konten und bereits verschickte Einladungslinks
bleiben gültig. Neue oder ungeklärte Zugangsaufträge behalten ihre Kopie.

`native-membership-preflight` prüft die Anzahl der Schreibzugriffe,
parallele Sperren, eine von MySQL abgewiesene Zeile und eine verlorene
Bestätigung nach erfolgreicher Änderung. Bei einer abgewiesenen Zeile
werden die Aufträge einzeln geprüft. Die Bereinigung versendet keine Mail.

### Paralleler Versand von Beitragsrechnungen und Erinnerungen

```sh
bash tools/ci/local-native.sh --core native-contribution-run-interface native-contribution-delivery-interface
bash tools/tests/run-mysql.sh contribution-reminders.php
```

Der Dienst berücksichtigt pro verantwortlicher Person bis zu 80 fällige,
freigegebene Aufträge und beginnt höchstens 20 Versandversuche pro Lauf.
Manuelle Freigaben haben Vorrang. Die Auswahl hält keine Sperren über den
Stapel. Ein gesperrter Auftrag bleibt beim nächsten Lauf an der Reihe.
Eine zwischenzeitlich erneuerte Freigabe erfordert eine neue Auswahl.

Der erste Schritt prüft das PDF in MySQL und reserviert den Auftrag.
Vor der Übergabe prüft DVM Rechte, Empfänger, Zahlung, Ordnerzugriff,
Dateifassung und gespeicherte Rechnungsdaten erneut. Erst jetzt überträgt
MySQL die PDF-Datei an PHP. Bei einer Teilzahlung enthält die Erinnerung
den Restbetrag und keinen Anhang mit dem vollen Betrag.

Die Tests verwenden unabhängige MySQL-Verbindungen und lokale
Testfunktionen für die Übergabe. Sie prüfen auch eine gesperrte
Ergebniszeile nach der Übergabe. In diesem Fall bleibt der Versandversuch
gespeichert. Vor einer erneuten Freigabe muss der Verein den tatsächlichen
Versand klären. Der Dienst wiederholt diese Nachricht nicht automatisch.
Ein weiterer Test simuliert einen veralteten und einen erneuerten
Kontenabruf sowie den Widerruf der Freigabe mit lokalen FinTS-Testdaten.
Bei unlesbaren Rechnungsdaten erwartet der Test einen Hinweis zur manuellen
Prüfung und die erfolgreiche Übergabe der nächsten intakten Nachricht. Er
fügt dazu in der Testdatenbank eine neue fehlerhafte Fassung hinzu. Die
ursprüngliche Dokumentfassung bleibt unverändert.

### Tägliche Beitragsautomatik

`bash tools/ci/local-native.sh --core native-original-jobs` prüft den
Tageslauf mit simuliertem FinTS-Abruf. Die Datenbank grenzt die Auswahl
auf fällige offene Beiträge ein. Vor dem Einreihen eines Auftrags prüft
der Dienst den aktuellen Zahlungsstand, den Empfänger, das Original und
die Freigabe beim zugehörigen Verein erneut.

Der Test sperrt eine bezahlte und eine offene Forderung über eine zweite
MySQL-Verbindung. Die bezahlte Forderung bleibt außen vor. Die offenen
Aufträge ohne Sperre laufen weiter. Der Tagesstatus `retry` lässt einen
weiteren Lauf am selben Tag zu. Nach der Freigabe darf nur der zuvor
gesperrte Auftrag hinzukommen. Der nächste Lauf prüft den Abschluss und
versendet nichts doppelt. Der Jahreslauf am 1. Januar und die manuelle
Vorschau haben weiterhin eigene Prüfungen.

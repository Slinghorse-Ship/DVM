# DVM – DeinVereinsManager

DVM ist eine selbst gehostete Webanwendung für die Vereinsarbeit. Vorstand und
Helfer verwalten Mitglieder, Beiträge, Rechnungen, Termine, Dokumente und die
Vereinswebsite über einen gemeinsamen Zugang. Berechtigungen bestimmen, wer
welche Daten sehen, bearbeiten, freigeben oder versenden darf.

Die Anwendung läuft auf der eigenen Domain mit PHP und MySQL. Name, Logo,
Absender, Briefpapier und Website-Gestaltung werden für den jeweiligen Verein
eingerichtet. Die Bedienung erfolgt im Browser auf PC, Tablet oder Smartphone.

## Was der Vereinsmanager kann

| Bereich | Aufgaben im Vereinsalltag |
|---|---|
| Mitglieder und Kontakte | Einzel- und Familienmitgliedschaften, Mitgliedsanträge mit E-Mail-Bestätigung, eigene Zusatzfelder, Mitgliedsausweise, Geburtstage sowie Excel-Import und -Export. |
| Beiträge und Rechnungen | Tarife und Beitragsforderungen verwalten, Rechnungen prüfen und erstellen, private Vorleistungen erstatten, Belege zuordnen und Spendenbescheinigungen vorbereiten. Beitragsmails werden bewusst zum Versand ausgewählt. |
| Bank und Kasse | Bankumsätze abrufen und zuordnen, Handkassen führen und Überweisungen über FinTS bearbeiten. Normale und Echtzeitüberweisungen hängen von Bank und TAN-Verfahren ab. Der Zahlungsstand folgt den tatsächlich zugeordneten Umsätzen. |
| Veranstaltungen und Tickets | Öffentliche Veranstaltungen, Ticketangebote, Bestellungen, Gutscheine und Einlass verwalten. Pro Veranstaltung sind mehrere benannte Kassen mit eigenen Salden und Abschlüssen möglich. |
| Vereinskalender | Termine, Vorstandssitzungen, Mitgliederversammlungen und Veranstaltungen überblicken; Beteiligte einladen und Rückmeldungen verfolgen. Veröffentlichungspläne stehen im eigenen Social-Kalender. |
| Dokumente und Berichte | Dateien, Vorlagen, Briefpapier, Tätigkeitsberichte und Gefährdungsbeurteilungen mit Risikomatrix bearbeiten. Freigaben und frühere Fassungen bleiben nachvollziehbar. |
| Inventar und Ausleihe | Gegenstände, Standorte, Bestände, Reservierungen, Ausgaben und Rückgaben führen; Anschaffungen mit ihren Belegen verbinden. |
| E-Mails, Newsletter und Presse | Gemeinsame Postfächer mit HTML-Anzeige, Anhängen, Suche und Antwortverlauf nutzen. Newsletter und Pressemitteilungen mit Vorlagen, Bildern, Veranstaltungsbausteinen und direkter Vorschau gestalten. |
| Social Hub | Facebook- und Instagram-Inhalte vorbereiten, gestalten und planen; Beiträge, Storys und Reels im Kalender öffnen. Das Bildstudio bietet Fotos, Texte, Ebenen und Tageshinweise. Die Veröffentlichung verwendet die eingerichteten Konten und Freigaberegeln. |
| Vereinswebsite | Seiten, Aktuelles, Fotogalerien und Veranstaltungsprogramm im Manager pflegen. Vier allgemeine Website-Vorlagen und eine Livevorschau helfen bei der Gestaltung. |
| Zusammenarbeit | Rollen und Zugriffsrechte, Vereinschat, Anhänge, Umfragen und Benachrichtigungen für die gemeinsame Arbeit verwenden. |
| Buchhaltung und Jahresabschluss | SKR42, EÜR, Bilanzjournal, GuV, Anlagen, Abschlussunterlagen, DATEV-Exporte und E-Bilanz-Vorbereitung unterstützen. |

**Video ist experimentell.** Vorlagenanimationen und lokale Video-/Reelerstellung
sind vorhanden. Verfügbare Formate und Funktionen hängen von Browser,
Serverlaufzeit und Hostingrechten ab; vor dem Einsatz auf der eigenen
Installation prüfen.

**Stand der E-Bilanz-Sonderfälle:** Die Rücklagenprüfung wurde erweitert:
getrennte Zwei- und Vierjahresfristen, Jahresfortschreibung der Ursprungsrücklage
und die Anwendbarkeitsprüfung neuer GmbH-Anteilskäufe nach einer Einbringung
sind umgesetzt. Die vollständige steuerliche Überleitung dieser Sonderfälle
in den E-Bilanz-Export ist noch nicht abgeschlossen. Beträge ungleich null auf den
SKR42-Sonderkonten **72500** und **72550** bleiben deshalb gesperrt, auch bei
manueller Taxonomiezuordnung. Das ist keine allgemeine Sperre der Bilanzfunktionen.
[Unterstützte Fälle, Jahrespakete und Freigaben](docs/EBILANZ-UMGEBUNGEN.md).

## Installation auf eigenem Webspace

Der normale Installationsweg ist ein Upload-Paket mit anschließendem
Browser-Assistenten. Ein Betreuer erstellt das Paket einmal aus dem Repository;
auf dem Webspace wird die Einrichtung im Browser durchgeführt.

### 1. Hosting vorbereiten

Benötigt werden:

- eine eigene HTTPS-Domain und **PHP ab 8.3**;
- eine **neue, leere MySQL-Datenbank ab 8.0.16** mit Rechten für Tabellen,
  Indizes und Trigger;
- PHP-Erweiterungen `pdo_mysql`, `curl`, `mbstring`, `openssl`, `sodium`, `gd`,
  `intl`, `dom`, `xmlreader`, `xmlwriter`, `zip`, `zlib` und `fileinfo`;
- privater Dateispeicher außerhalb des öffentlich erreichbaren Domainordners;
- für automatische Aufgaben einen PHP-Zeitplan beim Hoster, etwa in Plesk
  oder cPanel.

Die [Hosting-Anleitung](docs/WEBSPACE-INSTALLATION.md) beschreibt Webserver,
Dateirechte und die Prüfung der Voraussetzungen. MySQL ist die unterstützte
Datenbank; MariaDB gehört nicht zum geprüften Installationsweg.

### 2. Upload-Paket erstellen

Unter [Releases](https://github.com/Slinghorse-Ship/DVM/releases) beim gewünschten
Versionsstand **Source code (zip)** herunterladen und entpacken. Dieses automatisch
erzeugte GitHub-Archiv enthält den vollständigen Quellstand einschließlich der
mitgelieferten Laufzeitpakete. Auf einem Rechner mit PHP im entpackten Projektordner ausführen:

```sh
php distribution/build-webspace.php --target=/ABSOLUTER/PFAD/dvm-upload
```

Den Beispielpfad durch ein neues, leeres Ziel **außerhalb des Repositorys**
ersetzen; sein übergeordneter Ordner muss vorhanden sein. Das Ergebnis enthält
`app/`, `private/`, `web/` und `SETUP-KEY.txt`. Die benötigten PHP-Bibliotheken
sind enthalten. Der Hoster benötigt dafür weder Composer noch Docker oder SSH.

### 3. Hochladen und im Browser einrichten

1. `app/`, `private/` und `web/` als benachbarte Verzeichnisse hochladen.
2. Den öffentlichen Domainordner auf `web/` legen. Bei einem vorgegebenen
   Ordnernamen wie `httpdocs` kann `web/` entsprechend heißen; `app/` und
   `private/` bleiben außerhalb. `SETUP-KEY.txt` lokal aufbewahren.
3. `https://DEINE-DOMAIN/setup/` öffnen. Einrichtungsschlüssel aus
   `SETUP-KEY.txt`, Datenbankzugang, Vereinsdaten und Administratorkonto eintragen.
4. Die Prüfung und Einrichtung abschließen. Der Assistent richtet alle nötigen
   Datenbankstände automatisch ein. Danach unter `/login/` anmelden und
   `web/setup/` sowie die lokale Schlüsseldatei entfernen.
5. Im Manager Vereinsdaten, Rollen und benötigte Verbindungen einrichten.
   Die angezeigten [Hosting-Zeitpläne](docs/HOSTING-ZEITPLAENE.md) beim Hoster
   übernehmen und ihre tatsächlichen Läufe prüfen.

Eine neue Installation legt keine Demomitglieder oder fremden Betriebsdaten an.
Eine vorhandene DVM-Installation wird über den
[Paketupgrade-Assistenten](docs/PAKET-UPGRADE.md) aktualisiert.

### API-Schlüssel und Herstellerkennungen

Die Grundinstallation benötigt keine API-Schlüssel externer Anbieter. Für
Zusatzfunktionen werden eigene Zugänge eingerichtet:

| Zusatzfunktion | Benötigter Zugang |
|---|---|
| E-Mail und gemeinsame Postfächer | SMTP-/IMAP-Server, Benutzer und Passwort beziehungsweise App-Passwort. |
| FinTS-Banking | Registrierte 25-stellige Produkt-ID, Produktversion, Bankendpunkt/BLZ sowie eigener Bankzugang und TAN-Verfahren. |
| ELSTER/ERiC | Fünfstellige Hersteller-ID, passende private ERiC-/Jahrespakete und für die Abgabe eigenes Zertifikat mit Passwort. |
| Facebook/Instagram | Seiten-/Profikonto-IDs, API-Version und berechtigter Zugangstoken; optional App-Secret und Verifikationstoken für Webhooks. |
| Eventbrite | API-Token und Organisations-ID. |
| Karten-/Onlinezahlungen | Eigene SumUp-, Stripe- oder PayPal-Zugänge; je nach Anbieter zusätzlich Leser-/Webhook-Angaben. |
| Browser-Push | Lokales VAPID-Schlüsselpaar und persönliche Browsererlaubnis. |
| Wallet-Mitgliedsausweise | Eigene Apple-Pass-Zertifikate oder Google-Wallet-Aussteller-/Dienstkontodaten. |

**FinTS-Produkt-ID und ELSTER-Hersteller-ID sind unterschiedliche Kennungen.**
Wer sie beschafft, welche Felder gebraucht werden und wo die offiziellen
Registrierungen stehen, erklärt die
[Übersicht zu Verbindungen und Zugangsdaten](docs/VERBINDUNGEN-UND-ZUGANGSDATEN.md).
Tatsächliche Schlüssel und Passwörter bleiben außerhalb Git und des öffentlichen
Webbereichs.

### 4. OCR, XRechnung und ERiC bei Bedarf ergänzen

Diese drei Funktionen haben unterschiedliche Aufgaben. Die normale
Grundinstallation aktiviert sie nicht automatisch. Der Quellstand auf `main`
enthält die ELSTER-Anbindung ohne die ERiC-Bibliotheken. Für ELSTER das
vollständige Release [DVM-2026.12.23.2.zip](https://github.com/Slinghorse-Ship/DVM/releases/download/v2026.12.23.2/DVM-2026.12.23.2.zip) verwenden.

| Funktion | Einrichtung |
|---|---|
| **OCR** liest Text aus Fotos und gescannten Rechnungen. | Für eine neue Installation das Upload-Paket mit `--with-ocr` bauen und OCR im Assistenten auswählen. Erforderlich sind Linux x86_64, PHP-Prozessfunktionen sowie Landlock ABI 6 und seccomp. |
| **XRechnung/KoSIT** prüft strukturierte XML-Rechnungen nach den mitgelieferten Regeln. | Die Gruppe `kosit` vorbereiten, die mitgelieferte Java-Laufzeit und KoSIT privat konfigurieren und `VEREIN_KOSIT_RUNTIME` setzen. XML-Rechnungen brauchen keine OCR. |
| **ELSTER/ERiC** ergänzt die amtliche Steuerprüfung und den gesondert freizugebenden Übermittlungsweg. | Die Gruppe `eric` vorbereiten; eigene gültige Hersteller-ID, Formularkatalog, private Konfiguration und gegebenenfalls eigenes Zertifikat einrichten. Vertragsinformationen und aktuelle Mindestversion vor Nutzung prüfen. |

Das OCR-Paket für eine **neue** Installation wird so erstellt:

```sh
php distribution/build-webspace.php --target=/ABSOLUTER/NEUER/PFAD/dvm-upload --with-ocr
```

Für die getrennte Ergänzung vorhandene Offline-Pakete außerhalb des Webroots vorbereiten:

```sh
php distribution/prepare-runtimes.php --target=/PRIVAT/NEUE-DVM-ZUSATZLAUFZEITEN --components=ocr,kosit
```

Für ELSTER im entpackten Release zusätzlich die Gruppe `eric` auswählen. Der zweite Befehl entpackt und prüft Dateien;
er aktiviert keine bestehende Installation. Die anschließende Verbindung,
Konfigurationsfelder und Funktionsprüfung stehen gemeinsam in der
[Schrittfolge für OCR, XRechnung/KoSIT und ERiC](docs/ZUSATZLAUFZEITEN.md).
Die Schritte gelten auch für Docker; dort müssen die endgültigen Containerpfade
und Dateirechte verwendet werden. Das Standard-Dockerimage enthält diese drei
Zusatzlaufzeiten nicht.

Mail, Social-Konten und Banking anschließend mit den eigenen
[Zugängen](docs/VERBINDUNGEN-UND-ZUGANGSDATEN.md) einrichten.
[Betrieb und Hintergrundaufgaben](docs/BETRIEB.md) beschreiben den nächsten Schritt.

## Hilfe und technische Dokumentation

**Hilfe** oben rechts öffnet die passende Aufgabenhilfe innerhalb des
Vereinsmanagers und berücksichtigt die eigenen Rechte.

| Thema | Anleitung |
|---|---|
| Installation und Hosting | [PHP-Webspace einrichten](docs/WEBSPACE-INSTALLATION.md), [Docker-Betrieb](docker/dvm/README.md) |
| Paketaufbau und CLI-Einrichtung | [Installationspakete](distribution/README.md) |
| Automatische Aufgaben | [Zeitpläne für Plesk und cPanel](docs/HOSTING-ZEITPLAENE.md) |
| Updates | [Paketupgrade](docs/PAKET-UPGRADE.md) |
| Tägliche Arbeit | [Bedienübersicht](docs/BEDIENUNG.md), [Handbuch](docs/vereinsverwaltung/HANDBUCH.md) |
| OCR, XRechnung und ERiC | [Vorbereiten, verbinden und prüfen](docs/ZUSATZLAUFZEITEN.md) |
| Alle Anleitungen | [Dokumentation](docs/README.md) |
| Mitglieder aus Excel übernehmen | [Vorlage mit Anleitung](docs/vereinsverwaltung/vorlagen/DVM-Mitglieder-Vorlage.xlsx) |
| Aufbau des Quellcodes | [Architektur und Projektstruktur](docs/ARCHITECTURE.md) |

## Lizenz

Der eigene DVM-Code darf kostenlos für den eigenen anerkannt gemeinnützigen
Verein ohne Gewinnerzielungsabsicht genutzt werden. Beiträge, Spenden und
zweckgebundene Veranstaltungseinnahmen sind erlaubt. Gewinnorientierte oder
nicht gemeinnützige Vereine und kommerzielle Weiterverwertung benötigen vorher
eine gesonderte schriftliche Erlaubnis der Rechteinhaber. Drittanbieter behalten
ihre eigenen Lizenzbedingungen.

Maßgeblich sind die [Lizenzbedingungen](LICENSE) und die
[Erläuterung zur Nutzung](docs/LIZENZ.md).

## Entwicklung und lokale Prüfung

Für die dokumentierte Linux-Cloud-Entwicklungsumgebung unter
`/workspace/Kulturhus`:

```sh
bash tools/cloud/bootstrap.sh --setup
```

Bei bereits eingerichteter Umgebung verwenden `--start` und `--check` die
vorhandenen Dienste. Voraussetzungen und Prüfwege stehen in
[Entwicklungsstart](docs/CLOUD-NEUSTART-AUS-GIT.md) und
[lokalen Prüfungen](docs/LOKALE-PRUEFUNGEN-OHNE-GITHUB-CI.md).
Entwicklungsdaten, Schlüssel und Zugangsdaten bleiben außerhalb des Repositorys.

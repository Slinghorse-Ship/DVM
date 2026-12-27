# DVM: Architektur

DVM ist ein Vereinsmanager mit integrierter Website. Produktname, Vereinsdaten,
Domain und Konten sind getrennt. MySQL speichert die gemeinsamen Fachoriginale;
private Schlüssel und Dateien liegen außerhalb des öffentlichen Webroots.

## Anwendung und Daten

`vereinsverwaltung/native/` enthält Anmeldung, Website, Kommunikation, Medien und
Systemverwaltung. `vereinsverwaltung/src/` enthält Mitglieder-, Finanz-, Kalender-,
Dokumenten- und Inventardienste. `native/Integration/ManagerBridge` verbindet die
Konten mit den vorhandenen Vereinsakteuren und ihren aktuellen Rechten.

| Verzeichnis | Aufgabe |
|---|---|
| `vereinsverwaltung/native/` | Anmeldung, CMS, Kommunikation, Anbieterintegration und gemeinsame Managerhülle |
| `vereinsverwaltung/src/` | Fachmodule für Mitglieder, Finanzen, Dokumente, Inventar und Termine |
| `vereinsverwaltung/views/`, `public/` | Ansichten und lokale Browserressourcen |
| `vereinsverwaltung/bin/`, `tools/` | Private Worker sowie Dokument-, Steuer- und Medienwerkzeuge |
| `vereinsverwaltung/resources/` | Vorlagen, Kataloge, Schriften und lizenzierte Laufzeitressourcen |
| `banking/` | FinTS-Adapter und dessen gesperrte Abhängigkeiten |
| `distribution/` | Installer, Upgrade, Wiederherstellung, Paketmanifeste und Offline-Pakete |
| `docker/dvm/` | Docker-Build und Compose für die eigene Installation |
| `native-app/` | Native Mobilanwendungen und Gerätebrücken |
| `tools/ci/`, `vereinsverwaltung/tests/` | Lokale Software-, Browser- und Paketprüfungen |

Native Konten, persönliche Rollen, MFA, Einladungen und Passwort-Reset verwenden
keine zweite Verwaltungsoberfläche. Originalbelege, verschlüsselte Bankdaten,
Einwilligungen und ausgegebene Dokumente behalten ihre ursprünglichen Zuordnungen.
Bestehende interne Kennungen werden bei einer Text- oder Produktbereinigung
nicht umgeschrieben. Neue Installationen erhalten neue eigene Inhalte.

## Gleichzeitige Zugriffe mehrerer Vereine

Der HTTP-Einstieg lädt Fachklassen bei Bedarf über `src/autoload.php`.
Bei einer verschobenen Klasse oder mehreren Klassennamen in einer Datei
muss `src/module-files.json` jeden öffentlichen Namen auflösen können.
Der Paketbau prüft die Pfade und erzeugt daraus `src/compiled-module-files.php`.
In Produktion kann OPcache diese Zuordnung für mehrere Anfragen vorhalten.
Bestehende CLI-Einstiege können weiterhin `src/bootstrap.php` verwenden.

Die Sitzung bestimmt den Akteur. Der Manager ermittelt dessen Verein und
aktuelle Berechtigungen aus der Datenbank. Die gespeicherten nativen Rechte
allein erteilen keinen Zugriff. Für persönliche Seiten prüft
`ManagerBridge::personalAccess()` die eigene Zuordnung. Abweichungen
und unbekannte Aufrufe durchlaufen den vollständigen Abgleich.
Sein Schreibpfad sperrt zuerst den Quelldatensatz des jeweiligen Vereins.
Daten anderer Vereine dürfen weder über eine mitgeschickte Kennung noch
über gemeinsam genutzte Zwischenspeicher in die Antwort gelangen.

### Sitzung, Rechte und Navigation

- Für Kopfzeile und Website-Editor prüft `ManagerBridge::readView()` die
  native Sitzung, Kontozuordnung, Vereinszugehörigkeit und Rolle einmal pro
  Lesevorgang. MySQL hält die gemeinsam gelesenen Berechtigungszeilen mit
  `FOR SHARE` bis zum Ende der schreibgeschützten Transaktion. Auch bei
  Fehlern verwirft der Manager das Ergebnis. Eigene Prüfungen anderer
  Anmeldeverfahren und laufende Schreibtransaktionen bleiben unabhängig.
- `ManagerPage::supports()` prüft Methode, Ansicht, Untermenü und die
  zulässigen Parameter. Die Liste umfasst den Start ohne Parameter sowie
  ausgewählte GET- und HEAD-Aufrufe der Fachbereiche und der Website-Redaktion.
  POST, Dateiabrufe, fremde Profile, JSON-Endpunkte und unbekannte Parameter
  behalten ihre eigenen Prüfungen.
- `ManagerBridge::bindPage()` prüft Sitzung, Konto, Rolle, Verein, Amt
  und Schemaversion. Derselbe SELECT liefert die Kontoeinstellungen mit
  Versionsstand, beide Quellen für Vereinsangaben und die Sprachwahl.
  Die Buchwertansicht nutzt die bereits gelesene Steuereinstellung nur
  innerhalb der geprüften Seite. Fehlt sie in der Abfrage, etwa bei reiner
  Identitätsprüfung, liest der Manager sie für den aktuellen Verein separat.
  `ManagerPageSettings::projection()` liefert höchstens eine Zeile pro
  Sitzung. Die Lesesperren für die Identität beziehen sich auf die
  äußere Abfrage. Eine Liste mit mehreren Einträgen vervielfacht die
  Sitzungsdaten dadurch nicht.
- Für die Modulprüfung löst MySQL beim Vorbereiten der Seitenabfrage
  die Tabellennamen aus `NavigationFacts::MODULE_TABLES` auf. Die
  Bedingung `WHERE FALSE` schließt das Lesen von Modulzeilen aus.
  Fehlt eine optionale Tabelle oder ihr Leserecht, prüft der Manager
  die verfügbaren Module über `information_schema.tables` und lädt
  die Anzeigeeinstellungen separat. Die Sitzung und die Rechte werden
  auch dabei vollständig geprüft. Der nächste Seitenaufruf erkennt
  eine inzwischen abgeschlossene Installation.
- Beim Aufbau der Seite verwenden die Bootstrap- und Modulvorlagen
  dieselben Dateiversionen wie die Navigation. Der Paketbau erzeugt aus
  den freigegebenen Dateinamen und `src/Web/asset-versions.json` das
  Verzeichnis `src/Web/compiled-manager-assets.php`. Es enthält die
  öffentlichen Dateieinträge und deren JSON für den nativen Manager.
  Identität, erlaubte Ansichten und Menüziele ermittelt jede Anfrage selbst.
  Bei unveränderten deutschen Standardtexten entfallen die Übersetzungen
  der Menü- und Suchtexte. Andere Sprachen und eigene Beschriftungen
  werden weiterhin auf die zugelassenen Ziele angewendet.
- `ManagerPage::directory()` erkennt unterstützte Anfragen für Chat,
  Kontoeinstellungen und Rollenverwaltung. In derselben Lesetransaktion
  vergleicht `verifiedDirectory()` die nativen Konten und Rechte mit den
  Quelldaten des Vereins. Dafür genügen zwei weitere SELECTs. Die Menge
  der geprüften Daten wächst mit der Zahl der Konten. Bei Abweichungen
  endet die Lesetransaktion vor dem regulären Abgleich.
- `ManagerPageSettings::load()` bereitet die Anzeige auf. Der Sprachkatalog
  ist an das konkrete Zugriffsobjekt gebunden. Vereinsangaben und
  Vorlagenregeln sind nach Verein getrennt. Die aufbereiteten Daten gelten
  nur für die aktuelle Lesetransaktion. Nach Commit oder Rollback liest
  der nächste Aufruf seine Daten erneut. Wiederverwendet werden nur die
  fest im Programm hinterlegten deutschen Texte. Sprachwahl und eigene
  Übersetzungen stammen aus der jeweiligen Vereins- und Kontokonfiguration.
- Jeder Fachbereich lädt danach seine eigenen Daten. Das Dashboard prüft
  die Einrichtung anhand von Versionsnummern und Existenzprüfungen in einer
  Abfrage. Dafür werden keine vollständigen Listen von Tarifen oder
  Beitragszuordnungen geladen. Beim Mitgliederausweis bleibt die Wartezeit
  auf gesperrte Daten begrenzt. Ausstellen, Sperren und Herunterladen
  verwenden weiterhin die eigenständigen Kontrollen.
- `tests/native-appearance.php` vergleicht Menü, Sprache, Vereinsangaben,
  Ansichtsformular und Einrichtungsstatus mit den direkten Prüfungen für
  vier Rollen. Der Test prüft auch die Abfragezahl, den Sitzungsentzug
  und die Abgrenzung zu schreibenden Aufrufen.
- Während `Permissions::navigationRead()` gelten die Menüentscheidungen
  nur innerhalb eines Menüaufbaus und getrennt je Verbindung und Akteur.
  Das Amt ist zusätzlich an den Verein gebunden. Direkte Aufrufe und
  Änderungen prüfen die Berechtigung erneut. Die Sichtbarkeit eines
  Menüeintrags berechtigt zu keiner Aktion.
- Für persönliche Unterschriften und Prüfungen fragt der Manager gezielt
  das angemeldete Konto ab. Nur die Personenwahl benötigt das Verzeichnis.
  `tests/manager-read-budget.php` prüft die Abfragezahl mit zusätzlichen
  Konten. `tests/native-appearance.php` prüft Abmeldung und Fehlerfälle.

#### Bankdaten im Mitgliederportal

In der schreibgeschützten Ansicht prüft der Manager das Konto und die
Berechtigung zur Mitgliederauswahl. Ein SELECT zählt die Treffer. Ein zweiter
begrenzt die Auswahl auf sechs aktuelle Mitglieder und verknüpft erst danach
deren Bankdatensätze über Verein und Kontakt. Die Detailansicht lädt Name,
Bankdatensatz und Mandatsbedingungen des Vereins in einer Abfrage.
`MemberBankVault` gibt nur maskierte Bankangaben an die Seite zurück.
Die ausgewählten Bankdatensätze bleiben bis zum Ende der Lesetransaktion
mit `FOR SHARE OF b NOWAIT` geschützt. Der erste Indexzugriff prüft, welche
Datensätze im Lesestand vorhanden sind. Erst der zweite sperrt diese Zeilen.
So können andere Vereine auch bei leerer Tabelle ihre erste Bankverbindung
speichern. Beim Schreiben gilt weiter die Versionsprüfung. Für Änderungen und die vollständige
Anzeige bleibt die separate Bestätigung erforderlich.

#### Mitgliederliste mit zwei SELECTs

Bei GET und HEAD für die reguläre Mitgliederliste mit aktuellem MySQL-Schema,
synchroner Kontozuordnung und leerer Bankwarteschlange liest der native
Manager die Seite in einer gemeinsamen Transaktion.

1. `ManagerBridge::bindPage()` prüft die Identität und liefert Rechte und
   Anzeigeeinstellungen. Menü und Untermenüs verwenden die im Code
   definierten Einträge und diese Rechte ohne eigene Abfrage. Die Navigation
   übernimmt dabei den aktiven Akteur und den Anmeldenamen aus den bereits
   gesperrten Zeilen der Sitzung. Ohne gebundene Sitzung ermittelt sie den
   Akteur und die Kontozuordnung weiterhin für den angegebenen Verein.
2. `Registry::contactPage()` ermittelt die Trefferzahl und die gewünschte
   Seite zum Stichtag. Bei entsprechender Berechtigung enthält das Ergebnis
   auch die Beitragsdaten der sichtbaren Personen für das gewählte Jahr.
   Historische Zuordnungen bleiben bei einem Wiedereintritt erhalten.

Bei vereinsweiter Sortierung nach Name oder Geburtstag ohne Suche,
Statusfilter oder Stichtag ermittelt MySQL für „Aktuelle Mitglieder“ und
„Alle Mitglieder“ den letzten Zeitraum je Person in einem Durchgang.
Bei gleichem Eintrittsdatum entscheidet die größere Kennung. Der Status
des letzten Zeitraums bestimmt, ob die Person aktuell Mitglied ist.
Bei „Alle Kontakte“ genügt die Auswahl der sichtbaren Kontakte, bevor
MySQL deren Mitgliedszeiträume liest.

Die erste Seite verwendet dieselben Schlüssel für die Trefferzahl und
die sortierte Auswahl. Nur die sichtbaren Personen benötigen vollständige
Profile und Beitragsdaten. Weitere Seiten behalten die Begrenzung auf
die letzte verfügbare Seite. Bei einer leeren Seite bleiben die bestätigten
Beiträge ehemaliger Mitglieder für das gewählte Jahr abrufbar. Für
persönliche Zugänge gilt weiterhin die eigene Kontaktkennung.

Bei angeforderten gespeicherten Listen mit Schreibrecht oder einem Hinweis
auf offene FinTS-Freigaben mit Finanzschreibrecht lädt der Manager die
erlaubten Zusatzdaten in einem gemeinsamen weiteren SELECT. Ein Hinweis
aus dem jeweils letzten Banklauf allein erteilt keine Berechtigung.

Gezählt werden die an MySQL gesendeten SELECT-Anweisungen. Eine Anweisung
kann mehrere Tabellen und Unterabfragen enthalten. Transaktionssteuerung
und die mögliche Verlängerung einer gleitenden Sitzung zählen gesondert.
Abweichende Kontozuordnungen, fehlende Tabellen und andere Ansichten
können weitere Prüfungen und Abfragen auslösen.
`tests/native-appearance.php` prüft die Abfragezahl und den Sitzungsentzug,
`tests/past-dues.php` die historischen Beiträge und leere Ergebnisse.

#### Datenumfang je Ansicht

- Die Startseite, die normale Mitgliederliste, der Rechnungseingang, die
  Beleglisten und die Beitragsprüfung laden bei bestätigten GET- und
  HEAD-Aufrufen nur die benötigten Teile der Anfrageverarbeitung.
  Im Rechnungseingang bleiben die Prüfung von Dokument und E-Mail sowie
  die Fehlerseiten für fehlende oder unzulässige Quellen aktiv.
  Die Anwendung prüft Sitzung, Verein und Zugriffsrechte bei jedem Aufruf.
  Nach Übernahme des einmaligen Hinweises und Prüfung der gewählten Ansicht
  gibt sie die PHP-Sitzungsdatei vor dem Laden der Übersichten frei. Andere
  Tabs können die Sitzung dann öffnen. Die Lesetransaktion für die Rechte
  bleibt davon unabhängig. Schreibvorgänge, Downloads, gespeicherte Listen und
  Geburtstagslisten durchlaufen weiterhin ihre bisherigen Prüfungen.
- Beim Öffnen eines einzelnen Belegs aus der Beleg- oder Beitragsliste
  bleibt die PHP-Sitzung für Zahlungsformulare verfügbar. Auch nach dem
  Speichern nutzt der Manager diese Ansicht und zeigt die übersetzte
  Bestätigung einmal an. Nur bei einem ausgewählten Kontoumsatz öffnet
  er direkt die Zuordnung mit Umsatzkennung und Konto.
  Bei Einnahmen, Spenden und Beiträgen bereitet der Manager die Ansicht
  aus dem Lesestand der Seite vor. Vor der Ausgabe liest er das Original
  samt Zahlungen mit einer Lesesperre. Bei einer Abweichung oder einer
  konkurrierenden Sperre verwirft er die vorbereiteten Inhalte und bietet
  eine erneute Prüfung an.
  Die Vorschau ermittelt je Beleg, ob Zahlungszuordnungen,
  Positionsänderungen oder Dokumentverknüpfungen existieren. Nur innerhalb
  derselben geprüften Lesetransaktion kann sie leere Bereiche überspringen.
  Auch gelöste Zuordnungen zählen zur Historie. Der Dokumentzugriff prüft
  weiterhin Quelle, Pfad und Berechtigung.
  Bei Ausgaben prüft dieselbe Abfrage über Verein und Beleg, ob es einen
  Lieferantenkontakt, eine Veranstaltung, Inventarverknüpfungen oder eine
  Freigabeentscheidung gibt. Die Belegansicht und die Inventarvorschläge
  teilen sich die geprüfte Dokumentliste für denselben Nutzer und Verein.
  Die Vorschau prüft je Datei, ob eine Originalmail vorliegt. Nur wenn alle
  zugehörigen Dokumente lesbar sind, kann sie diese Information für die
  Mailanzeige nutzen. Der Abruf einer Mail prüft weiterhin ihre Prüfsumme
  und alle Anhänge. Die Zahlungsprüfung liest die Mailzuordnungen und die
  jüngste Entscheidung erneut unter Sperre.
  Bei der abschließenden Prüfung eines einzelnen Belegs liest der Manager
  Original, Gegenbuchungen, Zahlungen und das Vorliegen von Centnachweisen
  gemeinsam. Jede Teilabfrage setzt ihre eigene Lesesperre mit NOWAIT.
  Die Indizes für Verein und Beleg begrenzen den Zugriff auf die zugehörigen
  Zahlungen. Liegen Centnachweise vor, prüft der Manager zusätzlich alle
  ursprünglichen Zuordnungen und Teilrückzahlungen im Detail.
  Bei Ausgaben aus der Belegliste baut der Manager zunächst die Anzeige
  samt Positionsdaten und Dokumenten auf. Die Anzeige liest die geprüften
  Artikeldetails einmal pro Beleg. Vor der Zahlung prüft der Manager die
  Details erneut unter Sperre. Bekannte Ordnerkennungen dienen allein der
  gebündelten Abfrage über den Primärschlüssel aus Verein und Ordner.
  Die aktuellen gesperrten Zeilen bestimmen den Pfad
  und die Rechte. Neue übergeordnete Ordner lädt und sperrt er nach.
  Gibt es keine private Vorleistung,
  prüft er den Anspruch und dessen Verlauf über die jeweiligen Schlüssel.
  Bestehende Ansprüche behalten die Prüfung von Mitglied und Original unter
  Sperre. Vor dem Zahlungsformular liest der Manager das gesperrte Original
  und vergleicht die aktuelle Freigabe einschließlich Nachweisen, Dateistand
  und Leseberechtigung mit der angezeigten Prüfung. Bei Abweichung verwirft
  er die Anzeige. Ein neuer Abruf lädt den aktuellen Stand. Manuell geöffnete
  Überweisungen, gespeicherte Aufträge und Schreibvorgänge behalten ihre
  eigenen Prüfungen.
- Die Rechnungsansicht prüft die Links zur Inventaranlage für bis zu
  50 Positionen gemeinsam. Nur bei unveränderter Kontierung ohne vorherige
  Revision dürfen die aktuellen Positionsbezeichnungen als Original dienen.
  Je 100 zugängliche Originale vergleicht der Manager die Prüfsummen der
  exakten Dateiversionen und liest belegte Positionen einschließlich
  Sammelzuordnungen. Bereits verwendete Anfrageschlüssel schließen weitere
  Neuanlagen aus. Beim Öffnen und Speichern des Inventarentwurfs prüft
  der Manager die gewählte Position, Rechte und Originale erneut.
- Bei Teilzahlungen prüft die Belegansicht die Banknachweise für bis zu
  200 verschiedene Umsätze gemeinsam. Für vollständig bezahlte Belege
  ermittelt sie den noch verfügbaren Betrag je Umsatz. Nur bei einem
  Überschuss prüft sie auch die weiteren zugeordneten Belege über den
  Index aus Verein und Umsatz. Ein einziger offener Beleg schließt eine
  Rückzahlung des Überschusses aus. Die Liste möglicher Gegenbuchungen
  verwendet die bereits geprüfte Zahlung aus derselben Ansicht.
  Beim Speichern prüft der Manager die Originale erneut unter Sperre.
- Die Zahlungsansicht prüft das Konto und die aktuellen FinTS-Rechte mit
  einer gemeinsamen Lesesperre. Diese Abfrage ist auch in der schreibgeschützten
  Seitentransaktion zulässig. Eine Kontosperre verhindert die Vorbereitung.
  Die Änderung der Kontoeinstellungen behält ihre exklusive Sperre.
- Für die jüngste Dateifassung liest MySQL den Primärschlüssel aus Verein,
  Dokument und Revision rückwärts bis zum ersten Treffer. Die vollständige
  Sortierung vermeidet bei einer korrelierten Unterabfrage die Sortierung
  der gesamten Versionsgeschichte. Die Suche bleibt auf den Verein und das
  ausgewählte Dokument begrenzt. Die Anzeige verwendet den Lesestand der
  Seite. Bei der Freigabe, bei Bankgebühren, gemeinsamen Gegenbuchungen und
  der Prüfung von Steuerbescheiden sperrt auch die Unterabfrage die aktuelle
  Fassung. Eine zwischenzeitliche Korrektur macht die frühere Freigabe
  ungültig. Dokument und Dateidaten werden gemeinsam gelesen, die Prüfung
  der übergeordneten Ordner bleibt separat. Beim Speichern einer PDF-Rechnung
  prüft der Dublettenschutz unter Sperre, ob eine identische Datei die jüngste
  Fassung eines anderen Belegs ist. Frühere Fassungen blockieren die Erfassung
  nicht.
- Die Ansicht lädt aktive Anhänge über `documents_link_source` in Gruppen
  von höchstens 100 Dokumenten. Sie prüft die Ordnerrechte sowie Papierkorb,
  Vorschau und zugeordnete E-Mails. Die Freigabe berücksichtigt auch
  geschützte Anhänge derselben E-Mail. Gesperrte Originale und gewöhnliche
  Leseergebnisse bleiben getrennt. Wiederverwendbar sind sie nur für
  denselben Verein und Benutzer innerhalb der bestätigten Lesetransaktion.
  Schreibvorgänge prüfen die Originale und Berechtigungen erneut.
  Hat die Freigabe genau einen direkt verknüpften, lesbaren Anhang geprüft,
  kann die Belegseite dessen Zuordnung und Pfad wiederverwenden. Dafür
  müssen Beleg und Datei denselben Ordner und dieselben Zugriffsregeln
  haben. Weitere Dateien derselben E-Mail zählen dabei nicht als direkte
  Zuordnung. Bei mehreren Anhängen bleibt die Sortierung in MySQL.
  Die Anzeige einer privaten Auslage übernimmt die Gutschriftprüfung
  aus der Vorschau. Das Speichern prüft die Gutschrift erneut unter Sperre.
  Die Zahlungsvorschau übernimmt bereits gesperrte Originale der aktuellen
  Prüfung. Fehlende Originale und ihre Ordner prüft sie in Gruppen von
  höchstens 100 Dokumenten erneut unter Sperre. Für eingeschränkte
  Freigaben bleibt die Einzelprüfung mit Zählung unzugänglicher Dateien
  erhalten.
- Der Freigabeverlauf der Belegseite liest Betrag und Anzahl der
  Dateifassungen aus dem jeweiligen gespeicherten Prüfstand in MySQL.
  Das Belegpaket enthält weiterhin alle vollständigen Prüfstände.
  Für die Zahlungsprüfung ermittelt die Seite unter Lesesperre, welche
  Dokumente eine Originalmail haben. Nur dafür lädt sie die Nachrichten
  samt zugehörigen Anhängen und prüft deren Berechtigungen.
- Bei einer neuen Zahlung für heute prüfen Standard- und Echtzeitvorschau
  gemeinsam die Rechnungsfreigabe, das Vereinskonto, den Empfänger und
  bereits laufende Aufträge. Die Abfrage verknüpft Lieferant, aktiven
  Firmenkontakt und Bankverbindung über Verein und Kontakt. Beide
  Zahlungsarten behalten ihre eigenen Prüfsummen. Die Bestätigung prüft
  die ausgewählte Zahlungsart erneut mit den aktuellen Daten unter Sperre.
- Die XML-Vorschau der Belegseite liest die zugänglichen Dateifassungen
  zusammen mit dem neuesten Prüfbericht je Dokument. Die Abfrage verwendet
  Verein, Dokument und Revision aus der geprüften Zuordnung. Die Ansicht
  markiert einen früheren Bericht anhand von Revision und Prüfsumme.
  Eine Gruppe umfasst höchstens 32 XML-Dateien und insgesamt bis zu
  1 MiB Dateidaten. Größere Einzeldateien verarbeitet der Manager separat.
  Prüfberichte über 64 KiB lädt er einzeln über die genaue Berichtskennung.
  Die Vorschau gibt die Ergebnisse in der Reihenfolge der Anhänge aus.
- Bei einer einzelnen Belegansicht verwenden die Abschnitte dieselben
  bereits geprüften Buchungspositionen, Zahlungszuordnungen und Banknachweise
  für die Anzeige. Jede Auswahl behält höchstens ein Ergebnis mit bis zu
  100 Zeilen. Aktuelle Finanzentscheidungen lesen ihre Daten weiterhin mit
  Sperren. Fehlt die Freigabe, unterbleibt die Vorschau eines neuen
  Zahlungsauftrags. Bereits vorbereitete Aufträge bleiben erreichbar.
- Beim ersten Öffnen eines Ausgabenbelegs liest die Auswahl für private
  Auslagen bis zu 21 Mitglieder in Namensreihenfolge. Sie zeigt 20 an
  und nutzt den weiteren Treffer für den Link zur nächsten Seite.
  Bei höchstens 20 Treffern steht die Gesamtzahl bereits fest. In größeren
  Vereinen kann der Nutzer die Gesamtzahl aufrufen. Eine ausdrückliche
  Suche, die Seitenauswahl und die Berichtigung eines bestehenden Falls
  liefern weiterhin die genaue Trefferzahl. Die Mitgliedersuche und die
  Suche nach passenden Zahlungen bleiben beim Lesen des jeweiligen Belegs
  in derselben geschützten Seitenansicht. Die Formulare prüfen Suchbegriff
  und Seitenzahl. Speichervorgänge laufen weiterhin separat.
- Die Belegansicht liest die gespeicherte Lieferantenbezeichnung zusammen
  mit dem aktuellen Firmenkontakt und seinen Bankdaten. Die Verknüpfung
  prüft Verein, Profilzugriff und Archivstatus. Ohne Zugriff bleibt die
  Bezeichnung aus dem Beleg sichtbar. Die Ansicht erhält keine Bankdaten.
- Die einfache Zahlungsansicht liest die Rechnung und die laufenden
  Aufträge in einer Transaktion. Der gesperrte Prüfstand muss mit der
  angezeigten Freigabe übereinstimmen. Nur wenn kein Auftrag offen ist,
  kann die Ansicht neue Zahlungsarten anbieten. Beim Bestätigen prüft der
  Manager Rechte, Quellen, Freigabe und laufende Aufträge erneut.
  Der Manager erkennt optionale Tabellen für Sammelzahlungen, Erstattungen
  und Ausgangsrechnungen zusammen mit den anderen Modulen beim Seitenaufruf.
- Beim ausdrücklichen Aufruf von `view=dashboard` liest die Anmeldung
  das eigene Profil und die aktiven Kandidaten für den ersten Vorsitz
  mit Lesesperren in den jeweiligen SQL-Unterabfragen. Nur die bestätigte
  Sitzung darf diese Angaben bis zum Ende ihrer Lesetransaktion verwenden.
  Gewöhnliche Menühinweise erteilen keine Freigaberechte. Bei mehrdeutigem
  Vorsitz bleibt die Liste der zu prüfenden Berichte gesperrt.
  MySQL liefert die Gesamtzahl, die Zahl der Suchtreffer und höchstens
  fünf Berichte für die Kurzansicht oder 25 für die erweiterte Liste.
- Das Dashboard ermittelt Mitgliederzahlen, Geburtstage und Jubiläen gemeinsam.
  Bei Wiedereintritten zählt der erste Eintritt für das Jubiläum und der
  letzte Zeitraum für den Mitgliedsstatus. Bei nur einem Zeitraum liefert
  die Gruppierung bereits Nummer, Status, Eintrittsgenauigkeit und Ende.
  Nur bei mehreren Zeiträumen liest MySQL die erste und letzte Zeile über
  deren Schlüssel nach. Bei gleichem Eintrittsdatum entscheidet die Kennung.
  Die Abfrage fasst aktive Anmeldungen
  je Verein und Kontakt zusammen, damit mehrere Zugänge einer Person nur
  einmal zählen. In der persönlichen Ansicht bleiben beide Teilabfragen
  auf den eigenen Kontakt beschränkt. Auf einer frisch autorisierten
  Seite liefert MySQL höchstens drei Profile je Liste, auch wenn ein ganzer
  Jahrgang am selben Tag eingetreten ist. Bei gleichem Datum vergleichen
  MySQL und die vollständigen PHP-Listen die Namen als Text in Bytefolge.
  Derselbe SELECT liest die Jubiläumsregeln des Vereins. Gesperrte oder
  beschädigte Regeln betreffen nur die Jubiläen. Mitgliederzahlen und
  Geburtstage bleiben mit einer gesonderten Abfrage verfügbar.
- Interner Kalender und integrierter Website-Kalender liefern jeweils
  höchstens vier kommende oder laufende Termine und ihre Trefferzahl.
  Die Startseite zeigt die ersten vier aus beiden Quellen zusammen.
  Absagen und zurückgezogene Veröffentlichungen zählen nicht mit.
  Wer alle Vereinstermine sehen darf, liest auf
  der schreibgeschützten Managerseite die zuletzt bestätigten Termine.
  Laufende Änderungen an einem Termin blockieren diese Übersicht nicht.
  Beim Zugriff über eine persönliche Einladung prüft die Anwendung die
  aktuelle Zuordnung weiterhin mit einer Lesesperre. Auch die Terminauswahl
  der Gutscheinverwaltung liest bestätigte Daten. Das Öffnen einer Veranstaltung
  prüft den aktuellen Termin und mögliche Absagen erneut unter Sperre.
- Die Finanzübersicht summiert Beträge in Cent bereits in MySQL.
  Auf der schreibgeschützten Startseite liefert eine Abfrage Monatswerte,
  offene Beträge und maximal sechs Konten. Der Bestand berücksichtigt
  alle aktiven Konten des Vereins, auch außerhalb dieser Auswahl. Getrennte
  Ergebniszeilen verhindern eine Vervielfachung der Monatsbeträge je Konto.
  Für die Kontenstände gruppiert die Datenbank die Buchungen des Vereins
  einmal nach Konto. Interne Bewegungen werden je Buchung zusammengefasst.
  Damit zählen beide Seiten einer Umbuchung weiterhin zum Kontostand.
  In der Einnahmen- und Ausgabenübersicht bleibt nur der externe Anteil,
  beispielsweise die Bankgebühr. Aufgehobene Zuordnungen bleiben unberücksichtigt.
  SEPA-Prüfungen laden Originale in Gruppen und prüfen weiterhin jede
  Zuordnung. Für Buchungen bleiben Sperren und Versionsprüfungen aktiv.
- Für die Jahresauswertung lesen Buchungsjournal und Zahlungsdetails die
  Bewegungen gemeinsam. Die getrennte Tagessumme dient weiterhin der
  Abstimmung. Bei offenen Eingangsrechnungen prüft die Kassenprüfung die
  aktuelle Dateirevision, den Erkennungsstand und den Papierkorbstatus
  gemeinsam. Für die Zugriffsprüfung werden nur die benötigten Ordner und
  ihre übergeordneten Ordner geladen. Die Regeln für gemischte Bereiche und
  Aufnahmeanträge gelten auch für die Belegübersicht.
- In der Jahresvorschau bleiben die Abstimmung je Zahlung, die Zuordnung
  von Gegenbuchungen, die Kontensummen und die offenen Prüfungen erhalten.
  Die Ansicht speichert keine zweite Kopie der Journalzeilen. Die Vorschau
  zur Körperschaftsteuer 2025 liest Jahresprofil, Verein, Einstellungen und
  Entwurf zusammen. Bei einer EÜR ohne ausgewählte Anlagen berechnet sie
  nur die angezeigten Werte und prüft auf Sachspenden und Auslagen. Die
  Vorschau liefert keine Freigabe und keinen Hash zum Speichern. Bei
  Anlagen, im Assistenten und vor dem Speichern bleiben die vollständigen
  Prüfungen der Originale und des Pakets aktiv.
- Bei Änderungsanträgen liefert MySQL zwölf Listeneinträge pro Seite und die
  Trefferzahl im selben Lesestand. Nur die Einzelansicht lädt den verschlüsselten
  Antrag. Die Suche prüft jeden sichtbaren Namen pro Kontakt einmal. Ein offener
  eigener Antrag verhindert auch bei aktivem Filter eine zweite Einreichung.
  Das aktuelle Mitgliedsprofil wird nur während des schreibgeschützten
  Seitenaufrufs wiederverwendet.
- Der Kalender prüft Kontakte in Gruppen von bis zu 500 Personen. Er ändert
  nach der Versionsprüfung nur hinzugekommene und entfernte Einladungen.
  Bereits eingegangene Antworten bleiben erhalten.
- Der Chat fragt für die aktuelle Person die Teilnehmer der Unterhaltung
  und die Stummschaltung gemeinsam ab. Eine zusätzliche Nachricht zeigt an,
  ob ein älterer Abschnitt verfügbar ist. Für die 20 sichtbaren Nachrichten
  werden die Umfrageergebnisse gemeinsam ermittelt. Neben den Summen sieht
  das Konto nur seine eigene Stimmabgabe.
- Beim Speichern, Kopieren und Wiederherstellen von Webseiten werden
  Seitenverweise und Originalbilder in Gruppen von höchstens 200 Kennungen
  geprüft. Für die übergeordnete Seite bleibt die Prüfung auf Zyklen aktiv.
- Die Nachrichtenübersicht der Website liest die für die angezeigten
  Artikel benötigten Angaben gemeinsam. Sichtbarkeit, Bearbeitungsrechte
  und Freigabe hängen weiter vom jeweiligen Artikel und Konto ab.
- Bei Bedarf prüfen die Redaktionsseiten die Tabellen für PDF-Anhänge,
  Speichervorgänge, Veranstaltungsentwürfe und entfernte Medien mit
  einem SELECT. Die Prüfung gilt für eine Lesetransaktion. Der nächste
  Aufruf berücksichtigt einen inzwischen geänderten Installationsstand.

### Wahl der Transaktion

- `Transactions::read` eröffnet für eigenständige Manager-Abfragen eine
  schreibgeschützte MySQL-Transaktion. Sitzungs- und Rechteprüfungen bleiben
  aktiv. Die Verlängerung gleitender Sitzungen erfolgt außerhalb der Lesephase.
- Geburtstage und Jubiläen lesen in der schreibgeschützten Manageransicht
  den bestätigten Stand von Kontakten und Mitgliedschaften. Damit verhindert
  eine laufende Profiländerung keinen Aufruf der gesamten Liste. Die Prüfung
  von Zugriff und Jubiläumsregeln behält ihre Sperren. Bei Verwendung in
  einer Schreibtransaktion bleiben auch die Profilzeilen gesperrt.
- `Transactions::rowLocked` setzt für genau eine eigenständige Transaktion
  `READ COMMITTED`. Vor einer Änderung muss der Dienst einen vorhandenen
  Eigentümer sperren oder einen einzelnen Wert über einen eindeutigen Schlüssel
  atomar speichern. Beide Profilformulare sperren den aktiven Akteur und
  seine gegebenenfalls bereits vorhandenen Einstellungen mit einem SELECT.
  Sie prüfen Berechtigung und Versionsstand vor der Änderung. Profil,
  Revision und Protokoll werden gemeinsam geschrieben.
  Ein veraltetes Formular darf keine neuere Änderung überschreiben.
  Bei gespeicherten Mitgliederlisten entscheidet der eindeutige Schlüssel
  aus Verein und Name über gleichzeitige Erstanlagen. Löschen und
  Protokollierung erfolgen gemeinsam für den jeweiligen Verein.
- Beim Bearbeiten einer freien Liste sperrt der Dienst die betreffende
  Liste und prüft das Konto einmal pro Schreibvorgang. Eine Abfrage
  ermittelt die Zeilenzahl und prüft die Vorgangskennung. Auch bei
  2.000 aktiven Zeilen bestätigt der Dienst eine unveränderte Wiederholung,
  während er eine neue Zeile ablehnt.
- Bei Terminantworten sperrt MySQL den Termin mit `FOR SHARE` und ändert
  nur die Teilnahmezeile des angemeldeten Kontakts. Die Antwort und der
  Protokolleintrag gehören zur selben Transaktion. Im Chat sperren Senden,
  Bearbeiten und Abstimmen die betreffende Unterhaltung mit `FOR UPDATE`.
  Änderungen an derselben Unterhaltung werden nacheinander verarbeitet.
- Nach der Anmeldung bindet der Manager seine Verbindung über
  `bindManagerClub` an den serverseitig bestätigten Verein. Eine Verbindung
  kann den Verein während des Aufrufs nicht wechseln. Die CLI-Aufträge für
  Beitragserinnerungen und den FinTS-Abruf verwenden den Verein ihres
  konfigurierten Akteurs. Die Rechteprüfung und die Vereinsfilter jeder
  Fachabfrage bleiben erforderlich.
- Für mehrteilige Schreibvorgänge über `beginTransaction()` und
  `Transactions::run` enthält der MySQL-Sperrschlüssel Datenbank und Verein.
  Die Verbindung nutzt für diesen Vorgang `READ COMMITTED`, damit freie
  Indexbereiche zwischen Vereinen unabhängig bleiben. Im selben Verein
  warten solche Vorgänge aufeinander.
- Beim Zuordnen von Zahlungstags startet der Manager mit `beginRowTransaction()`
  eine Transaktion für den jeweiligen Kontoumsatz. Er prüft die Schreibrechte
  erneut und sperrt den Umsatz sowie die Auswahlversion. Der Umsatz schützt
  auch die erste Zuordnung, für die noch keine Versionszeile existiert.
  Die betroffenen Tags bleiben bis zum Abschluss gegen Umbenennung und
  Deaktivierung geschützt. Nur hinzugefügte und entfernte Verknüpfungen ändern
  sich. Auswahlversion, vollständiger Verlauf und Prüfprotokoll werden gemeinsam
  gespeichert.
- Beim Umbenennen oder Deaktivieren eines Zahlungstags sperrt der Manager
  den jeweiligen Katalogeintrag und prüft seine Version. Der eindeutige
  Index `payment_tag_name` verhindert doppelte Namen innerhalb eines Vereins.
  Nur das Anlegen benötigt eine gemeinsame Prüfung der Grenze von 200 Tags.
  `beginTagCreationTransaction()` reserviert dafür vor dem Zählen eine eigene
  MySQL-Sperre je Datenbank und Verein. Wartet ein Aufruf länger als eine
  Sekunde, erhält er einen wiederholbaren Konflikt. Die Reservierung endet
  mit Commit oder Rollback. Ohne Vereinsbindung bleibt die datenbankweite
  Koordination erhalten. Direkte PDO-Aufrufe ohne Managerverbindung sichern
  die Zählung beim Anlegen über die Vereinszeile ab.
- Ein einfacher Beleg ohne weitere Aktionen verwendet bei bestätigter
  Vereinsbindung `beginReceiptTransaction()`. Er teilt die Wartungssperre
  mit anderen Anfragen und prüft das Finanzrecht in der Transaktion.
  Belege mit Dateianhang, Zuordnung oder weiteren Aktionen behalten die
  gemeinsame Schreibsperre. Beide Wege verwenden denselben internen Zähler.
- Die Zeile `number_counters` mit `kind='entry'` gehört genau einem Verein.
  Sie entsteht beim ersten neuen Beleg in derselben Transaktion. Der Manager
  berücksichtigt die höchste vorhandene Nummer über den eindeutigen Index
  aus Verein und Nummer. Bereits gespeicherte Belege bleiben unverändert.
  Nach dem Sperren prüft er den Formularschlüssel erneut. Bei einem Abbruch
  werden Zähler, sichtbare Nummer, Beleg und Zubehör gemeinsam zurückgesetzt.
  Die Einstellungen zeigen weiterhin nur die konfigurierbaren Nummernkreise.
  Ältere Versionen, die jede Zählerzeile als konfigurierbar behandeln, müssen
  bei einem Rückwechsel den internen Zähler ebenfalls ausblenden.
- Bereits angelegte Profile sperren beim Bearbeiten die Kontaktzeile und
  prüfen die Profilversion sowie die Definition der individuellen Felder.
  Eine unabhängige Rechnung desselben Vereins kann dabei gespeichert werden.
  Das Anlegen einer Mitgliedschaft mit Nummernvergabe bleibt ein gemeinsamer
  Fachvorgang.
- Verbindungen ohne bestätigte Vereinsbindung behalten den bisherigen
  datenbankweiten Schreibschlüssel. Zur Koordination mit gebundenen
  Verbindungen sperren sie in der Transaktion die unveränderte Zeile der
  installierten Version in `schema_migrations` exklusiv. Mehrere Vereine können
  dieselbe Zeile gleichzeitig mit `FOR SHARE` sperren.
  Die Koordination betrifft diese Transaktionsart. Reine Lesevorgänge,
  explizite Zeilensperren, eigene PDO-Verbindungen und direkte
  `START TRANSACTION`-Aufrufe haben jeweils eigene Regeln. Beim Wechsel
  müssen alle PHP-Prozesse und Worker denselben Code verwenden.
- Verschachtelte Aufrufe bleiben in der Transaktion des Aufrufers.
  Wiederholungen nach einem Deadlock sind nur für vollständig zurückgerollte
  Vorgänge ohne externe Nebenwirkungen geeignet.

### Beitragsprüfung und Rechnungslauf

Unter „Beiträge prüfen“ in Bank und Kasse verwendet der Manager für die
Kontoauswahl und den Zahlungsabgleich dieselbe Liste aktiver Konten
innerhalb der bestätigten Lesetransaktion. Wie bei den Filtern für Belege
und Beiträge genügen Kennung, Name und Kontoart. Erst die Kontoübersicht
summiert die Buchungen. Wer nur Finanzleserechte besitzt, gelangt bei
Aufruf der Beitragsprüfung wie bisher zur regulären Bankansicht.
Diese lädt weiterhin die erforderlichen Einstellungen für Zahlungsdienste.
Die Liste kann bis zu 20 zusätzliche Eingänge für den Fall vorhalten,
dass einzelne Treffer nach dem Namens- und Tarifvergleich entfallen.
Bei größeren Verschiebungen liest sie die angezeigten Positionen aus
demselben Datenstand erneut. Die Auswahl eines früheren Beitragszahlers
oder einer Familie bleibt ein Vorschlag. Erst die bestätigte Zuordnung
prüft die Zahlung und die Berechtigungen erneut und schreibt die Buchung.

Die angemeldete Seite prüft die Verfügbarkeit der Tabellen für Bankquellen
und Rückzahlungen von Überbeträgen zusammen mit den übrigen Modulen.
Die Information gilt nur in der laufenden Lesetransaktion. Die nächste
Seite prüft erneut, auch nach einem Update. Ohne diesen Seitenkontext
prüfen die Finanzfunktionen die Tabellen wie bisher separat.

Die Übersicht ermittelt vor dem Blättern nur, ob ein Eingang zum Filter
passt. Bei einem abweichenden Betrag ohne Beitragstext reicht ein ähnlicher
Name dafür nicht aus. Eine bereits teilweise zugeordnete Zahlung bleibt
unter „Alle offenen Eingänge“ auffindbar. Erst für die sichtbaren
Zahlungen bewertet der Manager alle passenden Namen. Er zeigt bis zu
drei Vorschläge je Eingang und liest deren Zahlungsstände je Beitragsjahr
gemeinsam. Bei mehreren Treffern bleibt die Auswahl mehrdeutig.
Das Öffnen einer Zuordnung lädt die vollständige Personenauswahl.

Die Jahresprüfung liest je Verein bis zu 250 Beitragszahler pro Gruppe.
Mitgliedschaften der Familienangehörigen fließen auch dann in die Prüfung
ein, wenn die Personen in unterschiedlichen Gruppen stehen. Der Entwurf
in der Sitzung enthält den angezeigten Plan und seinen Prüfwert. Zur
Freigabe ermittelt der Manager alle Quelldaten erneut und vergleicht den
Prüfwert. Der Beleg zur Freigabe enthält weiterhin die vollständigen Quellen.

Die Vorschau verwendet eine Lesetransaktion. Eine manuelle Freigabe
behält die gemeinsame Schreibtransaktion für Forderungen, Originale,
Protokolle und Versandaufträge. Große manuelle Läufe können dadurch
andere Schreibvorgänge desselben Vereins verzögern.

Bei eigenständiger Rechnungsausgabe gibt der Worker seine Lesesperren
vor dem Rendern frei. Erst in einer neuen Transaktion prüft er Rechte,
Verein, Beitragszahler und Dokumentinhalt erneut. Ändert sich die Grundlage,
verwirft er das berechnete PDF. Unter Linux kann ein Beitragslauf dieselbe
Python-Laufzeit für bis zu 64 aufeinanderfolgende Rechnungen nutzen.
Nach Fehlern endet der Prozess sofort. Andere Läufe verwenden eigene Prozesse.
Für Spendenbescheinigungen bleibt der gesonderte Schreibschutz aktiv.

Die explizite Schemawartung prüft die zusätzlichen Indizes für Freigaben
im Protokoll, Beitragsjahr und Versandtag. Sie ergänzt fehlende Indizes
unter der bestehenden Wartungssperre. Die logische Schemaversion bleibt
gleich. Ältere Datenbanken können die Abfragen auch ohne die Indizes
ausführen. Bei großen Beständen Platz für den Indexaufbau einplanen.

### Bildvorschau der Social-Media-Vorlagen

Die Übersicht lädt den Inhalt von höchstens sechs sichtbaren Vorlagen gemeinsam.
Eine separat ausgewählte Vorlage außerhalb der Seite wird einzeln mit
Leserechten geladen. Vereinsname, Logo-ID und Webadresse werden innerhalb des
Aufrufs wiederverwendet. Der Abruf der Medien prüft weiterhin die Berechtigungen.
Die Vorschau berechnet Zeilenumbrüche und Ausschnitt in Originalgröße und
zeichnet direkt mit 270 oder 540 Pixeln Breite. Die klassische Vereinskarte
benötigt für ihre Fotoeffekte weiterhin die volle Auflösung. Der
Veröffentlichungsweg verwendet immer die volle Auflösung.

### Belege und Bankumsätze

Beim Speichern und Prüfen von Belegpositionen lädt der Manager die
abweichenden Kontoeinstellungen für Verein, Katalogjahr und die verwendeten
Kontonummern gemeinsam. Bei Ausgaben stammen Vorsteuerberechtigung und
Vorgabe aus derselben Einstellung. Der vollständige Kontenplan steht in
den Einstellungen weiterhin zur Verfügung.

`distribution/build-source-manifest.py` erzeugt und prüft den Index
`src/Finance/Tax/compiled-account-index.php` aus beiden SKR42-Dateien.
Er enthält nur Prüfsummen und die Positionen der Konten im Original.
Der Manager prüft die gesamte Datei nach Vereinheitlichung der Zeilenenden
und liest die angeforderten Konten aus genau diesen Bytes. Für 2025 prüft
er zusätzlich den Originalnachweis für die sechs Vergleichskonten.
`tests/datev-comparison-cache.php` vergleicht jeden Eintrag mit dem
vollständigen Katalog und simuliert geänderte Quellen und Nachweise.

Beim Erstellen des Belegordners prüft MySQL bis zu drei übergeordnete
Ordner je Abfrage. Bei einem längeren Pfad folgen weitere Abfragen bis
zur Wurzel. Fehlende Ordner und Zyklen brechen den Vorgang ab.
Die gemeinsame Transaktion für Nummernvergabe, Positionen, Ordner und
Protokoll bleibt bestehen.

Die Belegliste berechnet Anzahl und Summen für den gesamten Suchbereich in MySQL.
Stornierte Belege bleiben aus den Summen heraus. Bestätigte historische Ausgaben
verringern den offenen Betrag, ohne eine Zahlung zu erzeugen. Die Einzelheiten
eines Belegs und die zugehörigen Kontonamen werden erst für die sichtbaren IDs
geladen. Die Sortierung nach Geschäftspartnern vergleicht weiterhin Zahlentexte
und Namen nach den bisherigen PHP-Regeln. Dafür lädt sie Schlüssel, Nummer und
Name aller Treffer. Bei den übrigen Sortierungen begrenzt MySQL die Auswahl.

Die Wartungsmigration ergänzt den nicht eindeutigen Index
`entries_club_day_number` auf `(club_id, document_date, number)`. Damit
kann MySQL bei der Standardsortierung nach Datum und Belegnummer die erste
Seite ohne Sortierung aller Treffer auswählen. Die Berechnung der Gesamtsummen
berücksichtigt weiterhin sämtliche Treffer.

Für die Bankübersicht ermittelt eine gemeinsame SQL-Abfrage die Anzahlen je
Zuordnungsstatus und die sichtbaren IDs. Nur bei einem veralteten Seitenlink
außerhalb des aktuellen Bereichs wird die letzte gültige Seite neu bestimmt.
Innerhalb derselben Abfrage prüft MySQL für den angemeldeten Verein, ob es
Umbuchungen, Rückzahlungen von Überschüssen oder Teilrückzahlungen gibt.
Bei einer leeren Tabelle für diesen Verein entfallen die zugehörigen
Einzelprüfungen pro Umsatz. Sobald Einträge vorliegen, gelten die vollständigen
Berechnungen einschließlich Stornos und Teilbeträgen.
Umbuchungen und Rückzahlungen von Überschüssen nutzen die getrennten Indizes
der beiden Kontobewegungen. MySQL erhält für jede Teilabfrage einen Hinweis auf
den Index für Verein und Umsatz. Auch bei veralteten Statistiken nach einem
Import soll die Datenbank beide Schlüsselspalten verwenden. Alle Teilschritte
lesen denselben Datenstand.

### Jahresunterlagen und Nachweise

Die Jahresübersicht lädt die Bilanzberechnung erst beim Aufbau des Berichts.
Bei gespeicherten Jahresunterlagen bestimmt die erste Dateiversion, um welche
Art von Export es sich handelt. Für die Anzeige gelten die aktuelle Version,
die heutigen Leserechte und der letzte Papierkorbstatus.

Die PDF-Auswahl prüft die Rechte bis zum obersten Ordner, bevor sie Treffer
zählt und auf Seiten zu je sechs Nachweisen verteilt. Die Suche vergleicht
Titel, Datum und Kennung wie bisher mit der UTF-8-Kleinschreibung von PHP.
Dateiinhalte bleiben außerhalb der Liste. Für die sichtbaren Zeilen liest
die Anwendung Dateimetadaten und Verknüpfungen gebündelt. Bei einem
gespeicherten Entwurf prüft sie gezielt die ausgewählten Dokumentkennungen.

Die Paketwartung ergänzt den nicht eindeutigen Index
`history_club_document_sequence` auf `document_history`. Die ersten
128 Zeichen von Verein und Dokument entsprechen der maximalen Länge
der Kennungen in `documents`. Die Abfrage vergleicht beide Kennungen
vollständig und wertet die Reihenfolge der Historie aus. Der erneute
Wartungslauf prüft den vorhandenen Index und erhält alle Historieneinträge.

### Dokumentenablage und Rechnungseingang

Die Ablage bildet die beiden Zähler für aktive und noch nicht zugeordnete
Dokumente und die normale Liste aus einer gemeinsamen Auswahl pro Aufruf.
Für Suche, Ordner, Fachbereich und Archiv erhält die Seite eine eigene
gefilterte Auswahl. Die Zähler beziehen sich weiterhin auf alle zugänglichen
aktiven Dokumente. Die Gefährdungsbeurteilungen zählen zur Gesamtzahl und
bleiben mit ihrer jeweiligen Quelle verknüpft.

Für höchstens 100 angezeigte Dokumente lädt der Manager die aktuelle
Dateifassung, den Papierkorbstatus, die übergeordneten Ordner und die
Verknüpfungen in Gruppen. Er prüft für jede Zeile erneut sämtliche Rechte
einschließlich der Schutzbereiche erzeugter Vorschauen. Ein inzwischen
unzugängliches Original bricht den Abruf der Seite ab.

Der Rechnungseingang zählt die zugänglichen Belege nach Jahr und Status
gemeinsam. Eine Wortsuche ermittelt die Trefferzahl innerhalb der gewählten
Gruppe. Nur für die angezeigten sechs Rechnungen sind außerdem die
Herkunftsdaten aus dem E-Mail-Import nötig.

Bei der Prüfung verknüpfter Anschaffungen berechnet MySQL den SHA-256-Wert
der aktuellen Originaldatei. Die Inventaransicht liest zu den verknüpften
Gegenständen nur Kennung, Bezeichnung, Inventarnummer, Status und Version.
Vor dem Speichern prüft sie die Versionen unter gemeinsamen Zeilensperren
in der laufenden Buchungstransaktion. Positionsdetails und Zuordnungen
werden gemeinsam mit dem Beleg gespeichert.

Die Paketwartung ergänzt zwei nicht eindeutige Indizes für die Suche nach
demselben Original. `files_club_digest` umfasst Verein und die ersten 64
Zeichen des SHA-256-Werts in `document_files`. Die Abfrage vergleicht den
gesamten Wert. `acquisitions_club_digest` umfasst Verein, SHA-256-Wert,
Positionsnummer und Gegenstandskennung in `inventory_acquisition_sources`.
Die Wartung überprüft vorhandene Indizes, erhält frühere Fassungen und
kann nach einer Unterbrechung erneut ausgeführt werden.

### Zahlungsberichte und Kassenabschluss

Die Zahlungsberichte wählen zuerst die Kontobewegungen des Vereins im Zeitraum aus.
Zuordnungen und Teilrückzahlungen beziehen sich jeweils auf diese Auswahl und auf
die Originalbewegung bei einer Stornierung. Die explizite Datenbankmigration ergänzt
den Index `transactions_club_day` auf `(club_id, booked_on, id)`. Die Jahresauswertung
verwendet Tageswerte für die betroffenen Zeiträume gemeinsam. Für den bezahlten
Betrag eines Belegs zählen auch frühere Zahlungen außerhalb des Berichtszeitraums.
Bei den Tageswerten und Zahlungsdetails prüft MySQL innerhalb derselben
Abfrage, ob Umbuchungen, Überzahlungen und Teilrückzahlungen für diesen
Verein vorliegen. Leere Bereiche erfordern keine Suche pro Zahlung.
Die Tageswerte berücksichtigen jede Korrektur einmal pro Zahlung und
bleiben eine eigenständige Gegenprüfung zum Journal.

Liegen Zahlung und Storno im Zeitraum, liest das Journal die Zuordnungen
zur ursprünglichen Zahlung einmal. Beide Bewegungen behalten ihre
jeweilige Richtung und ihr Datum. Die Belegkennungen einer Gruppe werden
als ein JSON-Parameter übergeben. MySQL vergleicht sie über `JSON_TABLE`
mit dem Index auf Verein und Belegkennung.

Für jeweils bis zu 1.000 Belege prüft das Journal, ob weitere aktive
Zuordnungen oder separate Zahlungsnachweise existieren. Nur wenn beides fehlt,
beginnt die Verteilung direkt bei null. Bei vollständiger Zahlung übernimmt das
Journal nach der Summenprüfung die gespeicherten Positionsbeträge. Teilzahlungen
verwenden weiter die kumulierte Verteilung der Centbeträge.
Das Journal behält eine Zuordnung bis zur letzten zugehörigen Bewegung
und die Belegpositionen bis zur letzten Zuordnung im Bericht. Danach
gibt es die Zwischendaten frei. So kann auch ein später verarbeitetes
Storno noch auf die Originalpositionen zugreifen.

Die Nacharbeitsliste der Steuerkonten verarbeitet einen Beleg nach dem anderen.
Die Datenbank liefert nach Datum und Belegnummer sortierte Zeilen. PHP ordnet
die Positionen innerhalb jedes Belegs nach ihrer ursprünglichen Reihenfolge.
Die Übersicht zählt alle Gruppen und behält pro angezeigter Gruppe höchstens
die Treffer bis zum Ende der angeforderten Seite. Die Jahresauswahl bleibt
auch bei gefilterten Treffern vollständig.

Bei einer rückdatierten Ausgabe prüft die Kasse die Tagesendsalden ab dem Buchungstag.
Der Abschluss sperrt das betroffene Konto und prüft die Bewegungen in Gruppen von
höchstens 200, sortiert nach Buchungsdatum und ID. Die Sperren bleiben bis zum Ende
der Transaktion bestehen. Der Betragsvergleich im Browser bezieht sich auf das
angezeigte Enddatum. Beim Speichern ermittelt der Server den Saldo erneut und prüft
die Zuordnungen unabhängig von der Anzeige.

### Kapazität prüfen

Mit `bash tools/ci/local-native.sh --core native-manager-concurrency` lässt
sich der synthetische Test wiederholen. Er zählt SQL-Anweisungen je
Dienstaufruf und prüft die gespeicherten Antworten von 1.000 verschiedenen
Konten über acht PHP-Prozesse mit eigenen MySQL-Verbindungen. Die Prüfung
umfasst außerdem Vereinsgrenzen, veraltete Formulare, Rücknahmen und die
Zugriffsregeln für offene Belege. Während der erste Verein eine Rechnung
speichert, schreibt ein zweites Konto ein Mitgliedsprofil und ein anderer
Verein seine erste Rechnung. Beide Vereine beginnen mit der Nummer eins.
Um die Zahl gleichzeitig nutzbarer Browsersitzungen zu bestimmen,
ist ein eigener HTTP-Lasttest erforderlich.

Die Anzahl der PHP-Prozesse und der offenen MySQL-Verbindungen begrenzt die
gleichzeitige Verarbeitung. Der Betreiber muss Verbindungen für Hintergrundjobs
und Wartung einplanen. Vor einer Verteilung auf mehrere Webserver müssen
Sitzungsspeicher, private Dateien und Jobkoordination gemeinsam erreichbar sein.
Beim Lasttest getrennt erfassen, wie viele Sitzungen aktiv sind, wie viele
Anfragen gleichzeitig eintreffen und wie viele tatsächlich parallel laufen.
Zu messen sind Antwortzeiten einschließlich Warteschlange, Fehler, Sperrzeiten
und nach dem Test die Vollständigkeit von Revisionen und Vereinszuordnungen.

Grundlagen sind die MySQL-Dokumentation zu
[InnoDB-Sperren](https://dev.mysql.com/doc/refman/8.4/en/innodb-locking.html),
[konsistenten Lesezugriffen](https://dev.mysql.com/doc/refman/8.4/en/innodb-consistent-read.html)
und [Deadlocks](https://dev.mysql.com/doc/refman/8.4/en/innodb-deadlocks-handling.html)
sowie der [Leitfaden zur Mandantentrennung](https://learn.microsoft.com/en-us/azure/architecture/guide/multitenant/approaches/storage-data).

Die PHP-Kommandozeile verwendet beim Start über `src/bootstrap.php` dieselbe
Klassenzuordnung wie die Webanwendung. Worker laden die Fachmodule bei der
ersten Verwendung. Die gemeinsame Klasse `PaymentRules` liegt außerhalb
der beiden Namensräume und wird weiterhin direkt geladen.

Beim Erstellen des Quellverzeichnisses erzeugt
`python3 distribution/build-source-manifest.py` mit der PHP-Kommandozeile
die eingebauten deutschen und englischen Texte für OPcache. Der deutsche
Standardkatalog enthält auch die Menü- und Kontotexte. Für die
unveränderte deutsche Oberfläche erzeugt es zusätzlich das JSON für den
Browser und die für HTML-Attribute maskierte Fassung. Die Prüfung mit
`--check` vergleicht alle vier Dateien mit den Sprachmodulen. Eigene
Vereinstexte und die persönliche Sprachwahl bleiben an den aktuellen
Zugriff gebunden. Jede Änderung am deutschen Sprachpaket eines Vereins
führt zur Berechnung der Browsertexte aus seinem aktuellen Katalog.

## Oberfläche und Veröffentlichung

`native/Integration/ProductionSite` verbindet Website, Konto und Manager.
Öffentliche Inhalte stammen aus freigegebenen Fassungen. Bearbeitung, Freigabe,
zeitliche Planung und tatsächliche Veröffentlichung bleiben getrennte Schritte.
Der Browser lädt Bootstrap6 sowie die benötigten eigenen Skripte und Dateien
von der eigenen Installation. Aktive PHP-, Bild-, PDF-, Video-, Bank- und
Anbieterbibliotheken stehen mit ihren Lizenznachweisen im geprüften Paket.

Die Startseite und die öffentlichen Standardseiten verwenden für GET und HEAD
eine eigene schreibgeschützte MySQL-Transaktion. `WebsitePageAccess` prüft
das aktive öffentliche Konto, den Verein und das Leserecht gemeinsam.
Die Freigabe endet mit der Transaktion vor der HTML-Ausgabe. Auch ein Treffer
im Seitencache benötigt erneut diese Prüfung. Anträge, Konten, API und POST
verwenden weiter ihre eigenen Prüfungen.

Der Paketbau hinterlegt die Versionskennung für Website-Code und Stylesheets
in `src/Web/asset-versions.json`. Lokale Änderungen ohne Produktionsmodus
werden zur Laufzeit geprüft. Nach der Prüfung von Domain, HTTPS und Wartung
kann der Router fest registrierte öffentliche Dateien ohne Datenbank ausliefern.
Die unveränderliche Cache-Freigabe erfordert einen passenden Hash der Datei.
Für `/assets/saxophone.jpg` bleibt die Indexierungsfreigabe des Vereins maßgeblich.

Im Manager verwenden geeignete Seitenmenü- und Suchtreffer die bestehende
Teilnavigation. Jede Anfrage prüft Sitzung und Rechte und liefert den
aktuellen Seiteninhalt sowie das Menü des Kontos. Die Versionskennung umfasst
die Sitzungsidentität, die Sprache, die Browsertexte und das Verzeichnis
der Skripte und Stylesheets. Bei gleicher Kennung verwendet das Dokument
die bereits geladenen Texte und das Verzeichnis weiter.
Die Vorlage markiert die Länge der Metadaten in Bytes vor dem ersten
Skript. Die Versionsprüfung überspringt diesen bereits kodierten Abschnitt.
Auf der Startseite entfallen unter anderem Fotoeditor, Dateiübertragung
und Texteditor. Beim Wechsel in ein anderes Modul lädt die Teilnavigation
dessen Skripte und Stylesheets vor dem Anzeigen der neuen Seite. Bei der
Rückkehr zur Startseite entfernt sie nicht mehr benötigte Stylesheets.
Im Mitgliederportal und bei Protokollen lädt die Seite die Werkzeuge für
Bild-, Video- und Websitebearbeitung erst beim Wechsel in die Redaktion.
Das vollständige Verzeichnis bleibt für die Teilnavigation verfügbar.
Die eingebauten deutschen und englischen Menütexte werden pro Anfrage
einmal zusammengestellt. Änderungen des Vereins und die Berechtigungen
werden weiterhin für das jeweilige Konto berücksichtigt.

Bei einem geänderten Skript- oder Stylesheet-Verzeichnis öffnet der Browser
ein neues Dokument. Nach Zeitüberschreitung, HTTP 429 oder Serverfehlern
bleibt die bisherige Ansicht erhalten. Der Browser schickt den Aufruf
dann nicht automatisch ein zweites Mal. Dateiabrufe und eigenständige
Seiten behalten den normalen Browseraufruf.

## Private Hintergrundaufgaben

`native/Integration/Jobs` verarbeitet vorhandene Warteschlangen mit Original-,
Versions- und Rechtebindung. Mail, Website, Social, Bank, Postfach, Presse und
weitere Modi haben getrennte private Aufrufe. Systemaufgaben und Verbindungsstatus
besitzen eigene Worker. Ein Seitenaufruf startet keinen Hosting-Zeitplan.

Der Installer erzeugt eine Anleitung mit den konkreten Installationspfaden und
Zeitmustern. cPanel-Cron-Jobs oder Plesk-Aufgaben werden anschließend beim Hoster
eingetragen und anhand echter erfolgreicher Läufe geprüft.
[Hosting-Zeitpläne](HOSTING-ZEITPLAENE.md),
[Fachjobs und Freigaben](HOSTING-ZEITPLAENE.md).

## Installation und Betrieb

CLI- und Browser-Installer teilen dieselbe Initialisierung. Der vorbereitete
Upload enthält die benötigten PHP-Bibliotheken. Der HTTPS-Assistent prüft den
Dateibestand in begrenzten Schritten und verwendet eine leere eigene
MySQL-Datenbank. Einrichtungsschlüssel, CSRF und der abschließende Nachweis
begrenzen den Vorgang; nach Abschluss ist der Assistent gesperrt.

Normale Anfragen führen keine Schemamigration aus. Bestehende Installationen
verwenden den [Paketupgrade-Assistenten](PAKET-UPGRADE.md). Private Schlüssel,
Geschäftsdaten und freigegebene Originale bleiben geschützt.

Beim Wechsel von CMS 18 auf 19 ergänzt die Wartung den Index
`cms_event_end (club_id, ends_at, starts_at)` auf `khcms_events`.
Termine ohne Endzeit werden über ihren Beginn eingegrenzt. Die Migration
ändert keine Veröffentlichungen. Nach einer Unterbrechung prüft sie
die Spaltenfolge eines bereits angelegten Index vor der Freigabe der
Modulversion. Eine abweichende Definition stoppt die Aktualisierung.

[Webspace-Installation](WEBSPACE-INSTALLATION.md),
[Sicherung und Wiederherstellung](NATIVE-SICHERUNG-WIEDERHERSTELLUNG.md).

## Erweiterungen und Schnittstellen

Fachregeln, Datenzugriff, Formularaktionen und Darstellung bleiben getrennt.
Die [native API](NATIVE-API.md) nutzt benannte Ressourcen und vorhandene
Fachdienste mit aktuellen Rechten. Eigene Erweiterungen benötigen einen
entsprechend geprüften Adapter; eine API-Anfrage darf keine beliebige PHP-Datei,
SQL-Anweisung oder frei benannte Methode ausführen.

## Prüfgrenzen

Fachmodule besitzen eigene dokumentierte Verträge und Tests. Tatsächliche
Anbieter-/Gerätetests, qualifizierte Finanzsonderfälle und Auslieferungsprüfungen
bleiben gesonderte Nachweise; lokale Softwareprüfungen ersetzen sie nicht.

# Private PDF-Anlagen für Newsletter

Im Newsletter können bis zu zehn PDFs gemeinsam ausgewählt werden, insgesamt
höchstens 20 MB und je Datei höchstens 10 MB. Die Dateien bleiben in einem
separaten privaten Speicher. Jede Ausgabe und frühere Fassung verweist auf die
ursprünglichen unveränderlichen Dateien; andere Vereins- oder Website-Dokumente
werden nicht automatisch übernommen. Aktuelle Modulrechte werden geprüft.

Die globale Rechteprüfung bleibt optional. Bei aktivierter Prüfung gelten die
eingestellten Anforderungen auch für diese Anlagen. Eine angenommene genaue
Wiederholung erzeugt keine zusätzlichen Kopien. Bestätigtes Zurückrollen entfernt
nur neue Dateien; eine verlorene Commitantwort erhält angenommene Originale.

Die reine Statusprüfung überträgt keine PDF-Bytes. Ohne JavaScript öffnet sie ein
separates Lesefenster, während die Dateiauswahl im ursprünglichen Formular bleibt.
Gespeicherte Anlagen sind privat aus der konkreten Fassung erreichbar. Der
Versand übernimmt die geprüften Originalbytes als tatsächliche MIME-Anlagen.

Kommunikation 17 ergänzt das Zuordnungsregister nur beim ausdrücklichen Upgrade.
23 Fachprüfungen einschließlich Browser, 86 Browserverträge, zwölf lokale
Formularaktionen und 24 mobile Schriftansichten bestehen. Zehn betroffene native
Gruppen bestehen gemeinsam. Keine reale Mail oder Veröffentlichung ausgelöst.

Neuinstallation 231, verschlüsselte Wiederherstellung 215 und Paketupgrade 146
Prüfungen bestehen. Die tatsächliche Relokation erhält private Originalbytes,
Rechteangaben, ursprüngliche Fassung und erneut aufbereitete Mailanlage. Das
Upgrade ergänzt ausschließlich eine leere Zuordnungstabelle. 90 Browserprüfungen,
93 tatsächliche Upgradeschritte und 16 Statusaktionen bestehen.

## Versandablage ab Kommunikation 20

Beim Einplanen erhält jede Ausgabe eine eigene verschlüsselte Versandkopie
ihrer PDFs. Die Datenbank speichert sie in Teilen in
`native_newsletter_pdf_parts`. Pro Empfänger bleiben der persönliche Text,
der Abmeldelink, der Zustellstatus und der Verweis auf die Originaldateien im
eigenen Auftrag. Der Zustellverlauf kann die Liste ohne PDF-Daten öffnen.

Das Update über den Installer vor dem ersten neuen Versand durchführen.
Webanwendung und Versandworker gemeinsam aktualisieren. Laufende Worker vor
dem Wechsel auslaufen lassen. Der Schritt von 19 auf 20 legt die neue Tabelle
an und ergänzt bei Bedarf die bereits zu Version 19 gehörende Erinnerungstabelle.
Bestehende Aufträge mit eingebetteten Dateien bleiben lesbar. Die neue Tabelle
gehört mit den Aufträgen, den Browserfassungen und dem privaten Schlüssel in
die gesicherte Installation. Eine Rückkehr zu einer älteren Worker-Version
erfordert die vorherige Klärung noch offener Aufträge mit neuen PDF-Verweisen.

Vor jeder Zustellung prüft der Worker die Freigabe und die Einwilligung für den
jeweiligen Empfänger. Nur innerhalb eines Laufs kann er eine bereits geprüfte
Kopie von bis zu 4 MB erneut verwenden. Jede Kopie ist an Verein, Ausgabe,
Anlagenliste und Reihenfolge der Teile gebunden. Fehlt ein Teil oder stimmt
sein Inhalt beim Laden nicht, wird der Versand vor der Übergabe gestoppt.
Im Zustellverlauf die betroffene Ausgabe und ihre privaten Originale prüfen.
Vor einem neuen Versand bereits zugestellte und ungeklärte Nachrichten prüfen,
damit niemand dieselbe Nachricht mehrfach erhält.

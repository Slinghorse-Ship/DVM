<?php declare(strict_types=1);
namespace Kulturhus\Native\Web\Settings;

/** Display only fixed guidance, never raw provider messages or delivery details. */
final class WorkerGuidance
{
    public static function forRun(array $row): string
    {
        if ($row['stale']) {
            return 'Seit über 15 Minuten ohne Abschluss. Erst prüfen, ob die Aufgabe noch läuft.';
        }
        if ($row['status'] === 'failed') {
            return 'Im zuständigen Bereich prüfen, was bereits erledigt wurde. Erst danach erneut starten.';
        }
        if ($row['status'] !== 'needs_review') return '';

        $data = json_decode($row['summary_json'] ?? '', true, 16);
        $hints = [];
        $reply = $data['mail_replies'] ?? [];
        $issues = [$reply['delivery'] ?? [], $data['delivery_issues'] ?? []];
        foreach (['ticket_mails','account_mails','factor_mails'] as $key) {
            $issues[] = $data[$key] ?? [];
        }
        foreach ($issues as $issue) {
            if (($issue['uncertain'] ?? 0) > 0) {
                $hints['uncertain'] = 'Zustellungen prüfen. Der Versand ist unklar. Vor einem erneuten Versand den Empfang klären.';
            }
            if (($issue['rejected'] ?? 0) > 0) {
                $hints['rejected'] = 'Zustellung abgelehnt. Empfängeradresse und Versandprotokoll prüfen.';
            }
            if (($issue['blocked'] ?? 0) > 0 || ($issue['failed'] ?? 0) > 0) {
                $hints['blocked'] = 'Versand gestoppt. Freigabe und Verbindung im zuständigen Bereich prüfen.';
            }
        }
        if (($reply['failed'] ?? 0) > 0 || ($reply['status'] ?? '') === 'failed') {
            $hints[] = 'Mailantworten und Zugang zum Postfach prüfen.';
        }
        foreach (['newsletter'=>'Newsletter','social'=>'Social Media','press'=>'Presse'] as $module=>$label) {
            if (in_array($module, (array) ($data['suggestions_review'] ?? []), true)) {
                $hints[] = $label.' – Planung und Zugriffsrechte für automatische Entwürfe prüfen.';
            }
        }
        if (isset($data['newsletter_expiry'])) {
            $hints[] = 'Beim Newsletter die Bereinigung abgelaufener Anmeldungen und Abmeldungen prüfen.';
        }
        if (($data['invoice_reminders']['uncertain'] ?? 0) > 0) {
            $hints[] = 'Versand der Zahlungserinnerung unklar. Vor einem erneuten Versand den Empfang klären.';
        }
        if (($data['invoice_reminders']['unavailable'] ?? 0) > 0 || ($data['invoice_reminders']['blocked'] ?? 0) > 0) {
            $hints[] = 'Bei den offenen Rechnungen die Freigabe der Zahlungserinnerungen prüfen.';
        }
        $bank = $data['bank_sync']['counts'] ?? [];
        if (($bank['needs_auth'] ?? 0) > 0) $hints[] = 'Bankzugang erneut bestätigen.';
        if (($bank['needs_setup'] ?? 0) > 0 || ($bank['failed'] ?? 0) > 0) {
            $hints[] = 'Beim Bankumsatzabruf die Verbindung prüfen.';
        }
        if (($data['catalog_billing']['paused'] ?? 0) > 0) {
            $hints[] = 'Tarifabrechnung pausiert. Preise und Freigabe vor dem Fortsetzen prüfen.';
        }
        if (($data['contributions'] ?? '') === 'retry') {
            $hints[] = 'Beiträge werden beim nächsten Lauf erneut geprüft. Kein manueller Start nötig.';
        } elseif (in_array($data['contributions'] ?? '', ['paused','failed'], true)) {
            $hints[] = 'Bei den Mitgliedsbeiträgen die Freigabe und offenen Erinnerungen prüfen.';
        }
        if (in_array('cooldown', (array) ($data['social_checks'] ?? []), true)
            || in_array('needs_review', (array) ($data['social_checks'] ?? []), true)) {
            $hints[] = 'Social-Verbindung oder Anbieterpause prüfen.';
        }
        if (isset($data['event_drafts']) || ($data['story_automation']['review'] ?? 0) || ($data['event_publication']['review'] ?? 0)) {
            $hints[] = 'Geplante Beiträge zur Veranstaltung vor der Veröffentlichung prüfen.';
        }
        if (isset($data['events'])) $hints[] = 'Beim Veranstaltungsabgleich Änderungen und Bilder prüfen.';
        return $hints ? implode(' ', $hints) : 'Im zuständigen Bereich Veröffentlichungen oder Zustellungen prüfen.';
    }
}

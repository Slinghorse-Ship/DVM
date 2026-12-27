<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use PDO;

final class LedgerSchema
{
    public static function install(PDO $db):void
    {
        foreach([
            "pos_preferences(
                club_id VARCHAR(64) PRIMARY KEY, version INT NOT NULL, actor VARCHAR(128) NOT NULL,
                mode VARCHAR(16) NOT NULL, merchant VARCHAR(100) NOT NULL, revision INT NOT NULL,
                cash_account CHAR(32) NOT NULL, clearing CHAR(32) NOT NULL, since_day DATE NOT NULL,
                automatic TINYINT NOT NULL, updated_at DATETIME NOT NULL)",
            "pos_mail_reports(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, mailbox_key VARCHAR(128) NOT NULL,
                message_uid VARCHAR(128) NOT NULL, fingerprint CHAR(64) NOT NULL, filename VARCHAR(240) NOT NULL,
                state VARCHAR(16) NOT NULL, days JSON NOT NULL, created_at DATETIME NOT NULL,
                PRIMARY KEY(club_id,mailbox_key,message_uid,fingerprint),
                INDEX queue(club_id,merchant,state,created_at), INDEX by_file(club_id,merchant,fingerprint))",
            "pos_sync(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, kind VARCHAR(16) NOT NULL,
                cursor_json JSON NOT NULL, synced_at DATETIME NULL, last_error VARCHAR(255) NOT NULL DEFAULT '',
                PRIMARY KEY(club_id,merchant,kind))",
            "pos_imports(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, kind VARCHAR(16) NOT NULL,
                source_id VARCHAR(192) NOT NULL, day DATE NOT NULL, fingerprint CHAR(64) NOT NULL,
                summary JSON NOT NULL, updated_at DATETIME NOT NULL,
                PRIMARY KEY(club_id,merchant,kind,source_id), INDEX by_day(club_id,merchant,kind,day))",
            "pos_originals(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, kind VARCHAR(16) NOT NULL,
                source_id VARCHAR(192) NOT NULL, fingerprint CHAR(64) NOT NULL, sealed MEDIUMTEXT NOT NULL,
                created_at DATETIME NOT NULL, PRIMARY KEY(club_id,merchant,kind,source_id,fingerprint))",
            "pos_rules(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, item CHAR(64) NOT NULL,
                sphere VARCHAR(20) NOT NULL, tax_mode VARCHAR(20) NOT NULL, admission TINYINT NOT NULL,
                actor VARCHAR(128) NOT NULL, version INT NOT NULL, PRIMARY KEY(club_id,merchant,item))",
            "pos_reports(
                club_id VARCHAR(64) NOT NULL, id CHAR(32) NOT NULL, merchant VARCHAR(100) NOT NULL,
                day DATE NOT NULL, actor VARCHAR(128) NOT NULL, fingerprint CHAR(64) NOT NULL, summary JSON NOT NULL,
                sealed LONGTEXT NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(club_id,id),
                UNIQUE KEY original(club_id,merchant,day,fingerprint))",
            "pos_card_credits(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, code VARCHAR(100) NOT NULL,
                day DATE NOT NULL, clearing CHAR(32) NOT NULL, cents BIGINT NOT NULL, settled DATE NULL,
                PRIMARY KEY(club_id,merchant,code))",
            "pos_statement(
                club_id VARCHAR(64) NOT NULL, merchant VARCHAR(100) NOT NULL, day DATE NOT NULL, scope VARCHAR(110) NOT NULL,
                id CHAR(32) NOT NULL, actor VARCHAR(128) NOT NULL, event_id CHAR(32) NOT NULL,
                snapshot JSON NOT NULL, changed TINYINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL,
                PRIMARY KEY(club_id,merchant,day,scope), UNIQUE KEY statement_id(club_id,id), INDEX event(club_id,event_id,day))",
        ]as$table)$db->exec("CREATE TABLE IF NOT EXISTS $table ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        if(!$db->query("SHOW COLUMNS FROM pos_preferences LIKE 'settle_bank'")->fetch())
            $db->exec("ALTER TABLE pos_preferences ADD settle_bank CHAR(32) NOT NULL DEFAULT ''");
        if(!$db->query("SHOW COLUMNS FROM pos_preferences LIKE 'report_mailbox'")->fetch())
            $db->exec("ALTER TABLE pos_preferences ADD report_mailbox VARCHAR(128) NOT NULL DEFAULT '',
                ADD report_forward VARCHAR(254) NOT NULL DEFAULT ''");
    }
}

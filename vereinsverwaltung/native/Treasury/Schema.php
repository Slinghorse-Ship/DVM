<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

final class Schema
{
    public static function install(\PDO $db):void
    {
        foreach([
            "treasury_years(
                club_id VARCHAR(128) NOT NULL, period SMALLINT NOT NULL, version INT NOT NULL,
                state VARCHAR(16) NOT NULL, draft MEDIUMTEXT NOT NULL, published INT NULL,
                PRIMARY KEY(club_id,period))",
            "treasury_editions(
                club_id VARCHAR(128) NOT NULL, period SMALLINT NOT NULL, edition INT NOT NULL,
                snapshot MEDIUMTEXT NOT NULL, digest CHAR(64) NOT NULL, original MEDIUMBLOB NOT NULL,
                original_hash CHAR(64) NOT NULL, member_copy MEDIUMBLOB NOT NULL, member_hash CHAR(64) NOT NULL,
                PRIMARY KEY(club_id,period,edition))",
            "treasury_events(
                club_id VARCHAR(128) NOT NULL, period SMALLINT NOT NULL, version INT NOT NULL,
                actor VARCHAR(128) NOT NULL, operation VARCHAR(25) NOT NULL,
                digest CHAR(64) NOT NULL, happened_at VARCHAR(32) NOT NULL,
                PRIMARY KEY(club_id,period,version))"
        ]as$sql)$db->exec("CREATE TABLE IF NOT EXISTS $sql ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }
}

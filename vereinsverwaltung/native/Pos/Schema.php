<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;
use PDO;
final class Schema
{
    public static function install(PDO $db):void
    {
        LedgerSchema::install($db);
        foreach([
            "CREATE TABLE IF NOT EXISTS pos_products(club_id VARCHAR(64) NOT NULL,id CHAR(32) NOT NULL,label VARCHAR(160) NOT NULL,price_cents INT NOT NULL,color CHAR(7) NOT NULL,kind VARCHAR(16) NOT NULL,sphere VARCHAR(24) NOT NULL,active TINYINT NOT NULL,version INT NOT NULL,PRIMARY KEY(club_id,id))",
            "CREATE TABLE IF NOT EXISTS pos_shifts(club_id VARCHAR(64) NOT NULL,id CHAR(32) NOT NULL,event_id CHAR(32) NOT NULL,cash_account CHAR(32) NOT NULL,opened_by VARCHAR(128) NOT NULL,state VARCHAR(16) NOT NULL,opening_cents INT NOT NULL,counted_cents INT NULL,transfer_id CHAR(32) NULL,opened_at DATETIME NOT NULL,closed_at DATETIME NULL,PRIMARY KEY(club_id,id))",
            "CREATE TABLE IF NOT EXISTS pos_sales(club_id VARCHAR(64) NOT NULL,id CHAR(32) NOT NULL,shift_id CHAR(32) NOT NULL,state VARCHAR(24) NOT NULL,payload JSON NOT NULL,total_cents INT NOT NULL,cash_cents INT NOT NULL DEFAULT 0,voucher_cents INT NOT NULL DEFAULT 0,request_key CHAR(32) NOT NULL,fingerprint CHAR(64) NOT NULL,actor_id VARCHAR(128) NOT NULL,version INT NOT NULL,created_at DATETIME NOT NULL,receipt_json JSON NULL,PRIMARY KEY(club_id,id),UNIQUE(club_id,request_key))",
            "CREATE TABLE IF NOT EXISTS pos_attempts(club_id VARCHAR(64) NOT NULL,id CHAR(32) NOT NULL,sale_id CHAR(32) NOT NULL,method VARCHAR(24) NOT NULL,amount_cents INT NOT NULL,state VARCHAR(24) NOT NULL,reference VARCHAR(64) NOT NULL,external_id VARCHAR(100) NULL,result_json JSON NULL,created_at DATETIME NOT NULL,PRIMARY KEY(club_id,id),UNIQUE(reference))",
            "CREATE TABLE IF NOT EXISTS pos_transactions(provider VARCHAR(16) NOT NULL,merchant VARCHAR(100) NOT NULL,transaction_id VARCHAR(100) NOT NULL,club_id VARCHAR(64) NOT NULL,attempt_id CHAR(32) NOT NULL,PRIMARY KEY(provider,merchant,transaction_id))",
            "CREATE TABLE IF NOT EXISTS pos_value_vouchers(club_id VARCHAR(64) NOT NULL,id CHAR(32) NOT NULL,code_hash CHAR(64) NOT NULL,issued_sale CHAR(32) NOT NULL,face_cents INT NOT NULL,remaining_cents INT NOT NULL,state VARCHAR(24) NOT NULL,PRIMARY KEY(club_id,id),UNIQUE(club_id,code_hash))",
            "CREATE TABLE IF NOT EXISTS pos_value_moves(club_id VARCHAR(64) NOT NULL,id CHAR(32) NOT NULL,voucher_id CHAR(32) NOT NULL,sale_id CHAR(32) NOT NULL,cents INT NOT NULL,kind VARCHAR(16) NOT NULL,PRIMARY KEY(club_id,id),UNIQUE(club_id,voucher_id,sale_id,kind))",
            "CREATE TABLE IF NOT EXISTS pos_refunds(club_id VARCHAR(64) NOT NULL,sale_id CHAR(32) NOT NULL,state VARCHAR(24) NOT NULL,reason VARCHAR(500) NOT NULL,actor_id VARCHAR(128) NOT NULL,result_json JSON NULL,created_at DATETIME NOT NULL,PRIMARY KEY(club_id,sale_id))"
        ] as $sql)$db->exec($sql.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $db->exec("CREATE TABLE IF NOT EXISTS pos_closings(
            club_id VARCHAR(64) NOT NULL,shift_id CHAR(32) NOT NULL,actor_id VARCHAR(128) NOT NULL,
            expected_cents BIGINT NOT NULL,counted_cents BIGINT NOT NULL,variance_cents BIGINT NOT NULL,
            reason VARCHAR(500) NOT NULL,adjustment_id CHAR(32) NULL,report_json JSON NOT NULL,closed_at DATETIME NOT NULL,
            PRIMARY KEY(club_id,shift_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        if(!$db->query("SHOW COLUMNS FROM pos_products LIKE 'tax_mode'")->fetch())
            $db->exec("ALTER TABLE pos_products ADD tax_mode VARCHAR(20) NOT NULL DEFAULT 'review'");
        // Explicit install/upgrade only. Existing original sales remain untouched.
        $indexes=[
            'pos_sales'=>['pos_recent'=>'club_id,shift_id,created_at DESC,id','pos_state'=>'club_id,shift_id,state'],
            'pos_attempts'=>['pos_sale_attempt'=>'club_id,sale_id,state'],
            'pos_shifts'=>['pos_event'=>'club_id,event_id,state','pos_latest'=>'club_id,state,opened_at DESC,id'],
            'pos_value_vouchers'=>['pos_issuer'=>'club_id,issued_sale'],
            'pos_value_moves'=>['pos_move_sale'=>'club_id,sale_id,kind'],
        ];
        foreach($indexes as$table=>$definitions){
            $existing=$db->query("SHOW INDEX FROM $table")->fetchAll(PDO::FETCH_COLUMN,2);
            $clauses=[];
            foreach($definitions as$name=>$columns)if(!in_array($name,$existing,true))$clauses[]="ADD INDEX $name ($columns)";
            if($clauses)$db->exec("ALTER TABLE $table ".implode(',',$clauses));
        }
        if(!\Kulturhus\Native\Shared\Db::run($db,"SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='pos_products' AND column_name='benefit_label'")->fetchColumn())$db->exec("ALTER TABLE pos_products ADD benefit_label VARCHAR(160) NOT NULL DEFAULT ''");
    }
}

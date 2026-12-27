<?php declare(strict_types=1);
namespace Kulturhus\Verein\Infrastructure\Database;

use PDO;
use RuntimeException;

/** Non-unique access paths. Run only inside the operator's schema maintenance lock.
 * A previous installation remains readable without these physical optimizations. */
final class ContributionIndexes
{
    private const DEFINITIONS=[
        'finance_entries'=>['entries_club_day_number',['club_id','document_date','number']],
        'finance_transactions'=>['transactions_club_day',['club_id','booked_on','id']],
        'document_history'=>['history_club_document_sequence',['club_id(128)','document_id(128)','sequence']],
        'document_files'=>['files_club_digest',['club_id','sha256(64)']],
        'inventory_acquisition_sources'=>['acquisitions_club_digest',['club_id','sha256','source_ordinal','item_id']],
        'audit_events'=>['audit_club_object_sequence',['club_id','object_id(64)','sequence']],
        'contacts'=>['contacts_legacy_member',['club_id','legacy_member_number(80)']],
        'member_dues_people'=>['dues_club_year_entry',['club_id','year','entry_id']],
        'contribution_deliveries'=>['deliveries_club_year_day',['club_id','year','scheduled_for','id']],
    ];

    public static function install(PDO $db):void
    {
        if($db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')
            throw new RuntimeException('Die Indexpflege erfordert eine eigene MySQL-Wartungsverbindung.');
        require_once __DIR__.'/MemberAccessQueue.php';
        $definitions=self::DEFINITIONS;
        if(MemberAccessQueue::supported($db)){
            require_once __DIR__.'/WelcomeQueue.php';
            $definitions['manual_member_accounts']=MemberAccessQueue::INDEX;
            $definitions['membership_welcome']=WelcomeQueue::INDEX;
            $definitions['membership_applications']=['applications_club_status_date',
                ['club_id','dvm_application_status','dvm_application_date','id']];
        }
        $tables=array_keys($definitions);
        $marks=implode(',',array_fill(0,count($tables),'?'));
        $rows=$db->prepare("SELECT TABLE_NAME,INDEX_NAME,COLUMN_NAME,SUB_PART,NON_UNIQUE,COLLATION,IS_VISIBLE
            FROM information_schema.statistics WHERE table_schema=DATABASE()
            AND table_name IN ($marks)
            ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX");
        $rows->execute($tables);
        $existing=[];
        foreach($rows as $row){
            $table=$row['TABLE_NAME'];
            if(!isset($definitions[$table])||$definitions[$table][0]!==$row['INDEX_NAME'])continue;
            if(!$row['NON_UNIQUE']||$row['COLLATION']!=='A'||$row['IS_VISIBLE']!=='YES')
                throw new RuntimeException('Vorhandenen Berichtsindex prüfen.');
            $existing[$table][]=$row['COLUMN_NAME'].($row['SUB_PART']===null?'':'('.$row['SUB_PART'].')');
        }
        foreach($existing as $table=>$fields){
            if($fields!==$definitions[$table][1])throw new RuntimeException('Abweichenden Berichtsindex prüfen.');
        }
        if(isset($definitions['manual_member_accounts'])){
            foreach(['manual_member_accounts'=>['dvm_access',MemberAccessQueue::KIND],
                     'membership_welcome'=>['dvm_welcome',WelcomeQueue::KIND]] as$table=>[$prefix,$kind]){
                self::installColumns($db,$table,[
                    $prefix.'_kind'=>['tinyint',null,$kind],
                    $prefix.'_created'=>['varchar(64)','utf8mb4_unicode_ci','LEFT(created_at,64)'],
                ]);
            }
            self::installColumns($db,'membership_applications',[
                'dvm_application_status'=>['varchar(16)','utf8mb4_unicode_ci','LEFT(status,16)'],
                'dvm_application_date'=>['varchar(64)','utf8mb4_unicode_ci','LEFT(submitted_at,64)'],
            ]);
        }
        foreach($definitions as $table=>[$name,$columns]){
            if(isset($existing[$table]))continue;
            $fields=implode(',',array_map(static fn(string $column)=>preg_replace('/^([a-z_][a-z0-9_]*)/', '`$1`', $column),$columns));
            $db->exec("ALTER TABLE `$table` ADD INDEX `$name` ($fields), ALGORITHM=INPLACE, LOCK=NONE");
        }
    }

    /** Called under the migration lock. Use two online ALTERs because MySQL
     * needs a shared table lock to add virtual fields and their index together.
     * Timestamps written by DVM use gmdate('c') (25 characters). The original
     * text and all state fields remain untouched, including on an upgrade. */
    private static function installColumns(PDO $db,string $table,array $fields):void
    {
        if($db->inTransaction())throw new RuntimeException('Eigene Wartungsverbindung erforderlich.');
        $names=implode("','",array_keys($fields));
        $rows=$db->query("SELECT COLUMN_NAME,COLUMN_TYPE,COLLATION_NAME,EXTRA,GENERATION_EXPRESSION
            FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'
              AND COLUMN_NAME IN ('$names')");
        // Metadata may quote string literals and include a charset introducer.
        $normalize=static fn(string $sql)=>str_replace(
            ['`','_utf8mb4',"\\'", ' ',"\n",'(',')'],['','',"'"],strtolower($sql));
        foreach($rows as$row){
            $field=$row['COLUMN_NAME'];
            [$type,$collation,$expression]=$fields[$field]??throw new RuntimeException('Unerwartete Spalte für Mitgliedsanträge.');
            if($row['COLUMN_TYPE']!==$type||$row['COLLATION_NAME']!==$collation
                ||$row['EXTRA']!=='VIRTUAL GENERATED INVISIBLE'
                ||$normalize($row['GENERATION_EXPRESSION'])!==$normalize($expression))
                throw new RuntimeException('Abweichende Spalte für Mitgliedsanträge prüfen.');
            unset($fields[$field]);
        }
        if(!$fields)return;
        $add=[];
        foreach($fields as$name=>[$type,$collation,$expression]){
            $charset=$collation===null?'':" CHARACTER SET utf8mb4 COLLATE $collation";
            $add[]="ADD COLUMN `$name` $type$charset GENERATED ALWAYS AS ($expression) VIRTUAL INVISIBLE";
        }
        $db->exec("ALTER TABLE `$table` ".implode(',',$add).', ALGORITHM=INPLACE, LOCK=NONE');
    }
}

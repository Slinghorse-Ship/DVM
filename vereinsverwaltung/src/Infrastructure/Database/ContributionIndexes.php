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
        'member_dues_people'=>['dues_club_year_entry',['club_id','year','entry_id']],
        'contribution_deliveries'=>['deliveries_club_year_day',['club_id','year','scheduled_for','id']],
    ];

    public static function install(PDO $db):void
    {
        if($db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')
            throw new RuntimeException('Die Indexpflege erfordert eine eigene MySQL-Wartungsverbindung.');
        $tables=array_keys(self::DEFINITIONS);
        $marks=implode(',',array_fill(0,count($tables),'?'));
        $rows=$db->prepare("SELECT TABLE_NAME,INDEX_NAME,COLUMN_NAME,SUB_PART,NON_UNIQUE,COLLATION,IS_VISIBLE
            FROM information_schema.statistics WHERE table_schema=DATABASE()
            AND table_name IN ($marks)
            ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX");
        $rows->execute($tables);
        $existing=[];
        foreach($rows as $row){
            $table=$row['TABLE_NAME'];
            if(!isset(self::DEFINITIONS[$table])||self::DEFINITIONS[$table][0]!==$row['INDEX_NAME'])continue;
            if(!$row['NON_UNIQUE']||$row['COLLATION']!=='A'||$row['IS_VISIBLE']!=='YES')
                throw new RuntimeException('Vorhandenen Berichtsindex prüfen.');
            $existing[$table][]=$row['COLUMN_NAME'].($row['SUB_PART']===null?'':'('.$row['SUB_PART'].')');
        }
        foreach($existing as $table=>$fields){
            if($fields!==self::DEFINITIONS[$table][1])throw new RuntimeException('Abweichenden Berichtsindex prüfen.');
        }
        foreach(self::DEFINITIONS as $table=>[$name,$columns]){
            if(isset($existing[$table]))continue;
            $fields=implode(',',array_map(static fn(string $column)=>preg_replace('/^([a-z_][a-z0-9_]*)/', '`$1`', $column),$columns));
            $db->exec("ALTER TABLE `$table` ADD INDEX `$name` ($fields), ALGORITHM=INPLACE, LOCK=NONE");
        }
    }
}

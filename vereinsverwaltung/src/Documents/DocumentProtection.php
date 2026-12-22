<?php declare(strict_types=1);
namespace Kulturhus\Verein;

/** Preserve source permissions when a preview is copied into the document archive. */
final class DocumentProtection
{
    /** Read inherited protection before authorizing a move, even on older data. */
    public static function folderRestricted(\PDO $db,string $club,string $folder,bool $current=false):bool
    {
        if($folder==='')return false;
        // A receipt usually has three ancestor folders. Lock the actual rows, including
        // ancestors above a protected node. Longer paths continue in groups of three.
        $q=$db->prepare('SELECT f.id,f.parent_id,f.admission_only,
                p.id,p.parent_id,p.admission_only,g.id,g.parent_id,g.admission_only
            FROM document_folders f
            LEFT JOIN document_folders p ON p.club_id=f.club_id AND p.id=f.parent_id AND f.parent_id<>\'\'
            LEFT JOIN document_folders g ON g.club_id=p.club_id AND g.id=p.parent_id AND p.parent_id<>\'\'
            WHERE f.club_id=? AND f.id=?'.($current?' FOR SHARE':''));
        $seen=[];$restricted=false;
        while($folder!==''){
            $q->execute([$club,$folder]);
            $row=$q->fetch(\PDO::FETCH_NUM);
            for($i=0;$i<9 && $folder!=='';$i+=3){
                if(isset($seen[$folder])||count($seen)>30)throw new \DomainException('Ungültige Ordnerstruktur.');
                if(!isset($row[$i]))throw new \DomainException('Ordner nicht verfügbar.');
                $seen[$folder]=true;
                $restricted=$restricted||(bool)$row[$i+2];
                $folder=(string)($row[$i+1]??'');
            }
        }
        return $restricted;
    }
    /** Monotonic descendant protection, inside the caller's transaction. */
    public static function protectFolder(\PDO $db,string $club,string $folder):void
    {
        $q=$db->prepare('SELECT id,parent_id FROM document_folders WHERE club_id=?');$q->execute([$club]);$children=[];
        foreach($q as $row)$children[(string)($row['parent_id']??'')][]=$row['id'];
        $pending=[$folder];$seen=[];
        $folderUpdate=$db->prepare('UPDATE document_folders SET admission_only=1 WHERE club_id=? AND id=?');
        $documents=$db->prepare('UPDATE documents SET admission_only=1 WHERE club_id=? AND folder_id=? AND admission_only=0');
        while($pending){$id=array_pop($pending);if(isset($seen[$id]))continue;$seen[$id]=true;
            $folderUpdate->execute([$club,$id]);$documents->execute([$club,$id]);foreach($children[$id]??[] as $child)$pending[]=$child;
        }
    }
    public static function previewScopes(array $snapshot):array
    {
        $scopes=['settings'];$values=$snapshot['values']??null;
        // Older or incomplete snapshots cannot establish that finance data was absent.
        if(!is_array($values))return ['finance','settings'];
        foreach(['VEREINS_IBAN','VEREINS_BIC','KONTOINHABER','GLAEUBIGER_ID','PAYPAL_LINK'] as $key){
            if(!array_key_exists($key,$values)||!is_string($values[$key])||trim($values[$key])!=='')return ['finance','settings'];
        }
        return $scopes;
    }
}

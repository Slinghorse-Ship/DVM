<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
/** Read-only source lookup; no inventory, price, stock or financial mutation. */
final class InventoryFinancialSources
{
 public function __construct(private PDO$db,private string$actor){}
 private function access():string{if(!(new Inventory($this->db,$this->actor))->canRead())throw new DomainException('Inventarberechtigung erforderlich.');$a=Permissions::actor($this->db,$this->actor);if(!in_array($a['finance_access'],['read','write'],true))throw new DomainException('Finanzberechtigung für Belegauswahl erforderlich.');return$a['club_id'];}
 public function page(mixed$kind='expense',mixed$page=1,mixed$search='',mixed$move=''):array{
  $club=$this->access();if(!is_string($kind)||!in_array($kind,['expense','goods'],true)||(!is_int($page)&&!is_string($page))||!preg_match('/^[1-9][0-9]{0,6}$/D',(string)$page)||(int)$page>1000000||!is_string($search)||!mb_check_encoding($search,'UTF-8')||mb_strlen($search)>150||!is_string($move)||!in_array($move,['','next','previous','search'],true))throw new DomainException('Belegauswahl prüfen.');
  $page=(int)$page;if($move==='next')$page=min(1000000,$page+1);elseif($move==='previous')$page=max(1,$page-1);elseif($move==='search')$page=1;$f=new Finance($this->db,$this->actor);
  $result=$kind==='goods'?$f->goodsPage($page,$search):$f->entriesPage(['kind'=>'expense','q'=>$search],$page);$result['kind']=$kind;$result['search']=trim($search);if($this->access()!==$club)throw new DomainException('Vereinszugang geändert.');return$result;
 }
 /** Only the document labels required by the read-only individual item preview. */
 public function reviewLabels(array $references): array
 {
    if (!$references) return [];
    $club = $this->access();
    if (count($references)>50) throw new DomainException('Bitte höchstens 50 Einzelstücke prüfen.',422);
    $keys = [];
    foreach ($references as $reference) {
        if (!is_string($reference) || !preg_match('/^(expense|goods):([a-zA-Z0-9_-]{1,80})$/D',$reference,$m)) {
            throw new DomainException('Belegzuordnung prüfen.',422);
        }
        $keys[$reference] = [$m[1],$m[2]];
    }
    $sql = "SELECT j.pos,e.id AS expense_id,e.description,g.id AS goods_id,g.designation,g.description AS goods_description
        FROM JSON_TABLE(?, '$[*]' COLUMNS(
            pos FOR ORDINALITY, kind VARCHAR(10) PATH '$[0]',
            source_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci PATH '$[1]'
        )) j
        LEFT JOIN finance_entries e ON j.kind='expense' AND e.club_id=? AND e.id=j.source_id
            AND e.kind='expense' AND e.status<>'cancelled'
            AND NOT EXISTS (SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
        LEFT JOIN goods_donations g ON j.kind='goods' AND g.club_id=? AND g.id=j.source_id";
    $q = $this->db->prepare($sql);
    $q->execute([json_encode(array_values($keys),JSON_THROW_ON_ERROR),$club,$club]);
    $names = array_keys($keys);
    $labels = [];
    foreach ($q as $r) {
        $key = $names[(int)$r['pos']-1];
        if ($r['expense_id'] !== null) $labels[$key] = ['id'=>$r['expense_id'],'description'=>$r['description']];
        if ($r['goods_id'] !== null) $labels[$key] = ['id'=>$r['goods_id'],'designation'=>$r['designation'],'description'=>$r['goods_description']];
    }
    if ($this->access() !== $club) throw new DomainException('Vereinszugang geändert.',403);
    return $labels;
 }
 public function original(mixed$reference,string$item=''):array{
  $club=$this->access();if(!is_string($reference)||!preg_match('/^(expense|goods):([a-zA-Z0-9_-]{1,80})$/D',$reference,$m))throw new DomainException('Belegzuordnung prüfen.');$old=$item!==''?(new Inventory($this->db,$this->actor))->item($item):null;$f=new Finance($this->db,$this->actor);$r=$m[1]==='goods'?$f->goodsEntry($m[2]):$f->entry($m[2]);
  if($m[1]==='expense'&&($r['kind']!=='expense'||(in_array($r['payment_state'],['cancelled','reversed'],true)&&($old['source_entry']??'')!==$m[2])))throw new DomainException('Keine verfügbare Anschaffungsrechnung.');if($this->access()!==$club)throw new DomainException('Vereinszugang geändert.');return$r;
 }
}

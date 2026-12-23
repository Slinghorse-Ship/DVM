<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;use DomainException;
require_once __DIR__.'/InvoiceInbox.php';
/** Read-only suggestions from this supplier's existing accounting, never from document prose. */
final class InvoiceAccountingSuggestions
{
 public function __construct(private PDO $db,private string $actor){}
 public function suggest(string $document,string $supplier,string $date,array $positions,string $category,string $purpose='general',string $activity=''):array
 {
  $finance=new Finance($this->db,$this->actor);if(!$finance->canRead())throw new DomainException('Finanz-Leserecht erforderlich.');
  $doc=(new Documents($this->db,$this->actor))->document($document);
  $contact=(new Registry($this->db,$this->actor))->contact($supplier);
  if($contact['kind']!=='organisation'||!in_array('finance',$doc['scopes'],true)||$doc['club_id']!==$contact['club_id'])throw new DomainException('Rechnung und Firmenkontakt prüfen.');
  if(!array_is_list($positions)||count($positions)>50)throw new DomainException('Höchstens 50 Positionen prüfen.');
  foreach($positions as $row)if(!is_array($row)||!is_string($row['description']??null)||mb_strlen($row['description'])>300||!in_array($row['tax_rate']??null,['0','7','19'],true))throw new DomainException('Positionsangaben prüfen.');
  $context=InvoiceInbox::purposeData($purpose);$empty=array_fill(0,count($positions),null);
  if(!$positions||!isset(Finance::CATEGORIES[$category]))return $empty;
  $year=TaxCatalog::documentYear($date);if(!TaxCatalog::hasYear($year))return $empty;
  $params=[$contact['club_id'],$supplier,$category,sprintf('%04d-01-01',$year),sprintf('%04d-12-31',$year)];
  $event=in_array($context['type'],['appointment','artist','gema'],true);
  if($event){
   $where='EXISTS(SELECT 1 FROM finance_event_assignments a WHERE a.club_id=e.club_id AND a.entry_id=e.id AND a.purpose=? AND a.event_id=?)';
   array_push($params,$context['type'],$context['reference']);
  }else{
   $reviewContext=InvoiceInbox::historyContext($context['type'],$activity);
   if($reviewContext==='')return $empty;
   // An exact reviewed purpose is required. Free-text notes and old unclassified rows are never evidence.
   $where="EXISTS(SELECT 1 FROM invoice_position_details d WHERE d.club_id=p.club_id AND d.entry_id=p.entry_id
      AND d.ordinal=p.ordinal AND JSON_UNQUOTE(JSON_EXTRACT(d.details_json,'$.review_context'))=?
      AND JSON_UNQUOTE(JSON_EXTRACT(d.details_json,'$.reviewed'))='true')
      AND NOT EXISTS(SELECT 1 FROM finance_event_assignments a WHERE a.club_id=e.club_id AND a.entry_id=e.id)";
   $params[]=$reviewContext;
  }
  $q=$this->db->prepare("SELECT p.description,p.sphere,p.account_code,p.tax_rate,p.catalog_year FROM accounting_positions p
    JOIN finance_entries e ON e.club_id=p.club_id AND e.id=p.entry_id
    JOIN finance_supplier_contacts s ON s.club_id=e.club_id AND s.entry_id=e.id
    WHERE p.club_id=? AND s.contact_id=? AND e.kind='expense' AND e.status!='cancelled' AND e.category=?
      AND e.document_date BETWEEN ? AND ? AND $where
      AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id) LIMIT 10001");
  $q->execute($params);
  $catalog=$finance->taxAccounts($year);
  $key=static fn(array $p)=>$p['tax_rate'].'/'.mb_strtolower(preg_replace('/\s+/u',' ',trim($p['description'])));
  $matches=[];$count=0;
  while($p=$q->fetch(PDO::FETCH_ASSOC)){
   if(++$count>10000){$q->closeCursor();return $empty;}
   if((int)$p['catalog_year']!==$year)continue;
   $id=$key($p);$a=$catalog[$p['account_code']]??null;
   $value=[$p['sphere'],$p['account_code']];
   if(!$a||!$a['active']||TaxCatalog::sphereOf((string)$p['sphere'])===''||$p['sphere']==='9'
      ||(array_key_exists($id,$matches)&&$matches[$id]!==$value))$matches[$id]=null;
   else $matches[$id]=$value;
  }
  $out=[];
  foreach($positions as $row){
   $match=trim($row['description'])!==''?($matches[$key($row)]??null):null;
   // Past input tax treatment is never a decision for a new receipt.
   $out[]=$match?['sphere'=>$match[0],'account'=>$match[1],'booking_key'=>'',
      'notice'=>'Vorschlag aus früherer Kontierung mit SKR42 '.$year.'. Bitte prüfen.']:null;
  }
  return $out;
 }
}

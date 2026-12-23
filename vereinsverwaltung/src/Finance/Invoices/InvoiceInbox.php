<?php declare(strict_types=1);
namespace Kulturhus\Verein;
require_once __DIR__.'/InvoiceSupplierContacts.php';
require_once __DIR__.'/InvoicePositionReview.php';
require_once __DIR__.'/InvoiceInventoryCreate.php';
require_once __DIR__.'/InvoiceAcquisitionLinks.php';
use PDO;use DomainException;
final class InvoiceInbox
{
 public function __construct(private PDO $db,private string $actor){}
 /** A purpose organises the invoice; it never determines a tax sphere or VAT key. */
 public static function purposeOptions():array
 {
  return [
   'general'=>['label'=>'Keine besondere Vorgangsverknüpfung','category'=>'general','hint'=>'Wählen Sie bei einer Ausgabe für eine Veranstaltung den zugehörigen Termin. Die Verwendung des Einkaufs geben Sie separat an.'],
   'membership'=>['label'=>'Mitgliedschaft / Vereinswerbung','category'=>'membership','hint'=>'Zum Beispiel Flyer oder Werbemittel für neue Mitglieder. Die Ausgabe gehört in der Regel zum ideellen Bereich.'],
   'new_item'=>['label'=>'Inventar / Anschaffung','category'=>'inventory','hint'=>'Zum Beispiel Geräte, Möbel oder Zubehör. Der Gesamtbetrag bleibt am Originalbeleg nachvollziehbar.'],
   'insurance'=>['label'=>'Versicherung','category'=>'insurance','hint'=>'Welche Tätigkeit ist versichert? Eine Vereinsversicherung und eine Veranstaltung können unterschiedlich zuzuordnen sein.'],
   'artist'=>['label'=>'Künstler oder Band','category'=>'artist','hint'=>'Wählen Sie die zugehörige Veranstaltung. Die Art der Veranstaltung ist für die Sphäre entscheidend.'],
   'gema'=>['label'=>'GEMA / Musikrechte','category'=>'gema','hint'=>'Wählen Sie die zugehörige Veranstaltung. Die Rechnung wird auch dort bei GEMA verknüpft.'],
   'appointment'=>['label'=>'Veranstaltung / Werbemittel','category'=>'culture','hint'=>'Wählen Sie die zugehörige Veranstaltung, zum Beispiel für Plakate, Raummiete oder Veranstaltungstechnik.'],
   'mixed'=>['label'=>'Mehrere Zwecke / gemischte Rechnung','category'=>'general','hint'=>'Zum Beispiel Büromaterial und Waren für den Verkauf auf einer Rechnung. Die genaue Zuordnung kann intern später ergänzt werden.'],
  ];
 }
 /** The form and total-only saves share these rules. An activity does not prove a right to deduct VAT. */
 public static function allocationRules(array $preferences):array
 {
  $rules=[];
  $add=static function(string $key,string $category,string $sphere,string $account,string $title,bool $useDefault=true)use(&$rules,$preferences){
   if($useDefault&&($preferences[$category]??'')!=='')$sphere=$preferences[$category];
   $rules[$key]=compact('category','sphere','account','title');
  };
  $add('membership','membership','1','66310','Mitglieder gewinnen und über den Verein informieren');
  $add('club','general','1','68150','Allgemeine Vereinsarbeit und Bürobedarf');
  $add('asset_consumable','inventory','1','68150','Verbrauchsmaterial');
  $add('asset_equipment','inventory','1','06300','Langlebige Ausstattung');
  $add('rent','rooms','2','','Vermietung oder Geldanlage');
  $add('sales','culture','4','66310','Werbung für den Verkauf oder für Sponsoren');
  $add('goods','culture','4','','Waren zum Weiterverkauf',false);
  foreach(['event'=>'66310','event_cost'=>''] as $area=>$account){
   $add($area.'_ideell','culture','1',$account,'Kostenlose Vereinsveranstaltung ohne Verkauf',false);
   $add($area.'_purpose','culture','3',$account,'Veranstaltung im bestätigten Zweckbetrieb',false);
   $add($area.'_business','culture','4',$account,'Verkauf bei einer Veranstaltung',false);
  }
  return $rules;
 }

 /** Only retain reviewed, structured context. Never infer a purpose from notes or a supplier name. */
 public static function historyContext(string $type,string $activity):string
 {
  if(!in_array($type,['general','membership','new_item','insurance'],true)
     ||!isset(self::allocationRules([])[$activity])||str_starts_with($activity,'event_'))return '';
  return $type.'/'.$activity;
 }

 private function classification(array $data,string $date):array
 {
  if(!array_key_exists('classification_area',$data))return [];
  $area=(string)($data['classification_area']??'');$event=(string)($data['classification_event_kind']??'');$asset=(string)($data['classification_asset_kind']??'');$special=(string)($data['classification_special']??'none');$inputTax=(string)($data['classification_input_tax']??'unknown');$rate=(string)($data['classification_vat_rate']??'');
  $split=($data['use_invoice_positions']??'')==='1';
  if(!in_array($area,['membership','event','event_cost','club','asset','rent','sales','goods','uncertain'],true))throw new DomainException('Bitte den Verwendungszweck auswählen.');
  $isEvent=in_array($area,['event','event_cost'],true);
  if($isEvent&&!in_array($event,['ideell','purpose','business'],true))throw new DomainException('Bitte die Art der Veranstaltung auswählen.');
  if($area==='asset'&&!in_array($asset,['consumable','equipment'],true))throw new DomainException('Bitte die Art des Gegenstands auswählen.');
  if(!in_array($special,['none','mixed','foreign','credit','longterm','unclear'],true))throw new DomainException('Sonderfall prüfen.');
  if(!isset(InputTaxTreatment::OPTIONS[$inputTax]))throw new DomainException('Vorsteuerabzug prüfen.');
  if(!($split&&$rate==='')&&!in_array($rate,['0','7','19'],true))throw new DomainException('Steuersatz laut Originalrechnung auswählen.');
  if(($data['payment_source']??'none')==='private_advance'&&($data['invoice_recipient']??'club')!=='club')$inputTax='none';
  $activity=$isEvent?$area.'_'.$event:($area==='asset'?'asset_'.$asset:$area);
  $preferences=(new FinancePreferences($this->db,$this->actor))->data()['category_spheres'];
  $rules=self::allocationRules($preferences);
  $rule=$special==='none'?($rules[$activity]??null):null;
  $sphere=$rule['sphere']??'';$account=$rule['account']??'';
  if(!$split&&$rule&&isset($data['classification_rules'])&&$data['classification_rules']!==self::rulesVersion($rules)){
   throw new DomainException('Die Vorgaben des Vereins haben sich geändert. Bitte prüfen Sie die Zuordnung erneut.');
  }
  if(!$split&&$account!==''){
   $year=TaxCatalog::documentYear($date);$catalog=TaxCatalog::accounts(TaxCatalog::assignmentYear($year));
   if(!isset($catalog[$account])||empty($catalog[$account]['active']))throw new DomainException('Vorgeschlagenes Steuerkonto ist im SKR42-Katalog nicht aktiv. Bitte vor dem Speichern prüfen.');
  }
  $booking=$inputTax==='deductible'&&$account!==''?match($rate){'7'=>'8','19'=>'9',default=>''}:'';
  return ['activity'=>$rule?$activity:'','category'=>$rule['category']??'general','input_tax'=>$inputTax,
          'tax_rate'=>$rate,'sphere'=>$sphere,'account'=>$account,'booking_key'=>$booking];
 }

 public static function rulesVersion(array $rules):string
 {
  return hash('sha256',json_encode($rules,JSON_THROW_ON_ERROR));
 }

 /** Validate the complete reference before using it to narrow accounting history. */
 public static function purposeData(string $purpose):array
 {
  $parts=explode('|',$purpose);$type=$parts[0];
  if(!isset(self::purposeOptions()[$type])&&$type!=='item')throw new DomainException('Rechnungszweck prüfen.');
  $specific=in_array($type,['item','appointment','artist','gema'],true);$count=$type==='gema'?3:($specific?2:1);
  if(count($parts)!==$count)throw new DomainException('Rechnungszweck und zugehörigen Vorgang prüfen.');
  $reference=$parts[1]??'';
  if($specific&&($reference===''||strlen($reference)>150||preg_match('/[\x00-\x1f\x7f]/',$reference)))throw new DomainException('Bitte den zugehörigen Vorgang auswählen.');
  if($type==='gema'&&(!ctype_digit($parts[2])||strlen($parts[2])>10))throw new DomainException('GEMA-Stand prüfen.');
  return ['type'=>$type,'reference'=>$reference,'version'=>$type==='gema'?(int)$parts[2]:null];
 }
 private function incoming(array $doc,?array $mailOrigins=null):?array
 {
  if($doc['origin']!=='upload'||$doc['kind']!=='receipt'||!in_array('finance',$doc['scopes'],true)||!in_array($doc['state'],['active','archived'],true))return null;
  $entries=array_values(array_filter($doc['links'],fn($l)=>$l['source_type']==='entry'));
  $doc['inbox_status']=$doc['state']==='archived'?'archived':($entries?'assigned':'open');$doc['entry_links']=$entries;
  $doc['mail_origins']=$mailOrigins??($this->mailOrigins($doc['club_id'],[$doc['id']])[$doc['id']]??[]);
  return $doc;
 }
 private function mailOrigins(string $club,array $ids):array
 {
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $q=$this->db->prepare("SELECT document_id,sender,subject,received_at,imported_at FROM invoice_mail_imports
   WHERE club_id=? AND document_id IN ($marks) ORDER BY document_id,imported_at");
  $q->execute([$club,...array_values($ids)]);
  return $q->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);
 }
 public function pageDocuments(array $ids):array
 {
  $club=Permissions::finance($this->db,$this->actor)['club_id'];
  if(!$ids)return [];
  try{$docs=(new Documents($this->db,$this->actor))->documentPage($ids);}
  catch(DomainException $error){throw new DomainException('Eingangsrechnung nicht verfügbar.',0,$error);}
  $mail=$this->mailOrigins($club,$ids);
  $rows=[];
  foreach($docs as $doc){
   if($doc['club_id']!==$club)throw new DomainException('Eingangsrechnung nicht verfügbar.');
   $rows[]=$this->incoming($doc,$mail[$doc['id']]??[])??throw new DomainException('Eingangsrechnung nicht verfügbar.');
  }
  return $rows;
 }
 public function listing():array
 {
  if(!(new Finance($this->db,$this->actor))->canRead())throw new DomainException('Finanzleserecht erforderlich.');
  $documents=new Documents($this->db,$this->actor);$rows=[];
  foreach($documents->listing(['state'=>'all'])as$doc)if(($incoming=$this->incoming($doc))!==null)$rows[]=$incoming;
  return $rows;
 }
 public function document(string $id):array
 {
  if(!(new Finance($this->db,$this->actor))->canRead())throw new DomainException('Finanzleserecht erforderlich.');
  try{$doc=(new Documents($this->db,$this->actor))->documentPage([$id])[0];}catch(DomainException $error){throw new DomainException('Eingangsrechnung nicht verfügbar.',0,$error);}
  $page=$this->db instanceof MySqlDatabaseConnection?$this->db->pageRead():null;
  static $selected;
  $last=$page?($selected[$page]??null):null;
  if($last&&$last['actor']===$this->actor&&$last['doc']['club_id']===$doc['club_id']&&$last['doc']['id']===$id)return $last['doc'];
  $incoming=$this->incoming($doc)??throw new DomainException('Eingangsrechnung nicht verfügbar.');
  if($page){
   $selected??=new \WeakMap();
   $selected[$page]=['actor'=>$this->actor,'doc'=>$incoming];
  }
  return $incoming;
 }
 /** One deliberate save: existing Finance transaction includes original and optional purpose. */
 public static function suggestions(array $fields):array
 {
  $out=[];
  foreach(['Rechnungsnummer'=>'supplier_reference','Rechnungssteller'=>'counterparty'] as $label=>$field){$value=trim((string)($fields[$label]??''));if($value!==''&&!str_contains($value,' / ')&&!preg_match('/[\x00-\x1f]/',$value)&&strlen($value)<=($field==='counterparty'?200:120))$out[$field]=$value;}
  foreach(['Rechnungsdatum'=>'document_date','Fälligkeit'=>'due_date'] as $label=>$field){$value=(string)($fields[$label]??'');if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]))$out[$field]=$value;}
  $amount=trim((string)($fields['Rechnungsbetrag brutto']??''));
  if(($fields['Belegart']??'')==='Rechnung'&&($fields['Währung']??'')==='EUR'&&preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$amount)&&(float)$amount>0)$out['amount']=str_replace('.',',',$amount);
  if(isset($out['amount'])){
   $rate=self::suggestedVatRate($fields,Finance::cents($amount));
   if($rate!==null)$out['classification_vat_rate']=$rate;
  }
  return $out;
 }

 /** Compute one consistent suggestion for cached XML/PDF and an interactive OCR response. */
 public static function taxHint(array $result):array
 {
  $fields=$result['fields']??[];
  $empty=['rate'=>'','mixed'=>false,'check'=>false];
  if(($result['state']??'')!=='ready'||($fields['Belegart']??'')!=='Rechnung'||($fields['Währung']??'')!=='EUR')return $empty;
  $rates=[];$check=!empty($result['items_truncated']);
  $collect=static function(string $value)use(&$rates,&$check){
   foreach(explode('/',$value) as $raw){
    $raw=trim($raw);
    if($raw==='')continue;
    if(preg_match('/^(0|7|19)(?:[,.]0+)?\s*%?$/Du',$raw,$m))$rates[$m[1]]=true;
    else $check=true;
   }
  };
  foreach(['Umsatzsteuersatz','Steuersatz','Mehrwertsteuersatz','VAT rate'] as $label)$collect((string)($fields[$label]??''));
  foreach($result['items']??[] as $item){
   $collect((string)($item['tax_rate']??''));
   $category=$item['tax_category']??'';
   $lineRate=preg_replace('/[,.]0+$/D','',trim((string)($item['tax_rate']??'')));
   if($category!==''&&!match($category){
    'S'=>in_array($lineRate,['7','19'],true),
    'Z'=>$lineRate==='0',
    default=>false
   })$check=true;
  }
  $mixed=count($rates)>1;
  $rate=self::suggestions($fields)['classification_vat_rate']??'';
  if($rate!==''&&$rates&&!isset($rates[$rate]))$check=true;
  if($rate===''&&($rates||isset($fields['Umsatzsteuerkategorie'])))$check=true;
  return ['rate'=>$mixed||$check?'':$rate,'mixed'=>$mixed,'check'=>$check&&!$mixed];
 }

 /** A single rate is only a proposal. Mixed rates and special cases need review. */
 private static function suggestedVatRate(array $fields,int $gross):?string
 {
  $rate=null;
  foreach(['Umsatzsteuersatz','Steuersatz','Mehrwertsteuersatz','VAT rate'] as $label){
   $value=trim((string)($fields[$label]??''));
   if($value==='')continue;
   if(!preg_match('/^(0|7|19)(?:[,.]0+)?\s*%?$/Du',$value,$m)||($rate!==null&&$rate!==$m[1]))return null;
   $rate=$m[1];
  }
  $category=trim((string)($fields['Umsatzsteuerkategorie']??''));
  if($category!=='' && !match($category){
   'S'=>in_array($rate,['7','19'],true),
   'Z'=>$rate==='0',
   default=>false,
  })return null;
  try{
   $tax=isset($fields['Umsatzsteuerbetrag'])?Finance::cents((string)$fields['Umsatzsteuerbetrag']):null;
   $net=isset($fields['Rechnungsbetrag netto'])?Finance::cents((string)$fields['Rechnungsbetrag netto']):null;
  }catch(DomainException){return null;}
  if($tax===null && $net===null)return $rate;
  $net??=$gross-$tax;
  $tax??=$gross-$net;
  if($net<=0||$tax<0||$net+$tax!==$gross)return null;
  // A zero tax amount alone does not distinguish zero rating from exemption.
  if($tax===0 && $rate===null)return null;
  foreach($rate===null?['7','19']:[$rate] as $candidate){
   if(intdiv($net*(int)$candidate+50,100)===$tax)return $candidate;
  }
  return null;
 }
 public function existingReceipt(string $document,?string $exclude=null):?array
 {
  $a=Permissions::finance($this->db,$this->actor,false);
  $source=$this->document($document);
  if(empty($source['sha256'])||($source['mime']??'')!=='application/pdf')return null;
  // A matching digest can belong to an old revision. When saving, both
  // the matching file and the latest revision must come from locking reads.
  $lock=$exclude!==null?' FOR SHARE NOWAIT':'';
  $q=$this->db->prepare("SELECT e.id,e.display_number,e.status,e.paid_on FROM document_files f
   JOIN document_links l ON l.club_id=f.club_id AND l.document_id=f.document_id AND l.source_type='entry'
   JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.source_id
   WHERE f.club_id=? AND f.sha256=? AND f.document_id<>? AND e.id<>? AND e.kind='expense'
   AND e.status<>'cancelled' AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
   AND f.revision=(SELECT v.revision FROM document_files v FORCE INDEX (PRIMARY)
     WHERE v.club_id=f.club_id AND v.document_id=f.document_id
     ORDER BY v.club_id DESC,v.document_id DESC,v.revision DESC LIMIT 1$lock)
   ORDER BY e.number LIMIT 1$lock");
  $q->execute([$a['club_id'],$source['sha256'],$document,$exclude??'']);
  return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }
 public function create(string $document,int $version,array $data,string $key,string $purpose,string $reference,?Registry $registry=null):string
 {
  $finance=new Finance($this->db,$this->actor);if(!$finance->canWrite())throw new DomainException('Finanzschreibrecht erforderlich.');
  $data=InvoiceRecipientTax::prepareInvoice($data);
  $dueDateMissing=trim((string)($data['due_date']??''))==='';
  if($dueDateMissing)$data['due_date']=trim((string)($data['document_date']??''));
  if($finance->inputTaxEligibility()==='no'){
   $data['classification_input_tax']='none';
   if(is_array($data['invoice_positions']??null))foreach($data['invoice_positions'] as &$position)if(is_array($position))$position['input_tax']='none';
   unset($position);
  }
  $reference=trim($reference);if(strlen($reference)>120||preg_match('/[\x00-\x1f\x7f]/',$reference))throw new DomainException('Rechnungsnummer des Lieferanten prüfen.');
  $parts=explode('|',$purpose);$type=self::purposeData($purpose)['type'];
  $classification=$this->classification($data,(string)($data['document_date']??''));
  $data['category']=$classification['category']??$data['category']??'general';
  $review=InvoicePositionReview::form($data);
  if($review){
   $data['positions']=$review['positions'];
   if($review['tax_rounding'])$data['tax_rounding']=$review['tax_rounding'];
   $context=self::historyContext($type,$classification['activity']??'');
   if($context!=='')foreach($review['positions'] as $i=>$row){
    if($row['sphere']!==''&&$row['account']!=='')
     $review['details'][$i+1]['review_context']=$context;
   }
  }
  $classificationDescription=trim((string)($data['description']??''));if($classificationDescription==='')$classificationDescription='Eingangsrechnung';
  if(!$review&&$classification)$data['positions']=[['description'=>$classificationDescription,'amount'=>(string)($data['amount']??''),'tax_rate'=>$classification['tax_rate'],'sphere'=>$classification['sphere'],'account'=>$classification['account'],'booking_key'=>$classification['booking_key'],'input_tax'=>$classification['input_tax']]];
  $acquisitionLinks=InvoiceAcquisitionLinks::prepare($this->db,$this->actor,$document,$data,$review);
  $newItems=InvoiceInventoryCreate::requests($this->db,$this->actor,$data,$review);
  foreach($newItems as $ordinal=>$request)$review['details'][$ordinal]['new_inventory']=$request;
  $itemRefs=$data['item_refs']??[];if(!is_array($itemRefs)||count($itemRefs)>50)throw new DomainException('Bitte höchstens 50 Gegenstände auswählen.');
  $items=[];foreach($itemRefs as $ref){if(!is_string($ref)||!preg_match('/^([a-f0-9]{32})\|(\d+)$/D',$ref,$m))throw new DomainException('Gegenstandsauswahl prüfen.');if(isset($items[$m[1]]))throw new DomainException('Ein Gegenstand ist in dieser Rechnung mehrfach zugeordnet. Entferne die doppelte oder widersprüchliche Zuordnung ausdrücklich; es wird keine Version automatisch übernommen.',422);$items[$m[1]]=(int)$m[2];}
  $positions=$data['item_positions']??[];if(!is_array($positions))throw new DomainException('Positionsangaben prüfen.');$itemNotes=[];foreach($items as $id=>$v){$position=$positions[$id]??'';if(!is_string($position)||strlen($position)>300||preg_match('/[\x00-\x1f]/',$position))throw new DomainException('Position laut Rechnung bitte als kurzen Text eingeben.');$itemNotes[$id]=trim($position);}
  if($review)foreach($review['links'] as $ordinal=>$linkedItems)foreach($linkedItems as $id=>$itemVersion){if(isset($items[$id])&&$items[$id]!==$itemVersion)throw new DomainException('Gegenstandsversionen passen nicht zusammen.');$items[$id]=$itemVersion;$itemNotes[$id]=trim(($itemNotes[$id]??'').' Position '.$ordinal);}
  $supplier=trim((string)($data['supplier_contact']??''));$supplierVersion=(int)($data['supplier_version']??0);if($supplier!==''){$supplierRow=(new InvoiceSupplierContacts($this->db,$this->actor))->checked($supplier,$supplierVersion);$data['counterparty']=$supplierRow['name'];}
  $data['kind']='expense';$note=trim((string)($data['notes']??''));$purposeNote=match($type){'insurance'=>'Versicherung','new_item'=>'Inventar / Anschaffung','mixed'=>'Gemischte Rechnung',default=>''};$data['notes']=($dueDateMissing?'Zahlbar bis nicht auf Rechnung angegeben.\n':'').($reference!==''?'Lieferanten-Rechnungsnummer: '.$reference."\n":'').($purposeNote!==''?'Zweck: '.$purposeNote."\n":'').$note;
  $paymentSource=(string)($data['payment_source']??'none');$reimbursementContact=(string)($data['reimbursement_contact']??'');$invoiceRecipient=(string)($data['invoice_recipient']??'');
  if(!in_array($paymentSource,['none','club','private_advance'],true))throw new DomainException('Zahlungsweg prüfen.');
  if($paymentSource==='private_advance'&&($reimbursementContact===''||!isset(ExpenseReimbursements::RECIPIENTS[$invoiceRecipient])))throw new DomainException('Für eine private Vorleistung Mitglied und Rechnungsempfänger auswählen.');
  $paidOn=$paymentSource==='club'?(string)($data['club_paid_on']??''):null;
  $paymentNote=$paymentSource==='club'?(string)($data['club_payment_note']??''):'';
  if($items){
   $inventory=new Inventory($this->db,$this->actor);
   if(!$inventory->canWrite())throw new DomainException('Inventar-Schreibrecht für die Gegenstandszuordnung erforderlich.');
   $itemsById=$inventory->invoiceItems(array_keys($items),true);
   foreach($items as $id=>$itemVersion){
    $item=$itemsById[$id];
    $data['notes'].="\nInventar: ".$item['code'].' · '.$item['name'].($itemNotes[$id]!==''?' – Position laut Rechnung: '.$itemNotes[$id]:'');
   }
  }
  return $finance->createEntry($data,$key,function($entry)use($document,$version,$parts,$type,$registry,$supplier,$supplierVersion,$items,$itemNotes,$review,$newItems,$acquisitionLinks,$paymentSource,$reimbursementContact,$invoiceRecipient,$key,$paidOn,$paymentNote){
   if($paymentSource==='private_advance')(new ExpenseReimbursements($this->db,$this->actor))->createForEntry($entry,$reimbursementContact,$invoiceRecipient,$key);
   InvoiceAcquisitionLinks::assertCurrent($this->db,$this->actor,$document,$acquisitionLinks);
   $documents=new Documents($this->db,$this->actor);$before=$documents->document($document);$alreadyLinked=(bool)array_filter($before['links'],fn($link)=>$link['source_type']==='entry'&&$link['source_id']===$entry);
   if(!$alreadyLinked&&($prior=$this->existingReceipt($document,$entry))){
    throw new DomainException('Dieses PDF ist bereits als '.$prior['display_number'].' erfasst. Bitte den vorhandenen Beleg öffnen. Es wurde keine zweite Ausgabe gespeichert.',409);
   }
   if(!$alreadyLinked&&$items){
    $inventory=new Inventory($this->db,$this->actor);
    if(!$inventory->canWrite())throw new DomainException('Inventar-Schreibrecht für die Gegenstandszuordnung erforderlich.');
    $itemsById=$inventory->invoiceItems(array_keys($items),true);
    foreach($items as $id=>$itemVersion){
     $item=$itemsById[$id];
     if(!(int)$item['active']||(int)$item['version']!==$itemVersion)
      throw new DomainException('Ein ausgewählter Gegenstand wurde geändert oder archiviert. Bitte neu öffnen.');
    }
   }
   $extra=$type==='item'?[['type'=>'item','id'=>$parts[1]]]:[];
   if(!$alreadyLinked&&in_array($type,['appointment','artist','gema'],true)){
    $event=($registry??new Registry($this->db,$this->actor))->appointment($parts[1]);
    $club=Permissions::actor($this->db,$this->actor)['club_id'];
    if(($event['club_id']??'')!==$club)throw new DomainException('Termin gehört nicht zu diesem Verein.');
    $this->db->prepare('INSERT INTO finance_event_assignments(club_id,entry_id,event_id,purpose,event_title,starts_at,location,actor_id,created_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$club,$entry,$parts[1],$type,$event['title'],$event['starts_at'],$event['location']??'',$this->actor,gmdate('c')]);
    DocumentCatalog::register($this->db,$club,'appointment',$parts[1]);
    $extra[]=['type'=>'appointment','id'=>$parts[1]];
   }
   foreach($items as $id=>$itemVersion)$extra[]=['type'=>'item','id'=>$id,'position'=>$itemNotes[$id]];
   $documents->linkExpense($document,$version,$entry,0,$extra);
   if($alreadyLinked){InvoiceInventoryCreate::assertReplay($this->db,$this->actor,$entry,$newItems,$review);return;}
   if($paidOn!==null)(new InvoicePaymentReports($this->db,$this->actor))->save($entry,1,0,$paidOn,$paymentNote,$key);
   if($review)InvoicePositionReview::save($this->db,$this->actor,$entry,$review);
   if($newItems)InvoiceInventoryCreate::createForEntry($this->db,$this->actor,$entry,$newItems);
   if($supplier!=='')(new InvoiceSupplierContacts($this->db,$this->actor))->link($entry,$supplier,$supplierVersion);
   if($type==='gema')(new EventGema($this->db,$this->actor,$registry??new Registry($this->db,$this->actor)))->linkInvoice($parts[1],(int)$parts[2],$entry);
  },function(string$entry)use($document,$newItems,$review,$finance,$paidOn,$paymentNote,$key):void{
   $identity=Permissions::actor($this->db,$this->actor);(new Documents($this->db,$this->actor))->document($document,true);
   $q=$this->db->prepare("SELECT document_id FROM document_links WHERE club_id=? AND document_id=? AND source_type='entry' AND source_id=? FOR SHARE");$q->execute([$identity['club_id'],$document,$entry]);
   if(!$q->fetchColumn()||$finance->entry($entry)['kind']!=='expense')throw new DomainException('Diese ursprüngliche Vorgangskennung gehört nicht zu einem Beleg dieser Originalrechnung.',409);
   (new InvoicePaymentReports($this->db,$this->actor))->assertCreationReport($entry,$key,$paidOn,$paymentNote);
   InvoiceInventoryCreate::assertReplay($this->db,$this->actor,$entry,$newItems,$review);
  });
 }
 public function eventAssignment(string $entry):?array
 {
  $finance=new Finance($this->db,$this->actor);
  $e=$finance->entry($entry);
  if($finance->emptyReceiptPanel($entry,'event'))return null;
  $q=$this->db->prepare('SELECT * FROM finance_event_assignments WHERE club_id=? AND entry_id=?');$q->execute([$e['club_id'],$entry]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
 }
 public function archive(string $id,int $version,bool $archive,string $reason):void
 {
  if(!(new Finance($this->db,$this->actor))->canWrite())throw new DomainException('Finanzschreibrecht erforderlich.');
  $doc=$this->document($id);if($doc['entry_links'])throw new DomainException('Zugeordnete Originale können im Rechnungseingang nicht ausgeblendet werden.');
  (new Documents($this->db,$this->actor))->update($id,$version,['title'=>$doc['title'],'kind'=>$doc['kind'],'document_date'=>$doc['document_date'],'folder'=>$doc['folder_id'],'notes'=>$doc['notes'],'links'=>array_map(fn($l)=>$l['source_type'].':'.$l['source_id'],$doc['links']),'state'=>$archive?'archived':'active','reason'=>$reason],static function(array $locked){if(array_filter($locked['links'],fn($link)=>$link['source_type']==='entry'))throw new DomainException('Die Datei wurde inzwischen einem Finanzbeleg zugeordnet.');});
 }
}

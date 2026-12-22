<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

require_once dirname(__DIR__, 2).'/Finance/Invoices/InvoiceRecognition.php';

/** Derived follow-up work; deliberately no writable completion flag or tax assessment. */
final class TaxReviewQueue
{
    public function __construct(private PDO $db,private string $actor){}

    private static function reasons(string $sphere,string $account,?int $catalog,int $year):array
    {
        $out=[];
        if($sphere==='')$out['missing_sphere']='Den passenden Vereinsbereich (Sphäre) auswählen.';
        elseif(TaxCatalog::sphereOf($sphere)==='')$out['unknown_sphere']='Die nicht bekannte Sphäre prüfen und korrigieren.';
        elseif($sphere==='9')$out['technical_sphere']='Den technischen Sammelposten einem fachlichen Vereinsbereich zuordnen.';
        if($account==='')$out['missing_account']='Ein passendes Steuerkonto auswählen.';
        elseif($catalog!==$year||!TaxCatalog::hasYear($catalog))$out['unknown_catalog']='Die gespeicherte Kontenplanbasis passt nicht zu einem unterstützten Katalog des ausgewählten Jahres. Am Original und an der damaligen Buchhaltung prüfen.';
        return $out;
    }
    private static function inputTaxReasons(array $row):array
    {
        if(($row['entry_kind']??$row['kind']??'')!=='expense')return [];
        $row['entry_kind']='expense';$issues=InputTaxTreatment::exportIssues($row);
        return $issues?['input_tax_review'=>implode(' · ',$issues).'. In den Belegpositionen prüfen; Umsatzsteuer laut Original erhalten.']:[];
    }

    /**
     * Read metadata only; immutable document_files.sha256 binds the current cache.
     * XML/embedded_xml recognition caches work too. EInvoiceInspection has no
     * persisted field cache; a detail view or KoSIT report alone cannot establish
     * an invoice year here. Such files remain undated until captured/recorded.
     */
    private function inboxRows(int $year):array
    {
        $documents=new Documents($this->db,$this->actor);
        $dated=[];$undated=[];
        foreach($documents->openReceiptMetadata(InvoiceRecognition::VERSION) as $doc){
            $decoded=is_string($doc['fields_json'])?json_decode($doc['fields_json'],true):null;
            $fields=is_array($decoded)?array_filter($decoded,static fn($value)=>is_string($value)&&strlen($value)<=500):[];
            $suggestions=InvoiceInbox::suggestions($fields);
            $date=$suggestions['document_date']??'';
            $dateKnown=$date!==''&&(int)substr($date,0,4)>=2000&&(int)substr($date,0,4)<=(int)date('Y');
            if($dateKnown&&(int)substr($date,0,4)!==$year)continue;
            $cents=null;if(isset($suggestions['amount'])){try{$cents=Finance::cents($suggestions['amount']);}catch(DomainException){}}
            $row=['id'=>'inbox:'.$doc['id'],'number'=>$suggestions['supplier_reference']??'Eingangsrechnung','title'=>$doc['title'],
                'counterparty'=>$suggestions['counterparty']??'','cents'=>$cents,'date'=>$dateKnown?$date:$doc['document_date'],
                'date_basis'=>$dateKnown?'recognition':'document_fallback','basis'=>[
                    $dateKnown?'Rechnungsdatum aus der aktuellen Erkennung; am Original noch prüfen.':'Rechnungsjahr noch ungeklärt. Angezeigt wird nur das Dokumentdatum; keine Zuordnung zum gewählten Steuerjahr.',
                    $cents===null?'Rechnungsbetrag noch am Original prüfen.':'Erkannter Bruttobetrag, noch nicht gebucht oder als Zahlung berücksichtigt.'
                ],'reasons'=>[['code'=>'unrecorded_invoice','message'=>'Rechnung noch nicht erfasst. Original und Angaben im Rechnungseingang prüfen und zuordnen.']],
                'url'=>'?'.http_build_query(['view'=>'finance','tab'=>'inbox','status'=>'open','inbox_doc'=>$doc['id']])];
            if(!$dateKnown)$row['reasons'][]=['code'=>'invoice_year_unknown','message'=>'Das Rechnungsdatum am Original prüfen; das Dokumentdatum kann nur der Eingangstag sein.'];
            if($dateKnown)$dated[]=$row;else $undated[]=$row;
        }
        return [$dated,$undated];
    }

    /** One row per receipt, independent of payment and of the bank work list. */
    public function pendingEntries():array
    {
        $result=$this->pendingEntrySelection('','');
        unset($result['years']);
        return $result;
    }

    /** Keep the year picker complete, retaining details only for matching receipts. */
    public function pendingEntrySelection(string $yearFilter,string $search):array
    {
        $a=Permissions::finance($this->db,$this->actor,false);
        $years=[];
        $rows=iterator_to_array($this->pendingReceipts($a['club_id'],$yearFilter,$search,$years),false);
        return ['years'=>array_keys($years),'rows'=>$rows,'can_write'=>$a['finance_access']==='write'];
    }

    /** Keep group counts and the year picker complete even when showing only 25 receipts. */
    public function pendingEntryPage(string $yearFilter,string $search,string $selected,int $page):array
    {
        $counts=['missing'=>0,'provisional'=>0,'check'=>0,'history'=>0];
        if($selected!==''&&!isset($counts[$selected]))throw new DomainException('Ungültiger Filter.');
        $a=Permissions::finance($this->db,$this->actor,false);
        $years=[];$page=max(1,min(2000,$page));$size=25;
        $include=$selected!==''?[$selected]:['missing','provisional','check'];
        $groups=array_fill_keys($include,[]);
        foreach($this->pendingReceipts($a['club_id'],$yearFilter,$search,$years) as $row){
            $group=$row['group'];
            $counts[$group]++;
            // Rows beyond this prefix cannot enter this page, even if a later
            // receipt belongs to a higher-priority group. Keep stale links valid.
            if(isset($groups[$group])&&$counts[$group]<=$page*$size)$groups[$group][]=$row;
        }
        $total=$counts['missing']+$counts['provisional']+$counts['check'];
        $pages=max(1,(int)ceil(($selected===''?$total:$counts[$selected])/$size));
        $page=min($page,$pages);
        $rows=array_slice(array_merge(...array_values($groups)),($page-1)*$size,$size);
        return compact('counts','total','page','pages','rows')+['years'=>array_keys($years),'can_write'=>$a['finance_access']==='write'];
    }

    /** One ordered stream. Sort only the positions of a single receipt, so
     * MySQL can follow the club/date/number index without a joined filesort. */
    private function pendingReceipts(string $club,string $yearFilter,string $search,array &$years):\Generator
    {
        $sql="SELECT e.id,e.display_number,e.number,e.document_date,e.kind,e.counterparty,e.amount_cents,
            p.ordinal,p.account_code,p.account_name,p.sphere,p.catalog_year,p.tax_rate,p.booking_key,p.input_tax
            FROM finance_entries e LEFT JOIN accounting_positions p ON p.club_id=e.club_id AND p.entry_id=e.id
            WHERE e.club_id=? AND e.status<>'cancelled' AND NOT EXISTS
            (SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
            ORDER BY e.document_date DESC,e.number DESC LIMIT 50001";
        $buffered=$this->db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $q=null;
        try{
            $this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
            $q=$this->db->prepare($sql);
            $q->execute([$club]);
            $n=0;$item=null;$positions=[];
            foreach($q as $d){
                if(++$n>50000)throw new DomainException('Über 50.000 Positionen. Bitte die Kassenprüfung nach Jahr öffnen.');
                if($item!==null&&$item['id']!==$d['id']){
                    yield self::pendingReceipt($item,$positions);
                    $item=null;$positions=[];
                }
                $year=(int)substr($d['document_date'],0,4);
                $issues=self::reasons((string)$d['sphere'],(string)$d['account_code'],isset($d['catalog_year'])?(int)$d['catalog_year']:null,$year)+self::inputTaxReasons($d);
                if(!$issues)continue;
                $years[$year]=true;
                if($yearFilter!==''&&(int)$yearFilter!==$year)continue;
                $number=$d['display_number']?:sprintf('KH-%05d',$d['number']);
                if($search!==''&&mb_stripos($number.' '.$d['counterparty'],$search)===false)continue;
                $item??=['id'=>$d['id'],'number'=>$number,'year'=>$year,'date'=>$d['document_date'],
                    'amount'=>(int)$d['amount_cents'],'who'=>$d['counterparty'],'issues'=>[],'reference'=>true,'accounts'=>[]];
                $item['reference']=$item['reference']&&$year<TaxCatalog::HISTORICAL_REFERENCE&&(int)$d['catalog_year']===TaxCatalog::HISTORICAL_REFERENCE;
                $positions[(int)$d['ordinal']]=[$issues,$d['account_code'],$d['account_name']];
            }
            if($item!==null)yield self::pendingReceipt($item,$positions);
        }finally{
            try{if($q)$q->closeCursor();}
            finally{$this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);}
        }
    }

    private static function pendingReceipt(array $item,array $positions):array
    {
        ksort($positions);
        foreach($positions as [$issues,$code,$name]){
            if($code!=='')$item['accounts'][(string)$code]=$name;
            $item['issues']+=$issues;
        }
        $issues=$item['issues'];
        if($item['reference']&&array_keys($issues)===['unknown_catalog'])$item['group']='history';
        else $item['group']=array_intersect(['missing_account','missing_sphere','unknown_sphere'],array_keys($issues))?'missing':
            (isset($issues['technical_sphere'])?'provisional':'check');
        return $item;
    }

    public function build(int $year):array
    {
        if(!$this->db->inTransaction()){
            return Permissions::lockedRead($this->db,$this->actor,fn()=>$this->build($year));
        }
        $actor=Permissions::actor($this->db,$this->actor);
        if(!in_array($actor['finance_access'],['read','write'],true))throw new DomainException('Finanzleserecht erforderlich.');
        if($year<2000||$year>(int)date('Y'))throw new DomainException('Ein Jahr zwischen 2000 und dem laufenden Jahr wählen.');
        $report=(new TaxAnnualReport($this->db,$this->actor))->build($year);$rows=[];
        $query=$this->db->prepare("SELECT e.id,e.kind,e.display_number,e.number,e.description,e.counterparty,e.amount_cents,e.document_date,p.ordinal,p.sphere,p.account_code,p.catalog_year,p.tax_rate,p.booking_key,p.input_tax FROM finance_entries e LEFT JOIN accounting_positions p ON p.club_id=e.club_id AND p.entry_id=e.id WHERE e.club_id=? AND e.document_date>=? AND e.document_date<=? AND e.status!='cancelled' AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id) ORDER BY e.document_date,e.id,p.ordinal LIMIT 20001");
        $query->execute([$actor['club_id'],"$year-01-01","$year-12-31"]);
        $count=0;
        foreach($query as $d){
            if(++$count>20000)throw new DomainException('Mehr als 20.000 Belegpositionen im Jahr. Die Nacharbeitsliste kann nicht vollständig angezeigt werden.');
            $reasons=self::reasons((string)($d['sphere']??''),(string)($d['account_code']??''),isset($d['catalog_year'])?(int)$d['catalog_year']:null,$year)+self::inputTaxReasons($d);
            if(!$reasons)continue;
            $key='entry:'.$d['id'];
            $rows[$key]??=['id'=>$key,'number'=>$d['display_number']?:sprintf('KH-%05d',$d['number']),'title'=>$d['description'],'counterparty'=>$d['counterparty'],'cents'=>(int)$d['amount_cents'],'date'=>$d['document_date'],'basis'=>[],'reasons'=>[],'url'=>'?'.http_build_query(['view'=>'finance','tab'=>'receipts','entry'=>$d['id']])];
            $rows[$key]['basis']['document']='Belegdatum im gewählten Jahr; Belegbetrag, unabhängig von der Zahlung.';
            foreach($reasons as $code=>$message)$rows[$key]['reasons'][$code.':'.($d['ordinal']??0)]=['code'=>$code,'message'=>($d['ordinal']===null?'':'Position '.$d['ordinal'].': ').$message];
        }
        foreach($report['rows'] as $r){
            $entry=(string)($r['entry_id']??'');
            $reasons=$entry===''?['unallocated_payment'=>'Diesen Kontoumsatz einem vorhandenen Beleg zuordnen oder den fehlenden Beleg erfassen.']:self::reasons((string)$r['sphere'],(string)$r['account_code'],isset($r['catalog_year'])?(int)$r['catalog_year']:null,$year)+self::inputTaxReasons($r);
            if(!$reasons)continue;
            $key=$entry!==''?'entry:'.$entry:'transaction:'.$r['transaction_id'];
            $exists=isset($rows[$key]);
            $rows[$key]??=['id'=>$key,'number'=>$r['receipt_number']?:$r['transaction_number'],'title'=>$r['description'],'counterparty'=>$r['counterparty'],'cents'=>0,'date'=>$r['payment_date'],'basis'=>[],'reasons'=>[],'url'=>'?'.http_build_query($entry!==''?['view'=>'finance','tab'=>'receipts','entry'=>$entry]:['view'=>'finance','tab'=>'bank','transaction'=>$r['transaction_id']])];
            if(!isset($rows[$key]['basis']['document']))$rows[$key]['cents']+=(int)$r['signed_cents'];
            $rows[$key]['basis']['payment']='Zahlungsdatum im gewählten Jahr; ohne Belegbetrag wird der betroffene Zahlungsanteil angezeigt.';
            // A document already lists each faulty position; avoid repeating it for each instalment.
            if(!$exists||!isset($rows[$key]['basis']['document']))foreach($reasons as $code=>$message)$rows[$key]['reasons'][$code]=['code'=>$code,'message'=>$message];
        }
        foreach($rows as &$r){$r['basis']=array_values($r['basis']);$r['reasons']=array_values($r['reasons']);}unset($r);
        [$inboxRows,$undated]=$this->inboxRows($year);
        foreach($inboxRows as $row)$rows[$row['id']]=$row;
        uasort($rows,static fn($a,$b)=>[$a['date'],$a['id']]<=>[$b['date'],$b['id']]);
        $result=['year'=>$year,'rows'=>array_values($rows),'count'=>count($rows),'undated_rows'=>$undated,'undated_count'=>count($undated),'can_write'=>$actor['finance_access']==='write'];
        return $result;
    }
}

<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\Events\Tickets\Offers;
use Kulturhus\Verein\{Finance,TaxCatalog};

/** Post each reconciled daily statement once. A changed original requires correction, never a second posting. */
final class Statement
{
    public function __construct(private Desk $desk){}
    private static function amount(array $input,string $name):int
    {
        if(!is_string($input[$name]??null))throw new \DomainException('Geldbeträge vollständig eintragen.');
        return Finance::cents($input[$name]);
    }
    private static function text(array $input,string $name):string
    {
        $text=$input[$name]??'';
        if(!is_string($text)||mb_strlen($text)>240||!mb_check_encoding($text,'UTF-8'))throw new \DomainException('Kurzen Text eintragen.');
        return trim($text);
    }
    private function paper(array $input,string $day,int $receipts):array
    {
        $positions=$items=[];
        $accounts=$this->desk->finance->taxAccounts(TaxCatalog::assignmentYear((int)substr($day,0,4)));
        $parts=$input['parts']??[];
        if(!is_array($parts)||count($parts)>50)throw new \DomainException('Höchstens 50 Tagessummen angeben.');
        $total=$assigned=0;
        foreach($parts as$part){
            if(!is_array($part))throw new \DomainException('Tagessummen prüfen.');
            if(($part['amount']??'')==='')continue;
            $amount=self::amount($part,'amount');
            if(!$amount)continue;
            $name=self::text($part,'name');
            $mode=self::text($part,'tax_mode');
            $sphere=self::text($part,'sphere');
            if(!$name||!isset(Offers::TAX_MODES[$mode],Offers::SPHERES[$sphere]))throw new \DomainException('Bezeichnung, Bereich und Steuer für jede Tagessumme wählen.');
            $rate=in_array($mode,['7','19'],true)?$mode:'zero';
            $item=compact('amount','name','rate','mode','sphere');
            $items[]=$item;$total+=$amount;
            $position=Review::position($item,['sphere'=>$sphere,'tax_mode'=>$mode,'admission'=>($part['admission']??'')==='1'],$accounts);
            if($position){$positions[]=$position;$assigned+=$amount;}
        }
        if($receipts<0||($total&&$total!==$receipts))throw new \DomainException('Tageseinnahmen aus dem Zählbericht und Summe der Bereiche stimmen nicht überein.');
        return compact('items','positions')+['gross'=>$receipts,'cash'=>$receipts,'card'=>0,'unassigned'=>$receipts-$assigned];
    }
    private function proof(array $input,array $cfg,string $day,array $review):array
    {
        $id=self::text($input,'report');
        $ref=self::text($input,'reference');
        if($cfg['mode']==='paper'&&$ref!==''&&$id==='')return ['reference'=>$ref];
        $row=Db::run($this->desk->db,'SELECT id,fingerprint,summary FROM pos_reports WHERE club_id=? AND merchant=? AND day=? AND id=?',
            [$this->desk->club,$cfg['merchant'],$day,$id])->fetch();
        if(!$row)throw new \DomainException('Originalbericht auswählen oder bei Papier den Ablageort eintragen.');
        $meta=json_decode($row['summary'],true,16,JSON_THROW_ON_ERROR);
        if(($meta['kind']??'z')==='payout')throw new \DomainException('Auszahlungsberichte sind keine Z-Berichte.');
        if($cfg['mode']==='sumup'){
            if($meta['ext']==='tar')throw new \DomainException('TSE-Protokolle sind kein Z-Bericht.');
            if($meta['cash']===null){
                if(!$ref)throw new \DomainException('Z-Nummer vom Original eintragen.');
                $meta['cash']=self::amount($input,'z_cash');$meta['total']=self::amount($input,'z_total');
            }
            if($meta['cash']!==$review['cash']||$meta['total']!==$review['cash']+$review['card']+$review['other'])
                throw new \DomainException('Originalbericht und SumUp-Zahlungsarten stimmen nicht überein. Zeitraum, weitere Kassen und Rückgaben prüfen.');
        }
        return ['id'=>$id,'hash'=>$row['fingerprint'],'reference'=>$ref,'meta'=>$meta];
    }
    private function sales(array $cfg,string $day,array $input,?array $review=null):array
    {
        foreach(['opening','deposit','withdrawal','expenses','counted']as$key)$count[$key]=self::amount($input,$key);
        // Non-sale movements already have their own documents and must never be posted twice.
        $receipts=$count['counted']-$count['opening']-$count['deposit']+$count['expenses']+$count['withdrawal'];
        $reason=self::text($input,'reason');
        if($cfg['mode']==='paper'){
            $review=$this->paper($input,$day,$receipts);
            if(self::amount($input,'paper_total')!==$receipts)throw new \DomainException('Zählung und Einnahmen auf dem Tagesbericht stimmen nicht überein.');
        }else{
            if($day>=Finance::today())throw new \DomainException('Erst nach Ende des Kalendertags mit dem Z-Bericht abschließen.');
            $review??=(new Review($this->desk))->sales($cfg['merchant'],$day);
            if(!hash_equals(Review::hash($review),self::text($input,'snapshot')))throw new \DomainException('Verkäufe oder Zuordnungen geändert. Bitte neu prüfen.');
            if(!$review['proof']||$review['cash']<0||$review['card']<0||$review['other']!==0)throw new \DomainException('Gutscheine, negative Tagessummen oder fehlende Daten separat klären.');
            if($review['issues']&&$reason==='')throw new \DomainException('Offene Hinweise mit dem Original prüfen und Klärung dokumentieren.');
        }
        $original=$this->proof($input,$cfg,$day,$review);
        $difference=$receipts-$review['cash'];
        if($difference&&($reason===''||($input['variance']??'')!=='1'))throw new \DomainException('Differenz nachzählen, begründen und bestätigen.');
        $d=$this->desk;$finance=$d->finance;
        $label=($cfg['mode']==='paper'?'Offene Kasse':'SumUp').' · '.$day;
        $movements=$entries=[];
        $base=['booked_on'=>$day,'direction'=>'income','description'=>$label,'counterparty'=>'Veranstaltungskasse'];
        $key=static fn($name)=>substr(hash('sha256','pos:'.$name.':'.$day.':'.($cfg['merchant']?:$cfg['cash_account'])),0,32);
        if($review['cash'])$movements['cash']=$finance->recordRegisterMovementLocked($base+['account'=>$cfg['cash_account'],'amount'=>Finance::decimal($review['cash'])],$key('cash'));
        if($review['card'])$movements['card']=$finance->recordClearingLocked($base+['account'=>$cfg['clearing'],'amount'=>Finance::decimal($review['card'])],$key('card'));
        if($difference)$movements['variance']=$finance->recordRegisterMovementLocked(['account'=>$cfg['cash_account'],'amount'=>Finance::decimal(abs($difference)),
            'direction'=>$difference>0?'income':'expense','description'=>'Zähldifferenz · '.$reason]+$base,$key('variance'));
        foreach($review['credits']??[]as$code=>$cents)
            Db::run($d->db,'INSERT INTO pos_card_credits VALUES(?,?,?,?,?,?,NULL)',[$d->club,$cfg['merchant'],$code,$day,$cfg['clearing'],$cents]);
        $left=['cash'=>$review['cash'],'card'=>$review['card']];
        $version=['cash'=>1,'card'=>1];
        foreach(array_chunk($review['positions'],50)as$i=>$chunk){
            $entry=$finance->createOutgoingEntryLocked(['kind'=>'income','category'=>'general','description'=>$label,'counterparty'=>'Veranstaltungskasse',
                'document_date'=>$day,'due_date'=>$day,'positions'=>$chunk],$key('entry-'.$i));
            $due=array_sum(array_map(static fn($p)=>Finance::cents($p['amount']),$chunk));
            $v=1;
            foreach(['cash','card']as$method){
                $amount=min($due,$left[$method]);
                if(!$amount)continue;
                $finance->allocateWithinTransaction($movements[$method],$version[$method]++,$entry,$v++,Finance::decimal($amount),$key('allocate-'.$method.'-'.$i));
                $left[$method]-=$amount;$due-=$amount;
            }
            if($due)throw new \DomainException('Belegsumme überschreitet Zahlungseingang.');
            $entries[]=$entry;
        }
        return compact('count','difference','reason','original','movements','entries','review');
    }
    /** Require a single independently imported bank credit and previously approved sales. */
    private function exactCredit(array $cfg,array $review,string $day):string
    {
        $d=$this->desk;
        if(!$cfg['automatic']||!$cfg['settle_bank']||$cfg['actor']!==$d->actor||$review['blocked']||
            count($review['references'])!==1||count($review['candidates'])!==1||!$review['credits']||$day>=Finance::today())
            throw new \DomainException('Auszahlung manuell prüfen.');
        if(in_array(false,$review['reported'],true))throw new \DomainException('Auszahlungsbericht mit SumUp abgleichen.');
        $ref=(string)$review['references'][0];
        $candidate=reset($review['candidates']);
        $bank=$cfg['settle_bank'];
        if($bank!==$candidate['account_id']||strlen($ref)<6||!preg_match('/\bsumup\b/i',$candidate['counterparty'])||
            !preg_match('/(?<![A-Za-z0-9])'.preg_quote($ref,'/').'(?![A-Za-z0-9])/i',$candidate['description']))
            throw new \DomainException('Bankreferenz manuell prüfen.');
        $d->finance->requireActiveAccount($bank);
        $source=Db::run($d->db,"SELECT t.version FROM finance_transactions t JOIN bank_transaction_sources b
            ON t.club_id=b.club_id AND t.id=b.transaction_id
            JOIN bank_import_records r ON b.club_id=r.club_id AND r.id=b.record_id
            WHERE t.club_id=? AND t.id=? AND t.account_id=? AND r.state='imported' AND r.bank_status='BOOK'
            AND r.currency='EUR' AND r.cents=t.cents AND r.booked_on=t.booked_on
            AND b.kind='imported' AND t.cents=? FOR UPDATE",[$d->club,$candidate['id'],$bank,$review['net']])->fetchAll(\PDO::FETCH_COLUMN);
        if(count($source)!==1||(int)$source[0]!== (int)$candidate['version'])
            throw new \DomainException('Eindeutiger Original-Bankimport erforderlich.');
        foreach(array_chunk(array_keys($review['credits']),100)as$codes){
            $marks=implode(',',array_fill(0,count($codes),'?'));
            $rows=Db::run($d->db,"SELECT c.code FROM pos_card_credits c JOIN pos_statement s
                ON c.club_id=s.club_id AND c.merchant=s.merchant AND c.day=s.day AND s.scope='sales'
                WHERE c.club_id=? AND c.merchant=? AND c.code IN ($marks) AND c.settled IS NULL AND s.changed=0
                AND JSON_UNQUOTE(JSON_EXTRACT(s.snapshot,'$.settle_bank'))=?
                AND JSON_UNQUOTE(JSON_EXTRACT(s.snapshot,'$.settings_version'))=? FOR SHARE",
                [$d->club,$cfg['merchant'],...$codes,$bank,(string)$cfg['version']])->fetchAll();
            if(count($rows)!==count($codes))throw new \DomainException('Freigabe der Verkaufstage prüfen.');
        }
        if($review['fees']&&Db::run($d->db,"SELECT 1 FROM finance_transactions WHERE club_id=? AND booked_on=?
            AND cents=? AND (description LIKE '%SumUp%' OR counterparty LIKE '%SumUp%') LIMIT 1 FOR SHARE",
            [$d->club,$day,-$review['fees']])->fetchColumn())throw new \DomainException('Gebühr möglicherweise bereits erfasst.');
        return $candidate['id'];
    }
    public function settle(int $version):int
    {
        $d=$this->desk;
        $cfg=$d->current($version,false);
        if(!$cfg['automatic']||!$cfg['settle_bank']||$cfg['actor']!==$d->actor)return 0;
        $days=Db::run($d->db,"SELECT DISTINCT i.day FROM pos_imports i WHERE i.club_id=? AND i.merchant=?
            AND i.kind='payouts' AND i.day>=? AND i.day<? AND NOT EXISTS
            (SELECT 1 FROM pos_statement s WHERE s.club_id=i.club_id AND s.merchant=i.merchant AND s.day=i.day AND s.scope='bank')
            ORDER BY i.day DESC LIMIT 10",[$d->club,$cfg['merchant'],$cfg['since_day'],Finance::today()])->fetchAll(\PDO::FETCH_COLUMN);
        $done=0;
        foreach($days as$day){
            try{
                $this->save($version,$day,['confirm'=>'1'],true,true);
                $done++;
            }catch(\DomainException){ /* Leave unmatched or already allocated credits for manual reconciliation. */ }
        }
        return $done;
    }
    private function bank(array $cfg,string $day,array $input,bool $automatic):array
    {
        $review=(new Review($this->desk))->payouts($cfg['merchant'],$day,$cfg['clearing']);
        if(in_array(false,$review['reported'],true)&&($input['report_review']??'')!=='1')
            throw new \DomainException('Abweichenden Auszahlungsbericht vor dem Abgleich überprüfen.');
        $credit=$automatic?$this->exactCredit($cfg,$review,$day):self::text($input,'bank');
        if((!$automatic&&!hash_equals(Review::hash($review),self::text($input,'snapshot')))||!isset($review['candidates'][$credit])||$review['blocked'])
            throw new \DomainException('Bankeingang und Auszahlung neu prüfen.');
        foreach($review['credits']as$code=>$cents){
            if(Db::run($this->desk->db,'UPDATE pos_card_credits SET settled=? WHERE club_id=? AND merchant=? AND code=? AND clearing=? AND cents=? AND settled IS NULL',
                [$day,$this->desk->club,$cfg['merchant'],$code,$cfg['clearing'],$cents])->rowCount()!==1)
                throw new \DomainException('Kartenzahlung bereits abgerechnet. Bitte prüfen.');
        }
        $f=$this->desk->finance;
        $base=['booked_on'=>$day,'direction'=>'expense','account'=>$cfg['clearing'],'counterparty'=>'SumUp'];
        $key=static fn($name)=>substr(hash('sha256','pos:'.$name.':'.$day.':'.$cfg['merchant']),0,32);
        $movements=['payout'=>$f->recordClearingLocked($base+['description'=>'SumUp-Auszahlung · '.$day,'amount'=>Finance::decimal($review['net'])],$key('bank'),$credit)];
        if($review['fees']){
            $amount=Finance::decimal($review['fees']);$label='SumUp-Gebühren · '.$day;
            $movements['fee']=$f->recordClearingLocked($base+['description'=>$label,'amount'=>$amount],$key('fees'));
            $entry=$f->createOutgoingEntryLocked(['kind'=>'expense','category'=>'bank_fees','description'=>$label,'counterparty'=>'SumUp',
                'document_date'=>$day,'due_date'=>$day,'positions'=>[['description'=>$label,'amount'=>$amount,'sphere'=>'9','account'=>'68550','tax_rate'=>'0','input_tax'=>'none']]],$key('fee-receipt'));
            $f->allocateWithinTransaction($movements['fee'],1,$entry,1,$amount,$key('fee-assign'));
        }
        return compact('credit','review','movements','automatic');
    }
    public function post(int $version,string $day,array $input,bool $bank=false):string
    {
        return $this->save($version,$day,$input,$bank,false);
    }
    private function save(int $version,string $day,array $input,bool $bank,bool $automatic):string
    {
        Desk::day($day);
        $d=$this->desk;
        return Db::atomic($d->db,function()use($d,$version,$day,$input,$bank,$automatic){
            $cfg=$d->current($version);
            if($cfg['mode']==='external'||($bank&&$cfg['mode']!=='sumup')||($input['confirm']??'')!=='1')throw new \DomainException('Originale und Buchung bestätigen.');
            $scope=$bank?'bank':($cfg['mode']==='paper'?'paper-'.$cfg['cash_account']:'sales');
            $key=[$d->club,$cfg['merchant'],$day,$scope];
            $old=Db::run($d->db,'SELECT id FROM pos_statement WHERE club_id=? AND merchant=? AND day=? AND scope=? FOR UPDATE',$key)->fetchColumn();
            if($old)return $old;
            $review=null;
            $quick=($input['operation']??'')==='desk-confirm';
            if($quick){
                if($bank||$cfg['mode']!=='sumup')throw new \DomainException('SumUp-Kasse prüfen.');
                $review=(new Review($d))->sales($cfg['merchant'],$day);
                $input=(new DayClose($d))->confirmed($cfg,$day,$review,self::text($input,'proposal'));
            }
            $event=$bank?'':self::text($input,'event');
            if($event!==''&&!Db::run($d->db,'SELECT id FROM event_voucher_events WHERE club_id=? AND id=? FOR SHARE',[$d->club,$event])->fetchColumn())
                throw new \DomainException('Eigene Veranstaltung auswählen.');
            if($cfg['mode']==='sumup'){
                if($automatic){
                    if($d->account($rev)['merchant_code']!==$cfg['merchant']||$rev!==(int)$cfg['revision'])
                        throw new \DomainException('SumUp-Verbindung prüfen.');
                    $cutoff=(new \DateTimeImmutable($day,new \DateTimeZone('Europe/Berlin')))->modify('+1 day')->getTimestamp();
                    $complete=Db::run($d->db,"SELECT COUNT(*) FROM pos_sync WHERE club_id=? AND merchant=?
                        AND kind IN ('payouts','sales','transactions') AND synced_at IS NOT NULL AND last_error=''
                        AND CAST(JSON_UNQUOTE(JSON_EXTRACT(cursor_json,'$.last')) AS UNSIGNED)>=?",
                        [$d->club,$cfg['merchant'],$cutoff])->fetchColumn();
                    if((int)$complete!==3)throw new \DomainException('Vollständigen Abruf abwarten.');
                }
                $required=$bank?['payouts']:['sales','transactions'];
                $states=Db::run($d->db,"SELECT kind FROM pos_sync WHERE club_id=? AND merchant=? AND synced_at IS NOT NULL AND last_error=''",[$d->club,$cfg['merchant']])->fetchAll(\PDO::FETCH_COLUMN);
                if(array_diff($required,$states)||$day<$cfg['since_day'])throw new \DomainException('SumUp-Abruf erst vollständig abschließen.');
            }
            $snapshot=$bank?$this->bank($cfg,$day,$input,$automatic):$this->sales($cfg,$day,$input,$review);
            if($quick){
                $snapshot['count_confirmed']=true;
                $snapshot['settle_bank']=$cfg['settle_bank'];
                $snapshot['settings_version']=$version;
            }
            $id=bin2hex(random_bytes(16));
            Db::run($d->db,'INSERT INTO pos_statement VALUES(?,?,?,?,?,?,?,?,0,UTC_TIMESTAMP())',
                [...$key,$id,$d->actor,$event,json_encode($snapshot,JSON_THROW_ON_ERROR)]);
            return $id;
        });
    }
}

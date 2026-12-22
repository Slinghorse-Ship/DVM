<?php declare(strict_types=1);
namespace Kulturhus\Verein;

/** Classifies recorded money only. Never fetches or submits bank transactions. */
trait AutomaticMatching
{
    private static function matchWords(string $value):string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u',' ',$value)),'UTF-8');
    }

    /** Scan each catalogue once per batch. Never infer uniqueness from a truncated list. */
    private function matchingRows(string $sql,string $club,string $column='id'):\Generator
    {
        $cursor=null;
        do{
            $q=$this->db->prepare($sql.($cursor===null?'':" AND $column>?")." ORDER BY $column LIMIT 512");
            $q->execute($cursor===null?[$club]:[$club,$cursor]);
            $n=0;
            foreach($q as $row){$cursor=$row['id'];++$n;yield $row;}
        }while($n===512);
    }

    private function matchingCandidates(string $club,array $rows):array
    {
        $result=$purposes=$payers=$names=$suppliers=[];
        foreach($rows as $t){
            if($t['reversal_of']||$t['reversed_on']||$t['allocated_cents']||$t['remaining_cents']<=0||!empty($t['has_history']))continue;
            $id=$t['id'];$purposes[$id]=$t['description'];
            $payer=self::matchWords((string)$t['counterparty']);
            $parts=explode(' ',$payer);sort($parts);
            $payers[implode(' ',$parts)][]=$id;
            $names[$id]=' '.self::matchWords($t['description']).' ';
            if($payer!==''&&$t['cents']<0)$suppliers[$payer][]=$id;
            $result[$id]=['entries'=>[],'members'=>[],'names'=>[],'suppliers'=>[]];
        }
        if(!$result)return [];
        $combined=implode("\n",$purposes);
        $find=static function(string $ref)use($combined,$purposes):array{
            if($ref==='')return [];
            $pattern='/(?<![\pL\pN_-])'.preg_quote($ref,'/').'(?![\pL\pN_-])/iu';
            if(preg_match($pattern,$combined)===0)return [];
            return array_keys(preg_grep($pattern,$purposes));
        };
        foreach($this->matchingRows('SELECT id,display_number FROM finance_entries WHERE club_id=?',$club) as $e){
            foreach($find($e['display_number']) as $id)$result[$id]['entries'][]=$e['id'];
        }
        $sql='SELECT m.id,m.member_number,m.contact_id,c.legacy_member_number,c.name FROM memberships m JOIN contacts c ON c.club_id=m.club_id AND c.id=m.contact_id WHERE m.club_id=?';
        foreach($this->matchingRows($sql,$club,'m.id') as $m){
            foreach([$m['member_number'],$m['legacy_member_number']] as $number)
                foreach($find((string)$number) as $id)$result[$id]['members'][$m['contact_id']]=true;
            // Keep namesakes, including people with no open dues.
            $name=self::matchWords($m['name']);$parts=explode(' ',$name);
            if(count($parts)<2)continue;
            sort($parts);
            foreach($payers[implode(' ',$parts)]??[] as $id)$result[$id]['names'][$m['contact_id']]=true;
            foreach($names as $id=>$purpose)if(str_contains($purpose,' '.$name.' '))$result[$id]['names'][$m['contact_id']]=true;
        }
        if($suppliers){
            $sql="SELECT e.id,e.notes,s.supplier_name FROM finance_entries e JOIN finance_supplier_contacts s ON s.club_id=e.club_id AND s.entry_id=e.id WHERE e.club_id=? AND e.kind='expense' AND e.status='open'";
            foreach($this->matchingRows($sql,$club,'e.id') as $e){
                $ids=$suppliers[self::matchWords($e['supplier_name'])]??[];
                if(!$ids||preg_match_all('/^Lieferanten-Rechnungsnummer: ([^\r\n]+)$/m',$e['notes'],$refs)!==1)continue;
                $ref=trim($refs[1][0]);if(mb_strlen($ref)<3||strlen($ref)>120)continue;
                foreach(array_intersect($ids,$find($ref)) as $id)if(!$result[$id]['entries'])$result[$id]['suppliers'][]=$e['id'];
            }
        }
        $contacts=$dues=[];
        foreach($result as $options){
            $people=$options['members']?:$options['names'];
            if(count($people)===1)$contacts+=$people;
        }
        if($contacts){
            $q=$this->db->prepare('SELECT DISTINCT contact_id,entry_id FROM member_dues_people WHERE club_id=? AND contact_id IN ('.implode(',',array_fill(0,count($contacts),'?')).')');
            $q->execute([$club,...array_keys($contacts)]);
            foreach($q as $r)$dues[$r['contact_id']][]=$r['entry_id'];
        }
        foreach($result as $id=>$options){
            $people=$options['members']?:$options['names'];
            $result[$id]['dues']=$dues[array_key_first($people)]??[];
        }
        return $result;
    }

    private function autoMatchLocked(string $id):bool
    {
        $a=$this->actor(true);$t=$this->transactionDetail($id);
        $q=$this->db->prepare('SELECT 1 FROM finance_allocations WHERE club_id=? AND transaction_id=? LIMIT 1');
        $q->execute([$a['club_id'],$id]);if($q->fetchColumn())return false;
        $candidate=$this->matchingCandidates($a['club_id'],[$t])[$id]??null;
        return $candidate&&$this->applyMatch($a,$t,$candidate);
    }

    private function matchEntries(string $club,array $candidates):array
    {
        $ids=$entries=[];
        foreach($candidates as $options)foreach(['entries','dues','suppliers'] as $source)
            foreach($options[$source]??[] as $id)$ids[$id]=true;
        // Only a shortlist. insertAllocation locks and revalidates the current source.
        foreach(array_chunk(array_keys($ids),200) as $page){
            $q=$this->db->prepare('SELECT e.id,e.kind,e.notes,e.status,e.version,e.amount_cents,'.self::pastSettledSql().' past_settled,r.reversed_on,'.$this->allocatedSql().' allocated_cents FROM finance_entries e LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id WHERE e.club_id=? AND e.id IN ('.implode(',',array_fill(0,count($page),'?')).')');
            $q->execute([$club,...$page]);
            foreach($q as $row)$entries[$row['id']]=$this->paymentState($row);
        }
        return $entries;
    }

    private function applyMatch(array $a,array $t,array $options,?array &$entries=null):bool
    {
        $id=$t['id'];$matches=$options['entries'];$people=$options['members'];
        foreach($options['suppliers'] as $entryId){
            $candidate=$entries[$entryId]??$this->entry($entryId);
            if($candidate['payment_state']==='open'&&!$candidate['allocated_cents']&&$candidate['remaining_cents']===$t['remaining_cents'])$matches[]=$entryId;
        }
        if(!$people&&!$matches)$people=$options['names'];
        if(count($people)>1)return false;
        if($people){
            $duesIds=$options['dues'];
            if($matches&&array_diff($matches,$duesIds))return false;
            if(!$matches)foreach($duesIds as $duesId){$candidate=$entries[$duesId]??$this->entry($duesId);if($candidate['payment_state']==='open'&&!$candidate['allocated_cents']&&$candidate['remaining_cents']===$t['remaining_cents'])$matches[]=$candidate['id'];}
        }
        if(count($matches)!==1)return false;
        $e=$entries[$matches[0]]??$this->entry($matches[0]);
        if($e['kind']==='contribution'){
            $dues=json_decode($e['notes'],true);
            if(!is_array($dues)||empty($dues['payer'])||empty($dues['year']))return false;
            preg_match_all('/(?<!\d)20\d{2}(?!\d)/u',$t['description'],$years);
            $years=array_unique($years[0]);
            if(count($years)>1||($years&&reset($years)!==(string)$dues['year']))return false;
            if($people&&!isset($people[$dues['payer']]))return false;
            if(!$years&&substr($t['booked_on'],0,4)!==(string)$dues['year'])return false;
        }
        if($e['payment_state']!=='open'||$e['allocated_cents']||$e['remaining_cents']!==$t['remaining_cents']||(($t['cents']<0)!==($e['kind']==='expense')))return false;
        if($this->actor(true)['club_id']!==$a['club_id'])throw new \DomainException('Vereinszugang geändert.');
        $key=substr(hash('sha256','auto-allocation:'.$a['club_id'].':'.$id.':'.$e['id']),0,32);
        $allocation=$this->insertAllocation($id,(int)$t['version'],$e['id'],(int)$e['version'],self::decimal($t['remaining_cents']),$key);
        if($entries!==null)unset($entries[$e['id']]);
        $this->audit($a,'finance.allocation.automatic',$allocation,1);return true;
    }

    private function matchPage(string $account,array $ids):int
    {
        $count=$this->transaction(function()use($account,$ids){
            $a=$this->actor(true);$club=$a['club_id'];
            if($account!=='')$this->account($account);
            $sql='SELECT t.*,r.booked_on reversed_on,'.$this->transactionAllocatedSql().' allocated_cents'.$this->transactionSourceColumns().',
                EXISTS(SELECT 1 FROM finance_allocations l WHERE l.club_id=t.club_id AND l.transaction_id=t.id) has_history
                FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id
                LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id
                WHERE t.club_id=? AND t.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
            $q=$this->db->prepare($sql);$q->execute([$club,...$ids]);
            $byId=array_column($this->bankProofRows($q->fetchAll(),$club),null,'id');
            $rows=[];
            foreach($ids as $id){
                $t=$byId[$id]??throw new \DomainException('Kontotransaktion nicht verfügbar.');
                if($account!==''&&$t['account_id']!==$account)throw new \DomainException('Umsatz gehört nicht zum ausgewählten Konto.');
                $t['remaining_cents']=abs((int)$t['cents'])-(int)$t['allocated_cents'];
                $rows[$id]=$t;
            }
            $candidates=$this->matchingCandidates($club,$rows);
            $entries=$this->matchEntries($club,$candidates);
            $this->matchingWriter=$a;
            try{
                $count=0;
                foreach($candidates as $id=>$options){
                    if(!array_filter($options))continue;
                    $count+=(int)$this->applyMatch($a,$rows[$id],$options,$entries);
                }
                return $count;
            }finally{$this->matchingWriter=null;}
        });
        DonationPreparation::afterTransactions($this->db,$this->actorId,$ids);
        return $count;
    }

    public function matchRecordedTransactions(string $account='',?array $transactions=null):int
    {
        $this->actor(true);
        if($transactions!==null){
            if(!$transactions||count($transactions)>40)throw new \DomainException('Eine Seite mit höchstens 40 Umsätzen auswählen.');
            $seen=[];
            foreach($transactions as $id){
                if(!is_string($id)||$id===''||strlen($id)>100||isset($seen[$id]))throw new \DomainException('Umsatzauswahl prüfen.');
                $seen[$id]=true;
            }
        }else $transactions=array_column($this->transactions(['available'=>true,'account'=>$account]),'id');
        return Database::withTableCache($this->db,function()use($transactions,$account){
            $count=0;
            foreach(array_chunk($transactions,40) as $ids)$count+=$this->matchPage($account,$ids);
            return $count;
        });
    }
}

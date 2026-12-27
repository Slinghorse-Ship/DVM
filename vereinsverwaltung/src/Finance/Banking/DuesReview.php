<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** All matches are hints. Only an explicit payer and year can allocate a payment. */
trait DuesReview
{
    private static function duesWords(string $text):array
    {
        $text=strtr(mb_strtolower($text),['ä'=>'ae','ö'=>'oe','ü'=>'ue','ß'=>'ss']);
        return array_values(array_unique(array_filter(preg_split('/[^\p{L}]+/u',$text),
            static fn($s)=>mb_strlen($s)>=3&&!in_array($s,['familie','und','beitrag','mitglied','jahresbeitrag','mitgliedsbeitrag'],true))));
    }

    private ?\WeakMap $pageDuesPeriods=null;

    public function duesPeriods():array
    {
        $club=$this->actor(true)['club_id'];
        // Suggestions and each visible form need the same membership years.
        $page=Permissions::verifiedPage($this->db,$this->actorId)?$this->db->pageRead():null;
        if($page && isset($this->pageDuesPeriods[$page][$club]))return $this->pageDuesPeriods[$page][$club];
        $q=$this->db->prepare('SELECT contact_id,LEFT(starts_on,4) first_year,COALESCE(LEFT(ends_on,4),2099) last_year FROM memberships WHERE club_id=?');
        $q->execute([$club]);$periods=[];
        foreach($q as $r)$periods[$r['contact_id']][]=[(int)$r['first_year'],(int)$r['last_year']];
        if($page){
            $this->pageDuesPeriods??=new \WeakMap();
            $this->pageDuesPeriods[$page]=[$club=>$periods];
        }
        return $periods;
    }
    private static function inDuesYear(array $ranges,int $year):bool
    {
        foreach($ranges as [$first,$last])if($first<=$year&&$year<=$last)return true;
        return false;
    }
    private function duesIndex(array $choices):array
    {
        $periods=$this->duesPeriods();
        $q=$this->db->prepare('SELECT p.family_id,c.id,c.name FROM member_family_people p JOIN contacts c ON c.club_id=p.club_id AND c.id=p.contact_id
            WHERE p.club_id=? AND c.archived_at IS NULL');
        $q->execute([$this->actor(true)['club_id']]);$families=[];$index=[];$rates=[];$names=[];
        foreach($q as $r)$families[$r['family_id']][$r['id']]=self::duesWords($r['name']);
        foreach($choices as $key=>$payer){
            $parts=self::duesWords($payer['name']);
            $family=$payer['family_id']?self::duesWords((string)$payer['family_name']):[];
            $people=$families[$payer['family_id']]??[];
            $names[$key]=[$parts,$family,$people];
            // A first name alone is rejected below. A full name always has another indexed word.
            $payerKeys=count($parts)>1?array_slice($parts,1):$parts;
            foreach([$payerKeys,$family,...array_values($people)] as $list)foreach($list as $word)$index[$word][$key]=true;
            $rates[(int)$payer['amount_cents']]=true;
        }
        return compact('periods','index','rates','names');
    }

    /** Decide which forms to offer without reading the club's membership files. */
    public static function mentionsDues(array $t):bool
    {
        return (bool)preg_match('/beitr[aä]g|mitglied|jahresbeitr|familienbeit/iu',$t['description']);
    }

    public static function duesYearHint(array $t):array
    {
        preg_match_all('/(?<!\d)20\d{2}(?!\d)/u',$t['description'],$m);
        $years=array_values(array_unique(array_filter($m[0],static fn($y)=>(int)$y>=2020&&(int)$y<=(int)substr(self::today(),0,4)+1)));
        $year=count($years)===1?$years[0]:substr($t['booked_on'],0,4);
        return ['year'=>$year,'explicit'=>count($years)===1,'multiple'=>count($years)>1];
    }

    public static function offersPastDues(array $t,int $year):bool
    {
        return $t['account_kind']==='offline'&&!$t['allocated_cents']&&$year>=2020&&$year<(int)substr(self::today(),0,4);
    }

    public function duesHints(array $t,array $choices,?array $lookup=null):array
    {
        return $this->paymentHints($t,$choices,$lookup??$this->duesIndex($choices),false);
    }

    /** A filter only needs a name match and, for uncertain amounts, whether
     * any full name or relative matches. Visible suggestions use every score. */
    private function paymentHints(array $t,array $choices,array $lookup,bool $classify,bool $all=false):array
    {
        $text=self::mentionsDues($t);
        if($classify&&$text)return ['text'=>true];
        $reference=self::duesYearHint($t);
        $year=$reference['year'];
        $words=self::duesWords($t['counterparty'].' '.$t['description']);
        $rate=isset($lookup['rates'][(int)$t['remaining_cents']]);
        $strongOnly=$classify&&!$all&&!$rate;
        $hints=[];$keys=[];
        // Without a matching amount, only an unallocated payment with a
        // full name (at least two distinct words) can pass the filter.
        if(!$reference['multiple'] && (!$strongOnly||(!$t['allocated_cents']&&count($words)>=2))){
            foreach($words as $word)$keys+=$lookup['index'][$word]??[];
        }
        foreach($keys as $key=>$_){
            $payer=$choices[$key];
            if(!self::inDuesYear($lookup['periods'][$payer['id']]??[],(int)$year))continue;
            [$parts,$familyWords,$people]=$lookup['names'][$key];
            if($strongOnly&&!$people&&count($parts)<2)continue;
            $matched=array_intersect($parts,$words);
            // A shared first name alone is too weak to suggest a payer.
            if(count($matched)===1&&count($parts)>1&&isset($matched[0]))$matched=[];
            $full=count($matched)>1&&count($matched)===count($parts);
            $family=$familyWords&&!array_diff($familyWords,$words);
            $relative=false;
            if(!$full&&$payer['family_id'])foreach($people as $personId=>$person){
                if(!self::inDuesYear($lookup['periods'][$personId]??[],(int)$year))continue;
                if(count($person)>=2&&!array_diff($person,$words)){$relative=true;break;}
            }
            if($strongOnly&&!$full&&!$relative)continue;
            $amount=(int)$payer['amount_cents']===(int)$t['remaining_cents'];

            if($full||$relative||$matched||$family){
                $hints[$key]=['reason'=>$full?'Name passt':($relative?'Name eines Familienmitglieds passt':($family?'Familienname ähnlich':'Teil des Namens passt')),
                    'score'=>($full?6:($relative?5:($family?3:2)))+($amount?1:0)];
                if($classify)break;
            }
        }
        if(!$classify)uasort($hints,static fn($a,$b)=>$b['score']<=>$a['score']);
        return ['names'=>$hints,'rate'=>$rate,'text'=>$text]+$reference;
    }

    public function possibleDues(string $account,string $search,string $year,bool $all,mixed $page=1,bool $overviewOnly=false):array
    {
        $page=self::cataloguePage($page);
        $snapshot=!$this->db->inTransaction();
        return $this->bankCatalogueRead(function()use($account,$search,$year,$all,$page,$snapshot,$overviewOnly){
            $actor=$this->actor(true);$club=$actor['club_id'];
            // This is a preview. The matching transaction rechecks the account under lock.
            $banks=array_column(array_filter($this->activeAccountOptions($actor,$snapshot),static fn($a)=>$a['kind']==='offline'),'id');
            if($account!==''&&!in_array($account,$banks,true))throw new DomainException('Aktives Bankkonto wählen.');
            if($year!==''&&!preg_match('/^20\d\d$/D',$year))throw new DomainException('Jahr prüfen.');
            $search=self::field(['q'=>$search],'q',150);
            $counts=['text'=>0,'rate'=>0,'name'=>0,'other'=>0];$states=[];$rows=[];$choices=[];$total=0;$pages=1;
            if($banks){
                $ids=$account!==''?[$account]:$banks;
                $where=['t.club_id=?','t.account_id IN ('.implode(',',array_fill(0,count($ids),'?')).')','t.cents>0','t.reversal_of IS NULL',
                    'NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)'];
                $args=[$club,...$ids];
                if($year!==''){
                    // Match each explicit year. Only fall back to booking date when none is stated.
                    $valid=range(2020,(int)substr(self::today(),0,4)+1);
                    $pattern=static fn($years)=>'(^|[^[:digit:]])('.implode('|',$years).')([^[:digit:]]|$)';
                    $where[]='((t.booked_on BETWEEN ? AND ? AND NOT (t.description REGEXP ?)) OR (?=1 AND INSTR(t.description,?)>0 AND t.description REGEXP ?))';
                    array_push($args,$year.'-01-01',$year.'-12-31',$pattern($valid),(int)in_array((int)$year,$valid,true),$year,$pattern([$year]));
                }
                if($search!==''){
                    $where[]='(INSTR(LOWER(t.description),LOWER(?))>0 OR INSTR(LOWER(t.counterparty),LOWER(?))>0 OR INSTR(LOWER(a.name),LOWER(?))>0 OR t.id=?)';
                    array_push($args,$search,$search,$search,$search);
                }
                $deposits=$all?[]:$this->cashChoicesForAccounts($banks)['deposit'];
                if($deposits){
                    $where[]='t.id NOT IN ('.implode(',',array_fill(0,count($deposits),'?')).')';
                    $args=array_merge($args,array_keys($deposits));
                }
                [$consumed,$fundingArgs]=PaymentFunding::catalogueConsumption($this->db,$club);
                $args=[...$fundingArgs,...$args];
                $sql='SELECT t.id,t.version,t.account_id,t.booked_on,t.cents,t.counterparty,t.description,a.name account_name,a.kind account_kind,'
                    .$consumed.' AS allocated_cents FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id WHERE '
                    .implode(' AND ',$where).' HAVING allocated_cents<cents';
                // Explicit dues text is always eligible. Only ambiguous rows require name and rate
                // classification before paging. Keep their positions, not hydrated member lists.
                $ranked="SELECT b.*,ROW_NUMBER() OVER(ORDER BY booked_on DESC,id) AS pos,COUNT(*) OVER() AS n FROM ($sql) b";
                // Keep the requested page and at most one page of replacements
                // while PHP classifies ambiguous payments. Only these rows need
                // account details. The total before exclusions clamps oversized pages.
                $preview="SELECT r.*,((pos-1) DIV 20) BETWEEN LEAST(?,(n-1) DIV 20) AND ? AS wanted,
                            pos=1 OR NOT (LOWER(description) REGEXP 'beitr[aä]g|mitglied|jahresbeitr|familienbeit') AS classify
                          FROM ($ranked) r";
                $q=$this->db->prepare("SELECT IF(wanted,id,NULL) id,IF(wanted,version,NULL) version,
                    IF(wanted,account_id,NULL) account_id,booked_on,cents,counterparty,description,
                    IF(wanted,account_name,NULL) account_name,IF(wanted,account_kind,NULL) account_kind,
                    allocated_cents,pos,n,wanted,classify FROM ($preview) candidates
                    WHERE wanted OR classify ORDER BY pos");
                $q->execute([$page-1,$all?$page-1:$page,...$args]);
                $lookup=null;$excluded=[];$size=0;$candidates=[];
                foreach($q as $t){
                    $size=(int)$t['n'];
                    if($lookup===null){$choices=$this->duesPayers();$lookup=$this->duesIndex($choices);}
                    $classify=$t['classify'];$wanted=$t['wanted'];
                    unset($t['classify'],$t['wanted']);
                    if($wanted)$candidates[(int)$t['pos']]=$t;
                    if(!$classify)continue;
                    $t['remaining_cents']=(int)$t['cents']-(int)$t['allocated_cents'];
                    $info=$this->paymentHints($t,$choices,$lookup,true,$all);
                    if($info['text'])continue;
                    $type=$info['names']?'name':($info['rate']?'rate':'other');
                    if(!$all&&$type==='other'){
                        $excluded[]=(int)$t['pos'];continue;
                    }
                    ++$counts[$type];
                }
                $total=$size-count($excluded);
                $counts['text']=$total-array_sum($counts);
                $pages=max(1,(int)ceil($total/20));$page=min($page,$pages);
                if($total){
                    $first=($page-1)*20+1;$last=min($total,$first+19);$skip=[];
                    foreach($excluded as $pos){
                        if($pos>$last)break;
                        if($pos<=$first)++$first;else $skip[$pos]=true;
                        ++$last;
                    }
                    $positions=[];
                    for($pos=$first;$pos<=$last;++$pos)if(!isset($skip[$pos]))$positions[]=$pos;
                    $selected=array_intersect_key($candidates,array_flip($positions));
                    if(count($selected)!==count($positions)){
                        // A large shift after exclusions needs the exact page from
                        // the same snapshot. Never fill gaps with unrelated rows.
                        $q=$this->db->prepare("SELECT * FROM ($ranked) r WHERE pos IN (".implode(',',array_fill(0,count($positions),'?')).") ORDER BY pos");
                        $q->execute([...$args,...$positions]);
                        $selected=$q->fetchAll();
                    }
                    foreach($selected as $t){
                        unset($t['pos'],$t['n']);
                        $t['remaining_cents']=(int)$t['cents']-(int)$t['allocated_cents'];
                        $info=$this->duesHints($t,$choices,$lookup);
                        // Three ranked suggestions preserve the visible names, ties
                        // and ambiguity. Opening the form always loads every option.
                        if($overviewOnly)$info['names']=array_slice($info['names'],0,3,true);
                        $type=$info['text']?'text':($info['names']?'name':($info['rate']?'rate':'other'));
                        $rows[]=$t+['hints'=>$info,'reason'=>$type];
                    }
                }
                if($overviewOnly){
                    $shown=[];
                    foreach($rows as $row){
                        $hint=$row['hints'];
                        foreach($hint['names'] as $key=>$_)$shown[(int)$hint['year']][$choices[$key]['id']]=true;
                    }
                    foreach($shown as $y=>$ids)$states[$y]=$this->memberPaymentStates(array_keys($ids),$y);
                }
                foreach($rows as $i=>$t){
                    $info=$t['hints'];$rows[$i]['certain']=false;
                    if($info['multiple']||!$info['names'])continue;
                    $y=(int)$info['year'];
                    $states[$y]??=$this->memberPaymentStates(array_column($choices,'id'),$y);
                    foreach($info['names'] as $key=>$name){
                        $state=$states[$y][$choices[$key]['id']]['state']??'unknown';
                        $rows[$i]['hints']['names'][$key]['state']=$state;
                        $rows[$i]['certain']=count($info['names'])===1&&$name['score']===7&&!$t['allocated_cents']&&in_array($state,['open','unknown'],true);
                    }
                }
            }else $page=1;
            return compact('rows','counts','choices','total','pages','page','states');
        });
    }
}

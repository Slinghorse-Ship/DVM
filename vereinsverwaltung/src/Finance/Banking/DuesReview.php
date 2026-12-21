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

    private function duesFamilyNames():array
    {
        $club=$this->actor(true)['club_id'];
        $q=$this->db->prepare('SELECT p.family_id,c.name FROM member_family_people p JOIN contacts c ON c.club_id=p.club_id AND c.id=p.contact_id
            WHERE p.club_id=? AND c.archived_at IS NULL');
        $q->execute([$club]);$families=[];
        foreach($q as $r)$families[$r['family_id']][]=self::duesWords($r['name']);
        return $families;
    }

    public function duesHints(array $t,array $choices,?array $families=null):array
    {
        $words=self::duesWords($t['counterparty'].' '.$t['description']);
        $hints=[];$rate=false;$families??=$this->duesFamilyNames();
        foreach($choices as $key=>$payer){
            $parts=self::duesWords($payer['name']);
            $matched=array_intersect($parts,$words);
            // A shared first name alone is too weak to suggest a payer.
            if(count($matched)===1&&count($parts)>1&&isset($matched[0]))$matched=[];
            $full=count($matched)>1&&count($matched)===count($parts);
            $familyWords=$payer['family_id']?self::duesWords((string)$payer['family_name']):[];
            $family=$familyWords&&!array_diff($familyWords,$words);
            $relative=false;
            if(!$full&&$payer['family_id'])foreach($families[$payer['family_id']]??[] as $person){
                if(count($person)>=2&&!array_diff($person,$words)){$relative=true;break;}
            }
            $amount=(int)$payer['amount_cents']===(int)$t['remaining_cents'];
            $rate=$rate||$amount;
            if($full||$relative||$matched||$family){
                $hints[$key]=['reason'=>$full?'Name passt':($relative?'Name eines Familienmitglieds passt':($family?'Familienname ähnlich':'Teil des Namens passt')),
                    'score'=>($full?6:($relative?5:($family?3:2)))+($amount?1:0)];
            }
        }
        uasort($hints,static fn($a,$b)=>$b['score']<=>$a['score']);
        preg_match_all('/(?<!\d)20\d{2}(?!\d)/u',$t['description'],$m);
        $years=array_values(array_unique(array_filter($m[0],static fn($y)=>(int)$y>=2020&&(int)$y<=(int)substr(self::today(),0,4)+1)));
        return ['names'=>$hints,'rate'=>$rate,'text'=>(bool)preg_match('/beitr[aä]g|mitglied|jahresbeitr|familienbeit/iu',$t['description']),
            'year'=>count($years)===1?$years[0]:substr($t['booked_on'],0,4),'explicit'=>count($years)===1,'multiple'=>count($years)>1];
    }

    public function possibleDues(string $account,string $search,string $year,bool $all,mixed $page=1):array
    {
        $this->actor(true);
        $page=self::cataloguePage($page);
        $choices=$this->duesPayers();$families=$this->duesFamilyNames();
        $banks=array_filter($this->paymentAccounts(),static fn($a)=>$a['kind']==='offline');
        if($account!==''&&!in_array($account,array_column($banks,'id'),true))throw new DomainException('Aktives Bankkonto wählen.');
        if($year!==''&&!preg_match('/^20\d\d$/D',$year))throw new DomainException('Jahr prüfen.');
        // A depositor's name on an ATM slip is not evidence of a membership payment.
        $deposits=$all?[]:$this->cashBankChoices()['deposit'];
        $items=[];$counts=['text'=>0,'rate'=>0,'name'=>0,'other'=>0];
        foreach($banks as $bank){
            if($account!==''&&$bank['id']!==$account)continue;
            $p=1;
            do{
                $data=$this->transactionsPage(['account'=>$bank['id'],'assignment'=>'pending','direction'=>'income','q'=>$search],$p,100);
                foreach($data['rows'] as $t){
                    if(isset($deposits[$t['id']]))continue;
                    $info=$this->duesHints($t,$choices,$families);
                    if($year!==''&&$info['year']!==$year)continue;
                    $type=$info['text']?'text':($info['rate']?'rate':($info['names']?'name':'other'));
                    // A payer can send more or less than the annual fee without any reference.
                    $strongName=$info['names']&&max(array_column($info['names'],'score'))>=5;
                    if(!$all&&($type==='other'||($type==='name'&&(!$strongName||(int)$t['remaining_cents']!==(int)$t['cents']))))continue;
                    ++$counts[$type];
                    $items[]=$t+['hints'=>$info,'reason'=>$type];
                }
                ++$p;
            }while($p<=$data['pages']);
        }
        $total=count($items);
        $pages=max(1,(int)ceil($total/20));$page=min($pages,$page);
        usort($items,static fn($a,$b)=>strcmp($b['booked_on'],$a['booked_on'])?:strcmp($a['id'],$b['id']));
        $rows=array_slice($items,($page-1)*20,20);
        $states=[];
        foreach($rows as $i=>$t){
            $info=$t['hints'];if($info['multiple']||!$info['names'])continue;
            $y=(int)$info['year'];
            $states[$y]??=$this->memberPaymentStates(array_column($choices,'id'),$y);
            foreach($info['names'] as $key=>$name){
                $rows[$i]['hints']['names'][$key]['state']=$states[$y][$choices[$key]['id']]['state']??'unknown';
            }
        }
        return compact('rows','counts','choices','total','pages','page');
    }
}

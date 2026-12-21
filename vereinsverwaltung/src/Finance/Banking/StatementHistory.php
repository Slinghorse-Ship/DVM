<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Complete earlier statement periods only. An import never moves the current balance. */
trait StatementHistory
{
    public function extendStatementHistory(array $input, bool $save=false):array
    {
        $a=$this->actor(true);
        if($a['role']==='editor')throw new DomainException('Bankeinstellungen dürfen nicht geändert werden.');
        $id=self::field($input,'account',100,true);
        $from=self::field($input,'from',10,true);
        $until=self::field($input,'until',10,true);
        self::date($from);
        self::date($until);
        if($from<'1900-01-01'||$until<$from||$until>=$this->businessDay())throw new DomainException('Zeitraum des Auszugs prüfen.');
        $opening=self::openingCents(self::field($input,'opening',20,true),'offline');
        $closing=self::openingCents(self::field($input,'closing',20,true),'offline');
        $iban=Iban::normalize(self::field($input,'iban',50,true));
        $rows=$input['rows']??null;
        if(!is_array($rows)||!array_is_list($rows)||!$rows||count($rows)>500)throw new DomainException('Bitte 1 bis 500 Umsätze prüfen.');
        $sum=0;
        $seen=[];
        $entries=[];
        foreach($rows as $i=>$row){
            if(!is_array($row))throw new DomainException('Umsatz prüfen.');
            $date=self::field($row,'date',10,true);
            self::date($date);
            if($date<$from||$date>$until)throw new DomainException('Buchung außerhalb des früheren Zeitraums in Zeile '.($i+1).'.');
            $amount=self::field($row,'amount',20,true);
            $cents=self::openingCents($amount,'offline');
            if(!$cents)throw new DomainException('Nullbetrag in Zeile '.($i+1).'.');
            $party=self::field($row,'party',200);
            $text=self::field($row,'text',500,true);
            $key=$date.'|'.$cents.'|'.preg_replace('/[^\p{L}\p{N}]+/u','',mb_strtolower($party.' '.$text));
            if(isset($seen[$key]))throw new DomainException('Mögliche Dublette in Zeilen '.$seen[$key].' und '.($i+1).'. Beide Originale prüfen.');
            $seen[$key]=$i+1;
            $sum+=$cents;
            $entries[]=['account'=>$id,'booked_on'=>$date,'amount'=>ltrim($amount,'-'),'direction'=>$cents<0?'expense':'income','counterparty'=>$party,'description'=>$text];
        }
        if($opening+$sum!==$closing)throw new DomainException('Auszug stimmt nicht. Differenz '.number_format(($closing-$opening-$sum)/100,2,',','.').' €. Fehlende Zeilen und Vorzeichen prüfen.');
        return $this->transaction(function()use($id,$a,$iban,$from,$until,$opening,$closing,$entries,$sum,$save){
            $this->lockMovementAccount($id);
            $account=$this->requireActiveAccount($id);
            $settings=$this->accountSettings($id);
            $next=(new \DateTimeImmutable($until))->modify('+1 day')->format('Y-m-d');
            if($account['kind']!=='offline'||$account['opened_on']!==$next||(int)$account['opening_cents']!==$closing)
                throw new DomainException('Der Zeitraum muss direkt vor dem bisherigen Buchungsbeginn enden und der Schlusssaldo zum bisherigen Anfangsbestand passen.');
            $q=$this->db->prepare('SELECT id FROM bank_account_mappings WHERE club_id=? AND account_id=? AND identity_hash=? FOR UPDATE');
            $q->execute([$a['club_id'],$id,hash('sha256','iban:'.$iban)]);
            if(!$q->fetchColumn())throw new DomainException('Die IBAN des Auszugs stimmt mit keiner Bankverknüpfung des Kontos überein.');
            $q=$this->db->prepare('SELECT id FROM finance_transactions WHERE club_id=? AND account_id=? AND booked_on<? LIMIT 1 FOR UPDATE');
            $q->execute([$a['club_id'],$id,$next]);
            if($q->fetchColumn())throw new DomainException('Es gibt bereits ältere Buchungen. Bestand prüfen.');
            $q=$this->db->prepare('SELECT r.id FROM bank_import_records r JOIN bank_account_mappings m ON m.club_id=r.club_id AND m.id=r.mapping_id WHERE m.club_id=? AND m.account_id=? AND r.booked_on BETWEEN ? AND ? LIMIT 1 FOR UPDATE');
            $q->execute([$a['club_id'],$id,$from,$until]);
            if($q->fetchColumn())throw new DomainException('Für diesen Zeitraum liegen bereits Bankdaten vor. Bitte zuerst die Importprüfung öffnen.');
            $version=(int)$settings['version'];
            $result=['name'=>$account['name'],'count'=>count($entries),'sum'=>$sum,'from'=>$from,'until'=>$until,'opening'=>$opening,'closing'=>$closing,'version'=>$version];
            if(!$save)return $result;
            $this->db->prepare('UPDATE finance_accounts SET opened_on=?,opening_cents=? WHERE club_id=? AND id=?')->execute([$from,$opening,$a['club_id'],$id]);
            $this->db->prepare('INSERT INTO finance_account_settings(club_id,account_id,active,tax_account,fints_read,fints_write,version) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE version=version+1')
                ->execute([$a['club_id'],$id,1,$settings['tax_account'],$settings['fints_read'],$settings['fints_write'],$version+1]);
            $this->audit($a,'finance.history.'.$next,$id,$version+1);
            foreach($entries as $entry){
                $transaction=$this->insertTransaction($entry,bin2hex(random_bytes(16)),null,false);
                $this->audit($a,'finance.history.import',$transaction,$version+1);
            }
            return $result;
        });
    }
}

<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Finance,FinanceReports,PaymentFunding};
use Kulturhus\Verein\Settings\PaperAssets;
use Kulturhus\Verein\Infrastructure\Database\Transactions;
use PDO;

/** All reads share the caller's club and transaction. No receipt or payer text enters the report. */
final class Figures
{
    public function __construct(private PDO $db,private string $club,private string $actor){}

    public function logo():?array
    {
        $id=Db::run($this->db,"SELECT JSON_UNQUOTE(JSON_EXTRACT(payload,'$.logo')) FROM club_settings
            WHERE club_id=? AND section='paper'",[$this->club])->fetchColumn();
        return $id?PaperAssets::load($this->db,$this->club,$id):null;
    }

    public function accounts(int $year):array
    {
        $from=$year.'-01-01';$to=$year.'-12-31';
        $sql="SELECT a.id,a.name,a.kind,a.opened_on,a.opening_cents,
            COALESCE(t.before_year,0) prior_amount,COALESCE(t.all_amounts,0) all_amounts
            FROM finance_accounts a LEFT JOIN (
                SELECT account_id,SUM(IF(booked_on<?,cents,0)) before_year,SUM(cents) all_amounts
                FROM finance_transactions WHERE club_id=? AND booked_on<=? GROUP BY account_id
            ) t ON t.account_id=a.id WHERE a.club_id=? AND a.opened_on<=? ORDER BY a.kind,a.id";
        $accounts=[];
        foreach(Db::run($this->db,$sql,[$from,$this->club,$to,$this->club,$to])as$r){
            $opening=(int)$r['opening_cents'];
            $added=$r['opened_on']>$from?$opening:0;
            $accounts[$r['id']]=['name'=>$r['name'],'kind'=>$r['kind'],'since'=>$r['opened_on'],
                'start'=>$opening-$added+(int)$r['prior_amount'],'added'=>$added,'end'=>$opening+(int)$r['all_amounts']];
        }
        return $accounts;
    }

    private function categories(int $year,array $totals):array
    {
        $links=PaymentFunding::movementRows($this->db,annualJournal:true,indexReturnItems:Transactions::reading($this->db));
        $sql="WITH selected_payments AS (
            SELECT club_id,id,reversal_of,booked_on FROM finance_transactions
            WHERE club_id=? AND booked_on BETWEEN ? AND ?
        ), links AS ($links)
        SELECT LEFT(t.booked_on,4) yr,e.kind,e.category,
            SUM(IF(l.reversal_of IS NULL,l.cents,-l.cents)) amount
        FROM links l JOIN selected_payments t ON t.club_id=l.club_id AND t.id=l.movement_id
        JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
        GROUP BY LEFT(t.booked_on,4),e.kind,e.category";
        $lines=['income'=>[],'expense'=>[]];
        foreach(Db::run($this->db,$sql,[$this->club,($year-1).'-01-01',$year.'-12-31'])as$r){
            $side=$r['kind']==='expense'?'expense':'income';
            $category=match($r['kind']){
                'contribution'=>'membership','donation'=>'donations',default=>$r['category']
            };
            $label=Finance::CATEGORIES[$category]??'Sonstiges';
            $lines[$side][$label]??=[0,0];
            $lines[$side][$label][$year-(int)$r['yr']]+=(int)$r['amount'];
        }
        foreach($lines as$side=>&$rows){
            $rest=[];
            foreach([0,1]as$i)$rest[]=$totals[$i][$side.'_cents']-array_sum(array_column($rows,$i));
            if($rest!==[0,0])$rows['Noch zuzuordnen']=$rest;
            ksort($rows);
        }
        return $lines;
    }

    private function outstanding(string $to):array
    {
        $links=PaymentFunding::movementRows($this->db,annualJournal:true,indexReturnItems:Transactions::reading($this->db));
        $historical=Finance::pastSettledSql();
        $sql="WITH selected_payments AS (
            SELECT club_id,id,reversal_of FROM finance_transactions WHERE club_id=? AND booked_on<=?
        ), links AS ($links), paid AS (
            SELECT club_id,entry_id,SUM(IF(reversal_of IS NULL,cents,-cents)) amount
            FROM links GROUP BY club_id,entry_id
        )
        SELECT e.kind,SUM(GREATEST(0,e.amount_cents-COALESCE(p.amount,0))) amount
        FROM finance_entries e LEFT JOIN paid p ON p.club_id=e.club_id AND p.entry_id=e.id
        LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
        WHERE e.club_id=? AND e.document_date<=? AND e.status<>'cancelled'
        AND (r.reversed_on IS NULL OR r.reversed_on>?) AND NOT $historical GROUP BY e.kind";
        $open=['contribution'=>0,'expense'=>0,'income'=>0];
        foreach(Db::run($this->db,$sql,[$this->club,$to,$this->club,$to,$to])as$r)
            $open[$r['kind']==='donation'?'income':$r['kind']]+=(int)$r['amount'];
        return $open;
    }

    public function read(int $year):array
    {
        $to=$year.'-12-31';
        $club=Db::run($this->db,"SELECT COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(s.payload,'$.name')),''),c.name) name,
            JSON_UNQUOTE(JSON_EXTRACT(p.payload,'$.logo')) logo
            FROM clubs c LEFT JOIN club_settings s ON s.club_id=c.id AND s.section='club'
            LEFT JOIN club_settings p ON p.club_id=c.id AND p.section='paper' WHERE c.id=?",[$this->club])->fetch(PDO::FETCH_ASSOC);
        $name=$club['name'];
        $logo=$club['logo']?PaperAssets::logoDigest($this->db,$this->club,$club['logo']):null;
        $totals=(new FinanceReports($this->db,$this->actor))->treasuryTotals($year);
        $accounts=$this->accounts($year);
        $lines=$this->categories($year,$totals);
        $open=$this->outstanding($to);
        return compact('name','year','logo','accounts','totals','lines','open');
    }
}

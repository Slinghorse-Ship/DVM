<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;

/** Registry's atomic workbook write. Existing contacts retain the normal
 * version, folder, account and relationship checks during conversion. */
trait MemberImportWrites
{
    public function importMembers(callable $reviewedRows,?callable $afterCreate=null):array
    {
        return $this->transaction(function()use($reviewedRows,$afterCreate){
            $actor=$this->actor(true);
            $rows=$reviewedRows();
            $byLine=[];$pending=[];
            foreach($rows as$row){
                if($row['state']==='existing')continue;
                if($row['state']==='new'){
                    $pending[]=$row;
                    if(count($pending)<250)continue;
                }elseif($row['state']!=='convert'){
                    throw new DomainException('Importzeile nicht freigegeben.');
                }
                // Flush before conversion so generated numbers and audit events
                // retain the same order as in the confirmed workbook.
                $byLine+=$this->insertNewMembers($actor,$pending);
                $pending=[];
                if($row['state']==='convert')$byLine[$row['line']]=$this->convertImportContact($row);
            }
            $byLine+=$this->insertNewMembers($actor,$pending);
            if($afterCreate!==null)$afterCreate($rows,$byLine);
            return array_values($byLine);
        });
    }

    private function convertImportContact(#[\SensitiveParameter] array $row):string
    {
        $r=$row['record'];$id=$row['target'];
        if($r['legacy']!==''){
            $current=$this->contact($id);
            if(($current['legacy_member_number']??'')!==''&&$current['legacy_member_number']!==$r['legacy'])
                throw new DomainException('Alte Mitgliedsnummer inzwischen geändert.');
            $this->db->prepare('UPDATE contacts SET legacy_member_number=?,version=version+1 WHERE club_id=? AND id=?')
                ->execute([self::legacyNumber($r['legacy']),$current['club_id'],$id]);
        }
        $membership=$this->addMembership($id,$r['number'],$r['status']==='passiv'?'passiv':'aktiv',
            $r['start'],$r['end']===''?false:null,null,$r['start_precision']);
        if($r['end']!=='')$this->endMembership($membership,1,$r['end']);
        return $id;
    }

    /** Only IDs generated here can enter the new-profile path. The actor and
     * reviewed snapshot are still locked in the enclosing transaction. */
    private function insertNewMembers(array $actor,#[\SensitiveParameter] array $rows):array
    {
        if(!$rows)return [];
        $club=$actor['club_id'];$who=$actor['id'];
        $generated=[];$ids=[];$periods=[];
        foreach($rows as$row){
            $r=$row['record'];
            self::membershipStart($r['start'],$r['start_precision']);
            $period=bin2hex(random_bytes(16));
            $periods[$row['line']]=$period;
            if($r['number']==='')$generated[$period]=$r['start'];
        }
        $numbers=Numbering::allocateMembers($this->db,$club,$generated);
        $contacts=[];$memberships=[];$names=[];$accounts=[];$events=[];
        foreach($rows as$row){
            $r=$row['record'];$period=$periods[$row['line']];
            $number=$numbers[$period]??$r['number'];
            if(isset($row['proposed_number'])&&$number!==$row['proposed_number'])
                throw new DomainException('Bestand seit der Vorschau geändert. Vorschau erneut erstellen.');
            $status=$r['status']==='passiv'?'passiv':'aktiv';
            self::membershipFields($number,$status);
            [$name,$email,$address]=self::contactFields('person',$r['name'],$r['email'],$r['address']);
            [$phone,$birthday]=self::contactDetails(['phone'=>$r['phone'],'birthday'=>$r['birthday']]);
            $id=bin2hex(random_bytes(16));
            $ids[$row['line']]=$id;
            $names[$id]=$name;
            $contacts[]=[$id,$club,'person',$name,$email,$address,$phone,$birthday!==''?$birthday:null,self::legacyNumber($r['legacy'])];
            $at=gmdate('Y-m-d\TH:i:s\Z');
            $events[]=[$club,$who,'contact.saved',$id,1,$at];
            $events[]=[$club,$who,'membership.created',$period,1,$at];
            $ended=$r['end']!=='';
            if($ended){
                self::date($r['end']);
                if($r['end']<$r['start'])throw new DomainException('Austritt liegt vor Eintritt oder Eintritt fehlt.');
                $events[]=[$club,$who,'membership.ended.'.$status,$period,2,$at];
                $events[]=[$club,$who,'membership.ended',$period,2,$at];
            }else{
                $accounts[]=ManualMemberAccounts::newRow($actor,$id,$name,$email,false);
                $events[]=[$club,$who,'identity.manual.requested-without-mail',$id,1,gmdate('c')];
            }
            $memberships[]=[$period,$club,$id,$number,$ended?'ehemalig':$status,$r['start'],$r['start_precision'],
                $ended?$r['end']:null,$ended?2:1];
        }
        PreparedQueries::insertRows($this->db,
            'INSERT INTO contacts(id,club_id,kind,name,email,address,phone,birthday,legacy_member_number)',$contacts);
        try{
            PreparedQueries::insertRows($this->db,
                'INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on,starts_precision,ends_on,version)',$memberships);
        }catch(\PDOException $e){
            if((int)($e->errorInfo[1]??0)!==1062)throw $e;
            throw new DomainException('Diese Mitgliedsnummer ist bereits vergeben.',409,$e);
        }
        DocumentCatalog::registerNewMembers($this->db,$club,$names);
        PreparedQueries::insertRows($this->db,ManualMemberAccounts::INSERT,$accounts);
        PreparedQueries::insertRows($this->db,
            'INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at)',$events);
        return $ids;
    }
}

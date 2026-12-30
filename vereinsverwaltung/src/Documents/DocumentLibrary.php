<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
require_once __DIR__.'/Documents.php';
require_once __DIR__.'/ManagerDocumentWorkflows.php';

/** One catalogue, multiple protected source views; authoritative records stay in place. */
final class DocumentLibrary
{
    public const KINDS=Documents::KINDS+['assessment'=>'Gefährdungsbeurteilung','assessment-attachment'=>'HSE-Anlage'];
    public function __construct(private Documents $documents,private ?ManagerDocumentWorkflows $workflows=null){}
    public function canHse():bool
    {
        try{return $this->workflows!==null&&$this->workflows->allows();}catch(DomainException){return false;}
    }
    private function catalogue(array $filters,int $through,bool $withAssignment=false):array
    {
        $scope=$filters['scope']??'';if(!is_string($scope))throw new DomainException('Ungültige Dokumentansicht.');
        if($scope!==''&&$scope!=='hse'&&(!isset(DocumentCatalog::SCOPES[$scope])||!$this->documents->canScope($scope)))throw new DomainException('Diese Dokumentansicht ist nicht freigegeben.');
        $search=$filters['q']??'';if(!is_string($search)||preg_match('//u',$search)!==1||mb_strlen($search,'UTF-8')>150||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$search))throw new DomainException('Dokumentsuche prüfen.');
        $kind=$filters['kind']??'';if(!is_string($kind)||($kind!==''&&!isset(self::KINDS[$kind])))throw new DomainException('Dokumentart prüfen.');
        $state=$filters['state']??'active';if(!in_array($state,['active','archived','all','trash'],true))throw new DomainException('Dokumentstatus prüfen.');
        if($scope==='hse'&&!$this->canHse())throw new DomainException('Diese HSE-Dokumentansicht ist nicht freigegeben.');
        $central=($scope==='hse'||in_array($kind,['assessment','assessment-attachment'],true))
            ?['index'=>[],'total'=>0,'unassigned'=>0]
            :$this->documents->libraryCandidates($filters,$withAssignment,$through);
        $index=$central['index'];$hseRows=[];
        // A central-folder or concrete-source filter remains a view of that source.
        $hse=($scope===''||$scope==='hse')&&($filters['folder']??'')===''&&($filters['source_type']??'')===''&&($filters['unassigned']??'')!=='1'
            &&in_array($state,['active','all'],true)&&($kind===''||in_array($kind,['assessment','assessment-attachment'],true));
        if($hse&&$this->canHse())foreach($this->workflows->library() as $row){
            if($kind!==''&&$row['kind']!==$kind)continue;
            if(trim($search)!==''&&mb_stripos($row['title'].' '.$row['name'].' '.$row['links'][0]['label'],trim($search),0,'UTF-8')===false)continue;
            $hseRows[$row['id']]=$row;$index[]=['id'=>$row['id'],'document_date'=>$row['document_date'],'created_at'=>$row['created_at']];
        }
        usort($index,static fn($a,$b)=>strcmp($b['document_date'],$a['document_date'])?:strcmp($b['created_at'],$a['created_at'])?:strcmp($a['id'],$b['id']));
        return ['index'=>$index,'hse'=>$hseRows,'state'=>$state,
            'total'=>$central['total']+count($hseRows),'unassigned'=>$central['unassigned']];
    }
    public function count(array $filters=[]):int {return $this->catalogue($filters,0)['total'];}
    /** Derive both tab counts and the ordinary first or subsequent page from one permission check. */
    public function overview(?array $filters=null,int $page=1,int $size=6):array
    {
        if($filters!==null)self::validatePage($page,$size);
        $other=array_diff_key($filters??[],array_flip(['state','recursive','unassigned']));
        $filtered=($filters['state']??'active')!=='active'||array_filter($other,static fn($value)=>$value!=='');
        $through=$filters===null?0:self::through($page,$size);
        $catalogue=$this->catalogue(['state'=>'active'],$filtered?0:$through,true);
        $result=['total'=>$catalogue['total'],'unassigned'=>$catalogue['unassigned']];
        if($filters===null)return $result;
        if($filtered){
            unset($catalogue);
            return $result+['page'=>$this->window($this->catalogue($filters,$through),$page,$size)];
        }
        if(($filters['unassigned']??'')==='1'){
            $catalogue['index']=array_values(array_filter($catalogue['index'],static fn($row)=>$row['unassigned']??false));
            $catalogue['hse']=[];
            $catalogue['total']=$catalogue['unassigned'];
        }
        return $result+['page'=>$this->window($catalogue,$page,$size)];
    }
    public function page(array $filters=[],int $page=1,int $size=25):array
    {
        self::validatePage($page,$size);
        return $this->window($this->catalogue($filters,self::through($page,$size)),$page,$size);
    }
    private static function through(int $page,int $size):int
    {
        return $page>intdiv(PHP_INT_MAX,$size)?PHP_INT_MAX:$page*$size;
    }
    private static function validatePage(int $page,int $size):void
    {
        if($page<1||!in_array($size,[6,25,50,100],true))throw new DomainException('Ungültige Dokumentseite.');
    }
    private function window(array $catalogue,int $page,int $size):array
    {
        $index=$catalogue['index'];$hseRows=$catalogue['hse'];$state=$catalogue['state'];
        $window=Pagination::window($catalogue['total'],$page,$size);$chosen=array_slice($index,$window['offset'],$size);unset($window['offset']);$rows=[];
        $ids=array_values(array_diff(array_column($chosen,'id'),array_keys($hseRows)));
        $documents=array_column($this->documents->documentPage($ids,$state==='trash'),null,'id');
        foreach($chosen as $key){
            $row=$hseRows[$key['id']]??$documents[$key['id']];
            if($state==='trash')$row['state']='trash';
            $rows[]=$row;
        }
        return ['rows'=>$rows]+$window;
    }

}

<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
require dirname(__DIR__).'/src/bootstrap.php';
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\DocumentCatalog;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;

final class QueryFaultConnection extends PDO
{
    public array $prepared=[];public array $executed=[];public int $writes=0;
    public function __construct(public array $faults,public string $phase='execute',public string $state='HY000'){}
    public function prepare(string $query,array $options=[]):PDOStatement|false
    {
        $this->prepared[]=$query;
        if($this->phase==='prepare')$this->fault();
        return new QueryFaultStatement($this);
    }
    public function fault():void
    {
        $code=array_shift($this->faults)??0;if($code===0)return;
        $error=new PDOException('Controlled statement boundary');$error->errorInfo=[$this->state,$code,'Controlled statement boundary'];throw $error;
    }
}
final class QueryFaultStatement extends PDOStatement
{
    public function __construct(private QueryFaultConnection $connection){}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed
    {
        if($this->connection->phase==='fetch')$this->connection->fault();
        return end($this->connection->executed);
    }
    public function closeCursor():bool{return true;}
    public function execute(?array $params=null):bool{$this->connection->executed[]=$params;foreach($params??[]as$value){if(is_resource($value))stream_get_contents($value);elseif($value instanceof Stringable)(string)$value;}if($this->connection->phase==='execute')$this->connection->fault();$this->connection->writes++;return true;}
}
$n=0;$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException($label);$n++;echo 'PASS '.$label.PHP_EOL;};
$params=['actual_club'=>'own-test','actual_null'=>null,'actual_number'=>17,'actual_text'=>'Own bound ä🙂'];
foreach(['native'=>[Db::class,'run'],'documents'=>[DocumentCatalog::class,'query']]as$name=>$query){
 foreach(['prepare','execute']as$phase){$db=new QueryFaultConnection([1615,0],$phase);$statement=$query($db,'INSERT INTO own_synthetic_query VALUES (:actual_club,:actual_null,:actual_number,:actual_text)',$params);$check($statement instanceof PDOStatement&&count($db->prepared)===2&&$db->writes===1&&end($db->executed)===$params,$name.' recreates only one metadata-invalidated '.$phase.' statement and retains exact typed parameters');}
 $db=new QueryFaultConnection([1615,1615,1615,0]);$exception=null;try{$query($db,'UPDATE own_synthetic_query SET value=?',[1]);}catch(PDOException $error){$exception=$error;}$check($exception!==null&&$exception->errorInfo[1]===1615&&count($db->prepared)===3&&$db->writes===0,$name.' stops after three unexecuted invalidated attempts and preserves the actual exception');
 foreach([1205,1213,2006,2013,1062,1142,9999]as$code){$db=new QueryFaultConnection([$code,0]);$exception=null;try{$query($db,'UPDATE own_synthetic_query SET value=?',[1]);}catch(PDOException $error){$exception=$error;}$check($exception!==null&&$exception->errorInfo[1]===$code&&count($db->prepared)===1&&$db->writes===0,$name.' never retries lock, connection, constraint or permission outcome '.$code);}
 $db=new QueryFaultConnection([1615,0],'execute','23000');$rejected=false;try{$query($db,'INSERT INTO own_synthetic_query VALUES (?)',[1]);}catch(PDOException){$rejected=true;}$check($rejected&&count($db->prepared)===1,$name.' cannot treat a different SQL state as an unexecuted catalog invalidation');
 $stream=fopen('php://temp','w+b');fwrite($stream,'Exact owned original stream');rewind($stream);$db=new QueryFaultConnection([1615,0]);$failed=false;try{$query($db,'INSERT INTO own_synthetic_query VALUES (?)',[$stream]);}catch(PDOException){$failed=true;}$check($failed&&count($db->prepared)===1&&$db->writes===0&&ftell($stream)===strlen('Exact owned original stream'),$name.' never replays an already consumed resource parameter');fclose($stream);
 $value=new class implements Stringable{public int $calls=0;public function __toString():string{return 'Own bound value '.++$this->calls;}};$db=new QueryFaultConnection([1615,0]);$failed=false;try{$query($db,'INSERT INTO own_synthetic_query VALUES (?)',[$value]);}catch(PDOException){$failed=true;}$check($failed&&count($db->prepared)===1&&$db->writes===0&&$value->calls===1,$name.' does not reevaluate a mutable object parameter after the statement error');
 $db=new QueryFaultConnection([0,0]);$query($db,'INSERT INTO own_synthetic_query VALUES (?)',[1]);$check(count($db->prepared)===1&&$db->writes===1,$name.' successful statement executes once without replay');
}
$db=new QueryFaultConnection([]);
$sql='SELECT id FROM own_synthetic_query WHERE club_id=? AND id=?';
$read=PreparedQueries::firstReader($db,$sql);
$check($read(['A',1])===['A',1]&&$read(['B',2])===['B',2]&&count($db->prepared)===1,'reader binds and executes each lookup on one local handle');
$db->faults=[1615,0];
$check($read(['A',3])===['A',3]&&count($db->prepared)===2&&count($db->executed)===4,'invalidated idle statement is recreated with fresh values');
foreach([1615,1205,1213,2013]as$code){
    $db->faults=[$code,$code,$code];$before=count($db->executed);$error=null;
    try{$read(['A',4]);}catch(PDOException $e){$error=$e;}
    $check($error?->errorInfo[1]===$code&&count($db->executed)-$before===($code===1615?3:1),'reader preserves retry boundary for '.$code);
    $db->faults=[];$before=count($db->prepared);
    $check($read(['B',5])===['B',5]&&count($db->prepared)===$before+1,'discard failed handle after '.$code);
}
$db->phase='fetch';$db->faults=[1615];$before=count($db->executed);$error=null;
try{$read(['A',6]);}catch(PDOException $e){$error=$e;}
$check($error?->errorInfo[1]===1615&&count($db->executed)===$before+1,'a late fetch failure is never replayed');
echo json_encode(['suite'=>'native-prepared-queries','checks'=>$n,'provider_calls'=>0,'shared_database_mutations'=>0],JSON_THROW_ON_ERROR).PHP_EOL;

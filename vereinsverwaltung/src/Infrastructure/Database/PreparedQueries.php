<?php declare(strict_types=1);
namespace Kulturhus\Verein\Infrastructure\Database;

use PDO;
use PDOException;
use PDOStatement;

final class PreparedQueries
{
    private static ?\WeakMap $batchReads=null;

    /** Scope native statement handles to one bounded worker invocation on this connection. */
    public static function withBatchReads(PDO $db, callable $work): mixed
    {
        self::$batchReads??=new \WeakMap();
        if(isset(self::$batchReads[$db]))return $work();
        self::$batchReads[$db]=[];
        try{return $work();}finally{unset(self::$batchReads[$db]);}
    }

    /** Only fixed application queries opt in. Always bind and execute again.
     * A busy or failed handle cannot be borrowed by another read. */
    public static function read(PDO $db, string $sql, array $parameters, int $mode, bool $all=false): array|false
    {
        $reuse=isset(self::$batchReads[$db]) && $db->inTransaction();
        $q=$reuse ? (self::$batchReads[$db][$sql]??null) : null;
        if($q!==null)self::$batchReads[$db][$sql]=null;
        $q??=$db->prepare($sql);
        $q->execute($parameters);
        $rows=$all ? $q->fetchAll($mode) : $q->fetch($mode);
        if($reuse && $q->closeCursor())self::$batchReads[$db][$sql]=$q;
        return $rows;
    }

    /** MySQL 1615 occurs before execution; never retry other statement outcomes. */
    public static function run(PDO $db, string $sql, array $parameters = []): PDOStatement
    {
        return self::execute($db,$sql,$parameters,null);
    }

    /** A single read loop owns the idle handle. Always rebind and execute,
     * and only reuse it after a successful fetch and cursor close. */
    public static function firstReader(PDO $db,string $sql): \Closure
    {
        $idle=null;
        return static function(array $parameters) use ($db,$sql,&$idle):mixed {
            $statement=$idle;
            $idle=null;
            $statement=self::execute($db,$sql,$parameters,$statement);
            $row=$statement->fetch();
            if($statement->closeCursor())$idle=$statement;
            return $row;
        };
    }

    private static function execute(PDO $db,string $sql,array $parameters,?PDOStatement $statement):PDOStatement
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                $statement ??= $db->prepare($sql);
                $statement->execute($parameters);
                return $statement;
            } catch (PDOException $error) {
                if ($attempt >= 2 || ($error->errorInfo[0] ?? null) !== 'HY000' || (int)($error->errorInfo[1] ?? 0) !== 1615) {
                    throw $error;
                }
                foreach ($parameters as $value) {
                    if ($value !== null && !is_scalar($value)) throw $error;
                }
                // Recreate only the statement; transaction and callback ownership stay unchanged.
                $statement = null;
            }
        }
    }

    /** Parameterized multi-row inserts. Only fixed, application-owned SQL is
     * used for the prefix and conflict clause. Bound large notification bodies
     * separately from the row count. The caller owns the atomic write. */
    public static function insertRows(PDO $db,string $prefix,iterable $rows,string $suffix=''):int
    {
        if(!$db->inTransaction())throw new \LogicException('A batch needs a transaction.');
        $affected=0;$size=0;$values=[];$marks=[];$width=null;
        foreach($rows as $row){
            $width??=count($row);
            if(!$width||!array_is_list($row)||count($row)!==$width)throw new \LogicException('Invalid batch row.');
            $bytes=0;
            foreach($row as $value)$bytes+=strlen((string)$value)+12;
            if($marks&&(count($marks)>=500||$size+$bytes>524288)){
                $affected+=self::run($db,$prefix.' VALUES '.implode(',',$marks).$suffix,$values)->rowCount();
                $values=[];$marks=[];$size=0;
            }
            $marks[]='('.implode(',',array_fill(0,$width,'?')).')';
            array_push($values,...$row);
            $size+=$bytes;
        }
        if($marks)$affected+=self::run($db,$prefix.' VALUES '.implode(',',$marks).$suffix,$values)->rowCount();
        return $affected;
    }

    /** Six choices per page. The seventh match tells us whether an exact
     * count is needed. Only internal SQL fragments, with all filter values bound. */
    public static function choices(PDO $db,string $columns,string $source,string $order,array $args,int $page):array
    {
        $size=6;
        $select="SELECT $columns $source ORDER BY $order";
        if($page===1){
            $rows=self::run($db,$select.' LIMIT '.($size+1),$args)->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)<=$size)return ['rows'=>$rows,'page'=>1,'pages'=>1,'total'=>count($rows)];
            array_pop($rows);
        }
        $total=(int)self::run($db,"SELECT COUNT(*) $source",$args)->fetchColumn();
        $window=\Kulturhus\Verein\Pagination::window($total,$page,$size);
        if($page!==1||$total<=$size){
            $rows=$total?self::run($db,$select." LIMIT $size OFFSET ".$window['offset'],$args)->fetchAll(PDO::FETCH_ASSOC):[];
        }
        return ['rows'=>$rows,'page'=>$window['page'],'pages'=>$window['pages'],'total'=>$total];
    }

    /** Fixed SQL fragments only. Count and fetch the same locked rows. An empty
     * offset beyond page one carries no window value, so recover its total. */
    public static function lockedPage(PDO $db,string $columns,string $source,string $order,array $args,
        int $page,int $size,bool $clamp=false): array
    {
        return self::page($db,$columns,$source,$order,$args,$page,$size,$clamp,' FOR SHARE NOWAIT');
    }

    /** Snapshot for browsing only. The caller must lock and recheck the selected
     * sources separately before using them in a financial decision. */
    public static function snapshotPage(\Kulturhus\Verein\MySqlDatabaseConnection $db,string $columns,
        string $source,string $order,array $args,int $page,int $size): array
    {
        if (!$db->pageRead()) throw new \LogicException('A read-only manager page is required.');
        return self::page($db,$columns,$source,$order,$args,$page,$size,false,'');
    }

    private static function page(PDO $db,string $columns,string $source,string $order,array $args,
        int $page,int $size,bool $clamp,string $lock): array
    {
        if (!$db->inTransaction() || $page<1 || $size<1) throw new \LogicException('Invalid locked page.');
        $select="SELECT $columns,COUNT(*) OVER () AS _page_total $source ORDER BY $order LIMIT $size OFFSET ";
        $rows=self::run($db,$select.(($page-1)*$size).$lock,$args)->fetchAll(PDO::FETCH_ASSOC);
        $total=(int)($rows[0]['_page_total']??0);
        if (!$rows && $page>1) {
            $total=(int)self::run($db,"SELECT COUNT(*) $source".$lock,$args)->fetchColumn();
        }
        $pages=max(1,(int)ceil($total/$size));
        if ($clamp && $page>$pages) {
            $page=$pages;
            if ($total) $rows=self::run($db,$select.(($page-1)*$size).$lock,$args)->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows as &$row) unset($row['_page_total']);
        unset($row);
        return compact('rows','total','pages','page');
    }
}

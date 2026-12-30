<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;
require_once __DIR__.'/DocumentDeletion.php';
require_once __DIR__.'/TaxNoticeReads.php';
require_once __DIR__.'/DocumentSourceChoices.php';
require_once __DIR__.'/DocumentSourceOverview.php';
require_once dirname(__DIR__).'/Infrastructure/Media/CameraDocumentUploads.php';
require_once dirname(__DIR__, 1).'/Shared/Pagination.php';

final class Documents
{
    use DocumentDeletion;
    use TaxNoticeReads;
    use DocumentSourceChoices;
    use DocumentSourceOverview;

    // Use LATEST_FILE_JOIN for display. When the caller locks document d and
    // file f, the subquery also needs its own lock to see a concurrent revision.
    // Ordering by the full key lets MySQL seek backwards even with outer
    // references. Ordering by revision alone can sort and lock every version.
    private const LATEST_FILE_KEY="JOIN document_files f
        ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=(
            SELECT v.revision FROM document_files v FORCE INDEX (PRIMARY)
            WHERE v.club_id=d.club_id AND v.document_id=d.id
            ORDER BY v.club_id DESC,v.document_id DESC,v.revision DESC LIMIT 1";
    public const LATEST_FILE_JOIN=self::LATEST_FILE_KEY.')';
    public const LOCKED_FILE_JOIN=self::LATEST_FILE_KEY.' FOR SHARE NOWAIT)';

    public const KINDS=['receipt'=>'Eingangsbeleg','invoice'=>'Ausgangsbeleg','donation'=>'Spendennachweis','certificate'=>'Zuwendungsbescheinigung','membership'=>'Mitgliederdokument','inventory'=>'Inventarnachweis','photo'=>'Foto','other'=>'Vereinsdokument','record'=>'Interner Vorgangsnachweis','export'=>'Export','preview'=>'Dokumentvorschau'];
    private static ?\WeakMap $pageReceipts=null;
    private ?array $readActor=null;
    private ?array $readFolders=null;
    private ?bool $readBoard=null;
    private bool $batchUpload=false;
    public function __construct(private PDO $db,private string $actorId) {}
    private function actor(): array {return $this->readActor??Permissions::actor($this->db,$this->actorId);}
    /** Reuse one permission/folder snapshot only within a single bulk read. */
    private function readContext(callable $read,?array $folders=null):mixed
    {
        if($this->readActor!==null)return $read();
        $this->readActor=Permissions::actor($this->db,$this->actorId);
        try{
            $club=$this->readActor['club_id'];
            $this->readFolders=$folders===null
                ?array_column($this->q('SELECT * FROM document_folders WHERE club_id=?',[$club])->fetchAll(),null,'id')
                :$this->ancestorFolders($club,$folders);
            return $read();
        }finally{$this->readActor=null;$this->readFolders=null;$this->readBoard=null;}
    }
    /** Read the usual contribution path in one locking statement. A recursive
     * CTE with an outer lock would leave its underlying folder rows unlocked. */
    private function lockedFinancialPathRows(string $club,string $leaf):array
    {
        $fields=['id','parent_id','name','scope','admission_only'];
        $columns=[];
        foreach(['f','p','g','r'] as $alias){
            foreach($fields as $field)$columns[]="$alias.$field";
        }
        // A parent may be absent. Keep the child so financialPath() can reject
        // missing keys, wrong scopes and cycles exactly as for a batch.
        $row=$this->q("SELECT ".implode(',',$columns)."
            FROM document_folders f FORCE INDEX (PRIMARY)
            LEFT JOIN document_folders p FORCE INDEX (PRIMARY) ON p.club_id=f.club_id AND p.id=f.parent_id
            LEFT JOIN document_folders g FORCE INDEX (PRIMARY) ON g.club_id=p.club_id AND g.id=p.parent_id
            LEFT JOIN document_folders r FORCE INDEX (PRIMARY) ON r.club_id=g.club_id AND r.id=g.parent_id
            WHERE f.club_id=? AND f.id=? FOR SHARE NOWAIT",[$club,$leaf])->fetch(\PDO::FETCH_NUM);
        if(!$row)return [];
        $folders=[];
        foreach(array_chunk($row,count($fields)) as $values){
            if($values[0]===null)return $folders;
            $folder=array_combine($fields,$values);
            $folders[$folder['id']]=$folder;
        }
        return $folders;
    }

    /** Load each required folder at most once, even when many receipts
     * share a path. Missing ancestors and cycles are rejected by path(). */
    private function ancestorFolders(string $club,array $ids,bool $locked=false,bool $complete=false):array
    {
        $remaining=array_fill_keys($ids,true);
        static $paths;
        $page=$remaining && Permissions::verifiedPage($this->db,$this->actorId)?$this->db->pageRead():null;
        $known=$page?($paths[$page]??null):null;
        $parentsById=$known && $known['club']===$club && $known['actor']===$this->actorId?$known['parents']:[];
        $folders=[];
        // A non-locking page can read all paths in one snapshot. Keep the
        // locking traversal for mutations. path() checks each scope,
        // detects cycles and enforces the same depth limit on both paths.
        if(!$locked&&!$complete&&$remaining&&count($remaining)<=500){
            $marks=implode(',',array_fill(0,count($remaining),'?'));
            $q=$this->q("WITH RECURSIVE ancestors AS (
                SELECT club_id,id,parent_id,name,scope,admission_only,0 AS depth
                FROM document_folders WHERE club_id=? AND id IN ($marks)
                UNION DISTINCT
                SELECT p.club_id,p.id,p.parent_id,p.name,p.scope,p.admission_only,a.depth+1
                FROM ancestors a JOIN document_folders p ON p.club_id=a.club_id AND p.id=a.parent_id
                WHERE a.depth<30
            ) SELECT id,parent_id,name,scope,admission_only FROM ancestors",[$club,...array_keys($remaining)]);
            foreach($q as $row)$folders[$row['id']]=$row;
            if($page && count($folders)<=500){
                $parents=array_column($folders,'parent_id','id');
                if(count($parents)+count($parentsById)<=500)$parents+=$parentsById;
                $paths??=new \WeakMap();
                $paths[$page]=['actor'=>$this->actorId,'club'=>$club,'parents'=>$parents];
            }
            return $folders;
        }
        // Only the keys are hints. Read every row under its own lock, then
        // follow any changed parent links using the current rows below.
        if($locked && $complete && $parentsById){
            foreach($ids as $id){
                while(isset($parentsById[$id]) && count($remaining)<500){
                    $id=$parentsById[$id];
                    if(isset($remaining[$id]))break;
                    $remaining[$id]=true;
                }
            }
        }
        $depth=0;
        if($locked&&!$complete&&count($remaining)===1){
            $folders=$this->lockedFinancialPathRows($club,(string)array_key_first($remaining));
            $depth=count($folders);
            $next=end($folders)['parent_id']??null;
            if($depth<4||$next===null||isset($folders[$next]))return $folders;
            $remaining=[$next=>true];
        }
        for(;$remaining&&$depth<=30;++$depth){
            $parents=[];
            foreach(array_chunk(array_keys($remaining),500) as $batch){
                $marks=implode(',',array_fill(0,count($batch),'?'));
                $columns=$complete?'*':'id,parent_id,name,scope,admission_only';
                // A scan on club_id alone can lock unrelated folders for large batches.
                $index=$locked?' FORCE INDEX (PRIMARY)':'';
                $q=$this->q("SELECT $columns FROM document_folders$index
                    WHERE club_id=? AND id IN ($marks)".($locked?" FOR SHARE NOWAIT":""),[$club,...$batch]);
                foreach($q as $row){
                    $folders[$row['id']]=$row;
                    if($row['parent_id']!==null)$parents[$row['parent_id']]=true;
                }
            }
            $remaining=array_diff_key($parents,$folders);
        }
        return $folders;
    }

    public function canScope(string $scope,bool $write=false): bool
    {
        try{$a=$this->actor();if($a['role']==='editor')return false;$allowed=$write?['write']:['read','write'];return match($scope){
            'orga'=>in_array($a['documents_access'],$allowed,true),'finance'=>in_array($a['finance_access'],$allowed,true),'members'=>in_array($a['members_access'],$allowed,true),
            'inventory'=>in_array($a['inventory_access'],$allowed,true)||in_array($a['loans_access'],$allowed,true),'settings'=>(bool)$a['settings_access'],default=>false};
        }catch(DomainException){return false;}
    }
    public function canRead(): bool {if(BoardAccess::allowed($this->db,$this->actorId))return true;foreach(array_keys(DocumentCatalog::SCOPES) as $scope)if($this->canScope($scope))return true;return false;}
    public function canWrite(): bool {if(BoardAccess::allowed($this->db,$this->actorId))return true;foreach(array_keys(DocumentCatalog::SCOPES) as $scope)if($this->canScope($scope,true))return true;return false;}
    private function requireReadBoard():void
    {
        if($this->readActor===null){BoardAccess::require($this->db,$this->actorId);return;}
        $this->readBoard??=BoardAccess::allowed($this->db,$this->actorId);
        if(!$this->readBoard)throw new DomainException('Dieser Bereich ist nur für den aktuellen Vorstand und Superuser freigegeben.');
    }
    private function allow(array $scopes,bool $write=false,bool $admission=false):void {if($admission){if($write)BoardAccess::require($this->db,$this->actorId);else $this->requireReadBoard();$scopes=array_diff($scopes,['members']);}foreach($scopes as $scope)if(!$this->canScope($scope,$write))throw new DomainException('Keine ausreichende Berechtigung für dieses Dokument oder seine Zuordnungen.');}
    private function q(string $sql,array $args=[]): \PDOStatement {return DocumentCatalog::query($this->db,$sql,$args);}
    private static function text(mixed $v,int $max=200,bool $required=false):string {if(!is_string($v)||preg_match('//u',$v)!==1||mb_strlen($v,'UTF-8')>$max||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$v))throw new DomainException('Text ungültig oder zu lang.');$v=trim($v);if($required&&$v==='')throw new DomainException('Bitte alle Pflichtfelder ausfüllen.');return $v;}
    private static function date(mixed $v):string {$v=self::text($v,10,true);$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);if(!$d||$d->format('Y-m-d')!==$v)throw new DomainException('Dokumentdatum ist ungültig.');return $v;}
    private static function checkVersion(array $r,int $v):void {if((int)$r['version']!==$v)throw new DomainException('Dokument oder Ordner wurde inzwischen geändert. Bitte neu laden.');}
    private function tx(callable $fn):mixed {return $this->batchUpload?$fn():\Kulturhus\Verein\Infrastructure\Database\Transactions::run($this->db,$fn);}
    private function audit(string $id,string $action,int $version,array $data):void
    {
        $a=$this->actor();$now=gmdate('Y-m-d\TH:i:s\Z');$this->q('INSERT INTO document_history(club_id,document_id,actor_id,action,version,happened_at,details) VALUES(?,?,?,?,?,?,?)',[$a['club_id'],$id,$a['id'],$action,$version,$now,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        $this->q('INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],'document.'.$action,$id,$version,$now]);
    }
    private function rawFolder(string $id):array {$r=$this->readFolders!==null?($this->readFolders[$id]??null):$this->q('SELECT * FROM document_folders WHERE club_id=? AND id=?',[$this->actor()['club_id'],$id])->fetch();if(!$r)throw new DomainException('Ordner nicht verfügbar.');return $r;}
    public function folder(string $id):array {$r=$this->rawFolder($id);$this->allow([$r['scope']],false,(bool)$r['admission_only']);$r['path']=$this->path($id);return $r;}
    public function path(string $folder,bool $admission=false):string
    {
        $admission=$admission||(bool)$this->rawFolder($folder)['admission_only'];
        $parts=[];$seen=[];while($folder!==''){if(isset($seen[$folder])||count($parts)>30)throw new DomainException('Ungültige Ordnerstruktur.');$seen[$folder]=true;$r=$this->rawFolder($folder);$this->allow([$r['scope']],false,$admission||(bool)$r['admission_only']);array_unshift($parts,$r['name']);$folder=$r['parent_id']??'';}return '/'.implode('/',$parts);
    }
    public function folders():array {return $this->readContext(fn()=>$this->folderRows());}
    /** Metadata-only candidates use the same original ancestor checks as a document path. */
    public function readableFolderIds(bool $admission=false):array
    {
        return $this->readContext(function()use($admission){
            if($admission)$this->requireReadBoard();
            $ids=[];foreach(array_keys($this->readFolders)as$id){$id=(string)$id;try{$this->path($id,$admission);$ids[]=$id;}catch(DomainException){continue;}}
            return $ids;
        });
    }
    public function writableFolders():array {return $this->readContext(fn()=>array_values(array_filter($this->folderRows(),fn($folder)=>$this->canScope($folder['scope'],true))));}
    private function folderRows():array
    {
        $rows=$this->q('SELECT * FROM document_folders WHERE club_id=? ORDER BY name',[$this->actor()['club_id']])->fetchAll();$out=[];foreach($rows as $r){try{$this->allow([$r['scope']],false,(bool)$r['admission_only']);$r['path']=$this->path($r['id']);$out[]=$r;}catch(DomainException){continue;}}usort($out,fn($a,$b)=>strnatcasecmp($a['path'],$b['path']));return $out;
    }
    public function saveFolder(string $id,int $version,string $name,string $parent,string $scope):string
    {
        return $this->tx(function()use($id,$version,$name,$parent,$scope){
            $a=$this->actor();$name=self::text($name,200,true);if($name!==trim($name," .")||$name==='.'||$name==='..'||preg_match('/[\\\\\/:*?"<>|\r\n]/u',$name))throw new DomainException('Ordnername darf keine Pfadtrenner oder reservierten Zeichen enthalten.');
            $old=$id?$this->rawFolder($id):null;$restricted=$old?DocumentProtection::folderRestricted($this->db,$a['club_id'],$id):false;if($restricted)BoardAccess::require($this->db,$this->actorId);if($old){self::checkVersion($old,$version);$scope=$old['scope'];}elseif($version!==0)throw new DomainException('Ungültige Ordnerversion.');
            if($parent!==''){$p=$this->folder($parent);$restricted=$restricted||DocumentProtection::folderRestricted($this->db,$a['club_id'],$parent);if(!$old)$scope=$p['scope'];$this->allow([$scope],true,$restricted);if($p['scope']!==$scope)throw new DomainException('Ordner können nur innerhalb desselben Berechtigungsbereichs verschoben werden.');$cursor=$parent;$n=0;while($cursor){if($cursor===$id||++$n>24)throw new DomainException('Ordner kann nicht in sich selbst oder seine Unterordner verschoben werden.');$cursor=$this->rawFolder($cursor)['parent_id']??'';}}
            $this->allow([$scope],true,$restricted);
            if($old&&$old['system_key']&&$old['parent_id']===null&&$parent!=='')throw new DomainException('Bereichswurzel muss auf oberster Ebene bleiben.');
            $target=$id?:bin2hex(random_bytes(16));if($this->q('SELECT 1 FROM document_folders WHERE club_id=? AND parent_id <=> ? AND name=? AND id<>?',[$a['club_id'],$parent?:null,$name,$target])->fetchColumn())throw new DomainException('Dieser Ordnername ist hier bereits vorhanden.');
            if($id)$this->q('UPDATE document_folders SET name=?,parent_id=?,admission_only=?,version=version+1 WHERE club_id=? AND id=?',[$name,$parent?:null,(int)$restricted,$a['club_id'],$id]);else $this->q('INSERT INTO document_folders(club_id,id,parent_id,name,scope,admission_only) VALUES(?,?,?,?,?,?)',[$a['club_id'],$target,$parent?:null,$name,$scope,(int)$restricted]);
            if($restricted)DocumentProtection::protectFolder($this->db,$a['club_id'],$target);
            $this->audit($target,'folder',$version+1,['name'=>$name,'parent'=>$parent,'scope'=>$scope]);return $target;
        });
    }
    // One checked source and one attachment list across panels of the same verified page.
    // Each reader still checks its scope. Never share across actors, clubs or transactions.
    private static ?\WeakMap $pageSource=null;
    private static ?\WeakMap $pageAttachments=null;

    /** A readable invoice review has already selected the expense, its direct
     * attachments and their sources in this same snapshot. Only an identical
     * folder with the same access rules can supply the source path. */
    private function reviewedSource(object $page,string $club,string $id):?array
    {
        $batch=self::$invoiceAttachments[$page]??null;
        if(!$batch || $batch['actor']!==$this->actorId || $batch['club']!==$club
            || !class_exists(InvoiceApprovals::class,false))return null;
        $docId=InvoiceApprovals::displayedEvidence($this->db,$this->actorId,$id)['only_document']??null;
        $doc=$docId!==null?($batch['rows'][$docId]??null):null;
        if(!$doc || $doc['state']!=='active' || $doc['trashed'] || $doc['admission_only'])return null;
        foreach($doc['links'] as $link){
            if($link['club_id']!==$club || $link['source_type']!=='entry' || $link['source_id']!==$id
                || (int)$link['available']!==1 || $link['folder_id']!==$doc['folder_id'])continue;
            self::$pageAttachments??=new \WeakMap();
            self::$pageAttachments[$page]=['key'=>[$this->actorId,$club,'entry',$id],'rows'=>[$doc]];
            return $link+['path'=>$doc['path']];
        }
        return null;
    }

    public function source(string $type,string $id,bool $write=false):array
    {
        if(!isset(DocumentCatalog::TYPES[$type]))throw new DomainException('Unbekannte Zuordnung.');$club=$this->actor()['club_id'];
        $scope=match($type){'entry','goods','account'=>'finance','contact','application'=>'members','item','loan'=>'inventory','appointment'=>'orga'};$this->allow([$scope],$write,$type==='application');
        $page=Permissions::verifiedPage($this->db,$this->actorId)?$this->db->pageRead():null;
        if($page){
            $cached=self::$pageSource[$page]??null;
            $last=($cached['actor']??null)===$this->actorId?$cached['source']:null;
            if($last && $last['club_id']===$club && $last['source_type']===$type && $last['source_id']===$id)return $last;
        }
        $unlinked=false;
        $reviewed=$page && !$write && $type==='entry'?$this->reviewedSource($page,$club,$id):null;
        if($reviewed!==null){
            $r=$reviewed;
        }elseif($page && ($type==='entry'||$type==='account')){
            // Verify the same club and original as DocumentCatalog::raw in the
            // page snapshot. Only the existence of links is needed for an empty panel.
            $table=$type==='entry'?'finance_entries':'finance_accounts';
            $r=$this->q("SELECT s.*,EXISTS(SELECT 1 FROM document_links l
                        WHERE l.club_id=s.club_id AND l.source_type=s.source_type AND l.source_id=s.source_id) AS has_links
                    FROM document_sources s JOIN $table e ON e.club_id=s.club_id AND e.id=s.source_id
                    WHERE s.club_id=? AND s.source_type=? AND s.source_id=? AND s.available=1",[$club,$type,$id])->fetch();
            if(!$r)throw new DomainException('Zugeordneter Vorgang nicht verfügbar.');
            $unlinked=!(bool)$r['has_links'];
            unset($r['has_links']);
        }else{
            $r=$this->q('SELECT * FROM document_sources WHERE club_id=? AND source_type=? AND source_id=?',[$club,$type,$id])->fetch();
            if(!$r||!$r['available']||!DocumentCatalog::raw($this->db,$club,$type,$id))throw new DomainException('Zugeordneter Vorgang nicht verfügbar.');
        }
        if($page){
            if($reviewed===null)$r['path']=$this->readContext(fn()=>$this->path($r['folder_id']),[$r['folder_id']]);
            self::$pageSource??=new \WeakMap();
            self::$pageSource[$page]=['actor'=>$this->actorId,'source'=>$r,'unlinked'=>$unlinked];
        }else $r['path']=$this->path($r['folder_id']);
        return $r;
    }
    /** Only a verified, accessible source with no links can skip the invoice file lookups.
     * Unknown sources still use each format's own document and validation checks. */
    public function receiptWithoutLinks(string $id):bool
    {
        if(!Permissions::verifiedPage($this->db,$this->actorId))return false;
        try{$this->source('entry',$id);}catch(DomainException){return false;}
        return self::$pageSource[$this->db->pageRead()]['unlinked'];
    }

    public function canSource(string $type,string $id,bool $write=false):bool {try{$this->source($type,$id,$write);return true;}catch(DomainException){return false;}}
    public function writableSources():array
    {
        return $this->readContext(function(){
            $rows=$this->q('SELECT * FROM document_sources WHERE club_id=? AND available=1 ORDER BY document_date DESC,label',[$this->actor()['club_id']])->fetchAll();
            return array_values(array_filter($rows,fn($source)=>$this->canSource($source['source_type'],$source['source_id'],true)));
        });
    }
    public function sources():array
    {
        return $this->readContext(function(){
            $eligible=[];foreach($this->sourceIndexRows()as$row)$eligible[$row['source_type'].':'.$row['source_id']]=true;
            $counts=$this->sourceDocumentCounts();$rows=$this->q('SELECT * FROM document_sources WHERE club_id=? AND available=1 ORDER BY document_date DESC,label',[$this->actor()['club_id']])->fetchAll();$out=[];
            foreach($rows as$row){$key=$row['source_type'].':'.$row['source_id'];if(!isset($eligible[$key]))continue;$row['document_count']=$counts[$key]??0;$out[]=$row;}return$out;
        });
    }

    private function linksFrom(mixed $links,bool $write,array $previous=[]):array
    {
        if(!is_array($links)||count($links)>30)throw new DomainException('Höchstens 30 Zuordnungen pro Dokument.');$out=[];foreach($links as $link){if(!is_string($link))throw new DomainException('Ungültige Dokumentzuordnung.');if($link==='')continue;[$type,$id]=array_pad(explode(':',$link,2),2,'');$retained=array_values(array_filter($previous,fn($l)=>$l['source_type']===$type&&$l['source_id']===$id&&!$l['available']));if($retained){$r=$retained[0];$this->allow([$r['scope']],$write,$type==='application');}else $r=$this->source($type,$id,$write);$out[$type.':'.$id]=$r;}return array_values($out);
    }
    private function kindScope(string $kind):?string {return match($kind){'receipt','invoice','donation','certificate'=>'finance','membership'=>'members','inventory'=>'inventory',default=>null};}
    private function placement(array $data,array $links,bool $write,array $oldScopes=[],bool $admission=false):array
    {
        $admission=$admission||(bool)array_filter($links,fn($link)=>$link['source_type']==='application');
        $kind=self::text($data['kind']??'other',30);if(!isset(self::KINDS[$kind]))throw new DomainException('Unbekannte Dokumentart.');
        $scopes=$oldScopes;foreach($links as $s)$scopes[]=$s['scope'];$typeScope=$this->kindScope($kind);if($typeScope)$scopes[]=$typeScope;
        $folder=self::text($data['folder']??'',100);$date=self::date($data['document_date']??date('Y-m-d'));$club=$this->actor()['club_id'];
        if($folder!==''){$f=$this->rawFolder($folder);$scopes[]=$f['scope'];$admission=$admission||(bool)$f['admission_only'];}else{
            if($links){$preferred=$typeScope?array_values(array_filter($links,fn($l)=>$l['scope']===$typeScope)):[];$folder=($preferred[0]??$links[0])['folder_id'];}else{
                $scope=$typeScope??self::text($data['scope']??'orga',20);$scopes[]=$scope;$this->allow([$scope],$write);
                $root=match($scope){'finance'=>in_array($kind,['donation','certificate'],true)?'Spenden':'Finanzen','members'=>'Mitglieder','inventory'=>'Inventar','settings'=>'Einstellungen',default=>'Orga'};
                $part=match($kind){'export'=>'Exporte','preview'=>'Vorschauen','certificate'=>'Zuwendungsbescheinigungen',default=>'Eingang - noch zuordnen'};
                $folder=DocumentCatalog::folder($this->db,$club,[$root,substr($date,0,4),$part],$scope);
            }
        }
        $admission=$admission||DocumentProtection::folderRestricted($this->db,$club,$folder);
        if(!$scopes)$scopes[]=$this->rawFolder($folder)['scope'];$scopes=array_values(array_unique($scopes));sort($scopes);$this->allow($scopes,$write,$admission);
        return [$folder,$date,$kind,$scopes,$admission];
    }
    public static function inspectFile(string $name,string $bytes,bool $generated=false):array
    {
        $name=self::text($name,240,true);if(preg_match('/[\\\\\/:\r\n]/',$name)||$name==='.'||$name==='..')throw new DomainException('Ungültiger Dateiname.');
        if($bytes===''||strlen($bytes)>($generated?15000000:10485760))throw new DomainException($generated?'Erzeugtes Dokument zu groß.':'Dateien dürfen höchstens 10 MB groß sein.');
        $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));if(in_array($ext,['heic','heif'],true)){require_once dirname(__DIR__, 1).'/Infrastructure/Media/HeicImage.php';return [$name,HeicImage::mime($bytes),hash('sha256',$bytes)];}$image=@getimagesizefromstring($bytes);$mime=$image['mime']??'';
        if(in_array($mime,['image/png','image/jpeg'],true)){if(!in_array($ext,['png','jpg','jpeg'],true)||$image[0]*$image[1]>24000000)throw new DomainException('Bildformat oder Bildgröße ungültig.');}
        elseif($ext==='pdf'&&str_starts_with($bytes,'%PDF-'))$mime='application/pdf';
        elseif($ext==='xml'){
            // Preserve original invoice XML bytes. Syntax validation is not a tax/schema validation.
            if(!class_exists(\XMLReader::class))throw new DomainException('Die Serverlaufzeit für die XML-Prüfung fehlt.');
            if(!preg_match('//u',$bytes)||str_contains($bytes,"\0")||preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$bytes))throw new DomainException('XML muss UTF-8 verwenden und darf keine DTD oder externen Entitäten enthalten.');
            $previous=libxml_use_internal_errors(true);
            $xml=new \XMLReader();
            try{libxml_clear_errors();if(!$xml->XML($bytes,null,LIBXML_NONET))throw new DomainException('XML-Datei ist nicht wohlgeformt.');$element=false;while($xml->read()){if($xml->nodeType===\XMLReader::ELEMENT)$element=true;}if(!$element||libxml_get_errors())throw new DomainException('XML-Datei ist nicht wohlgeformt.');}
            finally{$xml->close();libxml_clear_errors();libxml_use_internal_errors($previous);}
            $mime='application/xml';
        }
        elseif(in_array($ext,['txt','csv','json'],true)&&!str_contains($bytes,"\0")&&preg_match('//u',$bytes))$mime=['txt'=>'text/plain','csv'=>'text/csv','json'=>'application/json'][$ext];
        elseif(in_array($ext,['docx','xlsx','odt','ods','zip'],true)&&str_starts_with($bytes,"PK\x03\x04"))$mime='application/octet-stream';
        else throw new DomainException('Unterstützt: PDF, XML, PNG, JPEG, Text/CSV/JSON sowie DOCX, XLSX, ODT, ODS und ZIP. Dateiendung und Inhalt müssen zusammenpassen.');
        return [$name,$mime,hash('sha256',$bytes)];
    }
    private function putFile(string $id,int $revision,string $name,string $mime,string $bytes,string $sha,array $snapshot):void
    {
        $a=$this->actor();$q=$this->db->prepare('INSERT INTO document_files(club_id,document_id,revision,name,mime,bytes,sha256,created_at,created_by,snapshot) VALUES(?,?,?,?,?,?,?,?,?,?)');
        foreach([$a['club_id'],$id,$revision,$name,$mime] as $i=>$v)$q->bindValue($i+1,$v);$q->bindValue(6,$bytes,PDO::PARAM_LOB);$q->bindValue(7,$sha);$q->bindValue(8,gmdate('Y-m-d\TH:i:s\Z'));$q->bindValue(9,$a['id']);$q->bindValue(10,json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));$q->execute();
    }
    public function upload(string $name,string $bytes,array $data,string $key,?callable $afterStore=null,?CameraDocumentUploads $prepared=null):string
    {
        if($prepared!==null&&($prepared->name!==$name||$prepared->bytes!==$bytes))throw new DomainException('Vorbereitete Datei passt nicht zum Upload.');
        $prepared??=CameraDocumentUploads::fromBytes($name,$bytes);
        return $this->store($prepared->name,$prepared->bytes,$data,$key,false,$prepared->source===null?[]:['camera_upload'=>$prepared->source],null,$afterStore);
    }
    /** The calling domain owns commit/rollback; all normal upload checks still run. */
    public function uploadWithinTransaction(string $name,string $bytes,array $data,string $key,?CameraDocumentUploads $prepared=null):string
    {
        if(!$this->db->inTransaction())throw new DomainException('Gemeinsame Speicherung benötigt einen laufenden Vorgang.');
        $previous=$this->batchUpload;$this->batchUpload=true;
        try{return $this->upload($name,$bytes,$data,$key,null,$prepared);}finally{$this->batchUpload=$previous;}
    }
    public function uploadMany(array $files,array $data,string $key,?callable $beforeStore=null):array
    {
        if(!array_is_list($files)||count($files)<1||count($files)>10||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Eine bis zehn Dateien auswählen.');
        $sourceTotal=0;$total=0;foreach($files as &$file){if(!is_array($file)||!is_string($file['name']??null)||!is_string($file['bytes']??null))throw new DomainException('Dateiliste ungültig.');if(($file['prepared']??null) instanceof CameraDocumentUploads&&($file['prepared']->name!==$file['name']||$file['prepared']->bytes!==$file['bytes']))throw new DomainException('Vorbereitete Datei passt nicht zum Upload.');$prepared=($file['prepared']??null) instanceof CameraDocumentUploads?$file['prepared']:CameraDocumentUploads::fromBytes($file['name'],$file['bytes']);if(($sourceTotal+=$prepared->source['bytes']??strlen($prepared->bytes))>CameraDocumentUploads::BATCH_INPUT_BYTES)throw new DomainException('Kameraoriginale zusammen bis 512 MiB auswählen.');$file['prepared']=$prepared;$file['name']=$prepared->name;$file['bytes']=$prepared->bytes;self::inspectFile($file['name'],$file['bytes']);$total+=strlen($file['bytes']);}unset($file);if($total>20971520)throw new DomainException('Dateien zusammen höchstens 20 MB.');
        return $this->tx(function()use($files,$data,$key,$beforeStore){if($beforeStore)$beforeStore();$this->batchUpload=true;try{$ids=[];foreach($files as $i=>$file){$fields=$data;foreach(['links','folder','scope'] as $assignment)if(array_key_exists($assignment,$file))$fields[$assignment]=$file[$assignment];if(array_key_exists('document_date',$file))$fields['document_date']=$file['document_date'];if(array_key_exists('title',$file)){$fields['title']=self::text($file['title'],300,true);}elseif(count($files)>1||trim($fields['title']??'')==='')$fields['title']=(trim($fields['title']??'')!==''?trim($fields['title']).' · ':'').$file['name'];$ids[]=$this->upload($file['name'],$file['bytes'],$fields,substr(hash('sha256',$key.':'.$i),0,32),null,$file['prepared']);}return $ids;}finally{$this->batchUpload=false;}});
    }
    /** Called only with server-generated bytes from an already authorized export/renderer. */
    public function generated(string $name,string $bytes,array $data,string $key,array $snapshot=[],?callable $beforeStore=null,?callable $afterStore=null):string {return $this->store($name,$bytes,$data,$key,true,$snapshot,$beforeStore,$afterStore);}
    /** A financial derivative retains every current source and ancestor restriction. */
    public function generatedForFinancialOriginal(string $sourceDocument,string $name,string $bytes,array $data,string $key,array $snapshot,?callable $beforeStore=null,?callable $afterStore=null):string
    {
        return $this->tx(function()use($sourceDocument,$name,$bytes,$data,$key,$snapshot,$beforeStore,$afterStore):string{
            try{Permissions::finance($this->db,$this->actorId,true);}catch(DomainException $failure){if($failure->getCode()===503||$failure->getMessage()==='Ein Speichervorgang läuft bereits. Bitte erneut versuchen.')throw $failure;throw new DomainException('Aktuelle Finanzschreibberechtigung erforderlich.',403,$failure);}
            $source=$this->currentFinancialOriginal($sourceDocument,1);
            if($source['trashed']||$source['document']['state']!=='active')throw new DomainException('Ursprüngliches Finanzdokument zuerst wiederherstellen.',409);
            $scopes=$source['document']['scopes'];$admission=(bool)$source['document']['admission_only'];
            foreach($source['folders']as$folder){$scopes[]=$folder['scope'];$admission=$admission||(bool)$folder['admission_only'];}
            $scopes[]='finance';$scopes=array_values(array_unique($scopes));sort($scopes);$this->allow($scopes,false,$admission);
            $data['folder']=$source['document']['folder_id'];$data['scope']='finance';
            return $this->store($name,$bytes,$data,$key,true,$snapshot,$beforeStore,$afterStore,$scopes,$admission);
        });
    }
    private function store(string $name,string $bytes,array $data,string $key,bool $generated,array $snapshot,?callable $beforeStore=null,?callable $afterStore=null,array $inheritedScopes=[],bool $inheritedAdmission=false):string
    {
        [$name,$mime,$sha]=self::inspectFile($name,$bytes,$generated);if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Vorgangskennung ungültig.');
        return $this->tx(function()use($name,$mime,$bytes,$sha,$data,$key,$generated,$snapshot,$beforeStore,$afterStore,$inheritedScopes,$inheritedAdmission){
            $a=$this->actor();try{$hash=hash('sha256',json_encode([$a['id'],$name,$generated?$snapshot:($snapshot===[]?$sha:[$sha,$snapshot]),$data,$generated],JSON_THROW_ON_ERROR));}catch(\JsonException){throw new DomainException('Dokumentangaben sind ungültig oder enthalten ungültigen UTF-8-Text.');}
            $previous=$this->q('SELECT * FROM document_requests WHERE club_id=? AND request_key=?',[$a['club_id'],$key])->fetch();if($previous){if(!hash_equals($previous['request_hash'],$hash))throw new DomainException('Vorgangskennung mit anderen Eingaben bereits verwendet.');$this->document($previous['document_id'],!$generated);return $previous['document_id'];}
            if($beforeStore)$beforeStore();
            if(!$generated&&in_array($data['kind']??'', ['record','export','preview'],true))throw new DomainException('Diese Dokumentart ist für erzeugte Dokumente reserviert.');
            $links=$this->linksFrom($data['links']??[],!$generated);
            if($generated&&($snapshot['kind']??'')==='letter'&&empty($data['folder'])&&!$links){
                $letterDate=self::date($data['document_date']??date('Y-m-d'));
                $this->allow(['orga']);
                $data['folder']=DocumentCatalog::folder($this->db,$a['club_id'],['Orga',substr($letterDate,0,4),'Ausgang - Briefe'],'orga');
            }
            [$folder,$date,$kind,$scopes,$admission]=$this->placement($data,$links,!$generated,$inheritedScopes,$inheritedAdmission);
            if($generated&&($kind==='preview'||($snapshot['kind']??'')==='letter')){$scopes=array_values(array_unique(array_merge($scopes,DocumentProtection::previewScopes($snapshot))));sort($scopes);$this->allow($scopes);}
            $title=self::text($data['title']??$name,300,true);$notes=self::text($data['notes']??'',4000);$id=bin2hex(random_bytes(16));$now=gmdate('Y-m-d\TH:i:s\Z');
            $this->q('INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,notes,created_at,created_by,admission_only) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$a['club_id'],$id,$folder,$title,$kind,$date,json_encode($scopes,JSON_THROW_ON_ERROR),$generated?'generated':'upload',$notes,$now,$a['id'],(int)$admission]);
            $this->putFile($id,1,$name,$mime,$bytes,$sha,$snapshot);foreach($links as $link)$this->q('INSERT INTO document_links VALUES(?,?,?,?)',[$a['club_id'],$id,$link['source_type'],$link['source_id']]);
            $this->q('INSERT INTO document_requests VALUES(?,?,?,?)',[$a['club_id'],$key,$hash,$id]);$this->audit($id,$generated?'generated':'uploaded',1,['name'=>$name,'sha256'=>$sha,'folder'=>$folder,'links'=>array_map(fn($l)=>$l['source_type'].':'.$l['source_id'],$links),'scopes'=>$scopes]);if($afterStore)$afterStore($id);
            if(!$generated)ManagerNotifications::invoiceReceived($this->db,$a['club_id'],$id);
            return $id;
        });
    }
    /** Receipt metadata for the finance review. Never read a file body or
     * unrelated links. Apply the same trash, scope and ancestor rules as document(). */
    public function openReceiptMetadata(string $parserVersion):array
    {
        $club=Permissions::finance($this->db,$this->actorId)['club_id'];
        $q=$this->db->prepare("SELECT d.id,d.title,d.document_date,d.scopes,d.folder_id,d.admission_only,
                (SELECT h.action FROM document_history h WHERE h.club_id=d.club_id AND h.document_id=d.id
                    AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1) AS trash_action,
                CASE WHEN json_valid(r.result_json) THEN json_extract(r.result_json,'$.fields') END fields_json
            FROM documents d ".self::LATEST_FILE_JOIN."
            LEFT JOIN invoice_recognition r ON r.club_id=d.club_id AND r.document_id=d.id AND r.state='ready'
                AND r.parser_version=? AND r.revision=f.revision AND r.sha256=f.sha256
            WHERE d.club_id=? AND d.state='active' AND d.origin='upload' AND d.kind='receipt'
                AND NOT EXISTS(SELECT 1 FROM document_links l WHERE l.club_id=d.club_id AND l.document_id=d.id AND l.source_type='entry')
            ORDER BY d.document_date,d.id LIMIT 20001");
        $q->execute([$parserVersion,$club]);$candidates=$q->fetchAll();
        if(count($candidates)>20000)throw new DomainException('Mehr als 20.000 offene Eingangsdateien. Die Nacharbeitsliste kann nicht vollständig angezeigt werden.');
        if(!$candidates)return [];
        return $this->readContext(function()use($club,$candidates){
            if($club!==$this->actor()['club_id'])throw new DomainException('Vereinszuordnung inzwischen geändert.');
            $visible=[];
            foreach($candidates as $row){
                if($row['trash_action']==='trashed')continue;
                $scopes=json_decode($row['scopes'],true,512,JSON_THROW_ON_ERROR);
                if(!in_array('finance',$scopes,true))continue;
                $admission=(bool)$row['admission_only'];
                try{
                    $this->allow($scopes,false,$admission);
                    $this->path($row['folder_id'],$admission);
                }catch(DomainException){continue;}
                $visible[]=array_intersect_key($row,['id'=>true,'title'=>true,'document_date'=>true,'fields_json'=>true]);
            }
            return $visible;
        },array_column($candidates,'folder_id'));
    }

    // Revision lookups use (club_id, document_id, revision). With newly imported
    // files the optimiser can otherwise scan the club's digest index for each file.
    /** Compact form options with the current revision for evidence labels. The save operation rechecks each original. */
    public function financialEvidenceOptions(bool $taxNoticesOnly=false):array
    {
        $club=Permissions::finance($this->db,$this->actorId)['club_id'];
        $filter=$taxNoticesOnly?" AND BINARY d.origin='upload' AND BINARY d.kind IN ('other','record') AND BINARY f.mime='application/pdf'":"";
        $extra=$taxNoticesOnly?',d.notes':'';
        $candidates=$this->q("SELECT d.id,d.title,f.revision,d.origin,d.kind,d.scopes,d.folder_id,d.admission_only$extra,
                CASE WHEN d.origin='generated' AND d.kind='preview' THEN f.snapshot ELSE NULL END protection_snapshot
            FROM documents d ".self::LATEST_FILE_JOIN."
            WHERE d.club_id=? AND BINARY d.state='active' $filter AND ".self::NOT_TRASHED."
            ORDER BY d.document_date DESC,d.created_at DESC,d.id",[$club])->fetchAll();
        return $this->readContext(function()use($candidates,$club,$taxNoticesOnly){
            if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
            $options=[];
            foreach($candidates as $row){
                if($taxNoticesOnly&&!preg_match('/steuer|freistell|bescheid|finanzamt/u',mb_strtolower($row['title'].' '.$row['notes'],'UTF-8')))continue;
                $scopes=self::documentScopes($row);
                if(!in_array('finance',$scopes,true))continue;
                $admission=(bool)$row['admission_only'];
                try{
                    $this->allow($scopes,false,$admission);
                    $this->path($row['folder_id'],$admission);
                }catch(DomainException){continue;}
                $options[]=['id'=>$row['id'],'title'=>$row['title'],'revision'=>$row['revision']];
            }
            return $options;
        },array_column($candidates,'folder_id'));
    }

    private static function documentScopes(array $r):array
    {
        $r['scopes']=json_decode($r['scopes'],true);
        if($r['origin']==='generated'&&$r['kind']==='preview'){$snapshot=json_decode($r['protection_snapshot']??'',true);$r['scopes']=array_values(array_unique(array_merge($r['scopes'],DocumentProtection::previewScopes(is_array($snapshot)?$snapshot:[]))));sort($r['scopes']);}
        return $r['scopes'];
    }
    public function document(string $id,bool $write=false,bool $includeTrash=false):array
    {
        if(!$write&&$this->db instanceof MySqlDatabaseConnection&&($page=$this->db->pageRead())){
            $cached=$this->pageReceipt($page,$id,$includeTrash);
            if($cached!==null)return $cached;
        }
        $r=$this->q("SELECT d.*,f.name,f.mime,f.sha256,f.revision,length(f.bytes) size,CASE WHEN d.origin='generated' AND d.kind='preview' THEN f.snapshot ELSE NULL END protection_snapshot FROM documents d JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=(SELECT MAX(revision) FROM document_files v FORCE INDEX (PRIMARY) WHERE v.club_id=d.club_id AND v.document_id=d.id) WHERE d.club_id=? AND d.id=?".($write&&$this->db->inTransaction()?' FOR UPDATE':''),[$this->actor()['club_id'],$id])->fetch();
        if($r){$r['trashed']=$this->q("SELECT action FROM document_history WHERE club_id=? AND document_id=? AND action IN ('trashed','trash-restored') ORDER BY sequence DESC LIMIT 1",[$r['club_id'],$id])->fetchColumn()==='trashed';if($r['trashed']&&!$includeTrash)throw new DomainException('Rechnung wurde gelöscht. Sie kann im Papierkorb wiederhergestellt werden.');}
        if(!$r)throw new DomainException('Dokument nicht verfügbar.');if($write)$this->checkCertificate($r);$r['scopes']=self::documentScopes($r);
        unset($r['protection_snapshot']);$this->allow($r['scopes'],$write,(bool)$r['admission_only']);$r['path']=$this->path($r['folder_id'],(bool)$r['admission_only']);$r['links']=$this->links($id);$r['references']=$this->references($r);return $r;
    }
    /** Hydrate at most one visible page, checking current permissions again for every original. */
    public function documentPage(array $ids,bool $includeTrash=false):array
    {
        // Different sections request the same original. Retain just one authorised
        // receipt (without file bytes) for the lifetime of a read-only SQL snapshot.
        if(!$this->db instanceof MySqlDatabaseConnection||!($page=$this->db->pageRead())
            ||count($ids)!==1||!is_string($ids[0]??null))return $this->visiblePage($ids,$includeTrash,false);
        $cached=$this->pageReceipt($page,$ids[0],$includeTrash);
        if($cached!==null)return [$cached];
        $rows=$this->visiblePage($ids,$includeTrash,false);
        if($rows[0]['origin']==='upload'&&$rows[0]['kind']==='receipt'){
            self::$pageReceipts??=new \WeakMap();
            self::$pageReceipts[$page]=['actor'=>$this->actorId,'row'=>$rows[0]];
        }
        return $rows;
    }

    private function pageReceipt(object $page,string $id,bool $includeTrash):?array
    {
        $last=self::$pageReceipts[$page]??null;
        if($last===null||$last['actor']!==$this->actorId||$last['row']['id']!==$id
            ||$last['row']['club_id']!==$this->actor()['club_id']||(!$includeTrash&&$last['row']['trashed']))return null;
        return $last['row'];
    }

    private const CHECK_BATCH=2000;

    /** Within a check selection, reuse one authority and each ancestor chain
     * only for the lifetime of this read. Never return denied metadata. */
    public function availableCheckDocuments(array $ids):array
    {
        $club=BoardAccess::require($this->db,$this->actorId)['club_id'];
        return $this->readContext(function()use($ids,$club){
            if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
            $available=[];
            foreach(array_chunk(array_unique($ids),self::CHECK_BATCH) as $batch){
                $available+=$this->visiblePage($batch,false,true,true);
            }
            return $available;
        },[]);
    }

    /** Reuse only complete authorised metadata from the invoice review on
     * this page. Locked originals, bundles and trash use separate reads. */
    private static ?\WeakMap $invoiceAttachments=null;

    public function checkInvoiceAttachments(array $ids):void
    {
        $rows=$this->documentPage($ids);
        if(!$rows || !Permissions::verifiedPage($this->db,$this->actorId))return;
        self::$invoiceAttachments??=new \WeakMap();
        self::$invoiceAttachments[$this->db->pageRead()]=[
            'actor'=>$this->actorId,'club'=>$this->actor()['club_id'],'rows'=>array_column($rows,null,'id'),
        ];
    }

    private function visiblePage(array $ids,bool $includeTrash,bool $forBundle,bool $checkOnly=false,?string $sourceClub=null):array
    {
        if(!$ids)return [];
        if(count($ids)>($checkOnly?self::CHECK_BATCH:100)||array_filter($ids,static fn($id)=>!is_string($id)||$id===''))throw new DomainException('Ungültige Dokumentseite.');
        $club=$this->actor()['club_id'];
        if(self::$invoiceAttachments!==null && !$includeTrash && !$forBundle && !$checkOnly
            && ($sourceClub===null || $sourceClub===$club) && Permissions::verifiedPage($this->db,$this->actorId)){
            $batch=self::$invoiceAttachments[$this->db->pageRead()]??null;
            if($batch && $batch['actor']===$this->actorId && $batch['club']===$club
                && !array_diff_key(array_fill_keys($ids,true),$batch['rows'])){
                return array_map(static fn($id)=>$batch['rows'][$id],array_values($ids));
            }
        }
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $columns=$checkOnly?'d.id,d.folder_id,d.scopes,d.admission_only,d.origin,d.kind':'d.*,f.name,f.mime,f.sha256,f.revision,LENGTH(f.bytes) size';
        $active=$checkOnly?" AND BINARY d.state='active' AND JSON_TYPE(d.scopes)='ARRAY'":'';
        $documents=$this->q("SELECT $columns,
                CASE WHEN d.origin='generated' AND d.kind='preview' THEN f.snapshot ELSE NULL END protection_snapshot,
                (SELECT h.action FROM document_history h WHERE h.club_id=d.club_id AND h.document_id=d.id
                    AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1) last_action
            FROM documents d ".self::LATEST_FILE_JOIN."
            WHERE d.club_id=? AND d.id IN ($marks)$active",[$club,...array_values($ids)])->fetchAll();
        $folders=array_column($documents,'folder_id');
        if($checkOnly){
            $missing=array_diff_key(array_fill_keys($folders,true),$this->readFolders);
            if($missing)$this->readFolders+=$this->ancestorFolders($club,array_keys($missing));
        }
        return $this->readContext(function()use($ids,$includeTrash,$documents,$club,$forBundle,$checkOnly,$sourceClub){
            if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
            $visible=[];
            foreach($documents as $row){
                try{
                    $row['trashed']=$row['last_action']==='trashed';
                    if($row['trashed']&&!$includeTrash)throw new DomainException('Rechnung wurde gelöscht. Sie kann im Papierkorb wiederhergestellt werden.');
                    $row['scopes']=self::documentScopes($row);
                    unset($row['last_action'],$row['protection_snapshot']);
                    $admission=(bool)$row['admission_only'];
                    $this->allow($row['scopes'],false,$admission);
                    $row['path']=$this->path($row['folder_id'],$admission);
                    $visible[$row['id']]=$checkOnly?true:$row;
                }catch(DomainException $denied){
                    if(!$forBundle && $sourceClub===null)throw $denied;
                }
            }
            if($sourceClub!==null){
                if($club!==$sourceClub)throw new DomainException('Vereinszuordnung inzwischen geändert.');
                return $visible?$this->orderedDocuments($ids,$visible):[];
            }
            // In a bundle an inaccessible attachment is reported on its entry.
            // Never disclose the reason or metadata for an omitted document.
            if($forBundle)return $visible;
            foreach($ids as $id)if(!isset($visible[$id]))throw new DomainException('Dokument nicht verfügbar.');
            return $this->orderedDocuments($ids,$visible);
        },$folders);
    }

    /** Fetch links once per authorised batch, then restore the caller's order. */
    private function orderedDocuments(array $ids,array $visible):array
    {
        $club=$this->actor()['club_id'];
        $marks=implode(',',array_fill(0,count($visible),'?'));
        $links=$this->q("SELECT l.document_id,s.* FROM document_links l JOIN document_sources s
            ON s.club_id=l.club_id AND s.source_type=l.source_type AND s.source_id=l.source_id
            WHERE l.club_id=? AND l.document_id IN ($marks) ORDER BY l.document_id,s.label",
            [$club,...array_keys($visible)])->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);
        $rows=[];
        $tax=null;
        foreach($ids as $id){
            if(!isset($visible[$id]))continue;
            $row=$visible[$id];
            $row['links']=$links[$id]??[];
            $row['references']=$this->references($row,$tax);
            $rows[]=$row;
        }
        return $rows;
    }

    /** Derived uses stay separate from user-editable document associations. */
    private function references(array $document,?array &$tax=null):array
    {
        if(!$this->canScope('finance')||$document['origin']!=='upload'||$document['mime']!=='application/pdf'||!in_array('finance',$document['scopes'],true))return [];
        $tax??=$this->taxNoticeSettings();
        if(!is_array($tax)||($tax['notice_document_id']??'')!==$document['id'])return [];
        return [['type'=>'tax_notice','label'=>'Steuereinstellungen · Hinterlegter Steuerbescheid','route'=>['view'=>'settings','section'=>'tax'],'automatic'=>true]];
    }
    private function taxNoticeSettings():array
    {
        if($this->db instanceof MySqlDatabaseConnection&&$this->db->pageRead()){
            return (new Settings($this->db,$this->actorId))->section('tax')['data'];
        }
        $payload=$this->q("SELECT payload FROM club_settings WHERE club_id=? AND section='tax'",[$this->actor()['club_id']])->fetchColumn();
        $tax=$payload?json_decode($payload,true):[];
        return is_array($tax)?$tax:[];
    }
    private function checkCertificate(array $r):void
    {
        if($r['origin']==='generated'&&$r['kind']==='certificate'&&$this->q("SELECT 1 FROM donation_receipts WHERE club_id=? AND document_id=?
            UNION ALL SELECT 1 FROM document_files WHERE club_id=? AND document_id=? AND revision=1
            AND JSON_UNQUOTE(JSON_EXTRACT(snapshot,'$.kind')) IN ('donation_scan','donation_review','donation_paper','signed_dues_scan') LIMIT 1",
            [$r['club_id'],$r['id'],$r['club_id'],$r['id']])->fetchColumn())throw new DomainException('Ausgestellte Bescheinigungen bleiben unverändert. Korrekturen erfolgen durch Storno am Spendenbeleg.');
    }

    /** For controls only. Mutations always load the current original with its write lock. */
    private function editableDocument(string $id,bool $includeTrash=false):array
    {
        if(!$this->db instanceof MySqlDatabaseConnection||!$this->db->pageRead())return $this->document($id,true,$includeTrash);
        $doc=$this->documentPage([$id],$includeTrash)[0];
        $this->checkCertificate($doc);
        $this->allow($doc['scopes'],true,(bool)$doc['admission_only']);
        return $doc;
    }

    public function canEdit(string $id):bool {try{$this->editableDocument($id);return true;}catch(DomainException){return false;}}
    /** Atomic original-to-expense association, also usable inside Finance::createEntry's transaction. */
    public function linkExpense(string $id,int $version,string $entry,int $entryVersion=0,array $additional=[]):void
    {
        $work=function()use($id,$version,$entry,$entryVersion,$additional){
            $doc=$this->document($id,true);$a=$this->actor();$expense=(new Finance($this->db,$a['id']))->entry($entry);
            $expenseSource=$this->source('entry',$entry,true);
            if($expense['kind']!=='expense'||in_array($expense['payment_state'],['cancelled','reversed'],true))throw new DomainException('Bitte eine aktive Ausgabe auswählen.');
            if($entryVersion&&(int)$expense['version']!==$entryVersion)throw new DomainException('Die Ausgabe wurde inzwischen geändert. Bitte neu öffnen.');
            if($doc['state']!=='active'||$doc['origin']!=='upload'||$doc['kind']!=='receipt')throw new DomainException('Bitte einen aktiven hochgeladenen Eingangsbeleg auswählen.');
            $entries=array_values(array_filter($doc['links'],fn($link)=>$link['source_type']==='entry'));
            if(count($entries)===1&&$entries[0]['source_id']===$entry)return;
            if($entries)throw new DomainException('Die Datei ist bereits einem Finanzbeleg zugeordnet. Bitte die bestehende Zuordnung öffnen.');
            if(count($additional)>51)throw new DomainException('Zu viele Gegenstandszuordnungen.');$purposeSources=[];foreach($additional as $ref){if(!is_array($ref)||!in_array($ref['type']??'', ['item','appointment'],true))throw new DomainException('Rechnungszweck prüfen.');$purposeSources[]=$this->source($ref['type'],(string)($ref['id']??''),true);}
            self::checkVersion($doc,$version);$scopes=array_values(array_unique([...$doc['scopes'],'finance',...array_column($purposeSources,'scope')]));sort($scopes);$this->allow($scopes,true);
            $beforePlacement=['document_date'=>$doc['document_date'],'folder_id'=>$doc['folder_id']];
            $afterPlacement=['document_date'=>$expense['document_date'],'folder_id'=>$doc['folder_id']];
            // Move only the untouched automatic finance intake. A chosen, renamed or
            // relocated folder remains intentional; the finance source still links it.
            $folder=$this->rawFolder($doc['folder_id']);
            if($folder['scope']==='finance'&&preg_match('~^/Finanzen/([0-9]{4})/Eingang - noch zuordnen$~D',$doc['path'],$match)
                &&($folder['system_key']??'')==='auto:'.hash('sha256','finance/Finanzen/'.$match[1].'/Eingang - noch zuordnen'))$afterPlacement['folder_id']=$expenseSource['folder_id'];
            $this->q('INSERT INTO document_links(club_id,document_id,source_type,source_id) VALUES(?,?,?,?)',[$a['club_id'],$id,'entry',$entry]);
            foreach($purposeSources as $source)$this->q('INSERT IGNORE INTO document_links(club_id,document_id,source_type,source_id) VALUES(?,?,?,?)',[$a['club_id'],$id,$source['source_type'],$source['source_id']]);
            $this->q('UPDATE documents SET document_date=?,folder_id=?,scopes=?,version=version+1 WHERE club_id=? AND id=?',[$afterPlacement['document_date'],$afterPlacement['folder_id'],json_encode($scopes,JSON_THROW_ON_ERROR),$a['club_id'],$id]);
            $this->audit($id,'expense-linked',$version+1,['entry_id'=>$entry,'previous_version'=>$version,'scopes'=>$scopes,'purposes'=>$additional,'before'=>$beforePlacement,'after'=>$afterPlacement]);
        };
        if($this->db->inTransaction())$work();else $this->tx($work);
    }
    private function links(string $id):array {return $this->q('SELECT s.* FROM document_links l JOIN document_sources s ON s.club_id=l.club_id AND s.source_type=l.source_type AND s.source_id=l.source_id WHERE l.club_id=? AND l.document_id=? ORDER BY s.label',[$this->actor()['club_id'],$id])->fetchAll();}
    /** Keep archive checks and signed source hashes on the original bytes. */
    public function downloadFile(string $id,int $revision=0):array
    {
        $file=$this->file($id,$revision);
        return $this->protectDownload($file,$id);
    }

    private function protectDownload(array $file,string $id,?string $kind=null):array
    {
        if($file['mime']!=='application/pdf')return $file;
        $meta=json_decode((string)($file['snapshot']??''),true);
        if(in_array($meta['kind']??'',['donation_form_draft','donation_receipt','donation_collection','signed_dues_scan','donation-cover','annual_dues_draft','annual_donation_overview'],true)
            ||in_array($kind??$this->document($id)['kind'],['donation','certificate'],true)){
            $file['bytes']=DocumentPreview::protectedDonation($file['bytes']);
            $file['sha256']=hash('sha256',$file['bytes']);
            $file['size']=strlen($file['bytes']);
        }
        return $file;
    }

    /** Original messages can contain attachments not in the current export selection. */
    public function readableFinanceAttachments(array $ids):array
    {
        if(!$this->db->inTransaction())throw new DomainException('Belegpaket benötigt einen gemeinsamen Lesestand.');
        Permissions::finance($this->db,$this->actorId);
        return array_keys($this->visiblePage($ids,false,true));
    }

    /** Current attachments only. Fetch at most one page within the export's byte budget.
     * Absent keys are restricted, null marks an accessible but inactive document. */
    public function financeDownloads(array $ids,int $remaining):array
    {
        if(!$this->db->inTransaction())throw new DomainException('Belegpaket benötigt einen gemeinsamen Lesestand.');
        $club=Permissions::finance($this->db,$this->actorId)['club_id'];
        $visible=$this->visiblePage($ids,false,true);
        $remaining=min(52428800,$remaining);
        $out=[];$batch=[];$size=0;
        foreach($visible as $id=>$row){
            if($row['state']!=='active'){$out[$id]=null;continue;}
            if($batch&&$size+$row['size']>2097152){
                $this->appendDownloads($club,$batch,$remaining,$out);
                $batch=[];$size=0;
            }
            $batch[$id]=$row;
            $size+=(int)$row['size'];
        }
        if($batch)$this->appendDownloads($club,$batch,$remaining,$out);
        return $out;
    }

    private function appendDownloads(string $club,array $batch,int &$remaining,array &$out):void
    {
        $args=[$club];
        foreach($batch as $row){$args[]=$row['id'];$args[]=$row['revision'];}
        $marks=implode(',',array_fill(0,count($batch),'(?,?)'));
        $query=$this->q("SELECT document_id,revision,name,mime,bytes,
                CASE WHEN mime='application/pdf' THEN snapshot END snapshot
            FROM document_files WHERE club_id=? AND (document_id,revision) IN ($marks)",$args);
        foreach($query as $file){
            $id=$file['document_id'];
            $doc=$batch[$id]??null;
            if(!$doc||(int)$doc['revision']!==(int)$file['revision'])continue;
            try{$file=$this->protectDownload($file,$id,$doc['kind']);}
            catch(DomainException){continue;}
            $remaining-=strlen($file['bytes']);
            if($remaining<0)throw new DomainException('Belegpaket über 50 MB. Zeitraum eingrenzen.');
            $out[$id]=['title'=>$doc['title'],'revision'=>(int)$file['revision'],
                'name'=>$file['name'],'mime'=>$file['mime'],'bytes'=>$file['bytes']];
        }
    }

    /** Recheck access for every approval. Once the ZIP holds this revision,
     * compare the actual stored bytes again without sending the BLOB twice. */
    public function financeApprovalFile(string $id,int $revision,bool $digestOnly):array
    {
        if(!$this->db->inTransaction()||$this->readActor!==null)throw new DomainException('Belegpaket benötigt einen gemeinsamen Lesestand.');
        // The role is locked FOR SHARE. Keep it only for this document and
        // its folder checks, never for another approval or a later export.
        $this->readActor=Permissions::finance($this->db,$this->actorId);
        try{
            $document=$this->document($id);
            $fields=$digestOnly?'SHA2(bytes,256) AS digest':'bytes';
            $file=$this->q("SELECT name,mime,$fields FROM document_files WHERE club_id=? AND document_id=? AND revision=?",
                [$this->readActor['club_id'],$id,$revision?:$document['revision']])->fetch();
            if(!$file)throw new DomainException('Dokumentversion nicht verfügbar.');
            if(!$digestOnly)$file['digest']=hash('sha256',$file['bytes']);
            return $file;
        }finally{$this->readActor=null;$this->readBoard=null;}
    }

    public function file(string $id,int $revision=0):array
    {
        $d=$this->document($id);$revision=$revision?:$d['revision'];$file=$this->q('SELECT * FROM document_files WHERE club_id=? AND document_id=? AND revision=?',[$this->actor()['club_id'],$id,$revision])->fetch();if(!$file)throw new DomainException('Dokumentversion nicht verfügbar.');return $file;
    }
    public function listing(array $filters=[]):array
    {
        if(count($filters)===2 && !empty($filters['source_type']) && isset($filters['source_id'])){
            return $this->linkedDocuments($filters['source_type'],$filters['source_id']);
        }
        return $this->readContext(fn()=>$this->listDocuments($filters));
    }

    /** The receipt, item and contact panels need only their own links.
     * Use the normal folder, trash, preview and scope checks for each batch. */
    private function linkedDocuments(string $type,string $id):array
    {
        $source=$this->source($type,$id);
        $club=$source['club_id'];
        $page=Permissions::verifiedPage($this->db,$this->actorId)?$this->db->pageRead():null;
        $key=[$this->actorId,$club,$type,$id];
        if($page && self::$pageSource[$page]['unlinked'])return [];
        if($page && (self::$pageAttachments[$page]['key']??null)===$key)return self::$pageAttachments[$page]['rows'];
        $ids=$this->q("SELECT d.id FROM document_links l
            JOIN documents d ON d.club_id=l.club_id AND d.id=l.document_id
            WHERE l.club_id=? AND l.source_type=? AND l.source_id=? AND d.state='active'
            ORDER BY d.document_date DESC,d.created_at DESC,d.id",[$club,$type,$id])->fetchAll(PDO::FETCH_COLUMN);
        $rows=[];
        foreach(array_chunk($ids,100) as $batch){
            foreach($this->visiblePage($batch,false,false,sourceClub:$club) as $row){
                if($row['state']!=='active')continue;
                foreach($row['links'] as $link){
                    if($link['source_type']===$type && $link['source_id']===$id){$rows[]=$row;break;}
                }
            }
        }
        if($page && count($rows)<=100){
            self::$pageAttachments??=new \WeakMap();
            self::$pageAttachments[$page]=compact('key','rows');
        }
        return $rows;
    }
    /** Small sorted source keys, with canonical checks for generated protected previews. */
    public function libraryIndex(array $filters=[],bool $withAssignment=false):array
    {
        return $this->libraryKeys($filters,$withAssignment,null);
    }

    /** Evidence links use the central library only, without workflow attachments. */
    public function checkChoicePage(string $query,int $page):array
    {
        if($page<1)throw new DomainException('Ungültige Dokumentseite.');
        $window=$this->libraryKeys(['q'=>$query,'state'=>'active'],false,$page);
        $window['rows']=$this->documentPage(array_column($window['rows'],'id'));
        return $window;
    }

    /** Candidates for the first $through entries of a merged catalogue, plus
     * exact visible counts. Keep all previews until their snapshots are checked.
     * Only the caller can order these keys together with its workflow rows. */
    public function libraryCandidates(array $filters,bool $withAssignment,int $through):array
    {
        if($through<0)throw new DomainException('Ungültige Dokumentseite.');
        return $this->libraryKeys($filters,$withAssignment,null,$through);
    }

    private function libraryKeys(array $filters,bool $withAssignment,?int $choicePage,?int $through=null):array
    {
        return $this->readContext(function()use($filters,$withAssignment,$choicePage,$through){
            $a=$this->actor();$term=self::text($filters['q']??'',150);$scope=self::text($filters['scope']??'',20);$folder=self::text($filters['folder']??'',100);
            if($scope!==''&&(!isset(DocumentCatalog::SCOPES[$scope])||!$this->canScope($scope)))throw new DomainException('Diese Dokumentansicht ist nicht verfügbar.');
            if($folder)$this->folder($folder);$type=$filters['source_type']??'';$source=$filters['source_id']??'';if($type)$this->source($type,$source);
            $allowed=[];foreach(array_keys(DocumentCatalog::SCOPES)as$key)if($this->canScope($key))$allowed[]=$key;
            $board=BoardAccess::allowed($this->db,$a['id']);$admission=$board?array_values(array_unique([...$allowed,'members'])):[];
            $normalFolders=$this->readableFolderIds();$admissionFolders=$board?$this->readableFolderIds(true):[];
            if($folder){$base=$this->path($folder);$within=function(bool$protected)use($folder,$base,$filters){return function(string$id)use($folder,$base,$filters,$protected):bool{return$id===$folder||(($filters['recursive']??'')==='1'&&str_starts_with($this->path($id,$protected),$base.'/'));};};$normalFolders=array_values(array_filter($normalFolders,$within(false)));$admissionFolders=array_values(array_filter($admissionFolders,$within(true)));}
            $args=[$a['club_id'],json_encode($allowed,JSON_THROW_ON_ERROR),json_encode($normalFolders,JSON_THROW_ON_ERROR),json_encode($admission,JSON_THROW_ON_ERROR),json_encode($admissionFolders,JSON_THROW_ON_ERROR)];
            $where=" WHERE d.club_id=? AND JSON_TYPE(d.scopes)='ARRAY' AND ((d.admission_only=0 AND JSON_CONTAINS(CAST(? AS JSON),CAST(d.scopes AS JSON)) AND JSON_CONTAINS(CAST(? AS JSON),JSON_QUOTE(d.folder_id))) OR (d.admission_only<>0 AND JSON_CONTAINS(CAST(? AS JSON),CAST(d.scopes AS JSON)) AND JSON_CONTAINS(CAST(? AS JSON),JSON_QUOTE(d.folder_id))))";
            $preview="(BINARY d.origin='generated' AND BINARY d.kind='preview')";
            $trash="COALESCE((SELECT BINARY h.action FROM document_history h WHERE h.club_id=d.club_id AND h.document_id=d.id AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1),'')='trashed'";
            $state=$filters['state']??'active';$where.=' AND '.($state==='trash'?'('.$trash.')':'NOT ('.$trash.')');
            if(!in_array($state,['all','trash'],true)){$where.=' AND BINARY d.state=?';$args[]=$state;}
            if($term!==''){$where.=" AND instr(lower(CONCAT(d.title,' ',d.notes)),lower(?))>0";$args[]=$term;}
            if($scope!==''){$where.=' AND ('.$preview.' OR JSON_CONTAINS(d.scopes,JSON_QUOTE(?)))';$args[]=$scope;}
            if(($filters['kind']??'')!==''){$where.=' AND BINARY d.kind=?';$args[]=$filters['kind'];}
            if($type){$where.=' AND EXISTS(SELECT 1 FROM document_links l JOIN document_sources s ON s.club_id=l.club_id AND s.source_type=l.source_type AND s.source_id=l.source_id WHERE l.club_id=d.club_id AND l.document_id=d.id AND l.source_type=? AND l.source_id=?)';array_push($args,$type,$source);}
            $projection='';$needsMime=false;
            $onlyUnassigned=($filters['unassigned']??'')==='1';
            if($onlyUnassigned||$withAssignment){
                $unlinked="BINARY d.origin<>'generated' AND NOT EXISTS(SELECT 1 FROM document_links l JOIN document_sources s ON s.club_id=l.club_id AND s.source_type=l.source_type AND s.source_id=l.source_id WHERE l.club_id=d.club_id AND l.document_id=d.id)";
                $notice=$this->canScope('finance')?($this->taxNoticeSettings()['notice_document_id']??''):'';
                if(is_string($notice)&&$notice!==''){
                    $needsMime=true;
                    $unlinked.=" AND NOT (d.id=? AND BINARY d.origin='upload' AND f.mime='application/pdf' AND JSON_CONTAINS(d.scopes,'\"finance\"'))";
                    // A projection is bound before WHERE; a filter comes last.
                    if($onlyUnassigned)$args[]=$notice;else array_unshift($args,$notice);
                }
                if($onlyUnassigned){
                    $where.=' AND '.$unlinked;
                    if($withAssignment)$projection=',1 AS unassigned';
                }else $projection=',('.$unlinked.') AS unassigned';
            }
            // Only existence matters for the key list. The chosen documents are
            // subsequently read at the latest revision, with all checks repeated.
            $source=' FROM documents d'.$where.' AND EXISTS(SELECT 1 FROM document_files f
                WHERE f.club_id=d.club_id AND f.document_id=d.id)';
            $order=' ORDER BY BINARY d.document_date DESC,BINARY d.created_at DESC,BINARY d.id';
            if($choicePage!==null){
                $sql='SELECT d.id,COUNT(*) OVER() AS hits,MAX('.$preview.') OVER() AS protected_preview'.$source.$order.' LIMIT 6 OFFSET ';
                $rows=$this->q($sql.(($choicePage-1)*6),$args)->fetchAll(PDO::FETCH_ASSOC);
                if(!$rows&&$choicePage>1){
                    $count=(int)$this->q('SELECT COUNT(*)'.$source,$args)->fetchColumn();
                    if($count)$rows=$this->q($sql.Pagination::window($count,$choicePage,6)['offset'],$args)->fetchAll(PDO::FETCH_ASSOC);
                }
                // A generated preview may carry additional scopes in its snapshot.
                // Never use an unchecked total or let a denied preview take a slot.
                if(empty($rows[0]['protected_preview'])){
                    $window=Pagination::window((int)($rows[0]['hits']??0),$choicePage,6);
                    unset($window['offset']);
                    return ['rows'=>$rows]+$window;
                }
            }
            // Only a configured tax notice needs the MIME type of the latest file.
            if($needsMime){
                $source=' FROM documents d '.self::LATEST_FILE_JOIN.$where;
            }
            $sql='SELECT d.id,d.document_date,d.created_at,'.$preview.' AS protected_preview'.$projection.$source;
            if($through===null){
                $sql.=$order;
            }else{
                // No omitted normal key can enter this prefix, even if all previews
                // are denied. Keep assigned and unassigned prefixes independently.
                // Oversized legacy keys need the full PHP bytewise sort.
                $limit=max(1,$through);
                $group=$withAssignment?'protected_preview,unassigned':'protected_preview';
                $free=$withAssignment?'SUM(unassigned) OVER totals':'0';
                $columns=$withAssignment?"id,document_date,created_at,protected_preview,unassigned":"id,document_date,created_at,protected_preview";
                // Share one totals window. Send its values only on the first
                // row of each partition, including when requesting a deep page.
                $sql="SELECT $columns,IF(position_no=1,hits,NULL) AS hits,
                        IF(position_no=1,free_count,NULL) AS free_count FROM (
                    SELECT k.*,COUNT(*) OVER totals AS hits,$free AS free_count,
                        MAX(GREATEST(OCTET_LENGTH(document_date),OCTET_LENGTH(created_at),OCTET_LENGTH(id))) OVER totals AS longest,
                        ROW_NUMBER() OVER(PARTITION BY $group ORDER BY BINARY document_date DESC,BINARY created_at DESC,BINARY id) AS position_no
                    FROM ($sql) k WINDOW totals AS ()
                ) ranked WHERE protected_preview OR position_no<=$limit OR longest>=@@session.max_sort_length";
            }
            $q=$this->q($sql,$args);
            $index=[];$previews=[];$denied=0;$total=0;$unassigned=0;
            foreach($q as$row){
                if($through!==null&&$row['hits']!==null){
                    $total=(int)$row['hits'];
                    $unassigned=(int)$row['free_count'];
                }
                if($row['protected_preview'])$previews[count($index)]=$row['id'];
                $key=['id'=>$row['id'],'document_date'=>$row['document_date'],'created_at'=>$row['created_at']];
                if($withAssignment)$key['unassigned']=(bool)$row['unassigned'];
                $index[]=$key;
            }
            // Older previews can inherit finance protection only from the latest
            // snapshot. Recheck scope, folder and trash before counting or slicing.
            // As for bundles, omit denied originals without loading their links.
            foreach(array_chunk($previews,16,true) as $batch){
                $visible=$this->visiblePage(array_values($batch),$state==='trash',forBundle:true);
                foreach($batch as $position=>$id){
                    if(!isset($visible[$id])||($scope!==''&&!in_array($scope,$visible[$id]['scopes'],true))){
                        unset($index[$position]);++$denied;
                    }
                }
                unset($visible);
            }
            if($through!==null){
                // Generated previews cannot be unassigned.
                return ['index'=>array_values($index),'total'=>$total-$denied,'unassigned'=>$unassigned];
            }
            if($previews)$index=array_values($index);
            return $choicePage===null?$index:Pagination::slice($index,$choicePage,6);
        });
    }
    /** Permission-filtered views of the same document IDs, originals and version history. */
    public function page(array $filters=[],int $page=1,int $size=25):array
    {
        if($page<1||!in_array($size,[25,50,100],true))throw new DomainException('Ungültige Dokumentseite.');
        return Pagination::slice($this->listing($filters),$page,$size);
    }
    private function listDocuments(array $filters):array
    {
        $q=self::text($filters['q']??'',150);$scope=self::text($filters['scope']??'',20);if($scope!==''&&(!isset(DocumentCatalog::SCOPES[$scope])||!$this->canScope($scope)))throw new DomainException('Diese Dokumentansicht ist nicht verfügbar.');$folder=self::text($filters['folder']??'',100);if($folder)$this->folder($folder);$type=$filters['source_type']??'';$source=$filters['source_id']??'';if($type)$this->source($type,$source);
        $ids=$this->q('SELECT id FROM documents WHERE club_id=? AND (?=\'\' OR instr(lower(CONCAT(title,\' \',notes)),lower(?))>0) ORDER BY document_date DESC,created_at DESC,id',[$this->actor()['club_id'],$q,$q])->fetchAll();$rows=[];
        foreach($ids as $i){try{$r=$this->document($i['id'],false,($filters['state']??'')==='trash');}catch(DomainException){continue;}
            if(($filters['state']??'')==='trash'){if(!$r['trashed'])continue;$r['state']='trash';}
            if(($filters['state']??'active')!=='all'&&$r['state']!==($filters['state']??'active'))continue;
            if($scope!==''&&!in_array($scope,$r['scopes'],true))continue;
            if(($filters['kind']??'')!==''&&$r['kind']!==$filters['kind'])continue;if(($filters['unassigned']??'')==='1'&&($r['links']||$r['references']||$r['origin']==='generated'))continue;
            if($folder){$base=$this->path($folder);if($r['folder_id']!==$folder&&!(($filters['recursive']??'')==='1'&&str_starts_with($r['path'],$base.'/')))continue;}
            if($type&&!array_filter($r['links'],fn($l)=>$l['source_type']===$type&&$l['source_id']===$source))continue;$rows[]=$r;
        }return $rows;
    }
    public function update(string $id,int $version,array $data,?callable $beforeUpdate=null):void
    {
        $this->tx(function()use($id,$version,$data,$beforeUpdate){$a=$this->actor();$old=$this->document($id,true);self::checkVersion($old,$version);if($beforeUpdate)$beforeUpdate($old);$links=$this->linksFrom($data['links']??[],true,$old['links']);[$folder,$date,$kind,$scopes,$admission]=$this->placement($data,$links,true,$old['scopes'],(bool)$old['admission_only']);
            // Permissions can grow with associations, never shrink by unlinking/moving.
            if(($old['origin']==='generated'&&$kind!==$old['kind'])||($old['origin']!=='generated'&&in_array($kind,['record','export','preview'],true)))throw new DomainException('Die Art eines erzeugten Nachweises darf nicht durch eine andere Dokumentart ersetzt werden.');
            $title=self::text($data['title']??'',300,true);$notes=self::text($data['notes']??'',4000);$state=$data['state']??'active';if(!in_array($state,['active','archived'],true))throw new DomainException('Ungültiger Dokumentstatus.');$reason=self::text($data['reason']??'',1000);
            $linkKeys=static function(array $rows):array{$keys=array_map(static fn(array $row):string=>$row['source_type'].':'.$row['source_id'],$rows);sort($keys);return$keys;};
            if($reason===''){
                if($state!==$old['state']||$kind!==$old['kind']||$linkKeys($links)!==$linkKeys($old['links']))throw new DomainException('Bitte die Änderung von Status, Dokumentart oder Zuordnung kurz begründen.');
                $reason='Dokumentangaben geändert';
            }
            $this->q('UPDATE documents SET folder_id=?,title=?,kind=?,document_date=?,scopes=?,state=?,notes=?,admission_only=?,version=version+1 WHERE club_id=? AND id=?',[$folder,$title,$kind,$date,json_encode($scopes,JSON_THROW_ON_ERROR),$state,$notes,(int)$admission,$a['club_id'],$id]);$this->q('DELETE FROM document_links WHERE club_id=? AND document_id=?',[$a['club_id'],$id]);foreach($links as $l)$this->q('INSERT INTO document_links VALUES(?,?,?,?)',[$a['club_id'],$id,$l['source_type'],$l['source_id']]);
            $this->audit($id,'metadata',$version+1,['reason'=>$reason,'before'=>array_intersect_key($old,array_flip(['folder_id','title','kind','document_date','scopes','state','notes','links'])),'after'=>$data,'scopes'=>$scopes]);
        });
    }
    public function newVersion(string $id,int $version,string $name,string $bytes,string $reason,?CameraDocumentUploads $prepared=null):void
    {
        if($prepared!==null&&($prepared->name!==$name||$prepared->bytes!==$bytes))throw new DomainException('Vorbereitete Datei passt nicht zum Upload.');
        $prepared??=CameraDocumentUploads::fromBytes($name,$bytes);$name=$prepared->name;$bytes=$prepared->bytes;$snapshot=$prepared->source===null?[]:['camera_upload'=>$prepared->source];[$name,$mime,$sha]=self::inspectFile($name,$bytes);$reason=self::text($reason,1000,true);$this->tx(function()use($id,$version,$name,$mime,$bytes,$sha,$reason,$snapshot){$a=$this->actor();$d=$this->document($id,true);self::checkVersion($d,$version);if($d['origin']==='generated')throw new DomainException('Erzeugte Nachweise und Exporte bleiben unverändert. Bitte einen neuen Nachweis erstellen oder eine getrennte Datei hochladen.');if($d['state']!=='active')throw new DomainException('Archivierte Dokumente zuerst wieder aktivieren.');$this->putFile($id,$d['revision']+1,$name,$mime,$bytes,$sha,$snapshot);$this->q('UPDATE documents SET version=version+1 WHERE club_id=? AND id=?',[$a['club_id'],$id]);$this->audit($id,'version',$version+1,['reason'=>$reason,'revision'=>$d['revision']+1,'sha256'=>$sha]);});
    }
    public function versions(string $id):array {$this->document($id);return $this->q('SELECT revision,name,mime,sha256,length(bytes) size,created_at,created_by FROM document_files WHERE club_id=? AND document_id=? ORDER BY revision DESC',[$this->actor()['club_id'],$id])->fetchAll();}
    public function history(string $id):array {
        $this->document($id);$rows=$this->q('SELECT * FROM document_history WHERE club_id=? AND document_id=? ORDER BY sequence DESC',[$this->actor()['club_id'],$id])->fetchAll();
        // Recipient decisions remain a board-only record even for ordinary original-file readers.
        if(!BoardAccess::allowed($this->db,$this->actorId)){foreach($rows as&$row)if($row['action']==='sharing')$row['details']='{}';unset($row);}
        return $rows;
    }
}

<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Current financial original metadata; ordinary document reads keep their contract. */
trait TaxNoticeReads
{
    /** Page after checking access, so inaccessible documents never affect the count or page boundaries. */
    public function taxPdfList(string $search='', ?int $page=null, ?array $selected=null):array
    {
        $club=Permissions::finance($this->db,$this->actorId)['club_id'];
        $args=[$club];
        $selection='';
        if($selected!==null){
            if(!$selected)return [];
            $selection=' AND d.id IN ('.implode(',',array_fill(0,count($selected),'?')).')';
            array_push($args,...array_values($selected));
        }
        $candidates=$this->q("SELECT d.id,d.folder_id,d.admission_only,d.scopes,d.title,d.document_date
            FROM documents d ".self::LATEST_FILE_JOIN."
            WHERE d.club_id=? AND d.state='active' AND d.origin='upload' AND BINARY f.mime='application/pdf'
                $selection AND ".self::NOT_TRASHED."
            ORDER BY d.document_date DESC,d.created_at DESC,d.id",$args)->fetchAll();
        return $this->readContext(function()use($candidates,$club,$search,$page,$selected){
            if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
            $ids=[];
            $query=mb_strtolower($search,'UTF-8');
            foreach($candidates as $row){
                if(json_decode($row['scopes'],true)!==['finance'])continue;
                if($query!==''&&!str_contains(mb_strtolower($row['title']."\n".$row['document_date']."\n".$row['id'],'UTF-8'),$query))continue;
                $admission=(bool)$row['admission_only'];
                try{
                    $this->allow(['finance'],false,$admission);
                    $this->path($row['folder_id'],$admission);
                }catch(DomainException){continue;}
                $ids[]=$row['id'];
            }
            if($selected!==null)return $ids;
            if($page===null)return $this->taxDocumentRows($ids,false);
            $count=count($ids);
            $pages=max(1,(int)ceil($count/6));
            $page=min($page,$pages);
            $rows=$this->taxDocumentRows(array_slice($ids,($page-1)*6,6),false);
            return compact('rows','count','page','pages','search');
        },array_column($candidates,'folder_id'));
    }

    private const NOT_TRASHED="COALESCE((SELECT BINARY h.action FROM document_history h
        WHERE h.club_id=d.club_id AND h.document_id=d.id AND h.action IN ('trashed','trash-restored')
        ORDER BY h.sequence DESC LIMIT 1),'')<>'trashed'";

    /** Read the original revision for classification and the latest revision for display. */
    public function recentTaxPackages(?int $toYear=null):array
    {
        $club=Permissions::finance($this->db,$this->actorId)['club_id'];
        $recent=$this->q("SELECT d.id,d.folder_id FROM documents d JOIN document_files f
            ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=1
            WHERE d.club_id=? AND d.kind='export' AND d.origin='generated' AND d.state='active'
            AND CASE WHEN json_valid(f.snapshot) THEN json_extract(f.snapshot,'$.kind') ELSE NULL END='tax_preparation'
            AND CASE WHEN json_valid(f.snapshot) THEN json_extract(f.snapshot,'$.version') ELSE NULL END IN (2,3)
            ORDER BY d.created_at DESC,d.id DESC LIMIT 12",[$club])->fetchAll();
        if(!$recent)return [];
        return $this->readContext(function()use($club,$recent,$toYear){
            if($this->actor()['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
            return $this->taxDocumentRows(array_column($recent,'id'),true,$toYear);
        },array_column($recent,'folder_id'));
    }

    /** Preserve document() metadata and ordering without fetching unrelated originals or links. */
    private function taxDocumentRows(array $ids,bool $packages,?int $toYear=null):array
    {
        $club=$this->actor()['club_id'];
        $rows=[];
        foreach(array_chunk($ids,250) as $batch){
            $marks=implode(',',array_fill(0,count($batch),'?'));
            $filter=$packages?"d.origin='generated' AND BINARY d.kind='export'":"d.origin='upload' AND BINARY f.mime='application/pdf'";
            // Keep the twelve-original window. Match the latest revision only
            // inside that window, before opening any working-paper snapshots.
            $args=[$club,...$batch];
            if($toYear!==null){
                $filter.=" AND CASE WHEN JSON_VALID(f.snapshot) THEN JSON_UNQUOTE(JSON_EXTRACT(f.snapshot,'$.to')) END=?";
                $args[]=(string)$toYear;
            }
            $documents=$this->q("SELECT d.*,f.name,f.mime,f.sha256,f.revision,LENGTH(f.bytes) size
                FROM documents d ".self::LATEST_FILE_JOIN."
                WHERE d.club_id=? AND d.id IN ($marks) AND d.state='active' AND $filter AND ".self::NOT_TRASHED,
                $args);
            $visible=[];
            foreach($documents as $row){
                $row['scopes']=json_decode($row['scopes'],true);
                if(!is_array($row['scopes'])||(!$packages&&$row['scopes']!==['finance']))continue;
                $row['trashed']=false;
                $admission=(bool)$row['admission_only'];
                try{
                    $this->allow($row['scopes'],false,$admission);
                    $row['path']=$this->path($row['folder_id'],$admission);
                }catch(DomainException){continue;}
                $visible[$row['id']]=$row;
            }
            if(!$visible)continue;
            array_push($rows,...$this->orderedDocuments($batch,$visible));
        }
        return $rows;
    }

    /** Current metadata under the caller's transaction, including all ancestor permissions. */
    public function taxNoticePage(string $query,int $page):array
    {
        if(!$this->db->inTransaction()||$this->readActor!==null)throw new \LogicException('Eigene Bescheidprüfung erforderlich.');
        $actor=Permissions::finance($this->db,$this->actorId);
        $club=$actor['club_id'];
        // Current reads must also see a replaced PDF or revoked folder behind an older snapshot.
        $candidates=$this->q("SELECT d.id,d.folder_id,d.title,d.admission_only,d.scopes,f.name,f.revision
            FROM documents d ".self::LOCKED_FILE_JOIN."
            WHERE d.club_id=? AND d.state='active' AND d.origin='upload' AND BINARY f.mime='application/pdf'
              AND JSON_CONTAINS(d.scopes,JSON_QUOTE('finance'))
              AND COALESCE((SELECT BINARY h.action FROM document_history h WHERE h.club_id=d.club_id
                AND h.document_id=d.id AND h.action IN ('trashed','trash-restored')
                ORDER BY h.sequence DESC LIMIT 1 FOR SHARE NOWAIT),'')<>'trashed'
            ORDER BY d.title,d.id FOR SHARE NOWAIT",[$club])->fetchAll();
        $folders=$this->ancestorFolders($club,array_column($candidates,'folder_id'),true,true);
        $this->readActor=$actor;
        $total=0;
        $visible=[];
        $needle=mb_strtolower($query,'UTF-8');
        try{
            foreach($candidates as $doc){
                try{
                    [$doc,$parts,$pathFolders]=$this->financialPath($doc,static fn($folder)=>$folders[$folder]??null);
                }catch(DomainException $failure){
                    if(in_array($failure->getCode(),[403,404,422],true))continue;
                    throw $failure;
                }
                $path='/'.implode('/',$parts);
                if($needle!==''&&!str_contains(mb_strtolower($doc['id'].' '.$doc['title'].' '.$doc['name'].' '.$path,'UTF-8'),$needle))continue;
                if(intdiv($total++,6)+1!==$page)continue;
                $visible[$doc['id']]=['revision'=>$doc['revision'],'path'=>$path,'folders'=>$pathFolders];
            }
        }finally{$this->readActor=null;$this->readBoard=null;}
        $pages=max(1,(int)ceil($total/6));
        if($page>$pages)throw new DomainException('Vollständige verfügbare Bescheidseite auswählen.',422);
        $rows=[];
        if($visible){
            $ids=array_keys($visible);
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $docs=$this->q("SELECT * FROM documents WHERE club_id=? AND id IN ($marks) FOR SHARE NOWAIT",
                [$club,...$ids])->fetchAll();
            $docs=array_column($docs,null,'id');
            $marks=implode(',',array_fill(0,count($ids),'(?,?)'));
            $args=[$club];
            foreach($visible as $id=>$item)array_push($args,$id,$item['revision']);
            $files=$this->q("SELECT document_id,name,mime,sha256,revision,LENGTH(bytes) size,created_at AS file_created_at,created_by AS file_created_by
                FROM document_files WHERE club_id=? AND (document_id,revision) IN ($marks) FOR SHARE NOWAIT",$args)
                ->fetchAll(\PDO::FETCH_UNIQUE|\PDO::FETCH_ASSOC);
            foreach($visible as $id=>$item){
                $doc=$docs[$id];
                $doc['scopes']=json_decode($doc['scopes'],true,64,JSON_THROW_ON_ERROR);
                $rows[]=['document'=>$doc,'file'=>$files[$id],'path'=>$item['path'],'folders'=>$item['folders'],'trashed'=>false];
            }
        }
        return ['rows'=>$rows,'total'=>$total,'pages'=>$pages,'page'=>$page,'page_input'=>(string)$page,'query'=>$query];
    }

    public function taxNotice(string $id,bool $eligible=true):array
    {
        $read=$this->financialOriginalRead($id,0,'Eigenen zugänglichen Steuerbescheid auswählen.');
        if($eligible&&($read['document']['origin']!=='upload'||$read['file']['mime']!=='application/pdf'||$read['document']['state']!=='active'||$read['trashed']||!in_array('finance',$read['document']['scopes'],true)))throw new DomainException('Bitte einen aktiven, hochgeladenen PDF-Steuerbescheid aus dem Bereich Finanzen & Spenden auswählen.',422);
        return$read;
    }
    /** Current scopes and all ancestor permissions also apply to already issued financial originals. */
    public function currentFinancialOriginal(string $id,int $revision=1):array
    {
        if($revision<1)throw new DomainException('Ursprüngliche Finanzdokumentfassung auswählen.',422);
        return$this->financialOriginalRead($id,$revision,'Eigenes zugängliches Finanzdokument auswählen.');
    }
    private static ?\WeakMap $pageFinancialDocuments=null;

    /** Lock one bounded batch of invoice originals. The transfer form needs
     * the exact same metadata, including complete folder rows, in this read. */
    public function checkInvoiceOriginals(array $ids):void
    {
        if(!$ids)return;
        if(!Permissions::verifiedPage($this->db,$this->actorId))throw new \LogicException('Bestätigte Leseseite erforderlich.');
        $club=$this->actor()['club_id'];
        $rows=$this->lockedInvoiceRows($club,$ids);
        self::$pageFinancialDocuments??=new \WeakMap();
        self::$pageFinancialDocuments[$this->db->pageRead()]=[$this->actorId,$club,$rows];
    }

    private function lockedInvoiceRows(string $club,array $ids):array
    {
        $heads=$this->financialHeads($club,$ids,true);
        $rows=[];
        foreach($ids as $id){
            $head=$heads[$id];
            if(!isset($head['file']))throw new DomainException('Eigenes zugängliches Finanzdokument auswählen.',422);
            $rows[$id]=['document'=>$head['document'],'file'=>$head['file'],'path'=>$head['path'],
                'folders'=>$head['folders'],'trashed'=>$head['trashed']];
        }
        return $rows;
    }

    /** The approval keeps only its last locked batch. The transfer view also
     * needs preceding batches, in link order and without the mail siblings. */
    public function reviewedInvoiceOriginals(array $ids):array
    {
        if(!Permissions::verifiedPage($this->db,$this->actorId))throw new \LogicException('Bestätigte Leseseite erforderlich.');
        $club=$this->actor()['club_id'];
        $saved=self::$pageFinancialDocuments[$this->db->pageRead()]??null;
        $known=$saved && $saved[0]===$this->actorId && $saved[1]===$club?$saved[2]:[];
        $result=[];
        foreach(array_chunk($ids,100) as $batch){
            $missing=array_diff_key(array_fill_keys($batch,true),$known);
            $rows=$missing?$this->lockedInvoiceRows($club,array_keys($missing)):[];
            foreach($batch as $id)$result[]=$known[$id]??$rows[$id];
        }
        return $result;
    }

    /** Current latest document for an explicit financial evidence selection. */
    public function currentFinancialDocument(string $id):array
    {
        if(self::$pageFinancialDocuments!==null && Permissions::verifiedPage($this->db,$this->actorId)){
            $saved=self::$pageFinancialDocuments[$this->db->pageRead()]??null;
            if($saved && $saved[0]===$this->actorId && $saved[1]===$this->actor()['club_id'] && isset($saved[2][$id]))return $saved[2][$id];
        }
        return$this->financialOriginalRead($id,0,'Eigenes zugängliches Finanzdokument auswählen.');
    }
    private function financialOriginalRead(string $id,int $revision,string $missing):array
    {
        if(!$this->db->inTransaction())return $this->tx(fn():array=>$this->financialOriginalRead($id,$revision,$missing));
        $a=Permissions::finance($this->db,$this->actorId);
        $doc=$this->q('SELECT * FROM documents WHERE club_id=? AND id=? FOR SHARE NOWAIT',[$a['club_id'],$id])->fetch();
        if(!$doc)throw new DomainException($missing,422);
        $args=[$a['club_id'],$id];if($revision>0)$args[]=$revision;
        $file=$this->q('SELECT name,mime,sha256,revision,length(bytes) size,created_at AS file_created_at,created_by AS file_created_by FROM document_files WHERE club_id=? AND document_id=?'.($revision>0?' AND revision=?':'').' ORDER BY revision DESC LIMIT 1 FOR SHARE NOWAIT',$args)->fetch();
        if(!$file)throw new DomainException($missing,422);
        [$doc,$parts,$folders]=$this->financialPath($doc,fn($folder)=>$this->q(
            'SELECT * FROM document_folders WHERE club_id=? AND id=? FOR SHARE NOWAIT',[$a['club_id'],$folder])->fetch());
        $trashed=$this->q("SELECT action FROM document_history WHERE club_id=? AND document_id=? AND action IN ('trashed','trash-restored') ORDER BY sequence DESC LIMIT 1 FOR SHARE NOWAIT",[$a['club_id'],$id])->fetchColumn()==='trashed';
        return ['document'=>$doc,'file'=>$file,'path'=>'/'.implode('/',$parts),'folders'=>$folders,'trashed'=>$trashed];
    }

    /** Apply exactly the same document, admission and ancestor checks in both read paths. */
    private function financialPath(array $doc,callable $lookup):array
    {
        $doc['scopes']=json_decode($doc['scopes'],true,64,JSON_THROW_ON_ERROR);
        try{$this->allow($doc['scopes'],false,(bool)$doc['admission_only']);}
        catch(DomainException $failure){throw new DomainException($failure->getMessage(),403,$failure);}
        $parts=[];$folders=[];$seen=[];$folder=$doc['folder_id'];$admission=(bool)$doc['admission_only'];
        while($folder!==''){
            if(isset($seen[$folder])||count($seen)>30)throw new DomainException('Ungültige Ordnerstruktur.',422);
            $seen[$folder]=true;
            $row=$lookup($folder);
            if(!$row)throw new DomainException('Ordner nicht verfügbar.',422);
            if(count($seen)===1)$admission=$admission||(bool)$row['admission_only'];
            try{$this->allow([$row['scope']],false,$admission||(bool)$row['admission_only']);}
            catch(DomainException $failure){throw new DomainException($failure->getMessage(),403,$failure);}
            array_unshift($parts,$row['name']);array_unshift($folders,$row);$folder=$row['parent_id']??'';
        }
        return [$doc,$parts,$folders];
    }

    /** Latest locked metadata only. The caller reads and verifies the bytes in the same transaction. */
    public function lockedFinancialHeads(string $club,array $ids):array
    {
        return $this->financialHeads($club,$ids,false);
    }

    private function financialHeads(string $club,array $ids,bool $complete):array
    {
        if(!$ids)return [];
        if(!$this->db->inTransaction()||count($ids)>250||$this->readActor!==null)
            throw new \LogicException('Eigene Prüfung der Finanzdokumente erforderlich.');
        $actor=Permissions::finance($this->db,$this->actorId);
        if($actor['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $args=[$club,...$ids];
        $columns=$complete?'d.*':'d.id,d.folder_id,d.kind,d.origin,d.scopes,d.admission_only';
        // With stale statistics LIMIT 1 can scan and lock the entire history
        // backwards for each document. Prefer the optional club/document index
        // and retain the full predicates, sequence order and current lock.
        $docs=$this->q("SELECT $columns,
                f.name,f.mime,f.sha256,f.revision,LENGTH(f.bytes) AS size,
                f.created_at AS file_created_at,f.created_by AS file_created_by,LENGTH(f.snapshot) AS snapshot_bytes,
                (SELECT /*+ JOIN_INDEX(h history_club_document_sequence) */ h.action FROM document_history h
                 WHERE h.club_id=d.club_id AND h.document_id=d.id
                    AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1 FOR SHARE NOWAIT) AS last_action
            FROM documents d LEFT ".self::LOCKED_FILE_JOIN."
            WHERE d.club_id=? AND d.id IN ($marks) ORDER BY d.id FOR SHARE NOWAIT",$args)->fetchAll();
        $folders=$this->ancestorFolders($club,array_filter(array_column($docs,'folder_id'),static fn($id)=>$id!==''),true,$complete);
        $this->readActor=$actor;
        try{
            $heads=[];
            $fileFields=array_flip(['name','mime','sha256','revision','size','file_created_at','file_created_by']);
            foreach($docs as $row){
                $doc=array_diff_key($row,$fileFields,['snapshot_bytes'=>true]);
                [$original,$parts,$path]=$this->financialPath($doc,static fn($folder)=>$folders[$folder]??null);
                $heads[$doc['id']]=['document'=>$doc,'trashed'=>$doc['last_action']==='trashed'];
                if($complete){
                    unset($original['last_action']);
                    $heads[$doc['id']]['document']=$original;
                    $heads[$doc['id']]['path']='/'.implode('/',$parts);
                    $heads[$doc['id']]['folders']=$path;
                }
                if($row['revision']!==null){
                    if((int)$row['revision']<1)throw new DomainException('Ursprüngliche Finanzdokumentfassung auswählen.',422);
                    $heads[$doc['id']]['snapshot_bytes']=(int)$row['snapshot_bytes'];
                    $heads[$doc['id']]['file']=array_intersect_key($row,$fileFields);
                }
            }
            foreach($ids as $id)if(!isset($heads[$id]))throw new DomainException('Eigenes zugängliches Finanzdokument auswählen.',422);
        }finally{$this->readActor=null;$this->readBoard=null;}
        return $heads;
    }
}

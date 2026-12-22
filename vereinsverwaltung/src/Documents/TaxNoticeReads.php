<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Current financial original metadata; ordinary document reads keep their contract. */
trait TaxNoticeReads
{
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
    /** Current latest document for an explicit financial evidence selection. */
    public function currentFinancialDocument(string $id):array
    {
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
        if(!$ids)return [];
        if(!$this->db->inTransaction()||count($ids)>250||$this->readActor!==null)
            throw new \LogicException('Eigene Prüfung der Finanzdokumente erforderlich.');
        $actor=Permissions::finance($this->db,$this->actorId);
        if($actor['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $args=[$club,...$ids];
        $docs=$this->q("SELECT d.id,d.folder_id,d.kind,d.origin,d.scopes,d.admission_only,
                (SELECT h.action FROM document_history h WHERE h.club_id=d.club_id AND h.document_id=d.id
                    AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1 FOR SHARE NOWAIT) AS last_action
            FROM documents d WHERE d.club_id=? AND d.id IN ($marks) ORDER BY d.id FOR SHARE NOWAIT",$args)->fetchAll();
        $folders=$this->ancestorFolders($club,array_filter(array_column($docs,'folder_id'),static fn($id)=>$id!==''),true);
        $this->readActor=$actor;
        try{
            $heads=[];
            foreach($docs as $doc){
                $this->financialPath($doc,static fn($folder)=>$folders[$folder]??null);
                $heads[$doc['id']]=['document'=>$doc,'trashed'=>$doc['last_action']==='trashed'];
            }
            foreach($ids as $id)if(!isset($heads[$id]))throw new DomainException('Eigenes zugängliches Finanzdokument auswählen.',422);
        }finally{$this->readActor=null;$this->readBoard=null;}
        $files=$this->q("SELECT f.document_id,f.name,f.mime,f.sha256,f.revision,LENGTH(f.bytes) size,
                f.created_at AS file_created_at,f.created_by AS file_created_by,LENGTH(f.snapshot) AS snapshot_bytes
            FROM document_files f WHERE f.club_id=? AND f.document_id IN ($marks)
              AND f.revision=(SELECT last_file.revision FROM document_files last_file
                WHERE last_file.club_id=f.club_id AND last_file.document_id=f.document_id
                ORDER BY last_file.revision DESC LIMIT 1 FOR SHARE NOWAIT)
            ORDER BY f.document_id FOR SHARE NOWAIT",$args);
        foreach($files as $file){
            $id=$file['document_id'];
            if((int)$file['revision']<1)throw new DomainException('Ursprüngliche Finanzdokumentfassung auswählen.',422);
            $heads[$id]['snapshot_bytes']=(int)$file['snapshot_bytes'];
            unset($file['document_id'],$file['snapshot_bytes']);
            $heads[$id]['file']=$file;
        }
        return $heads;
    }
}

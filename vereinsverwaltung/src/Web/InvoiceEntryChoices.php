<?php declare(strict_types=1);
namespace Kulturhus\Verein\Web;

use DomainException;
use PDO;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use Kulturhus\Verein\{Documents,Inventory,InvoiceSupplierContacts,Permissions,Registry};

/** Bounded current choices. Searching never adopts a source or a newer version. */
final class InvoiceEntryChoices
{
    /** Propose a contact for XML or previously read documents without writing to the registry.
     * @return array{?array,?array,string} matches for the chooser, selection, guidance
     */
    public static function issuerProposal(PDO $db,string $actor,array $seed,bool $canCreate):array
    {
        $fields=$seed['fields']??[];
        $name=trim((string)($fields['Rechnungssteller']??''));
        if(($seed['state']??'')!=='ready'||$name==='')return [null,null,''];
        try{
            $matches=(new InvoiceSupplierContacts($db,$actor))->issuerMatches($name);
        }catch(DomainException){
            return [null,null,'Bitte suchen Sie die Firma selbst und vergleichen Sie den Namen mit der Rechnung.'];
        }
        if($matches['total']===0)return [$matches,null,$canCreate
            ?'Keine passende Firma gefunden. Prüfen Sie die Schreibweise oder legen Sie die Firma neu an.'
            :'Keine passende Firma gefunden. Bitte die Kontaktverwaltung um Anlage bitten.'];
        if($matches['total']>1)return [$matches,null,'Mehrere Firmen passen zum Namen. Vergleichen Sie die Anschrift mit der Rechnung und wählen Sie die richtige Firma aus.'];
        $company=$matches['suppliers'][0];
        $iban=strtoupper(preg_replace('/\s+/u','',(string)($fields['IBAN']??'')));
        if($iban!=='' && $company['iban']!=='' && $iban!==$company['iban']){
            return [$matches,null,'Die IBAN weicht vom Firmenkontakt ab. Bitte prüfen Sie die Bankverbindung und wählen Sie die Firma selbst aus.'];
        }
        // Compare only explicit postal codes. A branch at a different
        // location may still be correct, but needs human confirmation.
        $postcode='/\b(\d{4,5})\s+\p{L}/u';
        if(preg_match($postcode,(string)($fields['Anschrift Rechnungssteller']??''),$invoice)
            && preg_match($postcode,$company['address'],$contact) && $invoice[1]!==$contact[1]){
            return [$matches,null,'Die Postleitzahlen auf Rechnung und Kontakt unterscheiden sich. Prüfen Sie die Anschrift und wählen Sie die Firma selbst aus.'];
        }
        return [$matches,$company,'Passende vorhandene Firma ausgewählt. Bitte am Original prüfen.'];
    }

    public static function operation(mixed $operation):bool
    {
        return is_string($operation)&&preg_match('/\Achoice_(company|item|event)_(search|previous|next|page)\z/D',$operation)===1;
    }

    public static function cursors(array $post):array
    {
        $input=$post['invoice_choices']??[];
        if(!is_array($input)||array_diff(array_keys($input),['company','item','event'])!==[])throw new DomainException('Rechnungsauswahl und Suchseiten prüfen.',422);
        $out=[];
        foreach(['company','item','event']as$kind){
            $row=$input[$kind]??[];
            if(!is_array($row)||array_diff(array_keys($row),$kind==='event'?['query','page','archive']:['query','page'])!==[])throw new DomainException('Rechnungsauswahl und Suchseiten prüfen.',422);
            $query=$row['query']??'';$page=$row['page']??'1';$archive=$row['archive']??'0';
            if(!is_string($query)||!mb_check_encoding($query,'UTF-8')||mb_strlen($query,'UTF-8')>150||preg_match('/[\x00-\x1f\x7f]/',$query)
                ||!is_string($page)||preg_match('/\A[1-9][0-9]{0,6}\z/D',$page)!==1||(int)$page>1000000||!in_array($archive,['0','1'],true))throw new DomainException('Rechnungsauswahl und Suchseiten prüfen.',422);
            $out[$kind]=['query'=>$query,'page'=>$page,'archive'=>$archive];
        }
        return$out;
    }

    public static function move(array $post,string $operation):array
    {
        if(!self::operation($operation))throw new DomainException('Rechnungsauswahl und Suchseiten prüfen.',422);
        [, $kind,$move]=explode('_',$operation);$cursor=self::cursors($post)[$kind];
        $page=match($move){'search'=>1,'previous'=>max(1,(int)$cursor['page']-1),'next'=>min(1000000,(int)$cursor['page']+1),default=>(int)$cursor['page']};
        $post['invoice_choices'][$kind]['page']=(string)$page;
        return$post;
    }

    public static function companies(PDO $db,string $actor,array $post):?array
    {
        $cursor=self::cursors($post)['company'];$selected=$post['supplier_contact']??'';
        if(!is_string($selected))throw new DomainException('Gewählte Firma prüfen.',422);
        $input=['contact_query'=>$cursor['query'],'contact_page'=>$cursor['page'],'contact_id'=>$selected];$service=new InvoiceSupplierContacts($db,$actor);
        try{$page=$service->page($input);}catch(DomainException$error){
            if($selected===''||$error->getMessage()!=='Gewählter Kontakt ist nicht mehr verfügbar.')throw$error;
            $page=$service->page(array_replace($input,['contact_id'=>'']));
        }
        if($page['total']===0&&Permissions::actor($db,$actor)['members_access']==='none')return null;
        return$page;
    }

    public static function companyOptions(?array $page):array
    {
        if($page===null)return[];$rows=$page['rows'];
        if($page['selected']!==null&&!in_array($page['selected']['id'],array_column($rows,'id'),true))array_unshift($rows,$page['selected']);
        return$rows;
    }

    /** Select only six small writable source records; never load stock or event bodies. */
    public static function items(PDO $db,string $actor,array $post):?array
    {
        $cursor=self::cursors($post)['item'];$inventory=new Inventory($db,$actor);$documents=new Documents($db,$actor);
        if(!$inventory->canWrite()||!$documents->canScope('inventory',true))return null;
        $club=Permissions::actor($db,$actor)['club_id'];$where=" FROM inventory_items i JOIN document_sources s ON s.club_id=i.club_id AND s.source_type='item' AND s.source_id=i.id AND s.available=1 WHERE i.club_id=? AND i.active=1 AND i.deleted_at IS NULL";$args=[$club];
        if(trim($cursor['query'])!==''){$where.=" AND instr(lower(concat(i.code,' ',i.name)),lower(?))>0";$args[]=trim($cursor['query']);}
        $window=PreparedQueries::choices($db,'i.id,i.name,i.code,i.version',$where,'i.name,i.code,i.id',$args,(int)$cursor['page']);
        return ['rows'=>$window['rows'],'query'=>$cursor['query'],'page'=>$window['page'],'pages'=>$window['pages'],'total'=>$window['total']];
    }

    public static function events(Registry $registry,array $post):array
    {
        $cursor=self::cursors($post)['event'];return$registry->appointmentChoicePage(['query'=>$cursor['query'],'page'=>$cursor['page'],'archive'=>$cursor['archive']==='1'])+['query'=>$cursor['query'],'archive'=>$cursor['archive']];
    }

    /** At most six candidates plus labels for the supported one hundred fifty original links. */
    public static function itemOptions(PDO $db,string $actor,array $post,?array $page):array
    {
        $out=[];foreach($page['rows']??[]as$row){$ref=$row['id'].'|'.$row['version'];$out[$ref]=['id'=>$ref,'label'=>$row['code'].' · '.$row['name'],'candidate'=>true];}
        if($page===null)return$out;
        $club=Permissions::actor($db,$actor)['club_id'];$read=[];
        $refLists=[$post['item_refs']??[]];foreach($post['invoice_positions']??[]as$row)$refLists[]=is_array($row)?($row['items']??[]):[];
        foreach($refLists as$refs)foreach($refs as$ref){
            if(!is_string($ref)||isset($out[$ref])||isset($read[$ref])||count($read)>=150||preg_match('/\A([a-f0-9]{32})\|([1-9][0-9]{0,9})\z/D',$ref,$parts)!==1)continue;
            $read[$ref]=[$parts[1],$parts[2]];
        }
        if(!$read)return $out;
        $ids=array_values(array_unique(array_column($read,0)));
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $query=$db->prepare("SELECT i.id,i.name,i.code,i.version FROM inventory_items i JOIN document_sources s ON s.club_id=i.club_id AND s.source_type='item' AND s.source_id=i.id AND s.available=1 WHERE i.club_id=? AND i.id IN ($marks) AND i.deleted_at IS NULL");
        $query->execute([$club,...$ids]);
        $items=array_column($query->fetchAll(PDO::FETCH_ASSOC),null,'id');
        foreach($read as $ref=>[$id,$version]){
            $item=$items[$id]??null;
            if($item)$out[$ref]=['id'=>$ref,'label'=>$item['code'].' · '.$item['name'],'candidate'=>false,'source_version'=>$version,'current_version'=>(string)$item['version']];
        }
        return$out;
    }
}

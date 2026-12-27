<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;use PDO;use ZipArchive;use DOMDocument;use DOMXPath;

/** A value-only, self-explanatory workbook. Example and guidance sheets never become import data. */
final class MemberWorkbook
{
    public const MARKER='"DVM-Members-v2"';
    public const HEADERS=['Name *','Mitgliedsnummer','Alte Mitgliedsnummer','E-Mail','Anschrift','Telefon','Geburtstag','Eintritt *','Austritt','Status','IBAN (Kontonummer)','Kontoinhaber','BIC','Jahresbeitrag (EUR)','Familienkennung','Familienname / Bezeichnung','Familien-Beitragszahler (ja/nein)'];
    public const FIELDS=['name','number','legacy','email','address','phone','birthday','start','end','status','iban','holder','bic','annual_fee','family_key','family_name','family_payer'];
    public const MAX_PEOPLE=999;
    public static function create(#[\SensitiveParameter] array $records=[]):string
    {
        $rows=[];foreach($records as$r){$row=[];foreach(self::FIELDS as$key){$value=$r[$key]??'';if(!is_string($value))throw new DomainException('Mitgliederwerte vollständig prüfen.');$row[]=$value;}$rows[]=$row;}
        $bytes=ContactSpreadsheet::memberList(self::HEADERS,$rows);$path=tempnam(sys_get_temp_dir(),'dvm-members-');if($path===false)throw new DomainException('Excel-Datei konnte nicht vorbereitet werden.');chmod($path,0600);file_put_contents($path,$bytes);$zip=new ZipArchive();$opened=false;
        try{
            if($zip->open($path)!==true)throw new DomainException('Excel-Datei konnte nicht vorbereitet werden.');$opened=true;
            $xml=static function(string$name)use($zip):DOMDocument{$d=new DOMDocument();$raw=$zip->getFromName($name);if(!is_string($raw)||!$d->loadXML($raw,LIBXML_NONET))throw new DomainException('Excel-Inhalt nicht verfügbar.');return$d;};
            $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';$rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
            $book=$xml('xl/workbook.xml');$properties=$book->createElementNS($ns,'workbookPr');$properties->setAttribute('date1904','0');$book->documentElement->insertBefore($properties,$book->documentElement->firstChild);$sheets=$book->getElementsByTagName('sheets')->item(0);$input=$sheets->firstChild;$input->setAttribute('name','Mitglieder');
            foreach([['Anleitung','2','rIdInstructions'],['Beispiel','3','rIdExample']]as[$name,$id,$rid]){$s=$book->createElementNS($ns,'sheet');$s->setAttribute('name',$name);$s->setAttribute('sheetId',$id);$s->setAttributeNS($rel,'r:id',$rid);if($id==='2')$sheets->insertBefore($s,$input);else$sheets->appendChild($s);}
            $names=$book->createElementNS($ns,'definedNames');foreach(['_DVM_MembersTemplate'=>self::MARKER,'_DVM_MembersInput'=>"'Mitglieder'!\$A\$1:\$Q\$1000"]as$name=>$value){$n=$book->createElementNS($ns,'definedName');$n->setAttribute('name',$name);$n->appendChild($book->createTextNode($value));$names->appendChild($n);}$book->documentElement->appendChild($names);
            $zip->addFromString('xl/workbook.xml',$book->saveXML());
            $rels=$xml('xl/_rels/workbook.xml.rels');$rns='http://schemas.openxmlformats.org/package/2006/relationships';foreach(['rIdInstructions'=>'sheet2.xml','rIdExample'=>'sheet3.xml']as$id=>$target){$n=$rels->createElementNS($rns,'Relationship');$n->setAttribute('Id',$id);$n->setAttribute('Type',$rel.'/worksheet');$n->setAttribute('Target','worksheets/'.$target);$rels->documentElement->appendChild($n);}$zip->addFromString('xl/_rels/workbook.xml.rels',$rels->saveXML());
            $types=$xml('[Content_Types].xml');foreach([2,3]as$i){$n=$types->createElementNS('http://schemas.openxmlformats.org/package/2006/content-types','Override');$n->setAttribute('PartName','/xl/worksheets/sheet'.$i.'.xml');$n->setAttribute('ContentType','application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml');$types->documentElement->appendChild($n);}$zip->addFromString('[Content_Types].xml',$types->saveXML());
            $styles=$xml('xl/styles.xml');$fills=$styles->getElementsByTagName('fills')->item(0);$fill=$styles->createElementNS($ns,'fill');$pattern=$styles->createElementNS($ns,'patternFill');$pattern->setAttribute('patternType','solid');$fg=$styles->createElementNS($ns,'fgColor');$fg->setAttribute('rgb','FF9A3412');$pattern->appendChild($fg);$fill->appendChild($pattern);$fills->appendChild($fill);$fills->setAttribute('count',(string)$fills->childNodes->length);$xfs=$styles->getElementsByTagName('cellXfs')->item(0);$required=$xfs->childNodes->item(1)->cloneNode(true);$required->setAttribute('fillId','3');$xfs->appendChild($required);$xfs->setAttribute('count',(string)$xfs->childNodes->length);$zip->addFromString('xl/styles.xml',$styles->saveXML());
            $sheet=$xml('xl/worksheets/sheet1.xml');$pr=$sheet->createElementNS($ns,'sheetPr');$setup=$sheet->createElementNS($ns,'pageSetUpPr');$setup->setAttribute('fitToPage','1');$pr->appendChild($setup);$sheet->documentElement->insertBefore($pr,$sheet->documentElement->firstChild);$xp=new DOMXPath($sheet);$xp->registerNamespace('s',$ns);foreach(['A1','H1']as$address)$xp->query('//s:c[@r="'.$address.'"]')->item(0)->setAttribute('s','2');$xp->query('//s:row[@r="1"]')->item(0)->setAttribute('ht','44');$xp->query('//s:row[@r="1"]')->item(0)->setAttribute('customHeight','1');foreach($xp->query('//s:col')as$i=>$col){$col->setAttribute('style','0');$col->setAttribute('width',(string)[22,16,18,28,30,18,15,16,15,14,30,27,17,22,24,30,28][$i]);}$pane=$sheet->getElementsByTagName('pane')->item(0);$pane->setAttribute('xSplit','1');$pane->setAttribute('topLeftCell','B2');$pane->setAttribute('activePane','bottomRight');
            $validations=$sheet->createElementNS($ns,'dataValidations');$hints=self::hints();foreach(self::FIELDS as$i=>$field){$v=$sheet->createElementNS($ns,'dataValidation');$list=in_array($field,['status','family_payer'],true);$v->setAttribute('type',$list?'list':'custom');$v->setAttribute('allowBlank','1');$v->setAttribute('showInputMessage','1');$v->setAttribute('showErrorMessage',$list?'1':'0');$v->setAttribute('errorStyle','stop');$v->setAttribute('promptTitle',str_replace(' *','',self::HEADERS[$i]));$v->setAttribute('prompt',$hints[$field][2]);$v->setAttribute('sqref',chr(65+$i).'2:'.chr(65+$i).'1000');if($field==='status'){$v->setAttribute('errorTitle','Status auswählen');$v->setAttribute('error','Bitte aktiv, passiv oder ehemalig auswählen.');}$formula=$sheet->createElementNS($ns,'formula1');$formula->appendChild($sheet->createTextNode($field==='status'?'"aktiv,passiv,ehemalig"':($field==='family_payer'?'"ja,nein"':'TRUE')));$v->appendChild($formula);$validations->appendChild($v);}$validations->setAttribute('count',(string)count(self::FIELDS));$margins=$sheet->getElementsByTagName('pageMargins')->item(0);$sheet->documentElement->insertBefore($validations,$margins);$zip->addFromString('xl/worksheets/sheet1.xml',$sheet->saveXML());
            $guidance=[['Mitgliederliste ausfüllen','','',''],['Nur das Blatt „Mitglieder“ ausfüllen. Eine Person pro Zeile. Die mit * markierten Felder sind für neue Mitgliedschaften erforderlich. Die beiden anderen Blätter dienen nur der Hilfe.','','',''],['Spalte','Pflicht?','Beispiel','So trägst du es ein']];foreach(self::FIELDS as$i=>$field){[$required,$example,$hint]=$hints[$field];$guidance[]=[self::HEADERS[$i],$required,$example,$hint];}
            $guidance[]=['Danach: als .xlsx speichern → im Vereinsmanager „Excel: Import & Export“ öffnen → Datei laden → Vorschau und mögliche Dubletten prüfen → erst danach bewusst übernehmen.','','',''];$guidance[]=['Wichtig: „Beispiel“ wird nicht importiert. Bestehende Profile werden nicht überschrieben. Eine gemeinsame Familien-E-Mail führt niemanden zusammen. Keine Formeln verwenden. Bankverbindungen ausschließlich als vollständige IBAN mit Kontoinhaber eintragen; dadurch entsteht kein SEPA-Mandat.','','',''];$guidance[]=['Ein Export enthält den aktuellen oder letzten Mitgliedschaftsstand der gewählten Personen. Familienkennung, Beitragszahler und aktueller Jahresbeitrag stehen in eigenen Spalten. Bankdaten sind nur über den gesondert bestätigten Bankexport enthalten. Die ganze Mitgliedschaftshistorie bleibt im Manager. Bis zu 999 Personen pro Datei.','','',''];
            $zip->addFromString('xl/worksheets/sheet2.xml',self::sheet($guidance,[26,15,25,67],true));
            $examples=[self::HEADERS,
                ['Anna Beispiel','00123','0007','familie@example.invalid','Musterweg 1, 12345 Musterstadt','01234 567890','17.04.1985','2015','','aktiv','DE89370400440532013000','Anna Beispiel','COBADEFFXXX','','FAM-001','Familie Beispiel','ja'],
                ['Mila Beispiel','00124','','familie@example.invalid','Musterweg 1, 12345 Musterstadt','','09.08.2007','01.02.2020','','aktiv','','','','0','FAM-001','Familie Beispiel','nein'],
                ['Lars Muster','00125','','lars@example.invalid','Musterweg 2, 12345 Musterstadt','','01.01.1990','2020','','aktiv','','','','','','','']
            ];$zip->addFromString('xl/worksheets/sheet3.xml',self::sheet($examples,[28,22,22,34,48,23,22,22,22,22,30,27,17,22,24,30,28],false));
            if(!$zip->close())throw new DomainException('Excel-Datei konnte nicht abgeschlossen werden.');$opened=false;$bytes=file_get_contents($path);if(!is_string($bytes))throw new DomainException('Excel-Datei nicht lesbar.');return$bytes;
        }finally{if($opened)$zip->close();unlink($path);}
    }
    private static function hints():array{return[
        'name'=>['Ja','Anna Beispiel','Vollständigen Namen eintragen. Jede Person bekommt eine eigene Zeile, auch Familienmitglieder.'],
        'number'=>['Nein','00123','Bestehende Vereinsnummer mit allen führenden Nullen übernehmen. Leer lassen, wenn noch keine Nummer vergeben ist.'],
        'legacy'=>['Nein','0007','Nur eine frühere Mitgliedsnummer eintragen. Das ersetzt keine aktuelle Nummer. Sonst leer lassen.'],
        'email'=>['Nein','anna@example.de','Eine gültige E-Mail-Adresse oder leer. Mehrere Familienmitglieder dürfen dieselbe Adresse verwenden.'],
        'address'=>['Nein','Musterweg 1, 12345 Musterstadt','Straße, Hausnummer, Postleitzahl und Ort zusammen eintragen. Ein Zeilenumbruch ist erlaubt.'],
        'phone'=>['Nein','01234 567890','Telefonnummer mit Vorwahl eintragen. Führende Nullen und ein + am Anfang bleiben erhalten.'],
        'birthday'=>['Nein','17.04.1985','Vollständiges Geburtsdatum als TT.MM.JJJJ oder JJJJ-MM-TT eintragen. Kein bloßes Jahr. Bei Unwissen leer lassen.'],
        'start'=>['Ja','01.02.2020 oder 2015','Tatsächlichen Eintritt als Datum eintragen. Ist nur das Jahr bekannt, nur die vierstellige Jahreszahl angeben. Kein Datum erfinden.'],
        'end'=>['Bei Austritt','31.12.2025','Nur bei beendeter Mitgliedschaft das tatsächliche Austrittsdatum eintragen. Sonst leer lassen.'],
        'status'=>['Nein','aktiv','Aus der Liste aktiv, passiv oder ehemalig auswählen. Leer bedeutet aktiv. Ehemalige Mitglieder brauchen ein Austrittsdatum.'],
        'iban'=>['Bei Bankdaten','DE89370400440532013000','Vollständige IBAN als Text eintragen. Leer lassen, wenn keine Bankverbindung übernommen werden soll. Eine alte Kontonummer ohne IBAN reicht nicht. Keine Beispieldaten übernehmen.'],
        'holder'=>['Bei IBAN','Anna Beispiel','Tatsächlichen Kontoinhaber eintragen. Bei eingetragener IBAN ist dieses Feld erforderlich. Es wird kein Lastschriftmandat erteilt.'],
        'bic'=>['Nein','COBADEFFXXX','BIC der Bank, falls bekannt. Sonst leer lassen. Keine Kontonummer und keine Bankleitzahl eintragen.'],
        'annual_fee'=>['Nein','30,00','Jahresbetrag in Euro ohne Eurozeichen eintragen. Leer bedeutet den eingerichteten Einzel- oder Familientarif. Angehörige: leer oder 0. Abweichende Beträge werden zur Klärung angehalten.'],
        'family_key'=>['Bei Familie','FAM-001','Für alle Personen derselben neuen Familie dieselbe eigene Kennung eintragen, etwa FAM-001. Bei bestehenden Familien die ID:-Kennung aus dem Export verwenden. Sonst leer lassen.'],
        'family_name'=>['Bei neuer Familie','Familie Beispiel','Bezeichnung derselben Familie einheitlich eintragen. Nachname, Anschrift oder E-Mail allein führen keine Personen zusammen.'],
        'family_payer'=>['Bei neuer Familie','ja oder nein','Je neuer Familie genau eine Person mit ja als Beitragszahler markieren, alle anderen mit nein. Der Familienbeitrag gilt einmal für die gesamte Familie. Einzelmitglieder: leer lassen.'],
    ];}
    private static function sheet(#[\SensitiveParameter] array$rows,array$widths,bool$guide):string
    {
        $e=static fn(string$s):string=>htmlspecialchars($s,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$last=chr(64+count($widths));$out='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension ref="A1:'.$last.count($rows).'"/><sheetViews><sheetView workbookViewId="0"><pane ySplit="'.($guide?3:1).'" topLeftCell="A'.($guide?4:2).'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="48"/><cols>';
        foreach($widths as$i=>$width)$out.='<col min="'.($i+1).'" max="'.($i+1).'" width="'.$width.'" customWidth="1"/>';$out.='</cols><sheetData>';foreach($rows as$i=>$row){$out.='<row r="'.($i+1).'" ht="'.($guide?($i===0?34:62):54).'" customHeight="1">';foreach($row as$j=>$value)$out.='<c r="'.chr(65+$j).($i+1).'" s="'.(($guide?in_array($i,[0,2],true):$i===0)?1:0).'" t="inlineStr"><is><t xml:space="preserve">'.$e($value).'</t></is></c>';$out.='</row>';}$out.='</sheetData>';if($guide){$merges=[1,2,count($rows)-2,count($rows)-1,count($rows)];$out.='<mergeCells count="'.count($merges).'">';foreach($merges as$row)$out.='<mergeCell ref="A'.$row.':D'.$row.'"/>';$out.='</mergeCells>';}$out.='<pageMargins left="0.3" right="0.3" top="0.5" bottom="0.5" header="0.2" footer="0.2"/><pageSetup orientation="landscape" paperSize="9" fitToWidth="1" fitToHeight="0"/></worksheet>';return$out;
    }
    private static function exportClub(PDO $db,string $actor):string
    {
        $a=Permissions::actor($db,$actor);
        if($a['members_access']!=='write')throw new DomainException('Mitglieder-Schreibrecht erforderlich.');
        return $a['club_id'];
    }

    /** Read one row per person. Apply search and status only after choosing
     * the latest membership, including a departure or a later re-entry. */
    public static function records(PDO $db,string $actor,string $scope,string $search):array
    {
        $club=self::exportClub($db,$actor);
        if(!in_array($scope,['current','members','former'],true)||!mb_check_encoding($search,'UTF-8')
            ||mb_strlen($search)>150||preg_match('/[\x00-\x1f\x7f]/',$search))
            throw new DomainException('Mitgliederauswahl für Excel vollständig prüfen.');
        $search=Registry::filters(['q'=>$search])['q'];
        $filter=match($scope){
            'current'=>" AND m.status IN ('aktiv','passiv','mitglied')",
            'former'=>" AND m.status='ehemalig'",
            default=>" AND m.status<>'kontakt'",
        };
        $args=[$club];
        if($search!==''){
            // Discard unrelated contacts before materializing their latest
            // period. A number from a previous period only makes a candidate:
            // the final predicate still requires the latest number or a profile hit.
            $profile='INSTR(LOWER(c.name),LOWER(?))>0 OR INSTR(LOWER(c.email),LOWER(?))>0
                OR INSTR(LOWER(c.legacy_member_number),LOWER(?))>0';
            $filter.=" AND ($profile OR c.id IN (
                SELECT h.contact_id FROM memberships h WHERE h.club_id=? AND INSTR(h.member_number,?)>0
            )) AND ($profile OR INSTR(m.member_number,?)>0)";
            array_push($args,$search,$search,$search,$club,$search,$search,$search,$search,$search);
        }
        $limit=self::MAX_PEOPLE+1;
        $sql="SELECT c.id,c.name,c.legacy_member_number,c.email,c.address,c.phone,c.birthday,
                m.member_number,m.starts_precision,m.starts_on,m.ends_on,m.status,
                f.id family_id,f.name family_name,f.payer_contact_id
            FROM contacts c
            JOIN LATERAL (
                SELECT period.member_number,period.starts_precision,period.starts_on,period.ends_on,period.status
                FROM memberships period FORCE INDEX (membership_contact)
                WHERE period.club_id=c.club_id AND period.contact_id=c.id
                ORDER BY period.starts_on DESC,period.id DESC LIMIT 1
            ) m ON TRUE
            LEFT JOIN member_family_people p ON p.club_id=c.club_id AND p.contact_id=c.id
            LEFT JOIN member_families f ON f.club_id=p.club_id AND f.id=p.family_id
            WHERE c.club_id=? AND c.archived_at IS NULL AND c.kind='person' $filter
            ORDER BY c.name,c.id LIMIT $limit";
        $rates=[];
        try{$rates=ContributionRates::all($db,$club);}catch(DomainException){}
        $records=[];
        foreach(\Kulturhus\Native\Shared\Db::stream($db,$sql,$args)as$c){
            if(count($records)>=self::MAX_PEOPLE)
                throw new DomainException('Mehr als 999 Personen. Suche eingrenzen und getrennte Excel-Dateien erstellen.');
            $family=$c['family_id']!==null;
            $payer=$family&&$c['payer_contact_id']===$c['id'];
            $fee=$family&&!$payer?0:($rates[$family?'family':'single']['amount_cents']??null);
            $records[]=[
                'name'=>$c['name'],'number'=>$c['member_number'],'legacy'=>$c['legacy_member_number']??'',
                'email'=>$c['email']??'','address'=>$c['address']??'','phone'=>$c['phone']??'','birthday'=>$c['birthday']??'',
                'start'=>$c['starts_precision']==='year'?substr($c['starts_on'],0,4):$c['starts_on'],
                'end'=>$c['ends_on']??'','status'=>$c['status'],'iban'=>'','holder'=>'','bic'=>'',
                'annual_fee'=>$fee===null?'':Finance::decimal($fee),
                'family_key'=>$family?'ID:'.$c['family_id']:'','family_name'=>$c['family_name']??'',
                'family_payer'=>$family?($payer?'ja':'nein'):'','_contact_id'=>$c['id'],
            ];
        }
        if(self::exportClub($db,$actor)!==$club)throw new DomainException('Vereinszugang seit der Auswahl geändert.');
        return $records;
    }
}

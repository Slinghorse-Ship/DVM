<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;

final class DocumentRecords
{
    public function __construct(private PDO $db,private string $actorId) {}
    private static function money(int $v):string{return number_format($v/100,2,',','.').' EUR';}
    public function build(string $type,string $id):array
    {
        $this->db->exec('BEGIN');try{$result=$this->snapshot($type,$id);$this->db->commit();return $result;}catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }
    private function snapshot(string $type,string $id):array
    {
        $store=new Documents($this->db,$this->actorId);$source=$store->source($type,$id);$a=Permissions::actor($this->db,$this->actorId);$r=DocumentCatalog::raw($this->db,$a['club_id'],$type,$id);
        $club=DocumentCatalog::query($this->db,'SELECT name FROM clubs WHERE id=?',[$a['club_id']])->fetchColumn();$sections=[];$warning='Gespeicherter Stand des Vorgangs zum angegebenen Erstellungszeitpunkt.';$title='Interner Vorgangsnachweis';$financial=new Finance($this->db,$this->actorId);
        $table=static fn(string $title,array $columns,array $rows)=>['title'=>$title,'columns'=>$columns,'rows'=>$rows];
        if($type==='entry'||$type==='goods'){
            if($type==='entry'){$r=$financial->entry($id);$title='Interner Belegnachweis';$warning='Interner gespeicherter Vorgangsnachweis. Kein neu ausgestellter Rechnungsbeleg.';$fields=['Nummer'=>$r['display_number']?:sprintf('KH-%05d',$r['number']),'Art'=>Finance::KINDS[$r['kind']],'Bezeichnung'=>$r['description'],'Name'=>$r['counterparty'],'Belegdatum'=>$r['document_date'],'Fälligkeit'=>$r['due_date'],'Zahlungsstatus'=>['open'=>'Offen','partial'=>'Teilbezahlt','paid'=>'Bezahlt','cancelled'=>'Verworfen','reversed'=>'Gegengebucht'][$r['payment_state']],'Gesamtbetrag'=>self::money((int)$r['amount_cents']),'Zugeordnet'=>self::money((int)$r['allocated_cents']),'Noch offen'=>self::money((int)$r['remaining_cents']),'Notiz'=>$r['notes']];}
            else{$r=$financial->goodsEntry($id);$title='Sachspenden-Nachweis';$fields=['Zuwender'=>$r['donor'],'Bezeichnung'=>$r['designation'],'Beschreibung'=>$r['description'],'Spendendatum'=>$r['received_on'],'Dokumentierter Wert'=>self::money((int)$r['value_cents']),'Wertermittlung'=>$r['valuation'],'Ursprung'=>['private'=>'Privatvermögen','business'=>'Betriebsvermögen','unknown'=>'Nicht angegeben'][$r['origin']],'Unterlagenvermerk'=>$r['evidence_present']?'Als vorhanden angegeben':'Nicht bestätigt'];}
            if($type==='goods'||($r['kind']??'')==='donation')$warning='Interner Spendenvorgang. KEINE Zuwendungsbescheinigung.';
            $sections[]=$table('Vorgang',['Angabe','Wert'],array_map(fn($k,$v)=>[$k,(string)$v],array_keys($fields),array_values($fields)));
            $positions=$financial->positions($type,$id);$sections[]=$table('Positionen und Kontierung',['Position','Brutto','Steuer','Sphäre / Konto'],array_map(fn($p)=>[$p['description'],self::money((int)$p['gross_cents']),$p['tax_rate'].' %',($p['account_code']!==''?$p['sphere'].' / '.$p['account_code']:'Noch nicht kontiert')."\n".$p['account_name']],$positions));$r['positions']=$positions;
        }elseif($type==='loan'){
            $r=(new Inventory($this->db,$this->actorId))->loan($id);$title='Ausleihprotokoll';$warning='Dokumentierter Ausleihstand. Eine Unterschrift wurde nicht digital erfasst.';
            $fields=['Ausleihe'=>Inventory::number((int)$r['number']),'Entleiher'=>$r['contact_name'],'Verwendungszweck'=>$r['purpose'],'Status'=>Inventory::STATES[$r['state']],'Beginn'=>$r['starts_on'],'Rückgabefrist'=>$r['due_on'],'Ausgegeben am'=>$r['issued_on']??'','Aufenthaltsort'=>$r['current_place'],'Vereinbarung'=>$r['notes']];
            $sections[]=$table('Ausleihe',['Angabe','Wert'],array_map(fn($k,$v)=>[$k,(string)$v],array_keys($fields),array_values($fields)));
            $sections[]=$table('Gegenstände',['Gegenstand / Ausgangsort','Vereinbart','Zurück','Verlust','Offen'],array_map(fn($p)=>[$p['item_code'].' · '.$p['item_name']."\n".$p['location_name'],$p['quantity'].' '.$p['unit'],(string)$p['returned'],(string)$p['lost'],(string)($r['state']==='cancelled'?0:$p['quantity']-$p['returned']-$p['lost'])],$r['lines']));
            $history=[];foreach($r['history'] as $h){$d=json_decode($h['details'],true);$d=$d[1]??$d;$history[]=[substr($h['happened_at'],0,19).' UTC',Inventory::ACTIONS[$h['action']]??$h['action'],$d['reason']??$d['purpose']??'',$h['actor_id']];}$sections[]=$table('Übergaben und Verlauf',['Zeitpunkt','Vorgang','Vermerk','Bearbeiter'],$history);
        }elseif($type==='contact'){
            $registry=new Registry($this->db,$this->actorId);$r=$registry->contact($id);$title='Mitglieder- und Kontaktstand';$fields=['Name'=>$r['name'],'E-Mail'=>$r['email'],'Anschrift'=>$r['address'],'Telefon'=>$r['phone'],'Geburtstag'=>$r['birthday']??'','Notizen'=>$r['notes']];$sections[]=$table('Kontaktdaten',['Angabe','Wert'],array_map(fn($k,$v)=>[$k,(string)$v],array_keys($fields),array_values($fields)));
            $memberships=$registry->memberships($id);$r['memberships']=$memberships;$sections[]=$table('Mitgliedschaften',['Nummer','Status','Beginn','Ende'],array_map(fn($m)=>[$m['member_number'],$m['status'],$m['starts_on'],$m['ends_on']??''],$memberships));
        }elseif($type==='item'){
            $inv=new Inventory($this->db,$this->actorId);$r=$inv->item($id);$places=$inv->whereabouts(['item'=>$id]);$r['places']=$places;$title='Inventarnachweis';$fields=['Inventarnummer'=>$r['code'],'Gegenstand'=>$r['name'],'Kategorie'=>$r['category'],'Eigentum'=>$r['ownership']==='club'?'Vereinseigentum':'Fremde Leihgabe','Zustand'=>$r['condition_note'],'Beschreibung'=>$r['notes']];$sections[]=$table('Gegenstand',['Angabe','Wert'],array_map(fn($k,$v)=>[$k,(string)$v],array_keys($fields),array_values($fields)));
            $sections[]=$table('Aufbewahrung',['Menge','Ort','Aufbewahrer','Status'],array_map(fn($p)=>[$p['quantity'].' '.$p['unit'],$p['location_name'],$p['holder_name']??'',['available'=>'Verfügbar','reserved'=>'Reserviert','issued'=>'Ausgegeben','blocked'=>'Gesperrt'][$p['state']]],$places));
            // Financial values intentionally belong to their financial source documents.
            unset($r['unit_value_cents'],$r['value_note'],$r['source_entry'],$r['source_goods']);
        }elseif($type==='account'){
            $r=$financial->account($id);$accounts=$financial->accounts();foreach($accounts as $account)if($account['id']===$id)$r=$account;$title='Kontostand-Nachweis';$fields=['Konto / Kasse'=>$r['name'],'Art'=>['cash'=>'Barkasse','offline'=>'Offlinekonto'][$r['kind']],'Beginn'=>$r['opened_on'],'Anfangsbestand'=>self::money((int)$r['opening_cents']),'Aktueller dokumentierter Bestand'=>self::money((int)$r['balance_cents'])];$sections[]=$table('Kontostand',['Angabe','Wert'],array_map(fn($k,$v)=>[$k,(string)$v],array_keys($fields),array_values($fields)));
        }elseif($type==='application'){
            $r=(new MembershipApplications($this->db,$a['club_id'],$this->actorId))->application($id);$title='Mitgliedsantrag';$answers=json_decode($r['answers'],true);$rows=[];foreach($answers as $k=>$v)$rows[]=[MembershipApplications::FIELDS[$k]??($k==='payment'?'Zahlungsart':$k),$k==='payment'?(['invoice'=>'Rechnung','sepa'=>'Lastschrift'][$v]??(string)$v):(string)$v];$sections[]=$table('Übermittelte Angaben',['Feld','Angabe'],$rows);$consent=json_decode($r['consent_snapshot'],true);$sections[]=$table('Gespeicherter Antrag und Hinweise',['Angabe','Wert'],[['Eingang',$r['submitted_at']],['Status',['pending'=>'Zur Prüfung','accepted'=>'Angenommen','rejected'=>'Abgelehnt'][$r['status']]],['Hinweis',$consent['title']??''],['Hinweistext',$consent['text']??''],['Zustimmung',!empty($consent['accepted'])?'Ja':'Nein'],['Prüfvermerk',$r['review_note']]]);
        }else{$title='Terminnachweis';$fields=['Titel'=>$r['title'],'Beginn'=>$r['starts_at'],'Ende'=>$r['ends_at'],'Ort'=>$r['location'],'Beschreibung'=>$r['description']];$sections[]=$table('Termin',['Angabe','Wert'],array_map(fn($k,$v)=>[$k,(string)$v],array_keys($fields),array_values($fields)));}
        return ['source'=>$source,'snapshot'=>$r,'record'=>['title'=>$title,'club'=>(string)$club,'reference'=>$source['label'],'date'=>$source['document_date'],'created_at'=>gmdate('Y-m-d H:i:s').' UTC','warning'=>$warning,'sections'=>$sections]];
    }
    /** Separate internal evidence from an uploaded invoice and from any payment decision. */
    public function expenseEvidence(string $entry):array
    {
        $actor=Permissions::finance($this->db,$this->actorId);
        $q=DocumentCatalog::query($this->db,"SELECT action FROM audit_events WHERE club_id=? AND object_id=?
            AND action IN ('expense.missing','expense.self-voucher') ORDER BY sequence DESC LIMIT 1",[$actor['club_id'],$entry]);
        $action=$q->fetchColumn();
        if($action!=='expense.self-voucher')return ['missing'=>$action==='expense.missing','voucher'=>null];
        $id=DocumentCatalog::query($this->db,"SELECT d.id FROM document_links l JOIN documents d ON d.club_id=l.club_id AND d.id=l.document_id
            JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id
            WHERE l.club_id=? AND l.source_type='entry' AND l.source_id=? AND d.kind='record' AND d.origin='generated'
            AND JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.snapshot),f.snapshot,'{}'),'$.kind'))='self-voucher' LIMIT 1",[$actor['club_id'],$entry])->fetchColumn();
        if($id)(new Documents($this->db,$this->actorId))->document($id);
        return ['missing'=>true,'voucher'=>$id?:null];
    }

    /** An unsigned archive copy. Only a signed original can confirm receipt of cash. */
    public function cashReceiptCopy(string $entry,string $reference,string $who,string $address,string $payer,string $service,string $place):string
    {
        $actor=Permissions::finance($this->db,$this->actorId,true);
        $docs=new Documents($this->db,$this->actorId);
        if(!$this->db->inTransaction()||!$docs->canSource('entry',$entry,true))throw new DomainException('Zum Ablegen der Quittung ist das Schreibrecht für Dokumente erforderlich.');
        $e=(new Finance($this->db,$this->actorId))->currentEntry($entry);
        if($e['kind']!=='expense'||$e['payment_state']!=='paid'||!$e['paid_on']||!str_starts_with($e['notes'],"Barbeleg ".$reference."\nBarquittung · "))
            throw new DomainException('Die Quittung passt nicht zur bezahlten Ausgabe.');
        $day=Finance::today();
        $club=DocumentCatalog::query($this->db,'SELECT name FROM clubs WHERE id=?',[$actor['club_id']])->fetchColumn();
        $rows=[
            ['Zahlender Verein',$club],['Ausgezahlt von',$payer],['An',$e['counterparty']],
            ['Bargeld empfangen durch',$who],['Anschrift',$address],['Veranstaltung und Leistung',$e['description']],
            ['Leistungsort und Datum',$place.' · '.date('d.m.Y',strtotime($service))],
            ['Bar bezahlt am',date('d.m.Y',strtotime($e['paid_on']))],['Betrag',self::money((int)$e['amount_cents'])],
            ['Empfangsbestätigung','Ich bestätige den Erhalt des oben genannten Betrags in bar.'],
            ['Ort, Datum und Unterschrift der empfangenden Person',"\n\n_________________________________"]
        ];
        $record=['title'=>'Barquittung · Kopie','club'=>$club,'reference'=>$reference.' · '.$e['display_number'],
            'created_at'=>'Erstellt am '.date('d.m.Y',strtotime($day)),
            'warning'=>'Ohne Unterschrift kein Empfangsnachweis. Unterschriebenes Original aufbewahren. Keine Rechnung und kein gesonderter Umsatzsteuerausweis.',
            'sections'=>[['title'=>'Barzahlung','columns'=>['Angabe','Wert'],'rows'=>$rows]]];
        return $docs->generated('Barquittung-'.substr($entry,0,10).'.pdf',DocumentPreview::pdf(['record'=>$record]),
            ['title'=>'Barquittung · Kopie · '.$e['display_number'],'kind'=>'record','document_date'=>$day,'links'=>['entry:'.$entry]],
            substr(hash('sha256','cash-receipt:'.$actor['club_id'].':'.$entry),0,32),
            ['kind'=>'cash-receipt-copy','entry'=>$entry,'record'=>$record]);
    }

    public function documentExpense(string $entry,int $version,string $choice,array $form):?string
    {
        $a=Permissions::finance($this->db,$this->actorId,true);
        $f=new Finance($this->db,$this->actorId);$e=$f->entry($entry);
        $field=static function(string $name,int $limit)use($form):string{
            $s=$form[$name]??null;
            if(!is_string($s)||trim($s)===''||mb_strlen($s)>$limit||preg_match('/[\x00-\x1f\x7f]/u',$s)!==0)
                throw new DomainException('Bitte „'.match($name){'reason'=>'Grund für den fehlenden Beleg','purpose'=>'Anlass der Ausgabe','issuer'=>'Name des Ausstellers','recipient'=>'Zahlungsempfänger'}.'“ in einer Zeile mit höchstens '.$limit.' Zeichen ausfüllen.');
            return trim($s);
        };
        $reason=$field('reason',300);
        if(!in_array($choice,['missing','self-voucher'],true)||$e['kind']!=='expense'||$e['version']!=$version||
            in_array($e['payment_state'],['cancelled','reversed'],true))throw new DomainException('Die Ausgabe wurde geändert oder storniert. Bitte öffne sie erneut und prüfe den aktuellen Stand.');
        $check=function()use($f,$a,$entry,$version,$choice){
            Permissions::finance($this->db,$this->actorId,true);
            DocumentCatalog::query($this->db,'SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT',[$a['club_id'],$entry]);
            $current=$f->currentEntry($entry);
            if($current['version']!=$version||$current['kind']!=='expense'||in_array($current['payment_state'],['cancelled','reversed'],true))throw new DomainException('Beleg inzwischen geändert.');
            $review=(new InvoiceApprovals($this->db,$this->actorId))->currentState($entry);
            if($review['original_count']||!$review['documents_readable'])throw new DomainException('Vorhandene Rechnungsdateien zuerst prüfen.');
            $prior=DocumentCatalog::query($this->db,"SELECT action FROM audit_events WHERE club_id=? AND object_id=?
                AND action IN ('expense.missing','expense.self-voucher') ORDER BY sequence DESC LIMIT 1 FOR SHARE NOWAIT",[$a['club_id'],$entry])->fetchColumn();
            if($prior==='expense.self-voucher'||$prior==='expense.'.$choice)throw new DomainException('Dieser Nachweis wurde bereits erfasst.');
            if($choice==='self-voucher'){
                if($current['payment_state']!=='paid'||!$current['paid_on']||$current['past_settled'])throw new DomainException('Zuerst die tatsächliche Zahlung zuordnen.');
                foreach($f->positions('entry',$entry,true) as $p)if((int)$p['tax_rate']>0&&($p['input_tax']??'')!=='none')
                    throw new DomainException('Vorsteuerangaben zuerst prüfen. Ein Eigenbeleg weist keine Vorsteuer nach.');
            }
        };
        $save=function()use($a,$choice,$reason,$entry,$version){
            $note=($choice==='missing'?'Kein Originalbeleg vorhanden':'Eigenbeleg erstellt').' · '.$reason;
            $changed=DocumentCatalog::query($this->db,"UPDATE finance_entries SET notes=CONCAT(COALESCE(notes,''),CHAR(10),?),version=version+1 WHERE club_id=? AND id=? AND version=?",[$note,$a['club_id'],$entry,$version]);
            if($changed->rowCount()!==1)throw new DomainException('Ausgabe geändert. Bitte neu öffnen.');
            DocumentCatalog::query($this->db,'INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',
                [$a['club_id'],$a['id'],'expense.'.$choice,$entry,$version+1,gmdate('c')]);
        };
        if($choice==='missing'){
            Infrastructure\Database\Transactions::run($this->db,function()use($check,$save){$check();$save();});
            return null;
        }
        if(($form['confirmed']??'')!=='1'||$e['payment_state']!=='paid'||!$e['paid_on'])throw new DomainException('Zahlung und Angaben zum Eigenbeleg bestätigen.');
        $docs=new Documents($this->db,$this->actorId);
        if(!$docs->canSource('entry',$entry,true))throw new DomainException('Dokument-Schreibrecht erforderlich.');
        $day=Finance::today();$number=$e['display_number']?:sprintf('KH-%05d',$e['number']);
        $club=DocumentCatalog::query($this->db,'SELECT name FROM clubs WHERE id=?',[$a['club_id']])->fetchColumn();
        $rows=[['Zahlung an',$field('recipient',160)],['Betrag',self::money((int)$e['amount_cents'])],
            ['Belegdatum',date('d.m.Y',strtotime($e['document_date']))],['Vollständig bezahlt',date('d.m.Y',strtotime($e['paid_on']))],
            ['Vereinszweck / Anlass',$field('purpose',300)],['Original fehlt, weil',$reason],['Erstellt von',$field('issuer',120)],
            ['Ort, Datum und Unterschrift',"\n\n_________________________________"]];
        $record=['title'=>'Eigenbeleg','club'=>$club,'reference'=>'Ausgabe '.$number,'created_at'=>'Erstellt am '.date('d.m.Y',strtotime($day)),
            'warning'=>'Interner Nachweis für eine bereits bezahlte Ausgabe. Keine Lieferantenrechnung. Kein Vorsteuerausweis. Zahlungsnachweis und weitere Unterlagen zusammen aufbewahren.',
            'sections'=>[['title'=>'Angaben zur Ausgabe','columns'=>['Angabe','Bestätigter Wert'],'rows'=>$rows]]];
        $pdf=DocumentPreview::pdf(['record'=>$record]);
        $key=substr(hash('sha256','self-voucher:'.$a['club_id'].':'.$entry),0,32);
        return $docs->generated('Eigenbeleg-'.substr($entry,0,10).'.pdf',$pdf,['title'=>'Eigenbeleg · '.$number,'kind'=>'record','document_date'=>$day,
            'links'=>['entry:'.$entry]],$key,['kind'=>'self-voucher','entry'=>$entry,'record'=>$record],$check,$save);
    }

    public function generate(string $type,string $id,string $key):string
    {
        $doc=$this->build($type,$id);$pdf=DocumentPreview::pdf($doc);$s=$doc['source'];$name=$doc['record']['title'].'-'.$s['document_date'].'-'.substr($id,0,8).'.pdf';
        $title=implode('',array_slice(preg_split('//u',$doc['record']['title'].' · '.$s['label'],-1,PREG_SPLIT_NO_EMPTY),0,70));
        return (new Documents($this->db,$this->actorId))->generated($name,$pdf,['title'=>$title,'kind'=>'record','document_date'=>$s['document_date'],'links'=>[$type.':'.$id]],$key,['type'=>$type,'id'=>$id,'data'=>$doc['snapshot']]);
    }
}

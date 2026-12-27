<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Events\Tickets\Offers;
use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\Web\Html;
use Kulturhus\Verein\{Finance,EventVouchers,WebsiteCalendar};

final class DeskPanel
{
    private array $cfg;
    private string $day;
    public function __construct(private Desk $desk,private string $csrf,private ?WebsiteCalendar $calendar=null){}
    private static function val(array $input,string $name):string
    {
        $value=$input[$name]??'';
        if(!is_string($value))throw new \DomainException('Formular erneut öffnen.');
        return $value;
    }
    public function action(array $post,array $files):array
    {
        if(!hash_equals($this->csrf,self::val($post,'csrf')))throw new \DomainException('Formular abgelaufen.');
        $get=static fn($k)=>self::val($post,$k);
        $version=(int)$get('version');$day=Desk::day($get('day'));
        $d=$this->desk;$op=$get('operation');$notice='saved';
        switch($op){
            case 'desk-save':
                $d->save($version,$get('mode'),$get('cash_account'),$get('clearing'),$get('since_day'),$get('automatic')==='1',$get('settle_bank'),$get('report_mail')==='1',$get('report_forward'));
                break;
            case 'desk-sync':
                $result=(new SumUpFeed($d))->run($version);
                $notice=$result['status'];
                break;
            case 'desk-report':
                $f=$files['original']??null;
                if(($f['error']??1)!==UPLOAD_ERR_OK||$f['size']>8388608||!is_uploaded_file($f['tmp_name']))throw new \DomainException('Originaldatei auswählen. Höchstens 8 MiB je Datei.');
                $reports=new Reports($d);
                $bytes=(string)file_get_contents($f['tmp_name']);
                if($d->current($version,false)['mode']==='sumup'){
                    $days=$reports->batch($version,$bytes,$day,$get('report_type')?:'auto');
                    if(!isset($days[$day]))$day=array_key_first($days);
                }else $reports->upload($version,$day,$bytes);
                $notice='archived';
                break;
            case 'desk-rule':
                (new Review($d))->map($version,$get('item'),$get('sphere'),$get('tax_mode'),$get('admission')==='1',(int)$get('prior'));
                $notice='mapped';
                break;
            case 'desk-confirm':
            case 'desk-close':
            case 'desk-bank':
                (new Statement($d))->post($version,$day,$post,$op==='desk-bank');
                $notice='posted';
                break;
            default:throw new \DomainException('Unbekannter Vorgang.');
        }
        if($op==='desk-sync'||($op==='desk-save'&&$get('mode')==='sumup'))return ['desk'=>'day','notice'=>$notice];
        return ['desk'=>'day','day'=>$day,'notice'=>$notice];
    }
    private static function euro(int $value):string{return number_format($value/100,2,',','.').' €';}
    private function form(string $action,string $extra=''):string
    {
        return '<form method="post" '.$extra.'>'.Html::hidden('csrf',$this->csrf).Html::hidden('operation','desk-'.$action)
            .Html::hidden('version',$this->cfg['version']).Html::hidden('day',$this->day);
    }
    private function settings():string
    {
        $c=$this->cfg;
        $cash=$this->desk->choices('cash');$offline=$this->desk->choices('offline');
        $h='<section class="pos-panel"><h2>Wie kassiert ihr vor Ort?</h2>'.$this->form('save','data-desk-settings');
        $notes=['paper'=>'Geldkassette und Originale vor Ort. Den bereits erstellten Tagesbericht später übertragen. Kein SumUp nötig.',
            'sumup'=>'Alle Vor-Ort-Verkäufe in der SumUp-App mit aktivierter Cloud-TSE kassieren. DVM übernimmt die Daten zur Prüfung.',
            'external'=>'Artikel und Rückgeld üben. Echter Verkauf bleibt bis zur Anbindung einer zertifizierten TSE gesperrt.'];
        foreach(Desk::MODES as$key=>$name)$h.='<label class="desk-choice"><input type="radio" name="mode" value="'.$key.'" '.($c['mode']===$key?'checked':'').'><span><strong>'.$name.'</strong><br>'.$notes[$key].'</span></label>';
        $h.='<div data-modes="paper sumup">'.Html::select('cash_account','Welche Handkasse erhält die Einnahmen?',[''=>'Bitte wählen']+$cash,$c['cash_account'])
            .'<a href="?view=finance&amp;tab=bank&amp;new_account=1&amp;kind=cash">Handkasse anlegen</a></div>'
            .'<div data-modes="sumup"><h3>SumUp vorbereiten</h3><p>Unter Einstellungen den SumUp-Zugang des Vereins hinterlegen. Erforderlich sind Leserechte für Verkäufe, Transaktionen und Auszahlungen.</p>'
            .Html::select('clearing','Separates SumUp-Verrechnungskonto (kein Bankkonto)',[''=>'Bitte wählen']+$offline,$c['clearing'])
            .'<a href="?view=finance&amp;tab=bank&amp;new_account=1&amp;kind=offline">Verrechnungskonto anlegen</a>'
            .Html::input('since_day','Ab welchem Tag einlesen?',$c['since_day'],'date','max="'.Finance::today().'"')
            .'<label><input type="checkbox" name="automatic" value="1" '.($c['automatic']?'checked':'').'> Automatischen Abruf mit meinen aktuellen Finanzrechten erlauben</label>'
            .'<h3>Berichte aus dem Rechnungspostfach</h3><label><input type="checkbox" name="report_mail" value="1" '.(!empty($c['report_mailbox'])?'checked':'').'> Neue SumUp-Berichte aus dem eingerichteten Rechnungspostfach übernehmen</label>'
            .Html::input('report_forward','Optional · eigene Absenderadresse für Weiterleitungen',$c['report_forward']??'','email','maxlength="254"')
            .'<p>Für Weiterleitungen „SumUp Z-Bericht“ oder „SumUp Auszahlung“ in den Betreff schreiben. Der Abruf speichert Originale und ordnet sie zu. Er bucht und bezahlt nichts.</p>'
            .'<p>Den Hosting-Auftrag „Rechnungspostfach abrufen“ aktivieren. Wenn SumUp keinen Bericht schickt, am jeweiligen Tag die Datei hochladen.</p>'
            .'<h3>Separater Bankabgleich</h3>'
            .Html::select('settle_bank','Auszahlungen für künftig bestätigte Tage automatisch abgleichen',[''=>'Aus · Bankeingang selbst prüfen']+$offline,$c['settle_bank']??'')
            .'<p>Mit Auswahl eines Bankkontos erlaubst du DVM, eindeutig passende importierte SumUp-Gutschriften zu verknüpfen und die zugehörigen Gebühren zu buchen. Keine Überweisung. Andere Fälle bleiben zur Prüfung offen.</p>'
            .'<p>Für den automatischen Abruf den Zeitplan „SumUp-Verkäufe abholen“ im Hosting einrichten. Umsätze erst nach Bestätigung buchen.</p></div>'
            .'<button>Kassenweg speichern</button></form></section>';
        return $h;
    }
    private function sync():string
    {
        $states=Db::run($this->desk->db,'SELECT kind,synced_at,last_error FROM pos_sync WHERE club_id=? AND merchant=?',
            [$this->desk->club,$this->cfg['merchant']])->fetchAll(\PDO::FETCH_UNIQUE|\PDO::FETCH_ASSOC);
        $h='<section class="pos-panel"><h2>SumUp · '.Html::e($this->cfg['merchant']).'</h2><p>'.($this->cfg['automatic']?'Automatischer Abruf freigegeben':'Nur manueller Abruf').' ab '.Html::e($this->cfg['since_day']).'</p>';
        foreach(['sales'=>'Verkäufe','transactions'=>'Zahlungen','payouts'=>'Auszahlungen']as$k=>$name){
            $r=$states[$k]??null;
            $h.='<p><strong>'.$name.'</strong> · '.Html::e(!$r?'Noch kein Abruf':($r['last_error']?:($r['synced_at']?$r['synced_at'].' UTC':'Weitere Seiten ausstehend'))).'</p>';
        }
        if($this->cfg['automatic']){
            $h.='<p>Privater Z-Berichtseingang · '.Html::e($states['reports']['last_error']??'').'</p>'
                .'<details><summary>Originale über den Hosting-Auftrag einlesen</summary><p>Optional die Originale in <code>private/sumup-z/'.Html::e($this->cfg['merchant']).'/</code> bereitstellen. SumUp liefert sie nicht über die öffentliche API. Der Auftrag liest nur den privaten Ordner. Alternativ hier hochladen.</p></details>';
        }
        return $h.$this->form('sync').'<button>Jetzt abrufen / fortsetzen</button></form></section>';
    }
    private function details(array $query):string
    {
        $d=$this->desk;$key=[$d->club,$this->cfg['merchant']];
        $base='?view=pos&amp;desk=day&amp;day=';
        $h='';
        foreach(Db::run($d->db,'SELECT DISTINCT day FROM pos_statement WHERE club_id=? AND merchant=? AND changed=1 ORDER BY day DESC LIMIT 20',$key)->fetchAll(\PDO::FETCH_COLUMN)as$day)
            $h.='<p role="alert"><a href="'.$base.$day.'">Nachträgliche Änderung am '.$day.' prüfen</a></p>';
        $payouts=Db::run($d->db,"SELECT DISTINCT i.day FROM pos_imports i WHERE i.club_id=? AND i.merchant=?
            AND i.kind='payouts' AND i.day>=? AND NOT EXISTS (SELECT 1 FROM pos_statement s
            WHERE s.club_id=i.club_id AND s.merchant=i.merchant AND s.day=i.day AND s.scope='bank')
            ORDER BY i.day DESC LIMIT 10",[...$key,$this->cfg['since_day']])->fetchAll(\PDO::FETCH_COLUMN);
        foreach($payouts as$day)$h.='<p><a href="'.$base.$day.'&amp;list=payouts#payout">Offene Auszahlung · '.$day.'</a></p>';
        $kinds=['sales'=>'Verkäufe','transactions'=>'Zahlungen','payouts'=>'Auszahlungen'];
        $kind=self::val($query,'list');
        if(!isset($kinds[$kind]))$kind='sales';
        $page=min(10000,max(1,(int)self::val($query,'page')));
        $url=$base.$this->day.'&amp;list=';
        $h.='<section class="pos-panel" id="imports"><h2>Einzelvorgänge am '.$this->day.'</h2><nav class="pos-actions">';
        foreach($kinds as$id=>$name)$h.='<a href="'.$url.$id.'#imports"'.($id===$kind?' aria-current="page"':'').'>'.$name.'</a>';
        $h.='</nav>';
        $rows=Db::run($d->db,'SELECT source_id,summary FROM pos_imports WHERE club_id=? AND merchant=? AND kind=? AND day=? ORDER BY source_id LIMIT 26 OFFSET '.(25*($page-1)),
            [...$key,$kind,$this->day])->fetchAll();
        if(!$rows)$h.='<p>Für diesen Tag liegen hier keine weiteren Daten vor.</p>';
        foreach(array_slice($rows,0,25)as$row){
            $r=json_decode($row['summary'],true,32,JSON_THROW_ON_ERROR);
            $h.='<details><summary>'.Html::e($row['source_id']).' · '.self::euro($r['gross']??$r['amount']).'</summary>';
            if($kind==='sales'){
                $h.='<p>'.Html::e($r['channel']).' · Bar '.self::euro($r['cash']).' · Karte '.self::euro($r['card']).' · Sonstige '.self::euro($r['other']).'</p>';
                foreach($r['lines']as$line)$h.='<p>'.Html::e($line['name']).' · '.self::euro($line['amount']).'</p>';
                foreach($r['refs']as$ref)$h.='<p>'.Html::e($ref['method'].' '.$ref['ref']).' · '.self::euro($ref['amount']).'</p>';
                foreach($r['issues']as$issue)$h.='<p>'.Html::e($issue).'</p>';
            }else{
                $h.='<p>'.Html::e(implode(' · ',array_filter([$r['status'],$r['type'],$r['payment'],$r['code'],$r['reference']]))).'</p>'
                    .'<p>Gebühr '.self::euro($r['fee']).' · Erstattet '.self::euro($r['refunded']).'</p>';
            }
            $h.='</details>';
        }
        if($page>1)$h.='<a href="'.$url.$kind.'&amp;page='.($page-1).'#imports">Zurück</a> ';
        if(count($rows)>25)$h.='<a href="'.$url.$kind.'&amp;page='.($page+1).'#imports">Weiter</a>';
        return $h.'</section>';
    }
    private function mailbox():string
    {
        $cfg=$this->cfg;
        if(!$cfg['report_mailbox'])return '';
        if(!hash_equals($cfg['report_mailbox'],ReportMail::mailbox($this->desk)))
            return '<p role="alert">Das Rechnungspostfach ist inaktiv oder hat sich geändert. Bitte den Kassenweg erneut einrichten.</p>';
        $rows=Db::run($this->desk->db,"SELECT filename,days,state FROM pos_mail_reports
            WHERE club_id=? AND merchant=? AND mailbox_key=? ORDER BY created_at DESC,message_uid DESC LIMIT 10",
            [$this->desk->club,$cfg['merchant'],$cfg['report_mailbox']])->fetchAll();
        $h='<details class="pos-panel"><summary>SumUp im Rechnungspostfach · letzte Anhänge</summary>';
        if(!$rows)$h.='<p>Noch kein Bericht eingegangen. Du kannst die Originaldatei direkt beim Tag hochladen.</p>';
        foreach($rows as$row){
            $h.='<p>'.Html::e($row['filename']).' · ';
            if($row['state']==='review')$h.='Im Postfach prüfen und Original hochladen';
            elseif($row['state']==='pending')$h.='Auswertung ausstehend';
            else foreach(json_decode($row['days'],true,8,JSON_THROW_ON_ERROR)as$day)
                $h.='<a href="?view=pos&amp;desk=day&amp;day='.Html::e($day).'">'.Html::e($day).'</a> ';
            $h.='</p>';
        }
        return $h.'</details>';
    }

    private function evidence(array &$proofs,?array $payout):string
    {
        $d=$this->desk;
        $rows=Db::run($d->db,'SELECT id,summary FROM pos_reports WHERE club_id=? AND merchant=? AND day=? ORDER BY created_at DESC',[$d->club,$this->cfg['merchant'],$this->day])->fetchAll();
        $h='<section class="pos-panel"><h2>Originale zum gewählten Tag</h2>';
        $sumup=$this->cfg['mode']==='sumup';
        $hasZ=false;
        $type='';
        foreach($rows as$r){
            $meta=json_decode($r['summary'],true,16,JSON_THROW_ON_ERROR);
            $title=strtoupper($meta['ext']).' · '.substr($r['id'],0,8);
            if(($meta['kind']??'z')==='payout'){
                $title.=$meta['items']?' · Auszahlung '.self::euro(array_sum(array_column($meta['items'],'net'))).' · '.implode(', ',array_keys($meta['items'])):' · Auszahlung manuell prüfen';
                $title.=!empty($payout['reported'][$r['id']])?' · Mit SumUp abgeglichen':' · SumUp-Abgleich offen';
            }elseif($meta['ext']!=='tar'){
                $hasZ=true;
                if($meta['cash']!==null)$title.=' · Z '.implode(', ',$meta['numbers']).' · Bar '.self::euro($meta['cash']).' · Gesamt '.self::euro($meta['total']);
                $proofs[$r['id']]=$title;
            }
            $h.='<p><a href="?view=pos&amp;desk=day&amp;original='.$r['id'].'">'.Html::e($title).' herunterladen</a></p>';
        }
        if($sumup){
            if(!$hasZ&&$this->day<Finance::today())$h.='<p>Kein Z-Bericht vorhanden. Bei Umsätzen das Original aus dem SumUp Download-Center hochladen.</p>';
            if($payout['proof']&&!$payout['reported'])$h.='<p>Auszahlungsbericht fehlt. Hier kannst du ihn ergänzen.</p>';
            $h.='<p>Keine Mail erhalten? Z-Bericht oder Auszahlungsbericht hier hochladen. Mehrere Tage derselben Berichtsart sind als ZIP möglich. Auszahlungen werden mit dem SumUp-Abruf verglichen. Es erfolgt keine Buchung. Bei unbekanntem Format den Tag prüfen und die Berichtsart selbst auswählen.</p>';
            $type=Html::select('report_type','Berichtsart',['auto'=>'Automatisch erkennen','z'=>'Z-Bericht','payout'=>'Auszahlungsbericht'],'auto');
        }
        return $h.$this->form('report','enctype="multipart/form-data"').$type.'<label>Original auswählen · PDF, ZIP, CSV oder TSE-TAR bis 8 MiB<input name="original" type="file" required accept=".pdf,.zip,.csv,.tar"></label><button>Datei archivieren</button></form></section>';
    }
    private function summary(array $r):string
    {
        $h='<section class="pos-panel"><h2>SumUp-Verkäufe am '.$this->day.'</h2><div class="desk-grid">';
        foreach(['gross'=>'Warenwert','cash'=>'Bar','card'=>'Karte','other'=>'Sonstige','tax'=>'Enthaltene USt','refunds'=>'Rückgaben','unassigned'=>'Noch zuzuordnen']as$k=>$name)
            $h.='<div>'.$name.'<br><strong>'.self::euro($r[$k]).'</strong></div>';
        $h.='</div><p>Nur Vor-Ort-Kasse (POS). Andere Verkaufskanäle ausgeschlossen · '.$r['outside'].'. Online-Tickets bleiben separat.</p>';
        foreach($r['issues']as$label=>$n)$h.='<p role="alert">'.$n.' × '.Html::e($label).'</p>';
        foreach($r['items']as$key=>$i){
            $rule=$i['rule'];
            $h.='<details><summary>'.Html::e($i['name']).' · '.self::euro($i['amount']).' · '.($i['account']?'SKR42 '.Html::e($i['account']):'Zuordnung prüfen').'</summary>';
            if($i['rate']==='review'){$h.='<p>Pfand, Gutscheine oder Sondersteuern im Original prüfen. Zuordnung im Finanzbereich vornehmen.</p></details>';continue;}
            $modes=['review'=>Offers::TAX_MODES['review']]+($i['rate']==='zero'?array_intersect_key(Offers::TAX_MODES,array_flip(['small','exempt'])):[$i['rate']=>Offers::TAX_MODES[$i['rate']]]);
            $h.=$this->form('rule').Html::hidden('item',$key).Html::hidden('prior',$rule['version']??0)
                .'<p>Für diesen Verein und '.($i['catalog']?'diesen Katalogartikel':'gleich benannte freie Artikel').' mit demselben Steuersatz merken. Die Originalbeträge bleiben erhalten.</p>'
                .Html::select('sphere','Wofür wurde verkauft?',[''=>'Bitte auswählen']+Offers::SPHERES,$rule['sphere']??'')
                .Html::select('tax_mode','Steuer laut Original',$modes,$rule['tax_mode']??'review')
                .'<label><input type="checkbox" name="admission" value="1" '.(!empty($rule['admission'])?'checked':'').'> Eintrittskarte</label><button>Zuordnung speichern</button></form></details>';
        }
        return $h.'</section>';
    }
    private static function money(string $key,string $label,string $default='0'):string
    {
        return Html::input($key,$label,$default,'text','required inputmode="decimal"');
    }
    private function countForm(bool $paper,array $proofs,array $review):string
    {
        $events=[''=>'Ohne einzelne Veranstaltung'];
        foreach((new EventVouchers($this->desk->db,$this->desk->actor,$this->calendar))->events()as$e)$events[$e['id']]=$e['title'];
        $selected=!$paper&&count($proofs)===1?array_key_first($proofs):'';
        $h='<section class="pos-panel"><h2>'.($paper?'Tagesbericht der offenen Barkasse':'Tagesabschluss abgleichen').'</h2>'
            .$this->form('close','data-desk-count data-cash="'.($paper?'':$review['cash']).'"')
            .Html::select('event','Veranstaltung',$events,'').Html::select('report','Archiviertes Original',[''=>'Bitte auswählen']+$proofs,$selected)
            .Html::input('reference',$paper?'Alternativ Ablageort und Nummer des Papierberichts':'Z-Nummer bei manueller Übernahme','','text','maxlength="240"');
        if(!$paper)$h.=Html::hidden('snapshot',Review::hash($review)).'<details><summary>Wenn die Summen im Original nicht automatisch erkannt wurden</summary><p>Die Beträge vom Z-Bericht abschreiben. Ein TSE-Protokoll allein reicht nicht.</p><div class="desk-grid">'
            .Html::input('z_cash','Bar laut Z-Bericht (€)','','text','inputmode="decimal"').Html::input('z_total','Alle Zahlungen laut Z-Bericht (€)','','text','inputmode="decimal"').'</div></details>';
        $h.='<h3>Bargeld zählen</h3><p>Nur Einnahmen dieses Tages buchen. Einlagen, Entnahmen und Ausgaben hier für die Kontrolle eintragen und separat im Kassenbuch belegen.</p><div class="desk-grid">'
           .self::money('opening','Anfangsbestand (€)').self::money('deposit','Einlagen (€)').self::money('withdrawal','Entnahmen (€)')
           .self::money('expenses','Barausgaben (€)').self::money('counted','Gezählt am Ende (€)','').'</div><p class="desk-result" data-count-summary aria-live="polite"></p>';
        if($paper){
            $h.=self::money('paper_total','Bareinnahmen laut Originalbericht (€)','').'<details><summary>Einnahmen auf Bereiche verteilen</summary><p>Die Tagessummen aus dem Bericht übertragen. Ohne Aufteilung bleibt die Einnahme zur Zuordnung offen.</p>';
            for($i=0;$i<6;$i++){
                $field='parts['.$i.']';
                $h.='<div class="desk-grid">'.Html::input($field.'[name]','Bereich '.($i+1),'','text','placeholder="z. B. Getränke"')
                    .Html::input($field.'[amount]','Summe (€)','','text','inputmode="decimal"')
                    .Html::select($field.'[sphere]','Sphäre',[''=>'Bitte wählen']+Offers::SPHERES,'')
                    .Html::select($field.'[tax_mode]','Steuer',Offers::TAX_MODES,'review')
                    .'<label><input type="checkbox" name="'.$field.'[admission]" value="1"> Eintritt</label></div>';
            }
            $h.='</details>';
        }else $h.=Html::input('reason','Klärungsvermerk bei offenen Hinweisen oder Differenz','','text','maxlength="240"')
            .'<label><input type="checkbox" name="variance" value="1"> Nachgezählt. Eine Abweichung als separate Kassendifferenz buchen.</label>';
        return $h.'<label><input type="checkbox" name="confirm" value="1" required> Ich habe die Originale geprüft. Diese Einnahmen sind noch nicht gebucht.</label><button>Tagesbericht verbindlich buchen</button></form></section>';
    }
    private function proposal(array $plan,array $r):string
    {
        if(isset($plan['blocked']))return '<p role="status">'.Html::e($plan['blocked']).'</p>';
        $p=$plan['proof'];
        $h='<section class="pos-panel desk-review"><h2>Tagesabschluss · '.$this->day.'</h2>'
            .'<p>'.Html::e($plan['event']['title']).' · '.Html::e($plan['account']).'</p>'
            .'<p><a href="?view=pos&amp;desk=day&amp;original='.$p['id'].'">Z-Bericht '.Html::e(implode(', ',$p['numbers'])).' öffnen</a> · Bar und Gesamtbetrag stimmen überein.</p>'
            .'<div class="desk-grid">';
        foreach(['Anfangsbestand'=>$plan['opening'],'Bar bezahlt'=>$r['cash'],'Bereits gebuchte Ausgänge'=>$plan['outgoing'],
            'Karte'=>$r['card'],'Umsatz gesamt'=>$r['gross'],'Enthaltene USt'=>$r['tax']]as$label=>$amount)
            $h.='<div>'.$label.'<br><strong>'.self::euro($amount).'</strong></div>';
        $expected=self::euro($plan['expected']);
        return $h.'</div><h3>Erwartet in der Kasse · '.$expected.'</h3>'
            .'<p>Bitte vor Ort nachzählen. Mit der Bestätigung erklärst du, dass du den Betrag gezählt, das Original geprüft und die Einnahmen noch nicht gebucht hast. Bei Abweichungen unten manuell prüfen.</p>'
            .($this->cfg['settle_bank']!==''&&$r['card']?'<p>Der automatische Abgleich von Bankgutschrift und Gebühren ist für diesen Tag aktiviert.</p>':'')
            .$this->form('confirm').Html::hidden('proposal',Review::hash($plan))
            .'<button name="confirm" value="1">Zählung bestätigen und Tagesabschluss buchen · '.$expected.'</button></form></section>';
    }
    private function bank(array $p):string
    {
        if(!$p['proof'])return '';
        $h='<section class="pos-panel" id="payout"><h2>Auszahlung vom '.$this->day.'</h2><p>Ausgezahlt '.self::euro($p['net']).' · Gebühren '.self::euro($p['fees']).'</p>';
        foreach(array_unique($p['blocked'])as$note)$h.='<p role="alert">'.Html::e($note).'</p>';
        if($p['blocked']||!$p['candidates'])return $h.'<p>Abzüge, Erstattungen oder ein fehlender eindeutiger Bankeingang erfordern eine Prüfung im Bankbereich.</p></section>';
        $choices=[''=>'Bankeingang auswählen'];
        foreach($p['candidates']as$id=>$r)$choices[$id]=$r['booked_on'].' · '.$r['name'].' · '.$r['description'];
        return $h.$this->form('bank').Html::hidden('snapshot',Review::hash($p)).Html::select('bank','Passende Gutschrift',$choices,'')
            .(in_array(false,$p['reported'],true)?'<label><input required type="checkbox" name="report_review" value="1"> Abweichende Berichte wurden einzeln geprüft.</label>':'')
            .'<label><input required type="checkbox" name="confirm" value="1"> Auszahlungsbetrag und Gebühren stimmen mit der Abrechnung überein. Gebühren sind noch nicht gebucht.</label>'
            .'<button>Gutschrift verknüpfen und Gebühren buchen</button></form></section>';
    }
    public function render(array $query):string
    {
        $this->cfg=$this->desk->config();$c=$this->cfg;
        $this->day=Desk::day(self::val($query,'day')?:Finance::today());
        $h='<nav class="pos-actions"><a href="?view=pos&amp;desk=settings">Kassenweg wählen</a><a href="?view=pos&amp;desk=day">Tagesbericht</a><a href="?view=pos&amp;desk=practice">Barverkauf üben</a><a href="?view=pos&amp;desk=historical">Einlass &amp; frühere Schichten</a></nav>';
        if(!$c['version']||($query['desk']??'')==='settings')return $h.$this->settings();
        $notice=['saved'=>'Kassenweg gespeichert.','archived'=>'Datei unverändert archiviert.','posted'=>'Abschluss gespeichert.','mapped'=>'Zuordnung gespeichert.',
            'busy'=>'Ein anderer Abruf läuft.','processed'=>'Abruf verarbeitet. Status der einzelnen Bereiche prüfen.','incomplete'=>'Abruf unvollständig. Keine automatische Buchung.'];
        $h.='<h2>'.Desk::MODES[$c['mode']].'</h2><p role="status">'.($notice[self::val($query,'notice')]??'').'</p>';
        if($c['mode']==='external')return $h.'<section class="pos-panel"><h2>Echtbetrieb gesperrt</h2><p>Vor dem ersten Verkauf sind eine zertifizierte TSE, Kassenregistrierung, Signaturen, Belege und ein geprüfter Datenexport erforderlich.</p><a class="button" href="?view=pos&amp;desk=practice">Barverkauf üben</a></section>';
        $paper=$c['mode']==='paper';
        $pending=$paper?[]:(new DayClose($this->desk))->pending($c);
        if($pending){
            if(!self::val($query,'day'))$this->day=$pending[0];
            $h.='<nav class="pos-actions" aria-label="Offene Verkaufstage"><strong>Noch offen</strong>';
            foreach(array_slice($pending,0,7)as$date)$h.='<a href="?view=pos&amp;desk=day&amp;day='.$date.'">'.$date.'</a>';
            $h.='</nav>';
        }
        $h.='<section class="pos-panel"><form method="get">'.Html::hidden('view','pos').Html::hidden('desk','day')
            .Html::input('day','Abrechnungstag',$this->day,'date','required max="'.Finance::today().'"').'<button>Tag anzeigen</button></form>';
        if($paper)$h.='<p>Bargeld vor Ort auf Papier dokumentieren und täglich zählen. Hier nur den fertigen Bericht eintragen.</p><a href="?view=pos&amp;desk=sheet">Papierbogen öffnen und drucken</a>';
        else $h.='<p>Verkäufe in der SumUp-App mit aktivierter TSE erfassen. Bei Veranstaltungen über Mitternacht beide Kalendertage derselben Veranstaltung zuordnen.</p>';
        $h.='</section>';
        if(!$paper)$h.=$this->mailbox();
        $payout=$paper?null:(new Review($this->desk))->payouts($c['merchant'],$this->day,$c['clearing']);
        $proofs=[];$evidence=$this->evidence($proofs,$payout);
        if($paper)$h.=$evidence;
        $done=[];
        foreach(Db::run($this->desk->db,"SELECT * FROM pos_statement WHERE club_id=? AND merchant=? AND day=?",
            [$this->desk->club,$c['merchant'],$this->day])->fetchAll()as$row){
            $done[$row['scope']]=true;
            $snapshot=json_decode($row['snapshot'],true,64,JSON_THROW_ON_ERROR);
            $r=$snapshot['review'];
            $h.='<section class="pos-panel"><h2>Gebucht · '.self::euro($r['gross']??$r['net']).'</h2>';
            if(isset($r['cash'])){
                $h.='<p>Bar '.self::euro($r['cash']).' · Karte '.self::euro($r['card']).' · Zähldifferenz '.self::euro($snapshot['difference']).'</p>';
                $h.='<p>'.Html::e($snapshot['original']['reference'].' '.$snapshot['reason']).'</p>';
                if($row['event_id']!==''){
                    $event=Db::run($this->desk->db,"SELECT e.title,SUM(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot,'$.review.cash'))+0) cash,
                        SUM(JSON_UNQUOTE(JSON_EXTRACT(s.snapshot,'$.review.card'))+0) card,COUNT(DISTINCT s.day) days
                        FROM pos_statement s JOIN event_voucher_events e ON e.club_id=s.club_id AND e.id=s.event_id
                        WHERE s.club_id=? AND s.event_id=? GROUP BY e.title",[$this->desk->club,$row['event_id']])->fetch();
                    if($event)$h.='<p>'.Html::e($event['title']).' · '.$event['days'].' gebuchte Tage insgesamt · Bar '.self::euro((int)$event['cash']).' · Karte '.self::euro((int)$event['card']).'</p>';
                }
            }else $h.='<p>Auszahlung · Gebühren '.self::euro($r['fees']).'</p>';
            if($row['changed'])$h.='<p role="alert">Nachträgliche Änderung der SumUp-Daten oder des Originals. Originalbuchung bleibt erhalten. Korrektur im Finanzbereich prüfen.</p>';
            if(!empty($r['unassigned']))$h.='<p>Offene Zuordnung · '.self::euro($r['unassigned']).'</p>';
            $h.='<a href="?view=finance&amp;tab=bank">Im Bankbereich prüfen</a></section>';
        }
        if(!isset($done[$paper?'paper-'.$c['cash_account']:'sales'])){
            $r=$paper?[]:(new Review($this->desk))->sales($c['merchant'],$this->day);
            if($paper)$h.=$this->countForm(true,$proofs,[]);
            else{
                $plan=(new DayClose($this->desk))->prepare($c,$this->day,$r);
                $h.=$this->proposal($plan,$r);
                $h.=$evidence;
                $manual=$this->summary($r);
                if($this->day<Finance::today()&&$r['proof'])$manual.=$this->countForm(false,$proofs,$r);
                $h.=isset($plan['blocked'])?$manual:'<details class="pos-panel"><summary>Abweichung, andere Veranstaltung oder Zuordnung prüfen</summary>'.$manual.'</details>';
            }
        }
        if(!$paper){
            if(isset($done['sales']))$h.=$evidence;
            if(!isset($done['bank']))$h.=$this->bank($payout);
            $h.=$this->sync().$this->details($query);
        }
        return $h;
    }
}

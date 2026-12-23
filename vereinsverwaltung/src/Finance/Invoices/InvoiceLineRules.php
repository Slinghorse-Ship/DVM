<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Non-binding hints only. These rules never post entries or infer input VAT eligibility. */
final class InvoiceLineRules
{
    public const MAX_ROWS=50;
    // Each group matches complete words or phrases, not fragments of product names.
    private const GROUPS=[
        ['inventory','06300','equipment','Bühne,Bühnenpodest,Bühnenpodeste,Bühnen Podest,Bühnen Podeste,Podest Beine,Podest Bein,Soundanlage,Soundtechnik,PA Box,PA Boxen,Subwoofer,Podest,Podeste,Podestbein,Podestbeine,Podestfuß,Podestfüße,Bühnenelement,Bühnenelemente,Traversen,Traverse,Bühnentechnik,Tontechnik,Lichttechnik,Beschallungsanlage,PA Anlage,Lautsprecher,Boxenstativ,Mikrofon,Mikrofone,Funkmikrofon,Mischpult,Verstärker,Scheinwerfer,Beamer,Leinwand,Kamera,Stativ,Laptop,Notebook,Monitor,Drucker,Projektor,Kühlschrank,Spülmaschine,Bierzeltgarnitur,Sportgerät,Sportgeräte,Turnmatte,Fußballtor,Turnbank,Mattenwagen,Tischtennisplatte,Klavier,Keyboard,Gitarre,Schlagzeug,Kontrabass,Tuba,Saxophon,Trompete,Notenpult,Musikanlage,Endstufe,Traversenlift,Bühnenfüße,Bühnenfuß,Bühnenpodestbein,Bühnenpodestbeine,Faltpavillon,Kaffeemaschine,Registrierkasse,Kassensystem'],
        ['inventory','06500','equipment','Bürostuhl,Schreibtisch,Büromöbel,Rollcontainer,Aktenschrank'],
        ['office','68150','','Bürobedarf,Büromaterial,Druckerpapier,Kopierpapier,Druckerpatrone,Druckerpatronen,Toner,Tonerkartusche,Briefumschläge,Briefumschlag,Aktenordner,Ordner,Kugelschreiber,Schreibblock,Schreibblöcke,Heftklammern,Notizblock,Textmarker'],
        ['postage','68000','','Briefporto,Porto,Briefmarke,Briefmarken,Postwertzeichen,Einschreiben'],
        ['office','68050','','Telefongebühren,Telefonanschluss,Mobilfunktarif,Telefonkosten,Telefonrechnung'],
        ['office','68100','','Internetanschluss,Internetzugang,DSL Anschluss,Internetgebühren,Glasfaseranschluss'],
        ['office','68200','','Fachliteratur,Fachbuch,Fachzeitschrift'],
        ['office','68210','','Fortbildung,Fortbildungskosten,Teilnahmegebühr Fortbildung,Seminargebühr,Schulungsgebühr,Weiterbildung'],
        ['office','68250','','Rechtsberatung,Anwaltskosten,Rechtsanwaltsgebühren'],
        ['office','68300','','Buchführung,Buchführungskosten,Buchhaltungsservice,Finanzbuchhaltung'],
        ['office','64950','','Softwarewartung,Hardwarewartung,Softwarepflege'],
        ['office','68370','','Softwarelizenz auf Zeit,Software Abo,Softwareabonnement,Jahreslizenz'],
        ['bank_fees','68550','','Kontoführung,Kontoführungsgebühr,Kontoführungsgebühren,Bankgebühren,Bankspesen'],
        ['bank_card','68550','','Kartengebühr,Bankkartengebühr'],
        ['rooms','63100','space','Saalmiete,Hallenmiete,Raummiete,Miete Vereinsheim,Miete Vereinsraum,Büromiete,Lagermiete'],
        ['rooms','63200','','Heizkosten,Heizöl,Fernwärme'],
        ['rooms','63250','','Stromverbrauch,Stromabschlag,Stromkosten,Stromlieferung,Gasverbrauch,Trinkwasser,Wasserversorgung,Wasserverbrauch'],
        ['rooms','63300','','Gebäudereinigung,Raumreinigung,Unterhaltsreinigung,Fensterreinigung,Endreinigung'],
        ['rooms','68590','','Müllabfuhr,Abfallentsorgung,Müllgebühren'],
        ['insurance','64000','','Vereinshaftpflicht,Vereinshaftpflichtversicherung,Haftpflichtversicherung,Unfallversicherung,Veranstalterhaftpflicht,Inventarversicherung'],
        ['insurance','64050','','Gebäudeversicherung'],
        ['culture','66000','','Werbeanzeige,Anzeigenwerbung,Werbeplakate,Flyerdruck,Plakatdruck,Plakatwerbung'],
        ['culture','67100','','Versandkarton,Versandkartons,Verpackungsmaterial'],
        ['culture','66500','','Reisekosten'],
        ['culture','66600','','Hotelübernachtung,Übernachtungskosten'],
        ['culture','66630','','Bahnfahrkarte,Bahnticket,Zugticket'],
        ['culture','63040','','Veranstaltungskosten,Veranstaltungspauschale,Veranstaltungsservice'],
        ['culture','52000','','Waren zum Weiterverkauf,Handelsware zum Weiterverkauf,Getränke zum Weiterverkauf,Speisen zum Weiterverkauf,Merchandise zum Weiterverkauf'],
        ['artist','59000','','Künstlerhonorar,Künstlerhonorare,Bandgage,Auftrittsgage,Künstlergage,Gage Musikgruppe'],
        ['gema','68370','','GEMA Lizenzgebühr,GEMA Gebühren,GEMA Gebühr,Musiklizenz auf Zeit'],
        ['general','64200','','Verbandsbeitrag,Fachverbandsbeitrag,Beitrag Dachverband'],
        ['general','68450','','Handwerkzeug,Schraubendreher,Schraubenschlüssel,Maulschlüssel,Seitenschneider,Steckschlüsselsatz,Kombizange,Rohrzange'],
        ['general','63030','','Transportkosten,Speditionskosten'],
        ['insurance','65200','','Kfz Versicherung,Kfz Haftpflichtversicherung,Fahrzeugversicherung'],
        ['insurance','67600','','Transportversicherung'],
        ['rooms','63350','repair','Instandhaltung Vereinsheim,Instandhaltung Vereinsräume,Reparatur Vereinsräume'],
        ['inventory','68350','hire','Gerätemiete,Technikmiete,Podestmiete,Bühnenmiete,Mietgebühr Veranstaltungstechnik'],
        ['inventory','64700','repair','Gerätereparatur,Reparatur Betriebsausstattung'],
    ];
    private const MODIFIERS=[
        'hire'=>'Miete,Mieten,Mietkosten,Mietpreis,Mietgebühr,Mietdauer,Mietzeitraum,gemietet,Leihgebühr,Leihgebühren,Ausleihe,Verleih,Rental',
        'repair'=>'Reparatur,Reparaturen,repariert,Instandsetzung,Instandhaltung',
        'buy'=>'Kauf,gekauft,Anschaffung,Kaufpreis',
        'stop'=>'Gutschrift,Storno,Retoure,Rückgabe,Rabatt,Skonto,Erstattung,Kaution,Pfand,Anzahlung,Teilrechnung,Abschlagsrechnung,Leasing,Kaufoption,Reverse Charge',
        'service'=>'Wartung,Reinigung,Aufbau,Abbau,Montage,Reparaturservice,Versand,Transport,Lieferkosten,Arbeitszeit,Personal,Service,Dienstleistung,Zubehör,Ersatzteil,Ersatzteile,Adapter,Kabel,Hülle,Schutzhülle,Tasche,Ständer,Halterung,Ersatz,inkl,inklusive',
        'for'=>'für',
        'legs'=>'Podestbein,Podestbeine,Podest Beine,Podest Bein,Podestfuß,Podestfüße,Bühnenpodestbein,Bühnenpodestbeine',
    ];

    public static function words(string $value):string
    {
        $lower=strtr(mb_strtolower($value,'UTF-8'),['ä'=>'ae','ö'=>'oe','ü'=>'ue','ß'=>'ss']);
        return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$lower));
    }

    /** Old preference records need no new key. Empty rows remove a rule explicitly. */
    public static function normalize(mixed $rows):array
    {
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>self::MAX_ROWS)throw new DomainException('Bitte die eigenen Artikelvorschläge prüfen.');
        $rules=[];$seen=[];
        foreach($rows as $row){
            if(!is_array($row)||count($row)!==3)throw new DomainException('Bitte die eigenen Artikelvorschläge prüfen.');
            foreach(['term','sphere','account'] as $key){
                if(!is_string($row[$key]??null)||!mb_check_encoding($row[$key],'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$row[$key]))throw new DomainException('Bitte die eigenen Artikelvorschläge prüfen.');
            }
            $term=trim($row['term']);$sphere=$row['sphere'];$account=trim($row['account']);
            if($term===''&&$sphere===''&&$account==='')continue;
            $word=self::words($term);
            if(mb_strlen($term)>100||mb_strlen($word)<3||!preg_match('/\p{L}/u',$word)||isset($seen[$word]))throw new DomainException('Jeden Suchbegriff nur einmal mit 3 bis 100 Zeichen eingeben.');
            if(!in_array(TaxCatalog::sphereOf($sphere),['1','2','3','4'],true)||!preg_match('/^[056][0-9]{4}$/D',$account))throw new DomainException('Für jeden Artikel einen Vereinsbereich und ein fünfstelliges Konto für die Anschaffung oder Ausgabe wählen.');
            $seen[$word]=true;$rules[]=compact('term','sphere','account');
        }
        return $rules;
    }

    /** The browser and the server-rendered form use the same current club definitions. */
    public static function definitions(array $preferences):array
    {
        $split=static fn(string $text)=>array_map(self::words(...),explode(',',$text));
        $groups=[];$custom=[];
        foreach(self::GROUPS as [$category,$account,$kind,$terms]){
            $sphere=$preferences['category_spheres'][$category]??'';
            if(!in_array(TaxCatalog::sphereOf($sphere),['1','2','3','4'],true))$sphere='';
            $groups[]=['terms'=>$split($terms),'kind'=>$kind,'sphere'=>$sphere,'account'=>$account];
        }
        foreach($preferences['invoice_rules']??[] as $rule)$custom[]=['terms'=>[self::words($rule['term'])],'kind'=>'custom','sphere'=>$rule['sphere'],'account'=>$rule['account']];
        return ['groups'=>$groups,'custom'=>$custom,'modifiers'=>array_map($split,self::MODIFIERS)];
    }

    public static function codes(array $preferences):array
    {
        return array_values(array_unique(array_merge(array_column(self::GROUPS,1),array_column($preferences['invoice_rules']??[],'account'))));
    }

    public static function draftHint(array $row,string $date,string $special,array $rules,array $accounts):?array
    {
        foreach(['sphere','account','booking_key'] as $field)if(($row[$field]??'')!=='')return null;
        if(!TaxCatalog::hasYear(TaxCatalog::documentYear($date)))return null;
        $item=self::match($rules,$row['description']??'',$special);
        if(!$item||empty($accounts[$item['account']]['active']))return null;
        $item['token']=hash('sha256',json_encode([$row['description'],$date,$special,$item,$accounts[$item['account']]['name']],JSON_THROW_ON_ERROR));
        return $item;
    }

    /** Explicit no-script confirmation updates just the selected unsaved row. */
    public static function accept(array $post,Finance $finance,array $preferences):array
    {
        [, $index,$token]=explode(':',$post['invoice_read']);
        $row=$post['invoice_positions'][$index]??null;
        $date=$post['document_date']??'';
        $year=TaxCatalog::documentYear($date);
        $hint=is_array($row)?self::draftHint($row,$date,$post['classification_special']??'none',self::definitions($preferences),$finance->invoiceAccounts($year,true)):null;
        if(!$hint||$hint['sphere']===''||!hash_equals($hint['token'],$token))throw new DomainException('Bitte den Artikel erneut prüfen. Die Angaben oder der Vorschlag haben sich geändert.',409);
        $row['account']=$hint['account'];$row['sphere']=$hint['sphere'];
        $private=($post['payment_source']??'')==='private_advance'&&($post['invoice_recipient']??'')!=='club';
        if($private||$finance->inputTaxEligibility()==='no')$row['input_tax']='none';
        $row['booking_key']=($row['input_tax']??'')==='deductible'?match($row['tax_rate']??''){'7'=>'8','19'=>'9',default=>''}:'';
        $post['invoice_positions'][$index]=$row;
        unset($post['positions_reviewed'],$post['positions_rounding_reviewed']);
        return $post;
    }

    /** Match one unassigned draft row, never original notes, supplier or OCR metadata. */
    public static function match(array $definitions,string $description,string $special):?array
    {
        if(!in_array($special,['none','mixed'],true))return null;
        $text=' '.self::words($description).' ';
        $has=static function(array $terms,string $in):bool{
            foreach($terms as $term)if(str_contains($in,' '.$term.' '))return true;
            return false;
        };
        $m=array_map(static fn($terms)=>$has($terms,$text),$definitions['modifiers']);
        if($m['stop']||($m['hire']&&$m['repair'])||($m['buy']&&($m['hire']||$m['repair'])))return null;
        foreach(['custom','groups'] as $source){
            $matches=array_filter($definitions[$source],static fn($rule)=>$has($rule['terms'],$text));
            if(!$matches)continue;
            // A specific phrase may contain another rule (e.g. Kfz-Haftpflichtversicherung).
            // Two independent phrases on the same line still need a manual decision.
            if(count($matches)>1){
                $matches=array_filter($matches,static function($rule)use($matches,$has,$text){
                    $rest=$text;
                    foreach($matches as$other){
                        if($other===$rule)continue;
                        foreach($other['terms']as$term){
                            if($has($rule['terms'],' '.$term.' '))$rest=str_replace(' '.$term.' ',' | ',$rest);
                        }
                    }
                    return $has($rule['terms'],$rest);
                });
                if(count($matches)!==1)return null;
            }
            $found=reset($matches);
            if($source==='custom'){
                $rest=str_replace(' '.$found['terms'][0].' ',' | ',$text);
                foreach(['hire','repair','service','for']as$key)if($has($definitions['modifiers'][$key],$rest))return null;
                return $found;
            }
            if(($m['service']||($m['for']&&!$m['hire']&&!$m['repair']&&!$m['legs']))&&$found['kind']==='equipment')return null;
            if($m['hire']||$m['repair']){
                $mode=$m['hire']?'hire':'repair';
                if($found['kind']==='equipment')return array_replace($found,['kind'=>$mode,'account'=>$m['hire']?'68350':'64700']);
                if($found['kind']!==$mode&&!($m['hire']&&$found['kind']==='space'))return null;
            }
            return $found;
        }
        return null;
    }
}

<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use Kulturhus\Verein\DocumentPreview;

final class Printout
{
    public static function date(string $iso):string
    {
        return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
    }

    /** The same ordered tables are used on screen and in the two separately rendered originals. */
    public static function sections(array $data):array
    {
        $s=$data['source'];$y=$s['year'];$input=$data['input'];$accounts=$s['accounts'];
        $member=!empty($data['member']);
        $tables=[];
        $add=static function(string $title,array $columns,array $rows,array $notes=[])use(&$tables){
            $values=[];
            foreach($rows as$row)$values[]=array_map(static fn($v)=>is_string($v)?$v:Report::euro($v),$row);
            $tables[]=compact('title','columns','values','notes');
        };
        $compare=['Position',(string)$y,(string)($y-1)];
        [$now,$before]=$s['totals'];
        $add('Das Jahr im Überblick',$compare,[
            ['Einnahmen',$now['income_cents'],$before['income_cents']],
            ['Ausgaben',$now['expense_cents'],$before['expense_cents']],
            ['Überschuss / Fehlbetrag',$now['result_cents'],$before['result_cents']]
        ]);
        $begin=$finish=[];$actualTotal=0;
        foreach($accounts as$id=>$r){
            $begin[]=[$r['name'],$r['start'],$r['added']];
            $actual=$input['balances'][$id]??null;
            $actualTotal=$actual===null||$actualTotal===null?null:$actualTotal+$actual;
            $finish[]=$member?[$r['name'],$r['end']]:[$r['name'],$r['end'],$actual,$actual===null?null:$actual-$r['end']];
        }
        $begin[]=['Gesamt',array_sum(array_column($accounts,'start')),array_sum(array_column($accounts,'added'))];
        $end=array_sum(array_column($accounts,'end'));
        $finish[]=$member?['Gesamt',$end]:['Gesamt',$end,$actualTotal,$actualTotal===null?null:$actualTotal-$end];
        $add('Anfangsbestände',['Konto / Kasse','Am 01.01.','Später eröffnet'],$begin,
            ['Ein später eingetragener Anfangsbestand zählt separat. Eigene zugeordnete Umbuchungen sind ergebnisneutral.']);
        foreach(['income'=>'Einnahmen','expense'=>'Ausgaben']as$side=>$label){
            $rows=[];
            foreach($s['lines'][$side]as$category=>$pair)$rows[]=[$category,...$pair];
            $rows[]=['Gesamt',$now[$side.'_cents'],$before[$side.'_cents']];
            $add($label,$compare,$rows);
        }
        $add('Endbestände am 31.12.',$member?['Konto / Kasse','Endbestand']:['Konto / Kasse','Berechnet','Geprüft','Differenz'],$finish);
        $rows=[];
        foreach(Report::OPEN as$key=>$label)$rows[]=[$label,$s['open'][$key]];
        $add('Offene Beträge am 31.12.',['Art','Betrag'],$rows,['Berechnet aus Belegen und den heute gültigen Zuordnungen bis zum Stichtag.']);
        $plan=$input['plan']??[];
        $rows=[];
        foreach(['income'=>'Einnahmen','expense'=>'Ausgaben']as$side=>$label){
            $p=$plan[$side]??null;$value=$now[$side.'_cents'];
            $rows[]=[$label,$p,$value,$p===null?null:$value-$p,$plan['next_'.$side]??null];
        }
        $add('Haushaltsplanung',['Jahr '.$y,'Plan','Ist','Abweichung','Plan '.($y+1)],$rows,['Ein Strich bedeutet, dass kein Betrag vorliegt.']);
        if(!$member){
            foreach(Report::TEXT as$key=>$label)if(($input['texts'][$key]??'')!=='')$add($label,[],[],[$input['texts'][$key]]);
            $notes=[];
            foreach($data['checks']??[]as$check){
                $notes[]=$check['name'].' · erfasst am '.self::date($check['at']).' Uhr durch '.($check['recorded_by']??$check['actor']).($check['note']!==''?"\n".$check['note']:'');
            }
            if(isset($data['signer'])){
                $notes[]=$input['place'].' · '.self::date($data['approved']).' Uhr';
                $notes[]='Elektronisch bestätigt durch '.$data['signer']['name'].' ('.$data['signer']['office'].')';
                $notes[]='Prüfstand SHA-256 · '.$data['basis'];
            }
            $add('Kassenprüfung und Freigabe',[],[],$notes?:['Prüfung steht aus.']);
        }else $add('Kassenprüfung',[],[],[isset($data['approved'])?
            $data['checks'].' Prüfbericht(e) · freigegeben am '.self::date($data['approved']).' Uhr':'Entwurf zur Besprechung']);
        return $tables;
    }

    public static function make(array $data,?array $logo):string
    {
        $s=$data['source'];
        return DocumentPreview::pdf(['treasury'=>['name'=>$s['name'],'year'=>$s['year'],
            'logo'=>$logo?base64_encode($logo['bytes']):null,'tables'=>self::sections($data),
            'member'=>!empty($data['member']),'edition'=>$data['edition']??null,'approved'=>isset($data['approved'])]]);
    }
}

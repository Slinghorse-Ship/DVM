<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use Kulturhus\Verein\Finance;
use DomainException;
use PDO;

final class Page
{
    private const STATES=['draft'=>'Entwurf','review'=>'In Prüfung','approved'=>'Freigegeben','published'=>'Für Mitglieder'];
    public static function year(array $params):int
    {
        $year=$params['year']??(string)((int)Finance::today()-1);
        if(!is_string($year)||!preg_match('/^\d{4}$/D',$year)||(int)$year<2001||(int)$year>(int)Finance::today())
            throw new DomainException('Bitte ein verfügbares Kalenderjahr auswählen.');
        return (int)$year;
    }

    public static function notice(string $op):string
    {
        return match($op){
            'save'=>'Entwurf gespeichert. Du kannst später weiterarbeiten.',
            'submit'=>'Im Vereinsportal zur Prüfung bereitgestellt. Die gewählten Personen bitte informieren.',
            'record'=>'Schriftlicher Prüfbericht erfasst.',
            'reopen'=>'Neue Bearbeitung geöffnet. Bisherige Freigaben bleiben im internen Archiv.',
            'approve'=>'Elektronisch bestätigt und als PDF archiviert. Die Mitgliederfassung kannst du jetzt prüfen und veröffentlichen.',
            'publish'=>'Mitgliederfassung unter Meine Belege veröffentlicht.',
            'hide'=>'Mitgliederfassung zurückgezogen.',
        };
    }

    public static function download(PDO $db,string $view,array $query):never
    {
        header('Cache-Control: private, no-store');
        try{
            $portal=$view==='portal';
            $books=new Books($db,(string)$_SESSION['actor'],$portal);
            $year=self::year($query);
            $type=input($query,'treasury_file');
            if($type==='proof'){
                $proof=$books->evidence($year,input($query,'proof'));
                header('Content-Type: application/octet-stream');
                header('X-Content-Type-Options: nosniff');
                header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode(basename($proof['name'])));
                echo $proof['bytes'];
                exit;
            }
            if($type==='show'){
                $data=$books->presentation($year);
                $slides=Printout::sections($data);
                require __DIR__.'/slides.php';
                exit;
            }
            $edition=filter_var($query['edition']??null,FILTER_VALIDATE_INT);
            if($type==='draft'&&$edition!==false){
                $bytes=$books->preview($year,$edition);
                $suffix='entwurf';
            }else{
                if(!$edition||!in_array($type,['member','original'],true))throw new DomainException('Fassung auswählen.');
                $member=$portal||$type==='member';
                $bytes=$books->pdf($year,$edition,$member);
                $suffix=$member?'mitglieder':'original';
            }
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="Kassenbericht-'.$year.'-'.$edition.'-'.$suffix.'.pdf"');
            header('Content-Length: '.strlen($bytes));
            echo $bytes;
        }catch(DomainException $ex){http_response_code(403);echo e($ex->getMessage());}
        exit;
    }

    public static function show(PDO $db,string $view,array $query,array $post):void
    {
        $portal=$view==='portal';$route=$portal?Books::PORTAL:Books::OFFICE;
        $back=$portal?'Meine Belege':'Auswertungen';
        echo '<link rel="stylesheet" href="treasury.css?v=1"><script defer src="treasury.js?v=1"></script>';
        echo '<div class="content treasury"><a href="'.e(url($route)).'">← '.e($back).'</a>';
        try{
            $books=new Books($db,(string)$_SESSION['actor'],$portal);
            $base=$route+['treasury'=>'1'];
            $workspace=$books->workspace($portal&&!isset($query['year'])?null:self::year($query),input($query,'bon_page','1'));
            if($workspace===null){
                echo '<h1>Kassenberichte</h1><p>Aktuell liegen keine veröffentlichten Berichte oder Prüfaufträge für dich vor.</p>';
                return;
            }
            ['year'=>$year,'years'=>$years,'page'=>$page]=$workspace;
            $audit=$workspace['audit'];
            // The complete list arrives without a pre-built receipt page.
            if($audit!==null)$audit['receipts']??=new ReceiptPage($audit,input($query,'bon_page','1'));
            $journal=$workspace['journal'];
            $base['year']=$year;
            $data=$page['data'];$state=$page['state'];$s=$data['source'];$input=$data['input'];
            $write=$page['write']??false;
            $edit=$write&&$state==='draft';
            $tables=Printout::sections($data);
            $version=(int)$page['version'];
            $start='<form method="post" action="'.e(url($base)).'">'.csrf()
                .'<input type="hidden" name="action" value="treasury-change"><input type="hidden" name="version" value="'.$version.'">';
            $failed=$edit&&($post['action']??'')==='treasury-change'&&($post['version']??'')===(string)$version;
            $value=static fn($key,$fallback)=>e($failed?input($post,$key,$fallback):$fallback);
            require __DIR__.'/workspace.php';
        }catch(DomainException $e){echo '<p role="alert">'.e($e->getMessage()).'</p>';}
        finally{echo '</div>';}
    }

    private static function table(array $table):void
    {
        echo '<h2>'.e($table['title']).'</h2>';
        if($table['columns']){
            echo '<div class="tr-scroll" tabindex="0" role="region" aria-label="'.e($table['title']).'"><table><thead><tr>';
            foreach($table['columns']as$c)echo '<th scope="col">'.e($c).'</th>';
            echo '</tr></thead><tbody>';
            foreach($table['values']as$row){
                echo '<tr><th scope="row">'.e(array_shift($row)).'</th>';
                foreach($row as$cell)echo '<td>'.e($cell).'</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
        }
        foreach($table['notes']as$note)echo '<p class="tr-note">'.nl2br(e($note)).'</p>';
    }

    private static function chart(array $s):void
    {
        $max=max(1,...array_map('abs',array_merge(...array_map('array_values',$s['totals']))));
        echo '<div class="tr-chart">';
        foreach(['income_cents'=>'Einnahmen','expense_cents'=>'Ausgaben']as$key=>$title){
            echo '<div><strong>'.$title.'</strong>';
            foreach($s['totals']as$i=>$row){
                echo '<div><span>'.($s['year']-$i).'</span><b>'.e(Report::euro($row[$key])).'</b></div>';
                echo '<div class="tr-track"><i style="width:'.round(abs($row[$key])/$max*100,2).'%"></i></div>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
}

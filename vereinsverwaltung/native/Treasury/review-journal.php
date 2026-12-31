<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;
use DomainException;
use Kulturhus\Native\Language\BankLedgerMessages;

// Adapt the approved slice to the regular Bank & Kasse view. Never bind a writer here.
$receiptRoute=(static function(array $basis,array $accounts,array $route,array $query,bool $portal,?array $audit):array{
    $year=(int)$route['year'];
    $current=input($query,'journal')==='current';
    $changed=Journal::changed($basis['submitted'],$basis['current'])||$accounts!==$basis['accounts'];
    if($current)$accounts=$basis['accounts'];
    $bankRoute=$route+['journal'=>$current?'current':'submitted'];
    // Only the assigned reviewer has a receipt panel. Its page has already
    // been bounded against the authorised receipts for this year.
    $receipts=$audit['receipts']??null;
    if($portal&&$receipts&&$receipts->pages>1){
        if($receipts->all)$bankRoute['bon_page']='all';
        elseif($receipts->number>1)$bankRoute['bon_page']=(string)$receipts->number;
    }
    $bankViewWritable=false;
    $bankLedgerText=static fn(string $source,array $values=[]):string=>BankLedgerMessages::text($source,[],$values);
    $bankProofText=static fn(string $source):string=>\Kulturhus\Native\Language\FinanceBankMessages::text($source,[]);
    $journalStatus=input($query,'assignment');
    $journalQuery=input($query,'bank_q');
    $accountId=input($query,'account');
    $bankListContext=$bankRoute;
    $journalError='';$journal=[];$bankCatalogue=null;
    try{
        $bankCatalogue=Journal::filter($basis[$bankRoute['journal']],$accounts,$year,$query);
        // Carry only successful journal filters. A new filter or mode starts
        // on page one, while a receipt link keeps the actual journal page.
        foreach(Journal::FILTERS as $key){
            $value=trim(input($query,$key));
            if($value!=='')$bankListContext[$key]=$value;
        }
        $journalCounts=$bankCatalogue['counts'];
        $journal=$bankCatalogue['visible'];
    }catch(DomainException $e){$journalError=$e->getMessage();}
    $reviewAccounts=[];
    foreach($accounts as $id=>$a)$reviewAccounts[$id]=$a['name'].' · '.Report::euro($a['end']);
    $available=$basis['available'];
    $returnJournal=$portal?[]:Journal::receiptContext($bankListContext,$year,$bankRoute['journal'],$bankCatalogue['page']??1);
    $detail=static function(array $r)use($portal,$audit,$route,$available,$returnJournal):void{
        echo e($r['description']);
        foreach($r['receipts'] as $receipt){
            $id=$receipt['id'];
            $label='Beleg '.$receipt['number'].' · '.dateDe($receipt['date']).' · '.Report::euro($receipt['paid']);
            echo '<small class="journal-row-action">';
            if($portal&&!isset($audit['entries'][$id]))echo e($label);
            else{
                $href=$portal?'#entry-'.bin2hex($id):url(['view'=>'finance','tab'=>'receipts','entry'=>$id]+$returnJournal);
                echo '<a href="'.e($href).'">'.e($label).'</a>';
            }
            foreach($receipt['originals'] as $file){
                $document=$file['id'];$revision=$file['revision'];
                if(($available[$id][$document][$revision]??null)!==$file['sha256']){
                    echo '<br>Original aktuell nicht verfügbar';
                    continue;
                }
                $href=$portal?url($route+['treasury_file'=>'proof','proof'=>$document.':'.$revision])
                    :url(['document_file'=>$document,'revision'=>$revision]);
                echo '<br><a data-review-original href="'.e($href).'">Original · Version '.(int)$revision.'</a>';
            }
            echo '</small>';
        }
    };
?>
<section class="tr-panel" data-review-journal="<?=e($bankRoute['journal'])?>">
<h2>Bank &amp; Kasse · <?=$year?></h2>
<nav class="tr-actions" aria-label="Kassenprüfung">
<?php foreach(['submitted'=>'Eingereichte Umsätze','current'=>'Aktuelle Umsätze'] as $mode=>$label):?>
<a class="tr-btn <?=$bankRoute['journal']===$mode?'':'tr-alt'?>" <?= $bankRoute['journal']===$mode?'aria-current="page"':'' ?> href="<?=e(url(['journal'=>$mode]+$bankListContext))?>#bank-journal"><?=e($label)?></a>
<?php endforeach ?>
<a href="#auswertungen">Auswertungen</a>
<a href="<?=e($portal?'#aktuelle-nachweise':url(['view'=>'finance','tab'=>'receipts','from'=>$year.'-01-01','to'=>$year.'-12-31']))?>">Belege und Nachweise</a>
</nav>
<?php if($changed):?><p role="status" class="tr-warn" data-review-change>Umsätze, Banknachweise oder Kontostände haben sich seit der Einreichung geändert. Der Kassenbericht zeigt weiterhin den eingereichten Stand.</p><?php endif ?>
<p><strong><?= $current?'Aktueller Stand · zum Vergleich':'Eingereichter Stand · Grundlage der Prüfung' ?></strong></p>
<?php if(!$current&&count(array_column($basis['submitted'],'bank_proved_cents'))!==count($basis['submitted'])):?>
<p data-review-proof-unknown>Bei dieser Einreichung wurde der Stand der Banknachweise nicht gespeichert.</p>
<?php endif ?>
<div class="tr-scroll">
<?php require dirname(__DIR__,2).'/views/Finance/Banking/journal.php'; ?>
</div>
</section>
<?php
    unset($bankListContext['bon_page']);
    if(($bankCatalogue['page']??1)>1)$bankListContext['bank_page']=$bankCatalogue['page'];
    return $bankListContext;
})($journal,$s['accounts'],$base,$query,$portal,$audit);

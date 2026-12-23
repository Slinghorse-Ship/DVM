<?php declare(strict_types=1);
use Kulturhus\Verein\{ManagerDocumentWorkflows,Permissions};
use Kulturhus\Verein\Documents\MemberAssessments;

if(!(Permissions::pageModules($db)['workflows']??ManagerDocumentWorkflows::installed($db)))return;
$assessmentBase=['view'=>'portal','tab'=>'safety'];
$assessmentPage=$_GET['assessment_page']??'1';
$assessmentService=new MemberAssessments($db,(string)$_SESSION['actor']);
try{
    $selectedAssessment=isset($_GET['assessment'])?$assessmentService->read($_GET['assessment'],$_GET['assessment_version']??null):null;
    $assessmentList=$assessmentService->page($assessmentPage);
    if($assessmentList===null)return;
}catch(\Throwable $failure){
    ?><p role="alert"><?= e($sgI('Diese Fassung ist nicht verfügbar.')) ?> <a href="<?= e(url($assessmentBase)) ?>"><?= e($sgI('Zurück zur Übersicht')) ?></a></p><?php
    return;
}
?>
<section class="card" id="gefaehrdungsbeurteilungen" data-member-assessments>
<h2><?= e($sgI('Freigegebene Gefährdungsbeurteilungen')) ?></h2>
<?php if($selectedAssessment): ?>
<a href="<?= e(url($assessmentBase+['assessment_page'=>$assessmentList['page']])) ?>#gefaehrdungsbeurteilungen"><?= e($sgI('Zurück zur Übersicht')) ?></a>
<h3><?= e($selectedAssessment['title']) ?></h3>
<p><?= e($sgI('Fassung')) ?> <?= (int)$selectedAssessment['version'] ?> · <?= e(dateDe(substr($selectedAssessment['updated_at'],0,10))) ?></p>
<dl><?php foreach($selectedAssessment['text'] as $label=>$value): ?>
<dt><strong><?= e($sgI($label)) ?></strong></dt><dd><?= nl2br(e($value)) ?></dd>
<?php endforeach ?></dl>
<?php foreach($selectedAssessment['risks'] as $risk): ?>
<article><h4><?= e($risk['category']) ?> · <?= e($risk['hazard']) ?></h4>
<p><strong><?= e($sgI('Mögliche Folgen')) ?></strong><br><?= nl2br(e($risk['impact'])) ?></p>
<p><strong><?= e($sgI('Schutzmaßnahmen')) ?></strong><br><?= nl2br(e($risk['controls'])) ?></p>
<p><?= e($sgI('Ausgangsbewertung')) ?> <?= e($risk['initial']) ?> · <?= e($sgI('Restbewertung')) ?> <?= e($risk['residual']) ?></p></article>
<?php endforeach ?>
<p><?= e($sgI('Diese Leseansicht ersetzt keine Unterweisung. Kläre offene Fragen vor dem Einsatz mit der verantwortlichen Person.')) ?></p>
<?php elseif(!$assessmentList['total']): ?>
<p><?= e($sgI('Zurzeit sind keine Gefährdungsbeurteilungen freigegeben.')) ?></p>
<?php else: ?>
<p><?= e($sgI('Wähle deine Tätigkeit und lies die Schutzmaßnahmen vor deinem Einsatz.')) ?></p>
<ul><?php foreach($assessmentList['rows'] as $assessment): ?>
<li><a href="<?= e(url($assessmentBase+['assessment'=>$assessment['id'],'assessment_version'=>$assessment['version'],'assessment_page'=>$assessmentList['page']])) ?>#gefaehrdungsbeurteilungen"><?= e($assessment['title']) ?></a> · <?= e($sgI('Fassung')) ?> <?= (int)$assessment['version'] ?> · <?= e(dateDe(substr($assessment['updated_at'],0,10))) ?></li>
<?php endforeach ?></ul>
<?php foreach([-1=>'Zurück',1=>'Weiter'] as $step=>$pageLabel):$nextPage=$assessmentList['page']+$step;if($nextPage<1||$nextPage>$assessmentList['pages'])continue; ?>
<a href="<?= e(url($assessmentBase+['assessment_page'=>$nextPage])) ?>#gefaehrdungsbeurteilungen"><?= e($sgI($pageLabel)) ?></a>
<?php endforeach;endif ?>
</section>

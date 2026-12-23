<?php declare(strict_types=1);
use Kulturhus\Verein\{BoardAccess,DocumentCatalog};

$area=match(true){
    input($_GET,'doc_mode')==='sources'=>'sources',
    input($_GET,'unassigned')==='1'=>'unassigned',
    input($_GET,'state')==='archived'=>'archive',
    input($_GET,'state')==='trash'=>'trash',
    default=>'library',
};
$areas=[
    'library'=>['Dokumente','?view=documents',$libraryActiveTotal],
    'unassigned'=>['Ohne Zuordnung','?view=documents&unassigned=1',$unassigned],
    'sources'=>['Vorgänge ohne Datei','?view=documents&doc_mode=sources',null],
    'archive'=>['Archiv','?view=documents&state=archived',null],
];
if($documentScope!=='hse')$areas['trash']=['Papierkorb','?view=documents&state=trash',null];
if(BoardAccess::allowed($db,(string)$_SESSION['actor']))$areas['checks']=['Fristen & Nachweise','?view=documents&tab=checks',null];
?>
<nav class="module-tabs document-area-nav" aria-label="<?= e($documentText('Dokumentenbereiche')) ?>">
<?php foreach($areas as $key=>[$caption,$link,$total]): ?>
    <a href="<?= e($link) ?>"<?= $area===$key?' aria-current="page"':'' ?>><?= e($documentText($caption)) ?><?= $total!==null?' · '.(int)$total:'' ?></a>
<?php endforeach ?>
</nav>
<?php if(!$doc&&!$newDocument&&!$folderEdit&&$area!=='trash'): ?>
<div class="document-area-tools">
    <p><?= e($documentText(match($area){
        'sources'=>'Hier fehlt die Datei. Wähle einen Vorgang und ergänze den Beleg.',
        'unassigned'=>'Die Datei ist schon da. Öffne sie und wähle den passenden Vorgang.',
        'archive'=>'Hier findest du archivierte Dokumente.',
        default=>'Wähle einen Bereich oder suche unten nach einem Dokument.',
    })) ?></p>
    <?php if($area!=='sources'): ?>
    <form method="get" class="document-scope-nav">
        <?= hidden('view','documents') ?>
        <?php if($area==='unassigned')echo hidden('unassigned','1');
        if($area==='archive')echo hidden('state','archived'); ?>
        <label><?= e($documentText('Vereinsbereich')) ?>
            <select class="form-control" name="scope">
                <option value=""><?= e($documentText('Alle Bereiche')) ?></option>
                <?php foreach(DocumentCatalog::SCOPES as $scope=>$label):if(!$documents->canScope($scope))continue; ?>
                    <option value="<?= e($scope) ?>"<?= $documentScope===$scope?' selected':'' ?>><?= e($documentText($label)) ?></option>
                <?php endforeach;if($documentLibrary->canHse()): ?>
                    <option value="hse"<?= $documentScope==='hse'?' selected':'' ?>><?= e($documentText('HSE & Gefährdungsbeurteilungen')) ?></option>
                <?php endif ?>
            </select>
        </label>
        <button class="btn btn-outline theme-secondary secondary"><?= e($documentText('Anzeigen')) ?></button>
    </form>
    <?php endif ?>
</div>
<?php endif ?>

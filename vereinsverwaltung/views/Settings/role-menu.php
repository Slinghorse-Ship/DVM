<?php declare(strict_types=1);
use Kulturhus\Verein\MenuRights;
$menuValues=is_array($data['menu_levels']??null)?$data['menu_levels']:[];
$menuChoices=['inherit'=>'Wie im Bereich','read'=>'Höchstens lesen','none'=>'Kein Zugriff'];
$renderMenuGroup=static function(string $group)use($menuValues,$menuChoices,$rt,$roleSelect):void{
    [$title,$items]=MenuRights::GROUPS[$group];
    $count=count(array_filter(array_intersect_key($menuValues,$items),static fn($value)=>$value!=='inherit'));
    ?>
    <details class="role-menu-group" data-menu-group="<?= e($group) ?>">
        <summary><?= e($rt($title)) ?> <small data-menu-count><?= $count?'('.$count.')':'' ?></small></summary>
        <div class="role-menu-bulk" hidden>
            <?php foreach($menuChoices as $choice=>$label): ?>
                <button type="button" class="btn btn-outline theme-secondary" data-menu-set="<?= e($choice) ?>"><?= e($rt('Alle')) ?> · <?= e($rt($label)) ?></button>
            <?php endforeach ?>
        </div>
        <div class="role-native-rights">
        <?php foreach($items as $key=>$label)$roleSelect('role_input[data][menu_levels]['.$key.']',$label,$menuChoices,$menuValues[$key]??'inherit',true); ?>
        </div>
    </details>
<?php }; ?>
<h3><?= e($rt('Rechte nach Menübereich')) ?></h3>
<p><?= e($rt('Wähle zuerst das Grundrecht. Unterpunkte übernehmen es automatisch. Du kannst einzelne Unterpunkte sperren oder auf Lesen begrenzen. Die Zahl in Klammern zeigt die Anzahl der Ausnahmen.')) ?></p>
<p><?= e($rt('Ein Beispiel für den Rechnungseingang. Wähle bei Finanzen „Bearbeiten“, sperre alle Unterpunkte und setze nur den Rechnungseingang auf „Wie im Bereich“.')) ?></p>
<?php foreach(['people'=>['members_access'],'finance'=>['finance_access'],'organisation'=>['documents_access','inventory_access','loans_access'],'portal'=>['minutes_access'],'communication'=>['press_access'],'settings'=>[]] as $menuGroup=>$fields): ?>
<fieldset class="role-menu-section">
    <legend><?= e($rt(MenuRights::GROUPS[$menuGroup][0])) ?></legend>
    <div class="role-native-rights">
        <?php foreach($fields as $field)$roleSelect('role_input[data]['.$field.']',$roleRights[$field],$roleLevels,$data[$field]??'',true); ?>
        <?php if($menuGroup==='settings')$roleSelect('role_input[data][settings_access]','Vereinseinstellungen und Rollen verwalten',['0'=>'Nein','1'=>'Ja'],$data['settings_access']??'',true); ?>
    </div>
    <?php if($menuGroup==='finance'): ?>
        <p><?= e($rt('Die Finanzrechte gelten auch für Steuern. Die Sammelauswahl für Finanzen umfasst beide Listen.')) ?></p>
    <?php elseif($menuGroup==='portal'): ?>
        <p><?= e($rt('Mitglieder lesen freigegebene Gefährdungsbeurteilungen unter „Sicher helfen“. Unterschriften und eigene Belege bleiben persönlich.')) ?></p>
    <?php elseif($menuGroup==='settings'): ?>
        <p><?= e($rt('Wer Rollen verwaltet, kann Rechte vergeben. Mindestens ein aktiver Zugang muss diese Berechtigung behalten. Lesen erlaubt keine Änderungen.')) ?></p>
    <?php endif ?>
    <?php $renderMenuGroup($menuGroup);if($menuGroup==='finance')$renderMenuGroup('tax'); ?>
</fieldset>
<?php endforeach ?>
<p><?= e($rt('Die Auswahl gilt für die Menüfunktionen. Verknüpfte Angaben können auch in anderen erlaubten Vorgängen erscheinen. Persönliche Ämter, Fachrechte und technische Administration werden gesondert geprüft.')) ?></p>
<h3><?= e($rt('Website, Newsletter, Social Media und Presse')) ?></h3>

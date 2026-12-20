<?php declare(strict_types=1);
namespace Kulturhus\Native\Web\Communication;
use Kulturhus\Native\Web\{Html,Workspace};
use Kulturhus\Native\Language\{Catalog,EditorialHubMessages as Messages};

/** Show only the actions of the selected workspace. */
final class EditorialHub extends Workspace
{
    public function navigation(string $module,string $section,string $planning):string
    {
        $messages=(new Catalog($this->db,$this->access))->messages();$t=static fn(string$s):string=>Html::e(Messages::text($s,$messages));
        $social=$module==='social';
        $context=array_intersect_key($_GET,array_flip(['plan_month','plan_channel','plan_state','plan_step']));
        $url=static fn(string $section,array $extra=[]):string=>Html::e('/?'.http_build_query(['view'=>$module,'section'=>$section]+$extra+$context));
        $tab=static fn(string $label,string $section,bool $active,array $extra=[]):string=>
            '<a data-nav href="'.$url($section,$extra).'"'.($active?' aria-current="page"':'').'>'.$t($label).'</a>';
        $calendar=$tab('Kalender','planning',$section==='planning'&&$planning==='month',['planning_view'=>'month']);
        $contents=$tab($social?'Inhalte':'Ausgaben','contents',in_array($section,['contents','compose','library','events'],true));
        $h='<div class="editorial-hub-bar" data-editorial-hub><nav class="edition-tabs" aria-label="'.$t($social?'Social Media':'Newsletter').'">';
        $h.=$social?$calendar.$contents:$contents.$calendar;
        if(!$social&&$this->can('newsletter','manage'))$h.=$tab('Empfänger','recipients',$section==='recipients');
        if($social&&$this->can('social','manage'))$h.=$tab('Interaktionen','review',in_array($section,['review','replies','inbox','mail','sync'],true));
        $h.=$tab('Vorlagen','templates',$section==='templates');
        $h.=$tab('Vorbereitung','planning',$section==='planning'&&$planning==='automation',['planning_view'=>'automation']);
        $h.=$tab('Verlauf','planning',$section==='planning'&&$planning==='history',['planning_view'=>'history']);
        $h.='</nav>';
        if($this->can($module,'edit')){
            $h.='<nav class="editorial-create" aria-label="'.$t('Neuer Inhalt').'">';
            if($social){
                foreach(['post'=>'Neuer Beitrag','story'=>'Neue Story','reel'=>'Neues Reel','carousel'=>'Neues Karussell']as$kind=>$label){
                    if($kind==='reel'&&!(new \Kulturhus\Native\Communication\Videos($this->db,$this->access,$this->mediaRoot))->installed())continue;
                    $style=$kind==='post'?'btn-solid theme-primary':'btn-outline theme-secondary';
                    $h.='<a class="btn '.$style.'" data-nav data-social-create="'.$kind.'" href="'.$url('compose',['new_kind'=>$kind]).'">'.$t($label).'</a>';
                }
            }else{
                $h.='<a class="btn btn-solid theme-primary" data-nav href="'.$url('compose').'">'.$t('Neue Ausgabe').'</a>';
            }
            $h.='</nav>';
        }
        if($social&&in_array($section,['contents','compose','library','events'],true)){
            $h.='<nav class="edition-tabs edition-formats" aria-label="'.$t('Inhalte').'">';
            $h.=$tab('Eigene Inhalte','contents',in_array($section,['contents','compose'],true));
            $h.=$tab('Plattformbeiträge','library',$section==='library');
            if((new \Kulturhus\Native\Communication\EventDrafts($this->db,$this->access,'social'))->sources())$h.=$tab('Veranstaltungen','events',$section==='events');
            $h.='</nav>';
        }
        return $h.'</div>';
    }
}

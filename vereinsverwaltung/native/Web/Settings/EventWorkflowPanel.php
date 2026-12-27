<?php declare(strict_types=1);
namespace Kulturhus\Native\Web\Settings;

use PDO;
use Kulturhus\Native\Events\Workflow;
use Kulturhus\Native\Shared\Access;
use Kulturhus\Native\Web\Html;

final class EventWorkflowPanel
{
    public static function render(PDO $db, Access $access, string $csrf, ?callable $text=null): string
    {
        $text??=static fn(string $label):string=>$label;
        $access->require('website','manage');
        $state=(new Workflow($db,$access))->get();
        return '<details class="panel" id="event-workflow"><summary>'.Html::e($text('Veranstaltungen & Tickets')).'</summary><form method="post">'
            .Html::hidden('csrf',$csrf).Html::hidden('operation','event-workflow').Html::hidden('version',$state['version'])
            .Html::select('source',$text('Veranstaltungsquelle'),array_map($text,Workflow::SOURCES),$state['source'])
            .Html::select('tickets',$text('Ticketverkauf'),array_map($text,Workflow::TICKETS),$state['tickets'])
            .Html::select('payment',$text('Zahlung für eigene Tickets'),array_map($text,Workflow::PAYMENTS),$state['payment'])
            .'<label class="check"><input class="check" type="checkbox" name="automatic_publication" value="1"'.($state['automatic_publication']?' checked':'').'><span>'.Html::e($text('Übernommene Termine automatisch auf der Website veröffentlichen')).'</span></label>'
            .'<button class="btn btn-solid theme-primary">'.Html::e($text('Veranstaltungsablauf speichern')).'</button></form></details>';
    }
    public static function input(array $post): array
    {
        if(array_key_exists('automatic_publication',$post)&&$post['automatic_publication']!=='1')throw new \DomainException('Veröffentlichungswahl prüfen.');
        return ['source'=>$post['source']??null,'tickets'=>$post['tickets']??null,'payment'=>$post['payment']??null,'automatic_publication'=>array_key_exists('automatic_publication',$post)];
    }
}

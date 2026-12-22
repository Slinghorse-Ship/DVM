<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

/** Explicit routes for page reads, chat badges and the read-only part of commands. */
final class ManagerPage
{
    private const TABS = [
        'help'=>[''], 'appearance'=>[''], 'dashboard'=>[''], 'audit'=>[''],
        'members'=>['','changes','archive'], 'contacts-extra'=>['favourites'], 'members-extra'=>['anniversaries'],
        'portal'=>['own','documents','changes','safety','application','signatures','vouchers','bank','card'],
        'calendar'=>['','gema','history'], 'minutes'=>[''], 'free'=>[''], 'material'=>[''], 'gema'=>[''],
        'documents'=>['','checks','inspections','workflows','activity-reports'],
        'inventory'=>['','where','items','assets','locations','loans'],
        'messages'=>['','inbox'],
        'finance'=>['','bank','receipts','contributions','contribution-mails','inbox','debit','reports',
            'tax','export','outgoing','book-values','donation-collections'],
        'donations'=>['','goods','money'],
        'website'=>['','pages','navigation','news','gallery','events','design','automation','module-settings','technical'],
        'social'=>['','social','design','automation','module-settings'],
        'newsletter'=>['','newsletter','recipients','design','automation','module-settings'],
        'press'=>['','press'],
        'settings'=>['','rates','services','numbers','texts','paper','tax-accounts','booking-keys',
            'sepa','donation-forms','languages','status','extensions','cache','api','system','member-cards'],
    ];

    /** A POST that only computes a preview. Neither approval nor a file
     * request may enter this read-only page transaction. */
    public static function contributionPreview(array $query,array $post,array $files):bool
    {
        return !$files && $query===['view'=>'finance','tab'=>'contribution-mails']
            && ($post['action']??null)==='contribution-run-native'
            && in_array($post['contributionrun_intent']??null,['annual','preview','current'],true)
            && !array_diff(array_keys($post),['action','csrf','data','contributionrun_draft',
                'contributionrun_intent','contributionrun_review','contributionrun_key']);
    }

    /** Only the read-only prelude of these commands uses the viewer join.
     * Their services authorize writes separately inside their own transactions. */
    public static function personalCommand(array $query,array $post,array $files): bool
    {
        return match ($post['action']??null) {
            'appearance-save' => $query===['view'=>'appearance'],
            'save-list','delete-list' => $query===['view'=>'members'],
            'respond','save-event','delete-event' => $query===['view'=>'calendar'],
            'free-create','free-row','free-configure','free-duplicate','free-bulk','free-archive','free-import',
            'free-share','free-export','free-delete','free-import-preview' =>
                $query===['view'=>'free'],
            'save','set-favourite','annual-contribution','membership-start','leave','assign-family','save-family' => is_string($post['id']??null) && $post['id']!==''
                && $query===['view'=>'members','id'=>$post['id']],
            'contribution-run-native' => !$files && $query===['view'=>'finance','tab'=>'contribution-mails']
                && in_array($post['contributionrun_intent']??null,['accept','discard'],true)
                && !array_diff(array_keys($post),['action','csrf','data','contributionrun_draft',
                    'contributionrun_intent','contributionrun_review','contributionrun_key','contributionrun_approved']),
            'cancel-entry' => $query===['view'=>'finance','tab'=>'receipts'],
            'create-account','create-transaction','delete-account' => $query===['view'=>'finance','tab'=>'bank'],
            // Attachments, workflows and inbox actions may require the full directory.
            'create-entry' => $query===['view'=>'finance','tab'=>'receipts'] && !$files
                && !array_diff(array_keys($post),['action','csrf','request_key','kind','description',
                    'counterparty','amount','category','document_date','due_date','position_description',
                    'position_amount','position_sphere','position_account','position_tax']),
            default => false,
        };
    }

    /** These screens need the full identity projection within the page snapshot. */
    public static function directory(array $query,string $method): bool
    {
        if (!in_array($method,['GET','HEAD'],true)) return false;
        if (($query['view']??'')==='settings' && ($query['tab']??'')==='roles') {
            foreach ($query as $value) if (!is_string($value)) return false;
            return !array_diff(array_keys($query),['view','tab','roles_q','roles_page','role_users_q','role_users_page']);
        }
        if (($query['view']??'')==='chat') {
            foreach ($query as $value) if (!is_string($value)) return false;
            if(isset($query['native_item'])&&!preg_match('/^[a-f0-9]{32}$/D',$query['native_item']))return false;
            if(isset($query['chat_before'])&&(!isset($query['native_item'])||!preg_match('/^[1-9][0-9]{0,18}$/D',$query['chat_before'])))return false;
            return !array_diff(array_keys($query),['view','native_item','chat_before','chat_rooms','chat_query','chat_page','chat_filter']);
        }
        ksort($query);
        return $query===['tab'=>'account','view'=>'settings'];
    }

    public static function supports(array $query,string $method): bool
    {
        if (!in_array($method,['GET','HEAD'],true)) return false;
        // The account start view is limited to dashboard, members, finance and calendar.
        if ($query===[]) return true;
        if(isset($query['native_endpoint'])){
            // The background badge counts messages for the authenticated viewer only.
            // Full chat status also contains notifications and keeps its separate path.
            ksort($query);
            return $query===['chat_badge'=>'1','item'=>'','native_endpoint'=>'chat-status'];
        }
        foreach ($query as $value) if (!is_string($value)) return false;
        $view=$query['view']??'';
        $tab=$query['tab']??'';
        if (!in_array($tab,self::TABS[$view]??[],true)) return false;
        $filters=match ($view) {
            'members'=>$tab==='' && in_array($query['list']??'current',['current','all','members','contacts','birthdays'],true)
                ? ['list','page','size','sort','direction','q','kind','status','as_of','saved','dues_year','show_lists'] : [],
            'dashboard'=>['period','setup','dashboard_reviews','dashboard_reviews_query','dashboard_reviews_page'],
            'help'=>['help_topic'],
            'appearance'=>['refresh'],
            'calendar'=>['date','mode','q','new_event','meeting'],
            'messages'=>$tab==='inbox'&&isset(\Kulturhus\Verein\Communication\Mailbox::ACCOUNTS[$query['mailbox_account']??''])
                ? ['mailbox_account'] : [],
            'finance'=>match ($tab) {
                'tax'=>match(true){
                    ($query['tax_entries']??'')==='1'=>['tax_entries','year','q','issue','p'],
                    ($query['tax_review']??'')==='1'=>['tax_review','year','q'],
                    default=>['tax_year','tax_preview'],
                },
                'contributions','receipts'=>['q','page','size','from','to','status','kind','sort','direction','account'],
                'bank'=>['account','assignment','from','to','q','page'],
                default=>[],
            },
            'documents'=>$tab==='activity-reports'?['report_kind']:[],
            'website'=>match($tab) {
                'events'=>['tickets'],
                'news'=>['q','year','status','page'],
                default=>[],
            },
            'social','newsletter'=>['section'],
            'settings'=>$tab==='' && in_array($query['section']??'',['mail','fields','salutations','bank','tax','finance_preferences'],true)
                ? ['section'] : [],
            default=>[],
        };
        return !array_diff(array_keys($query),['view','tab',...$filters]);
    }
}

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

    /** These GET/HEAD pages have no module action, upload or
     * download to dispatch. The caller still checks the page binding and access. */
    public static function summaryRead(array $query,string $method,array $post,array $files):bool
    {
        if($post||$files||!self::supports($query,$method))return false;
        return match($query['view']??''){
            'dashboard'=>true,
            'finance'=>match($query['tab']??''){
                // supports() separates journal filters from the dues review.
                'bank'=>true,
                'inbox'=>!isset($query['invoice_supplier_options']),
                // A receipt may open a session-bound transfer draft.
                'receipts','contributions'=>!isset($query['entry']),
                default=>false,
            },
            'members'=>($query['tab']??'')==='' && ($query['list']??'')!=='birthdays' && !isset($query['saved']),
            default=>false,
        };
    }

    /** Receipt pages prepare payment and reimbursement forms, but have no
     * downloads or unrelated module commands. Keep their PHP session open. */
    public static function receiptRead(array $query,string $method,array $post,array $files):bool
    {
        return !$post && !$files && ($query['view']??'')==='finance' && isset($query['entry'])
            && in_array($query['tab']??'',['receipts','contributions'],true) && self::supports($query,$method);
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
        // Event selection reads personal draft receipts. Like a filtered lookup,
        // its initial page must run outside the shared page transaction.
        if ($view==='social' && ($query['section']??'')==='events') return false;
        if ($view==='finance' && in_array($tab,['receipts','contributions'],true) && isset($query['entry'])) {
            // An exact original can also display the read-only reimbursement
            // member or payment picker. The form validates the term and page number.
            if(!preg_match('/^[a-f0-9]{32}$/D',$query['entry']))return false;
            if($tab==='receipts'){
                unset($query['reimbursement_member_page'],$query['reimbursement_member_search'],
                    $query['reimbursement_payment_page'],$query['reimbursement_payment_search']);
            }
            unset($query['entry']);
        }
        if ($view==='finance' && $tab==='bank' && ($query['dues_review']??null)==='1') {
            return !array_diff(array_keys($query),['view','tab','dues_review','account','dues_filter',
                'dues_search','dues_all','dues_page','dues_choose','dues_form']);
        }
        if ($view==='finance' && $tab==='bank' && isset($query['transaction'])) {
            // Displaying an existing draft or tag is a read. Capturing,
            // comparing and saving these values always goes through POST.
            foreach (['transaction','match_draft','payment_tag','tag_receipt'] as $field) {
                if (isset($query[$field]) && !preg_match('/^[a-f0-9]{32}$/D',$query[$field])) return false;
            }
            if (isset($query['dues_panel']) && !in_array($query['dues_panel'],['current','former'],true)) return false;
            if (isset($query['partial_panel']) && $query['partial_panel']!=='1') return false;
            if (isset($query['tag_history'])) {
                if (!in_array($query['tag_history'],['transaction','catalogue'],true)
                    || ($query['tag_history']==='catalogue' && !isset($query['payment_tag']))) return false;
                if (isset($query['tag_until']) && !preg_match('/\A[1-9][0-9]{0,9}\z/D',$query['tag_until'])) return false;
                unset($query['tag_history'],$query['tag_until']);
            }
            unset($query['match_draft'],$query['payment_tag'],$query['tag_receipt'],$query['dues_panel'],$query['partial_panel']);
            unset($query['transaction'],$query['match_q'],$query['match_page'],$query['own_q'],
                $query['own_page'],$query['own_account'],$query['excess_q'],$query['excess_page'],
                $query['excess_history_page']);
        }
        if ($view==='finance' && $tab==='inbox' && ($query['invoice_supplier_options']??null)==='1') {
            return !array_diff(array_keys($query),['view','tab','invoice_supplier_options','q','page','selected','exact']);
        }
        if ($tab==='changes' && in_array($view,['members','portal'],true)) {
            // The form still validates every value and the service rechecks the viewer.
            $filters=['view','tab','change','state','q','page'];
            if($view==='portal')array_push($filters,'submitted_request','compose');
            return !array_diff(array_keys($query),$filters);
        }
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
                'contributions','receipts'=>['q','page','size','per_page','from','to','status','kind','sort','order','direction','account'],
                'bank'=>['account','assignment','from','to','q','page','cash_page',
                    'bank_page','bank_q','bank_from','bank_to','bank_direction','bank_amount'],
                'inbox'=>['inbox_doc','status','inbox_q','inbox_year','inbox_page'],
                default=>[],
            },
            'documents'=>match($tab) {
                'activity-reports'=>['report_kind'],
                'checks'=>['check','new_check','q','state','attention','check_category','check_page',
                    'check_receipt','check_receipts','check_receipts_page'],
                default=>[],
            },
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

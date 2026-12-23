<?php declare(strict_types=1);
namespace Kulturhus\Verein;

/**
 * The manager has file and command dispatchers before the page router. Bind
 * the original destination once. Never infer the command from the visible tab.
 * Each fresh actor read still applies the current version of the role.
 */
final class MenuRequest
{
    private static ?array $context=null;
    private const FILES=[
        'portal:chat'=>['chat_updates','chat_file'],
        'organisation:workflows'=>['wf_export','wf_attachment'],
        'portal:minutes'=>['minute_file'],'portal:calendar'=>['calendar_print'],
        'people:applications'=>['admission_file'],'organisation:inventory'=>['inventory_asset'],
        'finance:bank'=>['bank_import','import_original','import_correction','transfer_original','transfer_xml','transfer_order_xml','source_transaction','new_account','new_transaction','edit_account','fints'],
        'finance:debit'=>['sepa_original','sepa_xml','sepa_order_xml'],
        'finance:inbox'=>['invoice_mail_original','invoice_mail_only_original','invoice_supplier_options','invoice_recognition','inbox_doc'],
        'finance:outgoing'=>['outgoing_einvoice','reminder_original','reminder_preview_pdf','reminder_preview_eml','reminder_decision_original'],
        'finance:donation-forms'=>['donation_original','cover_original','cover_preview_pdf','cover_preview_eml'],
        'finance:donation-collections'=>['donation_overview','annual_draft'],
        'tax:annual'=>['tax_filing_download','balance_pdf','balance_period_download','tax_filings'],
    ];

    private static function command(string $action,array $post,string $route):?string
    {
        return match(true){
            $action==='finance-tax-native'=>'tax:profile',
            $action==='save-tax-account'=>'tax:accounts',
            str_starts_with($action,'tax-'),str_starts_with($action,'balance-')=>'tax:annual',
            $action==='finance-bank-native'=>'finance:bank-settings',
            $action==='finance-preferences-native'=>'finance:finance_preferences',
            $action==='numbering-native'=>'finance:numbers',
            $action==='tariff-native'=> $route==='finance:services'?$route:'finance:rates',
            $action==='settings-save'=>MenuRights::key(MenuRights::setting(is_string($post['section']??null)?$post['section']:'')),
            str_starts_with($action,'sepa-'),str_starts_with($action,'debit-')=>'finance:debit',
            str_starts_with($action,'contribution-mail'),$action==='contribution-delivery-native'=>'finance:contribution-mails',
            str_starts_with($action,'contribution-'),$action==='annual-contribution'=>'finance:contributions',
            str_starts_with($action,'donation-collection-'),str_starts_with($action,'donation-waiver-')=>'finance:donation-collections',
            str_starts_with($action,'donation-contact')=>'finance:money',
            str_starts_with($action,'donation-')=>'finance:donation-forms',
            str_starts_with($action,'goods-'),$action==='create-goods'=>'finance:goods',
            str_starts_with($action,'outgoing-'),str_starts_with($action,'invoice-reminder-')=>'finance:outgoing',
            str_starts_with($action,'invoice-inbox-'),str_starts_with($action,'invoice-mail-'),$action==='einvoice-validate'=>'finance:inbox',
            $action==='create-entry'=>($post['inbox_guided']??'')==='1'?'finance:inbox':match($post['kind']??''){
                'donation'=>'finance:money','contribution'=>'finance:contributions',default=>'finance:receipts'},
            in_array($action,['cancel-entry','update-positions','position-edit-browse'],true)=>'finance:receipts',
            str_starts_with($action,'asset-')=>'finance:book-values',
            str_starts_with($action,'datev-'),in_array($action,['finance-bundle','finance-export'],true)=>'finance:export',
            preg_match('/^(fints|paypal|enable|bank|transfer|internal|excess|reimbursement|return|reverse|revoke|payment|statement|finance-account|quick)-/D',$action)===1,
            in_array($action,['create-account','delete-account','create-transaction','record-payment','allocate','release-allocation','settle-cash','close-cashbook','cash-export','auto-match','confirm-transfer-execution','link-return-order','assign-annual-payment','finance-match-discard'],true)=>'finance:bank',
            str_starts_with($action,'chat-')=>'portal:chat',
            str_starts_with($action,'minutes-')=>'portal:minutes',
            str_starts_with($action,'free-')=>'organisation:lists',
            str_starts_with($action,'gema-'),in_array($action,['save-gema','save-gema-check'],true)=>'organisation:gema',
            str_starts_with($action,'activity-report-')=>'organisation:activity-reports',
            str_starts_with($action,'document-workflow-')=>'organisation:workflows',
            str_starts_with($action,'document-')&&($post['return_context']??'')!=='invoice-inbox'=>'organisation:documents',
            str_starts_with($action,'series-'),str_starts_with($action,'calendar-'),in_array($action,['save-event','delete-event','respond','send-event-mail','create-event-print'],true)=>'portal:calendar',
            $action==='save-anniversary-rules'=>'people:occasions',
            str_starts_with($action,'member-import-'),str_starts_with($action,'member-excel-'),
            in_array($action,['join','leave','membership-start','save-family','assign-family'],true)=>'people:members',
            in_array($action,['save','save-list','delete-list','delete-contact','restore-contact'],true)=>$route==='people:contacts'?$route:'people:members',
            str_starts_with($action,'admission-'),str_ends_with($action,'-application'),$action==='save-application-settings'=>'people:applications',
            str_starts_with($action,'language-')=>'settings:languages',
            $action==='paper-settings-native'=>'settings:paper',
            $action==='text-settings-native'=>'settings:texts',
            str_starts_with($action,'api-token-')=>'settings:api',
            str_starts_with($action,'system-status-')=>'settings:status',
            default=>null,
        };
    }

    public static function bind(string $actor,array $query,array $post,string $method):void
    {
        // Keep identifiers only, never retain form bodies or uploaded documents.
        if(isset($query['id'])||isset($query['new']))$query['view']='members';
        $route=MenuRights::key($query);
        $write=!in_array($method,['GET','HEAD'],true);
        $targets=[$route];
        if($write&&is_string($post['action']??null)){
            $target=self::command($post['action'],$post,$route);
            if($target!==null)$targets[]=$target;
        }
        foreach(self::FILES as $key=>$fields)if(array_intersect($fields,array_keys($query)))$targets[]=$key;
        if(($query['download']??null)==='finance-report-xlsx')$targets[]='finance:reports';
        if(isset($query['entry'])&&!in_array($route,['finance:money','finance:contributions'],true))$targets[]='finance:receipts';
        if(isset($query['tax_entries'],$query['tax_review']))$targets[]='tax:review';
        if(isset($post['target_transaction'])&&$post['target_transaction']!=='')$targets[]='finance:bank';
        self::$context=[$actor,array_unique($targets),$write];
    }

    public static function allowed(array $actor):bool
    {
        if(empty($actor['menu_limits'])||!self::$context||self::$context[0]!==$actor['id'])return true;
        [, $keys,$write]=self::$context;
        foreach($keys as $key){
            $level=$actor['menu_limits'][$key]??'write';
            if($level==='none'||($write&&$level==='read'))return false;
        }
        return true;
    }

    /** Outside a specific workspace (including dashboard and generic exports),
     * use only the access common to all its pages. */
    public static function scope(array $actor):array
    {
        $targets=self::$context&&self::$context[0]===$actor['id']?self::$context[1]:[];
        $limits=$actor['menu_limits'];
        foreach(['finance_access'=>['finance','tax'],'members_access'=>['people']] as $field=>$groups){
            $keys=[];
            foreach($groups as $group)$keys+=MenuRights::GROUPS[$group][1];
            unset($keys['people:applications']);
            $restricted=array_intersect_key($limits,$keys);
            if(!$restricted)continue;
            $matched=array_intersect($targets,array_keys($keys));
            foreach($matched?:array_keys($restricted) as $key)$actor[$field]=MenuRights::cap($actor[$field],$limits[$key]??'write');
        }
        foreach(['inventory_access'=>'organisation:inventory','loans_access'=>'organisation:loans','minutes_access'=>'portal:minutes','documents_access'=>'organisation:documents'] as $field=>$key){
            if(isset($limits[$key]))$actor[$field]=MenuRights::cap($actor[$field],$limits[$key]);
        }
        return $actor;
    }
}

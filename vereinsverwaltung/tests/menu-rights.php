<?php declare(strict_types=1);
require __DIR__.'/manager-navigation.php';

use Kulturhus\Verein\{ClubChat,Finance,FinanceNavigation,ManagerNavigation,MenuRequest,MenuRights,Permissions,RoleCatalogue,WorkspaceAccess};
use Kulturhus\Verein\Settings\{RoleDraft,RoleInput};

$catalogue=new RoleCatalogue($db,'admin');
$data=RoleDraft::role($catalogue->role($role))['data'];
$access=new WorkspaceAccess($db,'reader');
$finance=new Finance($db,'reader');
$groupIds=static function(WorkspaceAccess $access):array{
    $items=[];
    foreach(ManagerNavigation::groups($access) as $group)$items[$group['id']]=array_column($group['items'],'id');
    return $items;
};
$groups=$groupIds($access);
check(in_array('portal:chat',$groups['portal'],true)&&!in_array('portal:chat',$groups['communication']??[],true),'chat belongs to the member portal');
check(!isset($groups['tax'])&&count(array_filter($groups['finance'],static fn($k)=>str_starts_with($k,'tax:')))===6&&$finance->canRead()&&!$finance->canWrite(),'existing reader retains all tax pages with no write');
foreach(FinanceNavigation::groups() as $group)foreach($group['children'] as $item)
    check(isset(MenuRights::GROUPS['finance'][1][MenuRights::key($item['route'])]),'finance route in role catalogue '.$item['label']);
$blocked=$data;
unset($blocked['menu_levels']['finance:bank']);
try{RoleInput::capture('role-save',['id'=>$role,'version'=>'1','data'=>$blocked]);throw new RuntimeException('partial permissions accepted');}
catch(DomainException $ex){check($ex->getCode()===422,'partial form rejected');}
$data['finance_access']='write';
foreach(['finance','tax'] as $group)foreach(MenuRights::GROUPS[$group][1] as $key=>$label)$data['menu_levels'][$key]='none';
$data['menu_levels']['finance:inbox']='inherit';
$data['menu_levels']['tax:review']='read';
$data['menu_levels']['portal:chat']='read';
$settings->saveRole($role,1,$data);
$stored=RoleDraft::role($catalogue->role($role));
check($stored['data']['menu_levels']===$data['menu_levels'],'role round trip retains all overrides');
$groups=$groupIds($access);
check($groups['finance']===['finance:inbox','tax:review'],'menu contains only permitted finance and tax children');
$visible=FinanceNavigation::visible($access);
check(array_column($visible,'id')===['inbox'],'finance subnavigation applies the same limits');
foreach(ManagerNavigation::search($access) as $item){
    $key=MenuRights::key($item['route']);
    if(($data['menu_levels'][$key]??'')==='none')throw new RuntimeException('hidden page searchable '.$key);
}
$bank=['view'=>'finance','tab'=>'bank'];
$inbox=['view'=>'finance','tab'=>'inbox'];
$tax=['view'=>'finance','tab'=>'tax','tax_review'=>'1'];
check(!$access->allows($bank)&&!$access->allows(['view'=>'settings','section'=>'tax'])&&$access->allows($tax),'direct pages enforce menu limits including tax settings');
$request=static function(array $query,array $post=[])use($db):bool{
    MenuRequest::bind('reader',$query,$post,$post?'POST':'GET');
    return MenuRequest::allowed(Permissions::roleActor($db,'reader'));
};
check($request($inbox)&&$finance->canWrite(),'invoice inbox remains writable');
try{$finance->createAccount('Synthetic','cash','0,00','2020-01-01');throw new RuntimeException('unrelated bank write');}
catch(DomainException $ex){check($ex->getCode()===403,'finance service checks bank authorization even on writable invoice route');}
check(!$request($inbox,['action'=>'create-account'])&&!$finance->canRead(),'bank command not granted by unrelated open page');
check(!$request($inbox+['balance_pdf'=>'test'])&&!$finance->canRead(),'early download follows owned menu permission');
check($request($tax)&&$finance->canRead()&&!$finance->canWrite(),'read-only tax review caps the finance service');
check(!$request($tax,['action'=>'tax-filing-save']),'read-only tax area refuses mutations');
check($request(['view'=>'dashboard'])&&!$finance->canRead(),'no unrelated finance summary on the dashboard');
check(!$request(['view'=>'chat'],['action'=>'chat-create']),'chat read-only command refused');
try{(new ClubChat($db,'reader'))->create('Synthetic',[]);throw new RuntimeException('read-only chat created');}
catch(DomainException $ex){check($ex->getMessage()==='Kein Chat-Zugriff.','chat service checks writing independently');}
$legacy=$data;unset($legacy['menu_levels']);
$settings->saveRole($role,2,$legacy);
check(!$access->allows($bank),'old client cannot silently clear menu exceptions');
$data['menu_levels']['portal:chat']='none';
$data['menu_levels']['finance:inbox']='none';
$settings->saveRole($role,3,$data);
check(!$request($inbox)&&!$request(['chat_updates'=>'1'])&&!$access->allows(['view'=>'chat']),'active account loses access on next request');
check($groupIds($access)['finance']===['tax:review'],'finance retains the permitted audit page');
$data['menu_levels']['tax:review']='none';
$settings->saveRole($role,4,$data);
check(!isset($groupIds($access)['finance']),'empty finance group disappears');
check((new WorkspaceAccess($db,'admin'))->allows($bank),'account limits do not change another account');
require_once __DIR__.'/../src/Web/View.php';
foreach([1,2,3,20000] as $last)foreach(array_unique([1,min(2,$last),$last]) as $number){
    $html=managerPageButtons(['page'=>$number,'pages'=>$last],'roles_page','Rollen');
    $htmlIsEmpty=$html==='';
    check(($last===1)===$htmlIsEmpty,'no paging controls for a single page');
    if($htmlIsEmpty)continue;
    check(str_contains($html,'aria-current="page">'.$number.'</strong>')&&!str_contains($html,'<input'),'current page indicated without editable page numbers');
    preg_match_all('/data-page-number="(\d+)"/',$html,$matches);
    check(count($matches[1])<=6&&min($matches[1])>=1&&max($matches[1])<=$last,'bounded navigation contains only reachable pages');
    foreach([1,$number-1,$number+1,$last] as $target)if($target!==$number&&$target>=1&&$target<=$last)
        check(in_array((string)$target,$matches[1],true),'available first, previous, next and last pages stay reachable');
}
$choice=managerPageSelect('draft_page','17',1000000);
check(str_contains($choice,' data-select-native'),'page choice stays a native selector regardless of label and option count');
check(substr_count($choice,'<option')<27&&str_contains($choice,'value="17" selected')&&str_contains($choice,'value="1000000"'),'large draft catalogues have bounded selectable pages');
echo "$n menu and role checks passed\n";

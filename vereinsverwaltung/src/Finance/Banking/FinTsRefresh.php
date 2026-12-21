<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Continue only an explicit refresh on the exact mapping and dialog version originally selected. */
final class FinTsRefresh
{
    public static function advance(array &$session,string $command,array $post,array $state,int $version,string $account,Finance $finance,BankImport $imports,FinTsDialog $dialog):array
    {
        $prior=$session['fints_refresh']??null;
        unset($session['fints_refresh']);
        if($account===''||!empty($post['payment_order'])||!empty($post['payment_kind'])||!empty($state['payment_order'])||in_array($state['task']??'',['transfer','direct-debit'],true))return $state;
        if($command==='fints-start-saved'&&($post['refresh_account']??null)===$account){
            $prior=['account'=>$account,'request'=>bin2hex(random_bytes(16)),'actor'=>$session['actor'],'expires'=>time()+900];
        }elseif(!in_array($command,['fints-select','fints-continue'],true)||($prior['actor']??null)!==$session['actor']||
            ($prior['version']??null)!==$version||($prior['account']??null)!==$account||($prior['expires']??0)<time())return $state;
        $finance->requireActiveAccount($account);
        if(!(int)$finance->accountSettings($account)['fints_read'])throw new DomainException('FinTS-Lesen ist für dieses Konto gesperrt.');
        $maps=array_values(array_filter($imports->mappings(),static fn($m)=>$m['account_id']===$account&&$m['provider']==='fints'&&$m['environment']==='PRODUCTION'));
        if(count($maps)!==1||isset($prior['mapping'])&&$prior['mapping']!==$maps[0]['id'])throw new DomainException('Bankverknüpfung nicht eindeutig. Konto bitte manuell prüfen.');
        $prior['mapping']=$maps[0]['id'];
        $matches=static fn($bank)=>!empty($bank['iban'])&&hash_equals($maps[0]['identity_hash'],BankImport::identity($bank));
        if($state['phase']==='accounts'){
            $choices=array_values(array_filter($state['accounts'],$matches));
            if(count($choices)!==1)throw new DomainException('Die Bank hat das verknüpfte Konto nicht eindeutig bestätigt.');
            $today=Finance::today();
            $state=$dialog->act('statement',['uid'=>$choices[0]['uid'],'from'=>(new \DateTimeImmutable($today))->modify('-89 days')->format('Y-m-d'),'to'=>$today],(int)$state['version']);
        }
        if($state['phase']==='ready'){
            if(!$matches($state['selected']??[]))throw new DomainException('Bankkonto hat sich geändert. Keine Übernahme.');
            $run=$dialog->import($account,(int)$state['version'],$prior['request']);
            $state['refresh_complete']=$run;
        }elseif(in_array($state['phase'],['select','medium','tan','decoupled','poll'],true)){
            $prior['version']=(int)$state['version'];
            $session['fints_refresh']=$prior;
        }
        return $state;
    }
}

<?php declare(strict_types=1);
namespace Kulturhus\Verein\Communication;
use DomainException;
use Kulturhus\Verein\BoardAccess;
use Kulturhus\Native\Web\Html;
use Kulturhus\Native\Delivery\DeliveryNotStarted;
use Kulturhus\Native\Language\MailboxMessages;
/** Private ordinary forms. Originals and command metadata remain bound to the opened context. */
final class MailboxPage
{
 private Mailbox $mailbox;
 private array $sourceQuery=[];
 private bool $blocked=false;
 public function __construct(private \PDO $db,private string $actor,private string $csrf,?Mailbox $mailbox=null,private array $messages=[]){$this->mailbox=$mailbox??new Mailbox($db,$actor,mailbox:Mailbox::selection($_GET));}
 private function t(string $source,array $values=[]):string{return MailboxMessages::text($source,$this->messages,$values);}
 private static function text(array $input,string $key,string $default='',int $limit=80000):string{return MailboxForm::text(array_key_exists($key,$input)?$input[$key]:$default,$limit,$key==='reply_text');}
 private static function version(array $input,string $key):int{return MailboxForm::version($input[$key]??null);}
 private static function context(array $input):array
 {
  $q=MailboxForm::query(['view'=>'messages','tab'=>'inbox']+array_intersect_key($input,array_flip(['mailbox_account','mailbox_state','mailbox_assigned','mailbox_page','mailbox_q'])));
  return['mailbox_account'=>$q['mailbox_account'],'mailbox_state'=>$q['mailbox_state'],'mailbox_assigned'=>$q['mailbox_assigned'],'mailbox_page'=>Mailbox::page($q['mailbox_page']),'mailbox_q'=>$q['mailbox_q']];
 }
 public function action(#[\SensitiveParameter] array $post,?array $query=null):array
 {
  if(!is_string($post['csrf']??null)||!hash_equals($this->csrf,$post['csrf']))throw new DomainException('Formular abgelaufen. Bitte Seite neu laden.',403);
  $source=MailboxForm::command($query,$post);BoardAccess::require($this->db,$this->actor);
  if(($source['mail']??'')!==''){
   $selected=$this->mailbox->get($source['mail']);
   if(isset($source['reply'])&&$this->mailbox->reply($source['reply'])['message_id']!==$selected['id'])throw new DomainException('Antwort gehört zu einer anderen Nachricht.',409);
  }
  if($this->mailbox->selected()!==$source['mailbox_account'])throw new DomainException('Postfachformular gehört nicht zur ursprünglichen Auswahl.',409);$context=self::context($post);$operation=$post['action'];$id=$query!==null?($source['mail']??''):self::text($post,'mail','',32);
  if($operation==='mailbox-compose'){
   $this->mailbox->composeNew($post['compose_id'],(int)$post['compose_version'],$post['compose_to'],$post['compose_subject'],$post['compose_text']);
   return $context+['notice'=>'Die neue E-Mail wurde vom Mailserver angenommen.'];
  }
  if($operation==='mailbox-settings'){
   if(!BoardAccess::superuser($this->db,$this->actor))throw new DomainException('Postfachkonfiguration benötigt aktuelle Superuserrechte.',403);
   $this->mailbox->saveSettings($post['mailbox'],self::version($post,'mailbox_version'));return$context+['mailbox_settings'=>'1','notice'=>$this->t('Postfach gespeichert.')];
  }
  if($operation==='mailbox-fetch'){$result=$this->mailbox->fetch();return$context+['mail'=>$id,'notice'=>$this->t('{new} neue Nachrichten übernommen; {existing} unveränderte Originale bereits vorhanden.',$result)];}

  $id=$post['mail'];
  if(in_array($operation,['mailbox-spam','mailbox-release'],true)){
   $spam=$operation==='mailbox-spam';
   $this->mailbox->feedback($id,self::version($post,'mail_version'),$spam);
   return array_replace($context,['mailbox_page'=>'1','notice'=>$this->t($spam?'Nachricht in Spam verschoben.':'Nachricht freigegeben. Du findest sie im Posteingang.')]);
  }
  if(in_array($operation,['mailbox-trash','mailbox-restore'],true)){$original=$this->mailbox->get($id);if($operation==='mailbox-restore'&&$original['state']!=='trashed')throw new MailboxConflict('Die Nachricht ist nicht mehr im Papierkorb. Aktuellen Stand öffnen.');$this->mailbox->change($id,self::version($post,'mail_version'),$original['assigned_to']??'',$operation==='mailbox-trash'?'trashed':'active');return$context+['mail'=>$id,'notice'=>$this->t($operation==='mailbox-trash'?'Mail in den Papierkorb verschoben.':'Mail wiederhergestellt.')];}
  if($operation==='mailbox-change'){$this->mailbox->change($id,self::version($post,'mail_version'),$post['assigned_to'],$post['message_state']);return$context+['mail'=>$id,'notice'=>$this->t('Zuständigkeit und Ablage gespeichert.')];}
  if(in_array($operation,['mailbox-reply-save','mailbox-reply-save-send'],true)){
   $reply=$this->mailbox->saveReply($id,$post['reply_id'],self::version($post,'reply_version'),$post['reply_text'],$post['reply_html']??null);
   if($operation==='mailbox-reply-save-send'){
    try{$reply=$this->mailbox->send($reply['id'],(int)$reply['version'],true);}catch(DeliveryNotStarted $error){throw new DomainException(DeliveryNotStarted::LABELS[$error->stage].' · Die Antwort bleibt gespeichert.',422,$error);}
    return$context+['mail'=>$id,'reply'=>$reply['id'],'notice'=>$this->replyState($reply['state'])];
   }
   return$context+['mail'=>$id,'reply'=>$reply['id'],'notice'=>$this->t('Antwort gespeichert. Die genaue Fassung vor dem Senden prüfen.')];
  }
  $reply=$this->mailbox->reply($post['reply_id']);if($reply['message_id']!==$id)throw new DomainException('Antwort gehört zu einer anderen Nachricht.',409);
  try{$reply=$this->mailbox->send($reply['id'],self::version($post,'reply_version'),($post['confirm_send']??null)==='1');}
  catch(DeliveryNotStarted $error){throw new DomainException(DeliveryNotStarted::LABELS[$error->stage].' · Die Antwort bleibt gespeichert.',422,$error);}
  return$context+['mail'=>$id,'reply'=>$reply['id'],'notice'=>$this->replyState($reply['state'])];
 }
 private static function url(array $query):string{return'?'.http_build_query(['view'=>'messages','tab'=>'inbox']+$query,'','&',PHP_QUERY_RFC3986);}
 private static function settingsUrl(string $account,bool $anchor=true):string
 {
  return '?'.http_build_query(['view'=>'settings','section'=>'mail','mailbox_account'=>$account],'','&',PHP_QUERY_RFC3986).($anchor?'#mailbox-settings':'');
 }
 public function settingsPanel(#[\SensitiveParameter] array $post=[],bool $open=false):string
 {
  if(!BoardAccess::superuser($this->db,$this->actor))return '';
  $account=$this->mailbox->selected();$context=self::context(['mailbox_account'=>$account]);$e=Html::e(...);
  $settings=$this->mailbox->settings();$data=$settings['data'];
  $h='<details id="mailbox-settings" class="card"'.(($open||$post!==[])?' open':'').'><summary>'.$e($this->t('Postfach einrichten')).'</summary><nav aria-label="'.$e($this->t('Gemeinsame Postfächer')).'">';
  foreach(Mailbox::ACCOUNTS as$key=>$label){
   $h.='<a class="btn '.($account===$key?'btn-solid theme-primary" aria-current="page':'btn-outline theme-secondary').'" href="'.$e(self::settingsUrl($key)).'">'.$e($this->t($label)).'</a> ';
  }
  $h.='</nav><h3>'.$e($this->t(Mailbox::ACCOUNTS[$account])).'</h3>';
  if($post!==[]){
   try{
    MailboxForm::command(['view'=>'messages','tab'=>'inbox','mailbox_account'=>$account],$post);
    if(($post['action']??null)!=='mailbox-settings'||!is_string($post['csrf']??null)||!hash_equals($this->csrf,$post['csrf']))$post=[];
   }catch(DomainException){return $h.$this->originalPanel([],$post).'</details>';}
  }
   if(($post['action']??null)==='mailbox-settings'){
    foreach(['email','imap_host','imap_user','folder','since']as$key)$data[$key]=$post['mailbox'][$key];
    $data['enabled']=($post['mailbox']['enabled']??null)==='1';$settings['version']=self::version($post,'mailbox_version');
   }
   $h.=$this->form('mailbox-settings',['mailbox_version'=>$settings['version']],$context).'<label class="general-settings-check"><input class="check" type="checkbox" name="mailbox[enabled]" value="1"'.($data['enabled']?' checked':'').'> '.$e($this->t('Empfang einschalten')).'</label><div class="form-grid">';
   foreach(['email'=>'Postfachadresse','imap_host'=>'IMAP-Server · TLS 993','imap_user'=>'Postfach-Benutzername','folder'=>'Postfachordner','since'=>'Nachrichten abrufen ab']as$key=>$label){
    $type=$key==='email'?'email':($key==='since'?'date':'text');
    if($key==='since'&&$post!==[]){$day=\DateTimeImmutable::createFromFormat('!Y-m-d',$data[$key]);if(!$day||$day->format('Y-m-d')!==$data[$key])$type='text';}
    $h.=Html::input('mailbox['.$key.']',$this->t($label),$data[$key],$type,'maxlength="254"');
   }
   // A same-page fragment only scrolls. Reload the persisted account with a fresh GET.
   $h.='<label>'.$e($this->t('Postfachpasswort')).'<input class="form-control" name="mailbox[imap_password]" type="password" autocomplete="new-password" maxlength="1000" value=""><small>'.$e($this->t($settings['password_set']?'Gespeichert · leer lassen zum Behalten':'Noch nicht gespeichert')).'</small></label></div><label class="general-settings-check"><input class="check" type="checkbox" name="mailbox[clear_password]" value="1"'.((($post['mailbox']['clear_password']??null)==='1')?' checked':'').'> '.$e($this->t('Gespeichertes Passwort entfernen')).'</label><p>'.$e($this->t('Antworten verwenden das zugeordnete Versandpostfach. Dessen Absender muss dieser Postfachadresse entsprechen.')).'</p><p>'.$e($this->t($settings['imap_available']?'IMAP-Erweiterung verfügbar.':'Für den Empfang muss die IMAP-Erweiterung auf dem Server eingerichtet sein.')).'</p><p>'.$e($this->t('Bis zu 25 E-Mails und 40 MB je Abruf, höchstens 40 MB je Nachricht.')).'</p><button class="btn btn-solid theme-primary">'.$e($this->t('Postfach speichern')).'</button></form><p><a href="'.$e(self::settingsUrl($account,false)).'">'.$e($this->t('Gespeicherten Postfachzugang öffnen')).'</a></p></details>';
  return $h;
 }
 private function form(string $action,array $values,array $context):string
 {
  $target=$action==='mailbox-settings'?self::settingsUrl($this->mailbox->selected()):self::url($this->sourceQuery);
  $h='<form method="post" action="'.Html::e($target).'">'.Html::hidden('csrf',$this->csrf).Html::hidden('action',$action);
  foreach($values+$context as$key=>$value)$h.=Html::hidden($key,(string)$value);return$h;
 }
 private function stamp(string $value):string
 {
  try{return(new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');}catch(\Throwable){return$this->t('Zeitpunkt nicht verfügbar');}
 }
 private function replyState(string $state):string{return$this->t(['draft'=>'Entwurf','blocked'=>'Nicht gesendet','sending'=>'Wird gesendet','uncertain'=>'','accepted'=>'Gesendet'][$state]??'');}
 private function incoming(array $message,array $context,bool $enabled):string
 {
  $e=Html::e(...);$id=$message['id'];$envelope=$message['envelope'];$selected=['mail'=>$id]+$context;
  // Older encrypted envelopes can predate support for large, embedded pictures.
  if(!$envelope['readable']&&in_array($message['state'],['active','archived','trashed'],true)){
   try{$envelope=\Kulturhus\Native\Communication\Mail\Mime::mailbox($this->mailbox->original($id))+$envelope;}catch(DomainException){}
  }
  $h='<article class="mailbox-bubble mailbox-incoming" data-mailbox-message data-mailbox-message-id="'.$e($id).'"><p class="mailbox-meta"><strong>'.$e($envelope['from']).'</strong> · '.$e($this->t('Empfangen')).' · '.$e($this->stamp($message['received_at'])).'</p><iframe class="mailbox-html-message" data-mailbox-html name="mailbox-html-'.$e($id).'" title="'.$e($this->t('E-Mail in HTML-Ansicht')).'" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" src="'.$e(self::url(['mailbox_html'=>$id]+$selected)).'"></iframe><details class="mx-original"><summary>Bilder und Textansicht</summary><p class="mailbox-image-choice"><a href="'.$e(self::url(['mailbox_html'=>$id,'mailbox_images'=>'1']+$selected)).'" target="mailbox-html-'.$e($id).'">'.$e($this->t('Externe Bilder anzeigen')).'</a></p><details><summary>'.$e($this->t('Textversion anzeigen')).'</summary><div class="mailbox-original-text">'.$e($envelope['readable']?$envelope['text']:$this->t('Der Mailtext kann hier nicht vollständig angezeigt werden. Bitte das vollständige Original öffnen.')).'</div></details></details>';
  try{$files=$this->mailbox->attachments($id);}catch(DomainException){$files=[];}
  if($files){$h.='<section class="mailbox-attachments" aria-label="'.$e($this->t('Anhänge')).'"><h3>'.$e($this->t('Anhänge')).'</h3><ul>';foreach($files as$file){$download=self::url(['mailbox_attachment'=>(string)$file['part']]+$selected);$h.='<li><a class="mailbox-attachment-download" download="'.$e($file['name']).'" href="'.$e($download).'">'.$e($file['name']).'</a><span class="mailbox-meta">'.number_format($file['size']/1024,1,',','.').' KB</span>';if($file['preview']!==''&&!$file['embedded'])$h.='<img class="mailbox-attachment-preview" loading="lazy" src="'.$e(self::url(['mailbox_inline'=>'1','mailbox_attachment'=>(string)$file['part']]+$selected)).'" alt="'.$e($file['name']).'">';$h.='</li>';}$h.='</ul></section>';}
  if($enabled&&in_array($message['state'],['active','archived'],true)&&$envelope['reply_to']!=='')$h.='<p class="mx-respond"><a class="btn btn-outline theme-secondary" href="'.($id===($this->sourceQuery['mail']??'')?'':$e(self::url($selected))).'#mailbox-reply">'.$e($this->t('Auf diese Mail antworten')).'</a></p>';
  return $h.'<p class="mx-download"><a download="nachricht-original.eml" href="'.$e(self::url(['mailbox_original'=>$id]+$selected)).'">'.$e($this->t('Original mit Anhängen herunterladen (.eml)')).'</a></p></article>';
 }
 private function pages(array $page,string $field,array $context):string
 {
  if($page['pages']<=1)return'';$e=Html::e(...);$h='<nav aria-label="'.$e($this->t('Weitere Postfacheinträge')).'">';
  foreach([-1=>'Zurück',1=>'Weiter']as$direction=>$label){$next=$page['page']+$direction;if($next>=1&&$next<=$page['pages'])$h.='<a class="btn btn-outline theme-secondary" href="'.$e(self::url([$field=>$next]+$context)).'">'.$e($this->t($label)).'</a> ';}
  $h.='<form method="get">'.Html::hidden('view','messages').Html::hidden('tab','inbox');foreach($context as$key=>$value)if($key!==$field)$h.=Html::hidden($key,(string)$value);
  return$h.Html::input($field,$this->t('Seite'),(string)$page['page'],'number','min="1" max="'.$page['pages'].'" required').'<button class="btn btn-outline theme-secondary">'.$e($this->t('Seite öffnen')).'</button></form></nav>';
 }
 private function originalPanel(array $query,#[\SensitiveParameter] array $post,bool $open=false):string
 {
  // Keep rejected context for diagnostics without putting technical metadata into the workflow.
  $json=str_replace(['<','>','&'],['\\u003c','\\u003e','\\u0026'],MailboxForm::originals($query,$post));$out='<script type="application/json" data-mailbox-preserved-input>'.$json.'</script>';
  if(in_array($post['action']??null,['mailbox-reply-save','mailbox-reply-save-send'],true)&&is_string($post['reply_text']??null))$out.='<label class="mailbox-failed-reply">'.Html::e($this->t('Dein Antworttext')).'<textarea class="form-control" rows="5" readonly>'.Html::e($post['reply_text']).'</textarea></label>';
  return$out;
 }
 private function reviewLink(array $query,#[\SensitiveParameter] array $post=[]):string
 {
  $mail=$query['mail']??null;
  if(!is_string($mail)||!preg_match('/\A[a-f0-9]{32}\z/D',$mail))return'<a class="btn btn-outline" href="'.Html::e(self::url([])).'">'.Html::e($this->t('Postfach öffnen')).'</a>';
  $target=['mail'=>$mail];$reply=$query['reply']??($post['reply_id']??null);
  if(is_string($reply)&&preg_match('/\A[a-f0-9]{32}\z/D',$reply)&&(!isset($post['mail'])||$post['mail']===$mail))$target['reply']=$reply;
  return'<a class="btn btn-outline" href="'.Html::e(self::url($target)).'">'.Html::e($this->t('Nachricht öffnen')).'</a>';
 }
 public function render(array $query,#[\SensitiveParameter] array $post=[]):string
 {
  BoardAccess::require($this->db,$this->actor);$e=Html::e(...);$start='<link rel="stylesheet" href="mailbox-workflows.css?v=20261226-1"><script src="mailbox-client.js?v=20261220-4" defer></script><section data-mailbox-workspace>';
  try{
   $this->sourceQuery=MailboxForm::query($query,!array_key_exists('view',$query)&&!array_key_exists('tab',$query));
   if($post!==[])MailboxForm::command($this->sourceQuery,$post);
   $this->blocked=$post!==[]&&in_array(http_response_code(),[403,404,409,500,503],true);
   if($this->sourceQuery['mailbox_account']!==$this->mailbox->selected())throw new DomainException('Postfachformular gehört nicht zur ursprünglichen Auswahl.',409);$body=$this->renderContent($this->sourceQuery,$post);$notice='';
   if($post!==[]&&http_response_code()>=400)$notice=$this->originalPanel($query,$post);
   if($this->blocked)$notice='<p role="status">'.$e($this->t('Bitte öffne die Nachricht erneut.')).'</p>'.$this->reviewLink($query,$post).$notice;
   return$start.$notice.($this->blocked?'<fieldset disabled data-mailbox-blocked>':'').$body.($this->blocked?'</fieldset>':'').'</section>';
  }catch(DomainException $error){
   if(http_response_code()<400)http_response_code($error instanceof MailboxConflict?409:(in_array($error->getCode(),[403,404,409,422,503],true)?$error->getCode():422));
   return$start.'<div class="content"><h1>'.$e($this->t('Postfach nicht verfügbar')).'</h1><p role="alert">'.$e(MailboxMessages::notice($error->getMessage(),$this->messages)).'</p>'.$this->originalPanel($query,$post,true).$this->reviewLink($query,$post).'</div></section>';
  }
 }
 private function outgoing(array $context):string
 {
  $e=Html::e(...);$list=$this->mailbox->outbox($context['mailbox_page'],$context['mailbox_q']);
  $h='<section class="mx-list mx-outbox" data-mailbox-outbox><h2><span>'.$e($this->t('Postausgang')).'</span><small>'.$e($this->t('{total} Nachrichten · Seite {page}/{pages}',['total'=>$list['total'],'page'=>$list['page'],'pages'=>$list['pages']])).'</small></h2>';
  $h.='<p class="mailbox-meta">'.$e($this->t('Hier stehen im Vereinsmanager gespeicherte Nachrichten und Antworten.')).'</p>';
  if(!$list['rows'])$h.='<p role="status">'.$e($this->t($context['mailbox_q']!==''?'Keine passenden Nachrichten gefunden.':'Noch keine ausgehenden Nachrichten.')).'</p>';
  foreach($list['rows'] as $row){
   $state=$row['state'];$label=match($state){
    'accepted'=>'Gesendet','draft'=>'Entwurf','blocked'=>'Nicht gesendet',
    'sending'=>'Versand begonnen',default=>'Versand unbestätigt',
   };
   $h.='<details class="mx-sent-row" data-outgoing-state="'.$e($state).'"><summary><span class="mx-sent-status">'.$e($this->t($label)).'</span> <strong>'.$e($row['subject']).'</strong><span class="mx-sent-meta">'.$e($this->t('An {recipient}',['recipient'=>$row['to']])).' · '.$e($this->stamp($row['updated_at'])).'</span></summary>';
   if(isset($row['from']))$h.='<p class="mailbox-meta">'.$e($this->t('Von {sender}',['sender'=>$row['from']])).'</p>';
   if(in_array($state,['uncertain','sending'],true))$h.='<p class="notice">'.$e($this->t('Die Annahme durch den Mailserver ist nicht bestätigt. Bitte vor erneutem Senden prüfen.')).'</p>';
   $h.='<div class="mx-sent-body">'.$e($row['text']).'</div>';
   if($row['kind']==='reply'){
    $destination=['mailbox_account'=>$context['mailbox_account'],'mail'=>$row['message_id'],'reply'=>$row['id']];
    $editing=in_array($state,['draft','blocked'],true);if($editing)$destination['edit_reply']='1';
    $h.='<p><a class="btn btn-outline theme-secondary" href="'.$e(self::url($destination)).($editing?'#mailbox-reply':'').'">'.$e($this->t($editing?'Entwurf bearbeiten':'Gespräch öffnen')).'</a></p>';
   }
   $h.='</details>';
  }
  return $h.$this->pages($list,'mailbox_page',$context).'</section>';
 }
 private function renderContent(array $query,#[\SensitiveParameter] array $post):string
 {
  $e=Html::e(...);$context=self::context($query);$settings=$this->mailbox->settings();$data=$settings['data'];$people=array_column($this->mailbox->people(),'name','id');$counts=$this->mailbox->counts($context['mailbox_assigned']);$id=self::text($query,'mail','',32);
  $outgoing=$context['mailbox_state']==='outbox';
  $folders=['active'=>'Posteingang','archived'=>'Ablage','spam'=>'Spam','risk'=>'Betrugsverdacht','trashed'=>'Papierkorb','outbox'=>'Postausgang'];
  $h='<div class="mx-shell" data-mailbox data-reading="'.($id!==''?'1':'0').'"><div class="mx-head"><h1>'.$e($this->t('Postfach')).'</h1>';
  $h.='<nav class="mx-accounts" aria-label="'.$e($this->t('Gemeinsame Postfächer')).'">';
  foreach(Mailbox::ACCOUNTS as$key=>$label){
   $h.='<a'.($key===$this->mailbox->selected()?' aria-current="page"':'').' href="'.$e(self::url(['mailbox_account'=>$key]+($outgoing?['mailbox_state'=>'outbox']:[]))).'">'.$e($this->t($label)).'</a>';
  }
  $h.='</nav><a class="mx-out" href="?view=messages">'.$e($this->t('Vereinssendungen')).'</a></div>';
  $h.='<div class="mx-bar">';
  $h.='<form method="get" class="mailbox-search" role="search">'.Html::hidden('view','messages').Html::hidden('tab','inbox').Html::hidden('mailbox_account',$context['mailbox_account']).Html::hidden('mailbox_state',$context['mailbox_state']).Html::hidden('mailbox_assigned',$context['mailbox_assigned']).'<input class="form-control" name="mailbox_q" type="search" value="'.$e($context['mailbox_q']).'" aria-label="'.$e($this->t('E-Mails durchsuchen')).'" maxlength="200" placeholder="'.$e($this->t('E-Mails durchsuchen')).'">'.'<button class="mx-find btn btn-solid theme-primary"><svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg><span class="mx-sr">'.$e($this->t('Suchen')).'</span></button>'.($context['mailbox_q']!==''?'<a class="mx-find" href="'.$e(self::url(array_replace($context,['mailbox_q'=>'','mailbox_page'=>'1']))).'" aria-label="'.$e($this->t('Suche zurücksetzen')).'">×</a>':'').'</form>';
  if(!$outgoing&&$data['enabled'])$h.=$this->form('mailbox-fetch',[],$context).'<button class="mailbox-fetch" title="'.$e($this->t('Nachrichten abrufen')).'" aria-label="'.$e($this->t('Nachrichten abrufen')).'"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M20 5v6h-6M4 19v-6h6M5 8a8 8 0 0 1 15 3M4 13a8 8 0 0 0 15 3"/></svg><span>'.$e($this->t('Nachrichten abrufen')).'</span></button></form>';
  $h.='</div><nav class="mx-folders" aria-label="'.$e($this->t('Postfachordner')).'">';
  foreach($folders as $state=>$label){
   if($state==='trashed')$h.='<div class="mx-last-folders">';
   $folder=array_replace($context,['mailbox_state'=>$state,'mailbox_page'=>'1']);
   if($state==='outbox'||$outgoing){$folder['mailbox_assigned']='all';$folder['mailbox_q']='';}
   $h.='<a'.($state===$context['mailbox_state']?' aria-current="page"':'').' href="'.$e(self::url($folder)).'">'.$e($this->t($label)).(isset($counts[$state])?' <span>'.$counts[$state].'</span>':'').'</a>';
   if($state==='outbox')$h.='</div>';
  }
  $h.='</nav><div class="mx-tools">';
  if($data['enabled']){
   $editing=($post['action']??'')==='mailbox-compose';
   $h.='<details class="mailbox-tools"'.($editing?' open':'').'><summary><strong>'.$e($this->t('Neue E-Mail')).'</strong></summary><section class="card">'
     .$this->form('mailbox-compose',['compose_id'=>$editing?$post['compose_id']:bin2hex(random_bytes(16)),'compose_version'=>$editing?$post['compose_version']:$settings['version']],$context)
     .'<p>'.$e($this->t('Von')).' <strong>'.$e($data['email']).'</strong></p>'
     .Html::input('compose_to',$this->t('An'),$editing?$post['compose_to']:'','email','required maxlength="320"')
     .Html::input('compose_subject',$this->t('Betreff'),$editing?$post['compose_subject']:'','text','required maxlength="320"')
     .'<label>'.$e($this->t('Nachricht')).'<textarea class="form-control" rows="9" name="compose_text" maxlength="20000" required>'.$e($editing?$post['compose_text']:'').'</textarea></label>'
     .'<label class="check mx-confirm-send"><input class="check" type="checkbox" required name="confirm_send" value="1"> '.$e($this->t('Empfänger und Nachricht geprüft')).'</label> <button class="btn btn-solid theme-primary">'.$e($this->t('E-Mail senden')).'</button></form></section></details>';
  }
  if($outgoing)return $h.'</div>'.$this->outgoing($context).'</div>';
  $h.='<details class="mailbox-tools mx-settings"><summary>'.$e($this->t('Filter')).($context['mailbox_assigned']!=='all'?' •':'').'</summary><section class="card"><p>'.$e($this->t('Neue Nachrichten werden beim Abruf automatisch auf Spam und Betrugsverdacht geprüft.')).'</p>';
  $states=['active'=>$this->t('Offen'),'archived'=>$this->t('Abgelegt'),'trashed'=>$this->t('Papierkorb'),'spam'=>'Spam','risk'=>'Betrugsverdacht'];$h.='</section><form method="get" class="card">'.Html::hidden('view','messages').Html::hidden('tab','inbox').Html::hidden('mailbox_account',$context['mailbox_account']).Html::hidden('mailbox_q',$context['mailbox_q']).'<div class="form-grid">'.Html::select('mailbox_state',$this->t('Ablage'),$states+['all'=>$this->t('Alle')],$context['mailbox_state']).Html::select('mailbox_assigned',$this->t('Zuständigkeit'),['all'=>$this->t('Alle'),'mine'=>$this->t('Mir zugewiesen'),'unassigned'=>$this->t('Noch nicht zugewiesen')],$context['mailbox_assigned']).'</div><button class="btn btn-outline theme-secondary">'.$e($this->t('Anzeigen')).'</button></form>';
  $h.='</details></div>';
  if($context['mailbox_state']==='trashed')$h.='<p class="mailbox-meta">'.$e($this->t('Der Papierkorb gilt im Vereinsmanager. Die Originale im E-Mail-Konto bleiben erhalten.')).'</p>';
  $h.='<div class="mailbox-layout" data-mailbox-selected="'.($id!==''?'1':'0').'">';
  $list=$this->mailbox->listing($context['mailbox_state'],$context['mailbox_assigned'],$context['mailbox_page'],$context['mailbox_q']);$missing=$list['page']!==$context['mailbox_page'];
  if($missing&&$id==='')throw new DomainException('Die ursprüngliche Ergebnisseite ist nicht mehr verfügbar. Eine neue Seite bewusst wählen.',422);
  $h.='<section class="mx-list" data-mailbox-list><h2><span>'.$e($this->t($folders[$context['mailbox_state']]??'Alle')).'</span><small>'.$e($this->t('{total} Nachrichten · Seite {page}/{pages}',['total'=>$list['total'],'page'=>$context['mailbox_page'],'pages'=>$list['pages']])).'</small></h2>';
  if($missing)$h.='<p role="status">'.$e($this->t('Diese Seite ist nicht mehr verfügbar.')).'</p><a class="btn btn-outline" href="'.$e(self::url(array_replace($context,['mail'=>$id,'mailbox_page'=>'1']))).'">'.$e($this->t('Zur ersten Seite')).'</a>';
  else{
   foreach($list['rows']as$row){
    $assigned=$row['assigned_to']!==null?($people[$row['assigned_to']]??$this->t('Früher zugewiesene Person')):$this->t('Noch nicht zugewiesen');$last=$row['latest_reply'];$preview=$last&&$last['updated_at']>$row['received_at']?$last['payload']['text']:$row['envelope']['text'];
    if(in_array($row['state'],['spam','risk'],true))$preview=$row['envelope']['filter_reason']??$states[$row['state']];
    $sender=trim($row['envelope']['from']);
    if(preg_match('/^(.+?)\s*<([^<>]+)>$/u',$sender,$parts)){
     $name=trim($parts[1]," \"'");
     if(strcasecmp($name,$parts[2])===0)$sender=$parts[2];
    }
    $stamp=$this->stamp($row['received_at']);
    $today=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin')))->format('d.m.Y');
    $short=str_starts_with($stamp,$today.' ')?substr($stamp,11):substr($stamp,0,10);
    $active=in_array($id,$row['conversation_ids']??[$row['id']],true);
    $h.='<article class="mailbox-message-card"'.($active?' aria-current="true"':'').'>';
    $initial=mb_strtoupper(mb_substr(ltrim($sender,"\"' <"),0,1))?:'@';
    $h.='<span class="mailbox-avatar" aria-hidden="true">'.$e($initial).'</span>';
    $h.='<div class="mx-from"><span class="mailbox-sender" title="'.$e($sender).'">'.$e($sender).'</span>';
    $h.='<time title="'.$e($stamp).'" datetime="'.$e($row['received_at']).'">'.$e($short).'</time></div>';
    $h.='<h3><a href="'.$e(self::url(['mail'=>$row['id']]+$context)).'">'.$e($row['envelope']['subject']).'</a></h3>';
    $h.='<p class="mailbox-list-preview">'.$e(mb_strimwidth(trim($preview),0,160,'…','UTF-8')).'</p>';
    $info=[];
    if($context['mailbox_state']==='all')$info[]=$states[$row['state']];
    if($last){
     $label=$this->replyState($last['state']);
     $info[]=($label!==''?$label.' · ':'').($people[$last['sent_by']??$last['created_by']]??$this->t('Frühere Verwaltungsperson'));
    }
    if(($row['conversation_count']??1)>1)$info[]=$row['conversation_count'].' '.$this->t('Nachrichten im Gespräch');
    if($row['assigned_to']!==null)$info[]=$assigned;
    if($info)$h.='<p class="mailbox-meta">'.$e(implode(' · ',$info)).'</p>';
    if($data['enabled']&&in_array($row['state'],['active','archived'],true)&&$row['envelope']['reply_to']!==''&&(!$last||!in_array($last['state'],['draft','blocked','sending','uncertain'],true))){
     $replyUrl=$active&&$id===$row['id']?'':self::url(['mail'=>$row['id']]+$context);
     $h.='<a class="mx-quick" href="'.$e($replyUrl).'#mailbox-reply" title="'.$e($this->t('Antworten')).'" aria-label="'.$e($this->t('Antwort an {address}',['address'=>$row['envelope']['reply_to']])).'"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 5 3 12l7 7v-4.5c5.5 0 8.5 1 11 4.5-.8-7-4-10-11-10z"/></svg><span>'.$e($this->t('Antworten')).'</span></a>';
    }
    $h.='</article>';


   }
   if(!$list['rows'])$h.='<p>'.$e($this->t('Keine Nachrichten für diese Auswahl.')).'</p>';$h.=$this->pages($list,'mailbox_page',$context);
  }
  $h.='</section>';if($id==='')return $h.'</div></div>';
  $message=$this->mailbox->get($id);$envelope=$message['envelope'];$selected=['mail'=>$id]+$context;$canReply=(in_array($message['state'],['active','archived'],true)&&$settings['data']['enabled']&&$envelope['reply_to']!=='')||in_array($post['action']??null,['mailbox-reply-save','mailbox-reply-save-send'],true);
  if(in_array($message['state'],['spam','risk'],true)){

   $h.='<section class="mailbox-thread" data-mailbox-conversation><header class="mailbox-thread-heading"><a class="btn btn-outline theme-secondary" href="'.$e(self::url($context)).'">'.$e($this->t('Zurück zur Liste')).'</a><h2>'.$e($states[$message['state']]).'</h2><p role="alert">'.$e($envelope['filter_reason']??'Manuell zurückgehalten.').'</p></header>';
   $h.='<div class="card"><h3>'.$e($envelope['subject']).'</h3><p>Absender: '.$e($envelope['from']).'</p>';
   if($envelope['reply_to']!=='')$h.='<p>Antwortadresse: '.$e($envelope['reply_to']).'</p>';
   $h.='<p>Links, Bilder, Anhänge und Antworten sind gesperrt. Prüfe den Absender über einen bekannten Kontakt.</p>';
   $preview=preg_replace('~(?:https?://|www\.)\S+~i','[Link entfernt]',$envelope['text']);
   $h.='<details><summary>Text ohne Links ansehen</summary><p class="mailbox-original-text">'.$e(mb_substr($preview,0,2000)).'</p></details>';
   $h.='<details><summary>Kein Spam? Nachricht freigeben</summary><p>Nach der Freigabe kannst du Links und Anhänge wieder öffnen. Eine Spam-Meldung für diese Adresse wird aufgehoben. Neue Nachrichten werden weiterhin auf Betrug geprüft.</p>'.$this->form('mailbox-release',['mail'=>$id,'mail_version'=>$message['version']],$context).'<button class="btn btn-outline theme-secondary">Geprüft und zurück in den Posteingang</button></form></details>';
   return $h.'</div></section></div></div>';
  }
  $replyId=self::text($query,'reply','',32);$reply=$replyId!==''?$this->mailbox->reply($replyId):null;if($reply&&$reply['message_id']!==$id)throw new DomainException('Antwort gehört zu einer anderen Nachricht.',409);
  $replies=$this->mailbox->conversationPage($id,Mailbox::page($query['reply_page']??'1'));if(isset($query['reply_page'])&&$replies['page']!==(int)$query['reply_page'])throw new DomainException('Die ursprüngliche Ergebnisseite ist nicht mehr verfügbar. Eine neue Seite bewusst wählen.',422);
  $history=$this->mailbox->history($id,Mailbox::page($query['history_page']??'1'));if(isset($query['history_page'])&&$history['page']!==(int)$query['history_page'])throw new DomainException('Die ursprüngliche Ergebnisseite ist nicht mehr verfügbar. Eine neue Seite bewusst wählen.',422);
  $threadActions='<div class="mailbox-message-actions">'.($canReply?'<a class="btn btn-solid theme-primary" data-mailbox-reply-jump href="#mailbox-reply">'.$e($this->t('Antworten')).'</a>':'');$trash=$message['state']==='trashed';$threadActions.=$this->form($trash?'mailbox-restore':'mailbox-trash',['mail'=>$id,'mail_version'=>$message['version']],$context).'<button class="btn btn-outline theme-secondary">'.$e($this->t($trash?'Wiederherstellen':'Mail löschen')).'</button></form></div>';
  if(!$trash)$threadActions.='<details><summary>Als Spam melden</summary><p>Diese Nachricht kommt in „Spam“. Für das aktuelle Postfach merkt sich der Filter die Absenderadresse bis zu 90 Tage. Die Meldung gilt nur für dieses Postfach und lässt sich im Spam-Ordner aufheben.</p>'.$this->form('mailbox-spam',['mail'=>$id,'mail_version'=>$message['version']],$context).'<button class="btn btn-outline theme-secondary">In Spam verschieben</button></form></details>';
  $h.='<section class="mailbox-thread" data-mailbox-conversation><header class="mailbox-thread-heading"><a class="mx-back" aria-label="'.$e($this->t('Zurück zur Liste')).'" href="'.$e(self::url($context)).'">'.$e($this->t('Zurück zur Liste')).'</a><h2>'.$e($envelope['subject']).'</h2><p class="mx-address">'.$e($envelope['from']).'</p>'.$threadActions.'</header><div class="mailbox-conversation-log" aria-label="'.$e($this->t('Gesprächsverlauf')).'">';
  $shown=$replies['rows'];if($reply&&!in_array($reply['id'],array_column($shown,'id'),true))$shown[]=$reply;usort($shown,static fn($a,$b)=>[$b['updated_at'],$b['id']]<=>[$a['updated_at'],$a['id']]);
  foreach($shown as$row){if(($row['direction']??'outgoing')==='incoming'){$h.=$this->incoming($row,$context,(bool)$settings['data']['enabled']);continue;}$h.='<article class="mailbox-bubble mailbox-outgoing" data-mailbox-reply data-mailbox-reply-id="'.$e($row['id']).'" data-mailbox-reply-state="'.$e($row['state']).'"><p class="mailbox-meta"><strong>'.$e($people[$row['sent_by']??$row['created_by']]??$this->t('Frühere Verwaltungsperson')).'</strong> · '.$e($this->stamp($row['updated_at'])).'</p><div class="mailbox-reply-html kh-richtext'.(str_contains($row['payload']['html']??'','white-space:pre-wrap')?' mailbox-original-text':'').'">'.\Kulturhus\Native\Shared\RichText::sanitize($row['payload']['html']??'<p>'.$e($row['payload']['text']).'</p>').'</div>'.(($label=$this->replyState($row['state']))!==''?'<p class="mailbox-reply-status">'.$e($label).'</p>':'');
   if($canReply&&in_array($row['state'],['draft','blocked'],true))$h.='<a class="btn btn-outline theme-secondary" href="'.$e(self::url(['mail'=>$row['message_id'],'reply'=>$row['id'],'edit_reply'=>'1']+$context)).'">'.$e($this->t('Entwurf bearbeiten')).'</a>';
   if($canReply&&$reply&&$reply['id']===$row['id']&&in_array($row['state'],['draft','blocked'],true)&&!isset($query['edit_reply']))$h.=$this->form('mailbox-reply-send',['mail'=>$id,'reply_id'=>$row['id'],'reply_version'=>$row['version'],'confirm_send'=>'1'],$context).'<p>'.$e($this->t('Diese gespeicherte Fassung an {address} senden',['address'=>$row['payload']['to']])).'</p><button class="btn btn-solid theme-primary">'.$e($this->t('Gespeicherte Antwort senden')).'</button></form>';
   $h.='</article>';
  }
  $h.=$this->pages($replies,'reply_page',$selected).'</div>';
  $correction=in_array($post['action']??null,['mailbox-reply-save','mailbox-reply-save-send'],true);$editing=$correction||($reply&&($query['edit_reply']??null)==='1');
  if($canReply){
   $draftId=$correction?$post['reply_id']:($editing?$reply['id']:bin2hex(random_bytes(16)));$draftVersion=$correction?self::version($post,'reply_version'):($editing?$reply['version']:0);$text=$correction?$post['reply_text']:($editing?$reply['payload']['text']:'');
   $richHtml=$correction?($post['reply_html']??null):($editing?$reply['payload']['html']:null);if($richHtml===null||str_contains($richHtml,'white-space:pre-wrap'))$richHtml='<p>'.str_replace("\n",'<br>',$e($text)).'</p>';$rich=\Kulturhus\Native\Web\RichTextEditor::render('reply_html',$richHtml,$this->t('Deine Antwort'),['required'=>true,'max'=>20000],interfaceText:$this->t(...));$rich=str_replace('name="reply_html"','name="reply_html" disabled data-mailbox-html-input',$rich);
   $h.='<section class="mailbox-composer" id="mailbox-reply" tabindex="-1"><h3>'.$e($this->t($editing?'Antwortentwurf bearbeiten':'Neue Antwort schreiben')).'</h3><p>'.$e($this->t('Antwort an {address}',['address'=>$envelope['reply_to']])).'</p>'.$this->form('mailbox-reply-save',['mail'=>$id,'reply_id'=>$draftId,'reply_version'=>$draftVersion],$context).'<div data-mailbox-rich hidden><button class="btn btn-outline theme-secondary mailbox-format-toggle" type="button" data-mailbox-format-toggle data-more-label="'.$e($this->t('Mehr Formatierung')).'" data-less-label="'.$e($this->t('Weniger Formatierung')).'" aria-expanded="false">'.$e($this->t('Mehr Formatierung')).'</button>'.$rich.'</div><label data-mailbox-plain>'.$e($this->t('Deine Antwort')).'<textarea class="form-control" name="reply_text" rows="3" maxlength="20000" placeholder="'.$e($this->t('Nachricht schreiben …')).'" required>'.$e($text).'</textarea></label><div class="mailbox-composer-actions"><button class="btn btn-solid theme-primary" name="action" value="mailbox-reply-save-send">'.$e($this->t('Antwort senden')).'</button><button class="btn btn-outline theme-secondary">'.$e($this->t('Entwurf speichern')).'</button></div></form></section>';
  }
  if(!$canReply){$reason=$message['state']==='trashed'?'Die Nachricht liegt im Papierkorb. Stelle sie wieder her, um zu antworten.':(!$settings['data']['enabled']?'Das Postfach ist ausgeschaltet. Den Postfachzugang zum Antworten einschalten.':'Für diese Nachricht fehlt eine eindeutige Antwortadresse. Bitte die Originalmail prüfen.');$h.='<p class="mailbox-meta" role="status">'.$e($this->t($reason)).'</p>';}
  $changePosted=($post['action']??null)==='mailbox-change';$assigned=$changePosted?$post['assigned_to']:($message['assigned_to']??'');$choices=[''=>$this->t('Noch nicht zugewiesen')]+$people;if($assigned!==''&&!isset($choices[$assigned]))$choices[$assigned]=$this->t('Früher gewählte Person · bitte neu auswählen');$messageState=$changePosted?$post['message_state']:$message['state'];$stateChoices=array_diff_key($states,['spam'=>1,'risk'=>1]);if(!isset($stateChoices[$messageState]))$stateChoices[$messageState]=$this->t('Gespeicherter Wert: {value}',['value'=>$messageState]);
  if($canReply&&empty($message['assigned_to']))$h.='<p class="mailbox-meta">'.$e($this->t('Du kannst auch ohne zugewiesene Person antworten.')).'</p>';
  $h.='<details class="card"'.($changePosted?' open':'').'><summary>'.$e($this->t('Zuständigkeit und Ablage')).'</summary>'.$this->form('mailbox-change',['mail'=>$id,'mail_version'=>$changePosted?self::version($post,'mail_version'):$message['version']],$context).Html::select('assigned_to',$this->t('Zuständige Person (optional)'),$choices,$assigned).Html::select('message_state',$this->t('Ablage'),$stateChoices,$messageState).'<button class="btn btn-outline theme-secondary">'.$e($this->t('Zuständigkeit und Ablage speichern')).'</button></form><p><a href="'.$e(self::url($selected)).'">'.$e($this->t('Aktuellen Stand öffnen')).'</a></p></details>';
  $h.='<details class="card"><summary>'.$e($this->t('Verlauf der Zuständigkeit und Ablage · {total}',['total'=>$history['total']])).'</summary>';
  foreach($history['rows']as$row){$after=$row['payload']['after'];$assigned=$after['assigned']!==null?($people[$after['assigned']]??$this->t('Früher zugewiesene Person')):$this->t('Noch nicht zugewiesen');$h.='<p>'.$e($this->t('Fassung {version}',['version'=>$row['version']])).' · '.$e($people[$row['actor_id']]??$this->t('Frühere Verwaltungsperson')).' · '.$e($this->stamp($row['happened_at'])).' · '.$e($states[$after['state']]).' · '.$e($assigned).'</p>';}
  return$h.$this->pages($history,'history_page',$selected).'</details></section></div></div>';

 }
}

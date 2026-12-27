<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;

/** Match the active office, person and signature upload in the same club. */
trait BoardSignatureBinding
{
 /** Bind new certificates to the current office holder, never the generating account. */
 private function firstBoard():array{
  $club=Permissions::actor($this->db,$this->actor)['club_id'];$holders=[];
  foreach($this->query("SELECT actor_id,office,version FROM admission_board WHERE club_id=? AND enabled=1 AND office='1. Vorstand'".$this->currentLock(),[$club])->fetchAll() as $office){
   try{$actor=Permissions::actor($this->db,$office['actor_id']);}catch(DomainException){continue;}
   if($actor['club_id']===$club&&$actor['role']!=='editor')$holders[]=[$office,$actor];
  }
  if(count($holders)!==1)throw new DomainException('Bitte unter Rollen zuweisen genau einen aktuellen ersten Vorstand hinterlegen.');
  [$office,$actor]=$holders[0];$name='';$version=0;
  if($actor['contact_id']){
   $contact=$this->query("SELECT name,version FROM contacts WHERE club_id=? AND id=? AND kind='person' AND archived_at IS NULL".$this->currentLock(),[$club,$actor['contact_id']])->fetch();
   if($contact){$name=trim($contact['name']);$version=(int)$contact['version'];}
  }else{
   $account=$this->query('SELECT payload,version FROM club_settings WHERE club_id=? AND section=?'.$this->currentLock(),[$club,'account:'.$actor['id']])->fetch();
   if($account){$settings=json_decode($account['payload'],true);if(is_string($settings['display_name']??null))$name=trim($settings['display_name']);$version=(int)$account['version'];}
  }
  if($name===''||mb_strlen($name)>180||preg_match('/[\x00-\x1f]/',$name))throw new DomainException('Bitte den vollständigen Namen des ersten Vorstands im zugeordneten Personenprofil hinterlegen.');
  return ['actor_id'=>$actor['id'],'office'=>$office['office'],'board_version'=>(int)$office['version'],'contact_id'=>$actor['contact_id'],'profile_version'=>$version,'name'=>$name];
 }
 /** An existing image must have been introduced after the current office assignment. */
 private function signatureProof(array $asset,array $signer):array{
  $club=Permissions::actor($this->db,$this->actor)['club_id'];
  // Only the first use proves the upload. Later edits can carry the same signature forward.
  $origin=$this->query("SELECT version,actor_id FROM settings_revisions
   WHERE club_id=? AND section='paper'
    AND CAST(JSON_EXTRACT(IF(JSON_VALID(payload),payload,NULL),'$.signature') AS BINARY)=CAST(JSON_QUOTE(?) AS BINARY)
   ORDER BY version ASC LIMIT 1".$this->currentLock(),[$club,$asset['id']])->fetch();
  $uploads=$origin?$this->query("SELECT sequence FROM audit_events WHERE club_id=? AND actor_id=? AND object_id='paper' AND object_version=? AND action IN('settings.signature.updated','settings.updated')".$this->currentLock(),[$club,$origin['actor_id'],$origin['version']])->fetchAll():[];
  $assigned=(int)$this->query("SELECT sequence FROM audit_events WHERE club_id=? AND object_id=? AND object_version=? AND action IN('admission.board.permission','admission.board.office-confirmed') ORDER BY sequence DESC LIMIT 1".$this->currentLock(),[$club,$signer['actor_id'],$signer['board_version']])->fetchColumn();
  $identity=(int)$this->query("SELECT sequence FROM audit_events WHERE club_id=? AND object_id=? AND action='identity.assigned' ORDER BY sequence DESC LIMIT 1".$this->currentLock(),[$club,$signer['actor_id']])->fetchColumn();
  if(count($uploads)!==1||!$assigned||(int)$uploads[0]['sequence']<=max($assigned,$identity))throw new DomainException('Die Unterschrift ist dem aktuellen ersten Vorstand noch nicht sicher zugeordnet. Bitte das aktuelle Vorstandsamt unter Rollen zuweisen prüfen und dessen Unterschrift unter Mein Account erneut hinterlegen.');
  return ['asset_id'=>$asset['id'],'upload_sequence'=>(int)$uploads[0]['sequence'],'office_sequence'=>$assigned,'identity_sequence'=>$identity];
 }
}

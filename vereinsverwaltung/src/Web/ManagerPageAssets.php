<?php declare(strict_types=1);
namespace Kulturhus\Verein;

/** Fixed local assets: page HTML may request a registered asset, never arbitrary code. */
final class ManagerPageAssets
{
 private const FILES = [
  'account-create.js',
  'account-settings.css',
  'account-native.css',
  'account-settings.js',
  'admission-permissions.js',
  'admissions.css',
  'app.js',
  'manager-panels.js',
  'application-catalogue.css',
  'application-setup.css',
  'member-cards.css',
  'member-cards.js',
  'application-setup.js',
  'application-form.css',
  'application-form.js',
  'application-pdf.js',
  'asset-guided.js',
  'balance-clearings.js',
  'balance-filing-local.css',
  'balance-period-sources.js',
  'balance-period-spheres.js',
  'balance-source-preview.js',
  'bank-journal.js',
  'bank-opening.js',
  'dues-payment.js',
  'cash-settlement.js',
  'cash-settlement.css',
  'quick-match.css',
  'statement-history.js',
  'bank-workflows.css',
  'payment-tags.css',
  'goods-catalogue.css',
  'finance-catalogue.css',
  'bank-workflows.js',
  'board-signature.css',
  'board-signature.js',
  'brand.css',
  'calendar-checks.css',
  'calendar-interface.css',
  'gema-interface.css',
  'gema-checklist.js',
  'calendar-sources.css',
  'calendar-checks.js',
  'calendar-meeting-attendees.js',
  'calendar-recipient-choices.js',
  'catalog-import.css',
  'catalog-pricing.css',
  'catalog-import.js',
  'chat.css',
  'chat.js',
  'choice-lists.js',
  'dialogs.css',
  'dialogs.js',
  'document-checks.js',
  'document-workflows.css',
  'risk-matrix.css',
  'dashboard-native.css',
  'document-workflows.js',
  'document-upload-groups.js',
  'documents.css',
  'documents.js',
  'donation-source-picker.css',
  'donation-form.css',
  'donation-cover-native.css',
  'debit-notice-native.css',
  'invoice-reminder-native.css',
  'donation-source-picker.js',
  'editorial-design.js',
  'editorial-modules.css',
  'enable-banking-forward.js',
  'event-vouchers.css',
  'event-vouchers.js',
  'excess-returns.css',
  'finance-form-preferences.js',
  'finance-account-settings.css',
  'finance-help.css',
  'finance-process.css',
  'finance-receipt.css',
  'finance-export.css','member-excel.css','asset-book-source.css',
  'finance-reimbursement.css',
  'annual-tax-native.css',
  'position-edit.css',
  'finance-intake.css',
  'finance-intake.js',
  'finance-outgoing.js',
  'finance-preferences.css',
  'finance-preferences.js',
  'treasury.css',
  'treasury.js',
  'finance-reports.css',
  'finance-reports.js',
  'finance-workflows.css',
  'invoice-catalogue.css',
  'invoice-draft-read.css',
  'invoice-entry-text.js',
  'financial-investment-profile.css',
  'financial-investment-profile.js',
  'form-validation.css',
  'form-validation.js',
  'free-tables.css',
  'free-tables.js',
  'gallery-upload.js',
  'handbook.css',
  'task-help.css',
  'handbook.js',
  'iban-validation.js',
  'image-preview.css',
  'image-preview.js',
  'inventory-accessories.js',
  'inventory-category-hints.js',
  'inventory-form.css',
  'inventory-catalogue.css',
  'inventory-form.js',
  'inventory-individuals.css',
  'inventory-individuals.js',
  'inventory-invoice-recognition.css',
  'inventory-invoice-recognition.js',
  'inventory-invoice-search.js',
  'inventory-piece-correction.css',
  'inventory-piece-correction.js',
  'inventory-pieces.css',
  'inventory-pieces.js',
  'inventory-remove.js',
  'inventory-stock-change.js',
  'inventory-validation.js',
  'inventory-where-filter.js',
  'inventory-item-metadata.css',
        'inventory-stock.css',
  'inventory-locations.css',
  'inventory.css',
  'inventory.js',
  'inventory-loans.css',
  'inventory-loan-actions.css',
  'inventory-files.css',
  'inventory-history.css',
  'inventory-lifecycle.css',
  'inventory-accounting.css',
  'inventory-links.css',
  'inventory-invoice-files.css',
  'inspections.css',
  'invoice-approval.css',
  'invoice-classification.js',
  'invoice-document-year.js',
  'invoice-inbox-detail.js',
  'invoice-inbox-source.css',
  'invoice-mail-source.css',
  'invoice-inbox-workspace.css',
  'invoice-assignment.css',
  'invoice-payment-report.css',
  'invoice-position-inventory.js',
  'invoice-purpose.js',
  'invoice-recognition.js',
  'invoice-reimbursement.js',
  'invoice-review-progress.js',
  'invoice-save-label.js',
  'invoice-supplier.js',
  'live-search.js',
  'live-uploads.css',
  'live-uploads.js',
  'personal-documents.css',
  'payment-reversals.css',
  'volunteer-forms.css',
  'personal-vouchers.css',
  'voucher-management.css',
  'photo-import.js',
  'photo-import.css',
  'photo-editor.js',
  'photo-copy.js',
  'photo-library.js',
  'photo-editor.css',
  'mailing-recipients.css',
  'mailing-recipients.js',
  'manager-lifecycle.js',
  'manager-interface.js',
  'manager-navigation.js',
  'member-bank.js',
  'member-bank.css',
  'member-changes.css',
  'member-list.css',
  'occasions.css',
  'mailbox-workflows.css',
  'mailbox-client.js',
  'tax-catalogues.css',
  'member-profile.css',
  'activity-reports.css',
  'minutes.css',
  'minutes.js',
  'navigation.css',
  'newsletter-builder.css',
  'newsletter-builder.js',
  'own-intangible-register.js',
  'partnership-review.js',
  'preview-pan.css',
  'preview-pan.js',
  'push.css',
  'push.js',
  'role-catalogue.css',
  'role-editor.js',
  'roles-native.css',
  'roles-native.js',
  'select-search.css',
  'select-search.js',
  'settings-text-preview.css',
  'settings-text-preview.js',
  'settings.css',
  'general-settings-native.css',
  'transfer-native.css',
  'outgoing-electronic.css',
  'outgoing-invoice-native.css',
 'outgoing-mail-native.css',
  'settings.js',
  'tariff-native.js',
  'simple-lists.css',
  'simple-lists.js',
  'simple-settings.css',
  'simple-settings.js',
  'style.css',
  'modern.css',
  'system-status.css',
  'system-status.js',
  'languages.css',
  'tax-filings.css',
  'tax-filing-local.css',
  'tax-guided.css',
  'tax-guided.js',
  'tax-preparation.css',
  'tax-preparation.js',
  'tax-review-queue.css',
  'tax-year-notes.css',
  'tax-year-notes.js',
  'volunteer-form.js',
  'voucher-jsqr-1.4.0.js',
  'website-native.css',
  'website-native.js',
  'website-navigation.css',
  'website-navigation.js',
  'website.css',
  'website.js',
  'workflows.css',
  'workflows.js',
  'xml-text-preview.css',
  'xml-text-preview.js',
 ];
 // JSON goes into a single-quoted HTML attribute. Also prevent character reference expansion.
 private const JSON_FLAGS=JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP;

 public static function manifest():array
 {
  return self::registry()['assets'];
 }

 public static function registry():array
 {
  $production=getenv('VEREIN_MODE')==='production';
  $native=getenv('KH_NATIVE_MANAGER')==='1';
  $compiled=__DIR__.'/compiled-manager-assets.php';
  if($production && $native && is_file($compiled))return require $compiled;

  $index=__DIR__.'/asset-versions.json';
  $versions=$production && is_file($index)
    ? json_decode((string)file_get_contents($index),true,4,JSON_THROW_ON_ERROR) : [];
  return self::buildRegistry($versions,$native);
 }

 /** Only registries in source code can add files. The index supplies hashes, never names. */
 public static function buildRegistry(array $versions,bool $native):array
 {
  $assets=[];
  $root=dirname(__DIR__,2);
  $version=static function(string $path)use($versions,$root):string{
   $relative=str_replace(DIRECTORY_SEPARATOR,'/',substr($path,strlen($root)+1));
   // Production bundles are indexed at build time. The asset endpoint
   // still validates the actual file when requested.
   if(isset($versions[$relative]))return $versions[$relative];
   if(!is_file($path))throw new \RuntimeException('Registered manager asset missing.');
   return substr(hash_file('sha256',$path),0,16);
  };
  foreach(self::FILES as $file){
   $hash=$versions['public/'.$file]??$version($root.'/public/'.$file);
   $assets[$file]=['url'=>$file.'?v='.$hash,'kind'=>str_ends_with($file,'.css')?'style':'script','module'=>in_array($file,['statement-history.js','application-pdf.js','preview-pan.js','system-status.js'],true)];
  }
  if($native){
   require_once dirname(__DIR__, 1).'/../native/bootstrap.php';
   foreach(\Kulturhus\Native\Integration\Assets::sources() as $file=>$path){
    $assets[$file]=['url'=>$file.'?v='.$version($path),'kind'=>str_ends_with($file,'.css')?'style':'script','module'=>\Kulturhus\Native\Web\BootstrapAssets::isModule($file)];
   }
  }
  return ['assets'=>$assets,'json'=>json_encode($assets,self::JSON_FLAGS)];
 }

 /** The identity and available views belong only to the current session. */
 public static function navigationJson(string $identity,array $views,?array $registry):string
 {
  $page=['protocol'=>1,'identity'=>$identity,'views'=>$views];
  if($registry===null)return json_encode($page+['reuseAssets'=>true],self::JSON_FLAGS);
  return substr(json_encode($page,self::JSON_FLAGS),0,-1).',"assets":'.$registry['json'].'}';
 }
 /** Load registered module styles before the first paint, preserving their cascade order. */
 public static function versionHtml(string $html,array $assets,int $metadataBytes=0):string
 {
  // The layout records the byte boundary before the first asset. The
  // escaped language and navigation metadata can be larger than the page.
  $metadata='';
  if($metadataBytes>0){
   $metadata=substr($html,0,$metadataBytes);
   $html=substr($html,$metadataBytes);
  }
  $html=preg_replace_callback('/(<(?:script|link)\b[^>]*?\s(?:src|href)=")([a-zA-Z0-9.-]+\.(?:js|css))(?:\?[^"<>]*)?("[^>]*>)/i',static function(array $m)use($assets):string{
   return isset($assets[$m[2]])?$m[1].htmlspecialchars($assets[$m[2]]['url'],ENT_QUOTES,'UTF-8').$m[3]:$m[0];
  },$html);
  $parts=preg_split('/(<body\b[^>]*>)/i',$html,2,PREG_SPLIT_DELIM_CAPTURE);
  if(count($parts)!==3||!str_contains($parts[0],'</head>'))return $metadata.$html;
  // Check only links present in this page, not every stylesheet in every module.
  $styles='';
  $body=preg_replace_callback('/<link\b(?=[^>]*\brel="stylesheet")[^>]*\bhref="([^"]+)"[^>]*>/i',static function(array $m)use($assets,&$styles):string{
   $name=explode('?',$m[1],2)[0];
   $asset=$assets[$name]??null;
   if(($asset['kind']??null)!=='style'||htmlspecialchars($asset['url'],ENT_QUOTES,'UTF-8')!==$m[1])return $m[0];
   $styles.=$m[0];
   return '';
  },$parts[2]);
  return $metadata.str_replace('</head>',$styles.'</head>',$parts[0]).$parts[1].$body;
 }
}

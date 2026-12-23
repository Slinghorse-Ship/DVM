<?php declare(strict_types=1);
namespace Kulturhus\Verein;
require_once __DIR__.'/EInvoiceLineItems.php';
require_once __DIR__.'/EInvoicePartyFields.php';
/** Bounded, namespace-aware display extraction; not financial validation or automatic booking. */
final class EInvoiceFields
{
 public static function details(string $bytes):array
 {
  $result=self::contents($bytes);
  return EInvoicePartyFields::read($bytes,$result['fields'])+$result;
 }

 public static function read(string $bytes):array
 {
  return self::scan($bytes,false)['fields']??[];
 }

 public static function contents(string $bytes):array
 {
  return self::scan($bytes,true)??['fields'=>[],'items'=>[],'items_truncated'=>false];
 }

 /** Do not expose any partial result until the entire XML stream passed the limits. */
 private static function scan(string $bytes,bool $withLines):?array
 {
  $names=['urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2'=>'cbc','urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2'=>'cac','urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100'=>'rsm','urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100'=>'ram','urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100'=>'udt'];
  $paths=['rsm:ExchangedDocument/ram:TypeCode'=>'Belegtyp-Code','cbc:ID'=>'Rechnungsnummer','cbc:IssueDate'=>'Rechnungsdatum','cbc:DueDate'=>'Fälligkeit','cbc:DocumentCurrencyCode'=>'Währung','cac:AccountingSupplierParty/cac:Party/cac:PartyLegalEntity/cbc:RegistrationName'=>'Rechnungssteller','cac:AccountingCustomerParty/cac:Party/cac:PartyLegalEntity/cbc:RegistrationName'=>'Empfänger','cac:LegalMonetaryTotal/cbc:PayableAmount'=>'Zahlbetrag laut Datei','cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount'=>'Rechnungsbetrag brutto','rsm:ExchangedDocument/ram:ID'=>'Rechnungsnummer','rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString'=>'Rechnungsdatum','rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty/ram:Name'=>'Rechnungssteller','rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeAgreement/ram:BuyerTradeParty/ram:Name'=>'Empfänger','rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:InvoiceCurrencyCode'=>'Währung','rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:DuePayableAmount'=>'Zahlbetrag laut Datei','rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:GrandTotalAmount'=>'Rechnungsbetrag brutto'];
  // Read the header breakdown only. Multiple subtotals remain separate so
  // a mixed invoice cannot look like a single rate after rounding.
  $ublTax='cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/';
  $ciiTax='rsm:SupplyChainTradeTransaction/ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/';
  $paths+=[$ublTax.'cbc:Percent'=>'Umsatzsteuersatz',$ublTax.'cbc:ID'=>'Umsatzsteuerkategorie',
           $ciiTax.'ram:RateApplicablePercent'=>'Umsatzsteuersatz',$ciiTax.'ram:CategoryCode'=>'Umsatzsteuerkategorie'];
  if($bytes===''||strlen($bytes)>10485760)return null;
  $reader=new \XMLReader();
  $previous=libxml_use_internal_errors(true);
  $stack=[0=>''];$field=null;$values=[];$nodes=0;$root='';$lines=null;
  try{
   libxml_clear_errors();
   if(!$reader->XML($bytes,null,LIBXML_NONET))return null;
   $reader->setParserProperty(\XMLReader::LOADDTD,false);
   $reader->setParserProperty(\XMLReader::SUBST_ENTITIES,false);
   while($reader->read()){
    $depth=$reader->depth;
    $type=$reader->nodeType;
    if(++$nodes>200000||$depth>64||$type===\XMLReader::DOC_TYPE||$type===\XMLReader::ENTITY_REF)return null;
    if($type===\XMLReader::ELEMENT){
     if($depth===0){
      $root=$reader->localName;
      if(!in_array('{'.$reader->namespaceURI.'}'.$root,[
       '{urn:oasis:names:specification:ubl:schema:xsd:Invoice-2}Invoice',
       '{urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2}CreditNote',
       '{urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100}CrossIndustryInvoice',
      ],true))return null;
      if($withLines)$lines=new EInvoiceLineItems($root);
      continue;
     }
     // Only the immediate parent is relevant. A foreign element cannot
     // turn its descendants into trusted invoice fields.
     $parent=$stack[$depth-1];
     $prefix=$names[$reader->namespaceURI]??null;
     $path=$stack[$depth]=$parent===null||$prefix===null||strlen($reader->localName)>100
       ?null:($depth===1?'':$parent.'/').$prefix.':'.$reader->localName;
     $lines?->start($reader,$path??'',$depth);
     $field=null;
     if(isset($paths[$path])&&!$reader->isEmptyElement){
      $field=$paths[$path];
      $fieldDepth=$depth;
      $values[$field]=isset($values[$field])?$values[$field].' / ':'';
     }
    }elseif($type===\XMLReader::TEXT||$type===\XMLReader::CDATA){
     if($field!==null)$values[$field]=mb_substr($values[$field].$reader->value,0,300);
     else $lines?->text($reader);
    }elseif($type===\XMLReader::END_ELEMENT){
     if($field!==null&&$depth===$fieldDepth)$field=null;
     $lines?->end($depth);
    }
   }
   if($root===''||libxml_get_errors())return null;
   $code=trim($values['Belegtyp-Code']??'');
   $values['Belegart']=match($root){
    'Invoice'=>'Rechnung',
    'CreditNote'=>'Gutschrift',
    'CrossIndustryInvoice'=>match($code){'380'=>'Rechnung','381'=>'Gutschrift',default=>'Unbekannt'},
   };
   return ['fields'=>array_filter(array_map('trim',$values),fn($v)=>$v!=='')]+($lines?->result()??[]);
  }finally{$reader->close();libxml_clear_errors();libxml_use_internal_errors($previous);}
 }
}

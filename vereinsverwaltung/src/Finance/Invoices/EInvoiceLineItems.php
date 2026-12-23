<?php declare(strict_types=1);
namespace Kulturhus\Verein;
/** Original decimal strings only. No accounting amounts, tax decisions or auto-booking. */
final class EInvoiceLineItems
{
 private const UBL=['cbc:ID'=>'number','cbc:InvoicedQuantity'=>'quantity','cbc:CreditedQuantity'=>'quantity','cac:Item/cbc:Name'=>'name','cac:Price/cbc:PriceAmount'=>'unit_price','cac:Price/cbc:BaseQuantity'=>'price_base_quantity','cbc:LineExtensionAmount'=>'net_amount','cac:Item/cac:ClassifiedTaxCategory/cbc:Percent'=>'tax_rate','cac:Item/cac:ClassifiedTaxCategory/cbc:ID'=>'tax_category'];
 private const CII=['ram:AssociatedDocumentLineDocument/ram:LineID'=>'number','ram:SpecifiedTradeProduct/ram:Name'=>'name','ram:SpecifiedLineTradeDelivery/ram:BilledQuantity'=>'quantity','ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:ChargeAmount'=>'unit_price','ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:BasisQuantity'=>'price_base_quantity','ram:SpecifiedLineTradeSettlement/ram:SpecifiedTradeSettlementLineMonetarySummation/ram:LineTotalAmount'=>'net_amount','ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:RateApplicablePercent'=>'tax_rate','ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode'=>'tax_category'];
 private array $items=[];
 private bool $truncated=false;
 private ?array $item=null;
 private array $seen=[];
 private ?string $capture=null;
 private int $captureDepth=0;
 private string $linePath;
 private int $lineDepth;
 private array $paths=[];

 /** Keep the standalone reader on the same bounded scan as the invoice preview. */
 public static function read(string $bytes):array
 {
  require_once __DIR__.'/EInvoiceFields.php';
  $result=EInvoiceFields::contents($bytes);
  unset($result['fields']);
  return $result;
 }

 public function __construct(string $root)
 {
  $this->linePath=match($root){
   'CrossIndustryInvoice'=>'rsm:SupplyChainTradeTransaction/ram:IncludedSupplyChainTradeLineItem',
   'CreditNote'=>'cac:CreditNoteLine',
   'Invoice'=>'cac:InvoiceLine',
  };
  $this->lineDepth=$root==='CrossIndustryInvoice'?2:1;
  foreach(($root==='CrossIndustryInvoice'?self::CII:self::UBL) as $suffix=>$key){
   $this->paths[$this->linePath.'/'.$suffix]=$key;
  }
 }

 public function start(\XMLReader $reader,string $path,int $depth):void
 {
  $this->capture=null;
  if($this->truncated)return;
  if($path===$this->linePath && !$reader->isEmptyElement){
   if(count($this->items)>=200){$this->truncated=true;return;}
   $this->item=array_fill_keys(['number','name','quantity','unit','unit_price','price_base_quantity','net_amount','tax_rate','tax_category'],'');
   $this->item['ambiguous']=false;
   $this->seen=[];
   return;
  }
  if($this->item===null || !isset($this->paths[$path]) || $reader->isEmptyElement)return;
  $key=$this->paths[$path];
  if(isset($this->seen[$key])){$this->item['ambiguous']=true;return;}
  $this->seen[$key]=true;
  $this->capture=$key;
  $this->captureDepth=$depth;
  if($key==='quantity')$this->item['unit']=mb_substr((string)$reader->getAttribute('unitCode'),0,30);
 }

 public function text(\XMLReader $reader):void
 {
  if($this->capture===null)return;
  $key=$this->capture;
  $this->item[$key]=mb_substr($this->item[$key].$reader->value,0,300);
 }

 public function end(int $depth):void
 {
  if($this->item===null)return;
  if($depth===$this->lineDepth){
   foreach($this->item as $key=>$value)if(is_string($value))$this->item[$key]=trim($value);
   $this->items[]=$this->item;
   $this->item=null;
   $this->capture=null;
  }elseif($depth===$this->captureDepth)$this->capture=null;
 }

 public function result():array
 {
  return ['items'=>$this->items,'items_truncated'=>$this->truncated];
 }
}

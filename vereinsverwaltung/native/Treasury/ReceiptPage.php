<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

/** Paginate only receipts already selected for this authorised review. */
final class ReceiptPage
{
    private const SIZE=100;
    public readonly int $total;
    public readonly int $pages;
    public readonly int $number;
    public readonly bool $all;
    public readonly int $first;
    public readonly int $last;
    public array $visible=['sales'=>[],'linkedSales'=>[]];
    public array $shiftLinks=[];

    public function __construct(array $audit,mixed $requested)
    {
        $this->total=count($audit['sales'])+count($audit['linkedSales']);
        $this->pages=max(1,(int)ceil($this->total/self::SIZE));
        $this->all=$requested==='all';
        $page=is_string($requested)?filter_var($requested,FILTER_VALIDATE_INT):false;
        $this->number=$page>=1&&$page<=$this->pages?$page:1;
        $this->first=($this->number-1)*self::SIZE+1;
        $this->last=$this->all?$this->total:min($this->total,$this->number*self::SIZE);
        $index=0;
        foreach(['sales','linkedSales']as$group){
            foreach($audit[$group]as$sale){
                $shift=$sale['shift_id'];
                $page=intdiv($index++,self::SIZE)+1;
                $visible=$this->all||$page===$this->number;
                if($visible)$this->visible[$group][]=$sale;
                if(!isset($audit['closings'][$shift])&&!isset($audit['linkedClosings'][$shift]))continue;
                // A single jump per other page keeps even very large shifts navigable.
                if($visible)$this->shiftLinks[$shift]['here'][]=$sale['id'];
                else $this->shiftLinks[$shift]['other'][$page]??=$sale['id'];
            }
        }
    }
}

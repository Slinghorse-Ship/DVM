<?php declare(strict_types=1);
namespace Kulturhus\Verein\Inventory;

/** Row numbers point into the submitted form, never into another user's inventory. */
final class IndividualIssue extends \DomainException
{
    public readonly array $values;

    public function __construct(public readonly string $template, int $number, int $status=422, ?int $first=null)
    {
        $this->values = ($first === null ? [] : ['first'=>$first]) + ['number'=>$number];
        parent::__construct(strtr($template, ['{number}'=>(string)$number, '{first}'=>(string)$first]), $status);
    }
}

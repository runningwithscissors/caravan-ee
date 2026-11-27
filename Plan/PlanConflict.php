<?php

namespace BisonDigital\Caravan\Plan;

/**
 * The plan cannot be built or applied as asked (for example --existing=fail and the
 * planned objects already exist).
 */
class PlanConflict extends \RuntimeException
{
    /** @var string[] */
    private array $problems;

    public function __construct(array $problems)
    {
        $this->problems = $problems;
        parent::__construct(implode('; ', $problems));
    }

    public function problems(): array
    {
        return $this->problems;
    }
}

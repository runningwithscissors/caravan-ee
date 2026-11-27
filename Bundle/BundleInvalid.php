<?php

namespace BisonDigital\Caravan\Bundle;

/**
 * The bundle failed verification. Carries every problem found, not just the first.
 */
class BundleInvalid extends \RuntimeException
{
    /** @var string[] */
    private array $problems;

    /**
     * @param string[] $problems
     */
    public function __construct(array $problems)
    {
        $this->problems = $problems;
        parent::__construct('The bundle is not valid: ' . implode('; ', $problems));
    }

    /**
     * @return string[]
     */
    public function problems(): array
    {
        return $this->problems;
    }
}

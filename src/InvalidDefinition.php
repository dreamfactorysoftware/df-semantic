<?php

namespace DreamFactory\Core\Semantic;

/** A catalog entry whose definition fails validation; carries every problem found. */
class InvalidDefinition extends \InvalidArgumentException
{
    /** @param string[] $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode('; ', $errors));
    }
}

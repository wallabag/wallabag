<?php

namespace Wallabag\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class ValidTaggingRule extends Constraint
{
    public string $message = 'The rule « %rule% » is invalid: each condition must use a variable.';
}

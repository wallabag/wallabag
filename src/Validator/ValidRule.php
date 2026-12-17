<?php

namespace Wallabag\Validator;

use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
class ValidRule extends Constraint
{
    public string $invalidMessage = 'The rule « %rule% » is invalid.';

    public string $accessNotAllowedMessage = 'The variable « %access% » does not exist.';

    public string $operatorNotAllowedMessage = 'The operator « %operator% » does not exist.';

    /**
     * @param string[] $allowedVariables
     * @param string[] $allowedOperators
     */
    public function __construct(
        public array $allowedVariables,
        public array $allowedOperators,
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(null, $groups, $payload);
    }
}

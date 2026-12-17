<?php

namespace Wallabag\Validator;

use RulerZ\Parser\Parser;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class ValidRuleValidator extends ConstraintValidator
{
    public function __construct(
        private readonly Parser $parser,
    ) {
    }

    public function validate($value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidRule) {
            throw new UnexpectedTypeException($constraint, ValidRule::class);
        }

        try {
            $rule = $this->parser->parse((string) $value);
        } catch (\Hoa\Compiler\Exception) {
            $this->context
                ->buildViolation($constraint->invalidMessage)
                ->setParameter('%rule%', (string) $value)
                ->addViolation();

            return;
        }

        $allowedVariables = array_map('strtolower', $constraint->allowedVariables);

        foreach ($rule->getAccesses() as $access) {
            $path = [$access->getId()];

            foreach ($access->getDimensions() as $dimension) {
                $path[] = $dimension[1];
            }

            $variable = strtolower(implode('.', $path));

            if (!\in_array($variable, $allowedVariables, true)) {
                $this->context
                    ->buildViolation($constraint->accessNotAllowedMessage)
                    ->setParameter('%access%', $variable)
                    ->addViolation();
            }
        }

        $allowedOperators = array_map('strtolower', $constraint->allowedOperators);

        foreach ($rule->getOperators() as $ruleOperator) {
            $operator = strtolower($ruleOperator->getName());

            if (!\in_array($operator, $allowedOperators, true)) {
                $this->context
                    ->buildViolation($constraint->operatorNotAllowedMessage)
                    ->setParameter('%operator%', $operator)
                    ->addViolation();
            }
        }
    }
}

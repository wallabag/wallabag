<?php

namespace Wallabag\Validator;

use Hoa\Compiler\Exception as CompilerException;
use Hoa\Ruler\Model\Bag\Context;
use Hoa\Ruler\Model\Operator;
use RulerZ\Parser\Parser;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

class ValidTaggingRuleValidator extends ConstraintValidator
{
    private Parser $parser;

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? new Parser();
    }

    public function validate($value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidTaggingRule) {
            throw new UnexpectedTypeException($constraint, ValidTaggingRule::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!\is_string($value)) {
            throw new UnexpectedValueException($value, 'string');
        }

        try {
            $model = $this->parser->parse($value);
        } catch (CompilerException) {
            // Syntax errors are already reported by the RulerZ valid rule constraint.
            return;
        }

        if ($this->isInvalidCondition($model->getExpression())) {
            $this->context
                ->buildViolation($constraint->message)
                ->setParameter('%rule%', $value)
                ->addViolation();
        }
    }

    private function isInvalidCondition(mixed $node): bool
    {
        if (!$node instanceof Context) {
            return true;
        }

        if (!$node instanceof Operator) {
            return false;
        }

        $name = strtolower($node->getName());

        if (\in_array($name, ['and', 'or', 'xor', 'not'], true)) {
            foreach ($node->getArguments() as $argument) {
                if (!$argument instanceof Context || $this->isInvalidCondition($argument)) {
                    return true;
                }
            }

            return false;
        }

        foreach ($node->getArguments() as $argument) {
            if ($argument instanceof Context && $this->isInvalidCondition($argument)) {
                return true;
            }
        }

        return false;
    }
}

<?php

namespace Wallabag\Tests\Unit\Validator;

use RulerZ\Parser\Parser;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Wallabag\Validator\ValidRule;
use Wallabag\Validator\ValidRuleValidator;

/**
 * @extends ConstraintValidatorTestCase<ValidRuleValidator>
 */
final class ValidRuleValidatorTest extends ConstraintValidatorTestCase
{
    /**
     * @dataProvider validRules
     */
    public function testValidRule(string $rule): void
    {
        $this->validator->validate($rule, $this->createConstraint());

        $this->assertNoViolation();
    }

    public static function validRules(): iterable
    {
        yield 'single condition' => ['title = "wallabag"'];
        yield 'case insensitive variable' => ['readingtime > 10'];
        yield 'combined conditions' => ['title matches "wallabag" and readingTime > 10'];
    }

    public function testInvalidRule(): void
    {
        $this->validator->validate('title =', $this->createConstraint());

        $this->buildViolation('The rule « %rule% » is invalid.')
            ->setParameter('%rule%', 'title =')
            ->assertRaised();
    }

    public function testUnknownVariable(): void
    {
        $this->validator->validate('unknownVar = 1', $this->createConstraint());

        $this->buildViolation('The variable « %access% » does not exist.')
            ->setParameter('%access%', 'unknownvar')
            ->assertRaised();
    }

    public function testUnknownOperator(): void
    {
        $this->validator->validate('title != "wallabag"', $this->createConstraint());

        $this->buildViolation('The operator « %operator% » does not exist.')
            ->setParameter('%operator%', '!=')
            ->assertRaised();
    }

    protected function createValidator(): ValidRuleValidator
    {
        return new ValidRuleValidator(new Parser());
    }

    private function createConstraint(): ValidRule
    {
        return new ValidRule(
            allowedVariables: ['title', 'readingTime'],
            allowedOperators: ['=', '>', 'and', 'matches'],
        );
    }
}

<?php

namespace Wallabag\Tests\Unit\Validator;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Validation;
use Wallabag\Validator\ValidTaggingRule;
use Wallabag\Validator\ValidTaggingRuleValidator;

final class ValidTaggingRuleValidatorTest extends TestCase
{
    public static function validRules(): iterable
    {
        yield 'simple comparison' => ['readingTime <= 5'];
        yield 'logical comparison' => ['title matches "wallabag" OR content matches "wallabag"'];
        yield 'negated comparison' => ['not isArchived = true'];
        yield 'function call' => ['length(domainName) <= 42'];
    }

    /**
     * @dataProvider validRules
     */
    public function testAcceptsRuleWithVariablesInEveryCondition(string $rule): void
    {
        $violations = Validation::createValidator()->validate($rule, new ValidTaggingRule());

        $this->assertCount(0, $violations);
    }

    public static function invalidRules(): iterable
    {
        yield 'bare string operand' => ['content matches "shell script" OR "programming" OR "scripting"'];
        yield 'bare string after and' => ['title matches "wallabag" AND "php"'];
        yield 'bare number after not' => ['not 42'];
        yield 'bare string as whole rule' => ['"programming"'];
    }

    /**
     * @dataProvider invalidRules
     */
    public function testRejectsLiteralWithoutVariableInCondition(string $rule): void
    {
        $violations = Validation::createValidator()->validate($rule, new ValidTaggingRule());

        $this->assertCount(1, $violations);
        $this->assertSame('The rule « ' . $rule . ' » is invalid: each condition must use a variable.', (string) $violations[0]->getMessage());
    }

    public function testRejectsAnUnrelatedConstraint(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        (new ValidTaggingRuleValidator())->validate('readingTime <= 5', new NotBlank());
    }

    public function testRejectsANonStringValue(): void
    {
        $this->expectException(UnexpectedValueException::class);

        (new ValidTaggingRuleValidator())->validate(123, new ValidTaggingRule());
    }
}

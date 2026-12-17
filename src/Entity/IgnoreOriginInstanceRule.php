<?php

namespace Wallabag\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Wallabag\Repository\IgnoreOriginInstanceRuleRepository;
use Wallabag\Validator\ValidRule;

/**
 * Ignore Origin rule.
 */
#[ORM\Table(name: '`ignore_origin_instance_rule`')]
#[ORM\Entity(repositoryClass: IgnoreOriginInstanceRuleRepository::class)]
class IgnoreOriginInstanceRule implements IgnoreOriginRuleInterface, RuleInterface
{
    /**
     * @var int
     */
    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    private $id;

    /**
     * @var string
     */
    #[ORM\Column(name: 'rule', type: 'string', nullable: false)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[Assert\Regex(pattern: '/[\x00-\x08\x0A-\x1F\x7F]|\?>/', match: false, message: 'The rule can not contain control characters or the ?> sequence.')]
    #[ValidRule(
        allowedVariables: ['host', '_all'],
        allowedOperators: ['=', '~'],
    )]
    private $rule;

    /**
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    public function setRule(string $rule): static
    {
        $this->rule = $rule;

        return $this;
    }

    /**
     * @return string
     */
    public function getRule()
    {
        return $this->rule;
    }
}

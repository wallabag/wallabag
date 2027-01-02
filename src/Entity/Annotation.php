<?php

namespace Wallabag\Entity;

use Doctrine\ORM\Mapping as ORM;
use JMS\Serializer\Annotation\Exclude;
use JMS\Serializer\Annotation\ExclusionPolicy;
use JMS\Serializer\Annotation\Groups;
use JMS\Serializer\Annotation\SerializedName;
use JMS\Serializer\Annotation\VirtualProperty;
use Symfony\Component\Validator\Constraints as Assert;
use Wallabag\Helper\EntityTimestampsTrait;
use Wallabag\Repository\AnnotationRepository;

/**
 * Annotation.
 */
#[ORM\Table(name: 'annotation')]
#[ORM\Entity(repositoryClass: AnnotationRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ExclusionPolicy('none')]
class Annotation
{
    use EntityTimestampsTrait;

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
    #[ORM\Column(name: 'text', type: 'text')]
    #[Groups(['entries_for_user', 'export_all'])]
    private $text;

    /**
     * @var \DateTime
     */
    #[ORM\Column(name: 'created_at', type: 'datetime')]
    private $createdAt;

    /**
     * @var \DateTime
     */
    #[ORM\Column(name: 'updated_at', type: 'datetime')]
    private $updatedAt;

    /**
     * @var string
     */
    #[ORM\Column(name: 'quote', type: 'text')]
    #[Assert\Length(max: 10000, maxMessage: 'validator.quote_length_too_high')]
    #[Groups(['entries_for_user', 'export_all'])]
    private $quote;

    /**
     * @var array
     */
    #[ORM\Column(name: 'ranges', type: 'array')]
    #[Groups(['entries_for_user', 'export_all'])]
    private $ranges;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[Exclude]
    private $user;

    #[ORM\JoinColumn(name: 'entry_id', referencedColumnName: 'id', onDelete: 'cascade')]
    #[ORM\ManyToOne(targetEntity: Entry::class, inversedBy: 'annotations')]
    #[Exclude]
    private $entry;

    /*
     * @param User     $user
     */
    public function __construct(User $user)
    {
        $this->user = $user;
    }

    /**
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * @param string $text
     */
    public function setText($text): static
    {
        $this->text = $text;

        return $this;
    }

    /**
     * @return string
     */
    public function getText()
    {
        return $this->text;
    }

    /**
     * Get created.
     *
     * @return \DateTime
     */
    public function getCreatedAt()
    {
        return $this->createdAt;
    }

    /**
     * Get updated.
     *
     * @return \DateTime
     */
    public function getUpdatedAt()
    {
        return $this->updatedAt;
    }

    /**
     * @return string
     */
    public function getQuote()
    {
        return $this->quote;
    }

    /**
     * @param string $quote
     */
    public function setQuote($quote): static
    {
        $this->quote = $quote;

        return $this;
    }

    /**
     * @return array
     */
    public function getRanges()
    {
        return $this->ranges;
    }

    /**
     * @param array $ranges
     */
    public function setRanges($ranges): static
    {
        $this->ranges = $ranges;

        return $this;
    }

    /**
     * @param User $user
     */
    public function setUser($user): static
    {
        $this->user = $user;

        return $this;
    }

    /**
     * @return User
     */
    public function getUser()
    {
        return $this->user;
    }

    #[VirtualProperty]
    #[SerializedName('user')]
    public function getUserName()
    {
        return $this->user->getName();
    }

    /**
     * @param Entry $entry
     */
    public function setEntry($entry): static
    {
        $this->entry = $entry;
        $entry->setAnnotation($this);

        return $this;
    }

    /**
     * @return Entry
     */
    public function getEntry()
    {
        return $this->entry;
    }

    #[VirtualProperty]
    #[SerializedName('annotator_schema_version')]
    public function getVersion(): string
    {
        return 'v1.0';
    }
}

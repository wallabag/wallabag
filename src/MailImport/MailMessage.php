<?php

namespace Wallabag\MailImport;

readonly class MailMessage
{
    /**
     * @param string[] $recipients
     */
    public function __construct(
        public int $uid,
        public array $recipients,
        public string $rawHeader,
        public string $text,
        public string $html,
    ) {
    }
}

<?php

namespace Wallabag\Operator\PHP;

/**
 * Provides a "notmatches" operator used for tagging rules.
 *
 * It asserts that a given pattern is not contained in a subject, in a
 * case-insensitive way.
 *
 * This operator will be used to compile tagging rules in PHP, usable
 * directly on Entry objects for instance.
 * It's registered in RulerZ using a service;
 */
class NotMatches
{
    public function __invoke($subject, $pattern): bool
    {
        if (null === $subject) {
            return true;
        }

        return false === mb_stripos((string) $subject, (string) $pattern);
    }
}

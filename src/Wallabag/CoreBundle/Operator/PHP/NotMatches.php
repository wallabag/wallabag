<?php

namespace Wallabag\CoreBundle\Operator\PHP;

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
    public function __invoke($subject, $pattern)
    {
        // On PHP 7.4, mb_stripos() warns about an empty or null pattern, stripos() does not
        if ('' === (string) $pattern) {
            return false === stripos($subject, $pattern);
        }

        return false === mb_stripos($subject, $pattern, 0, 'UTF-8');
    }
}

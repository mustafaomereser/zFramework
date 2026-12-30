<?php

namespace zFramework\Core;

/**
 * Something that is wrong and does not stop the page: reported, never thrown.
 * See errorWarning().
 */
class Warning extends \ErrorException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 0, E_USER_WARNING);
    }
}

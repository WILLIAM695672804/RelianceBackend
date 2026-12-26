<?php

namespace App\Modules\Auth\Services;

/** Refus d'une connexion sociale ; `reason` est transmis à l'application. */
class SocialAuthException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message ?: $reason);
    }
}

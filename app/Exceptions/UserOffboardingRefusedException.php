<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when someone who may not remove a user tries to: only a super_admin removes a
 * user, and never themself.
 */
class UserOffboardingRefusedException extends RuntimeException
{
    /**
     * The message shown to the admin who was refused.
     *
     * @var string
     */
    public const string MESSAGE = 'You cannot remove this user.';

    /**
     * Build the refusal with its fixed message.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}

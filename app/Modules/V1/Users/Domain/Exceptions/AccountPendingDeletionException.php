<?php

namespace App\Modules\V1\Users\Domain\Exceptions;

use RuntimeException;

class AccountPendingDeletionException extends RuntimeException
{
    public function __construct(public readonly string $restoreUntil)
    {
        parent::__construct(__('auth.account_pending_deletion'));
    }
}

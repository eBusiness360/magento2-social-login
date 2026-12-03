<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Cron;

use Yu\SocialLogin\Model\EmailConfirmation;
use Yu\SocialLogin\Model\ResourceModel\PendingRegistration;

class CleanPendingRegistrations
{
    public function __construct(
        private readonly PendingRegistration $resource
    ) {
    }

    /**
     * Delete expired registration requests: they hold personal data and can no longer be confirmed.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->resource->deleteExpired(EmailConfirmation::LINK_LIFETIME);
    }
}

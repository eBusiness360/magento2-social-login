<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Block\Social;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\View\Element\Template;
use Yu\SocialLogin\Model\Config;
use Yu\SocialLogin\Model\EmailConfirmation;

class Confirm extends Template
{
    /**
     * Pending request of the session token; false once looked up and not found.
     *
     * @var array{profile: \Yu\SocialLogin\Model\Data\SocialProfile, email: string}|false|null
     */
    private array|false|null $pending = null;

    public function __construct(
        Template\Context $context,
        private readonly CustomerSession $customerSession,
        private readonly EmailConfirmation $emailConfirmation,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Email the account will be created for.
     *
     * @return string
     */
    public function getEmail(): string
    {
        $pending = $this->getPending();

        return $pending ? $pending['email'] : '';
    }

    /**
     * Name of the provider the account will be linked to.
     *
     * @return string
     */
    public function getProviderLabel(): string
    {
        $pending = $this->getPending();

        return $pending ? $this->config->getProviderLabel($pending['profile']->getProvider()) : '';
    }

    /**
     * Name on the social profile, so the owner of the email can tell whether the request is theirs.
     *
     * @return string
     */
    public function getProfileName(): string
    {
        $pending = $this->getPending();
        if (!$pending) {
            return '';
        }
        $profile = $pending['profile'];

        return trim($profile->getFirstname() . ' ' . $profile->getLastname());
    }

    /**
     * Target URL of the confirmation POST form.
     *
     * @return string
     */
    public function getFormAction(): string
    {
        return $this->getUrl('yu_social_login/social/confirmpost');
    }

    /**
     * Pending request of the token, looked up once per page.
     *
     * @return array{profile: \Yu\SocialLogin\Model\Data\SocialProfile, email: string}|null
     */
    private function getPending(): ?array
    {
        if ($this->pending === null) {
            $this->pending = $this->emailConfirmation->find((string)$this->customerSession->getYuSocialConfirmToken()) ?? false;
        }

        return $this->pending ?: null;
    }
}

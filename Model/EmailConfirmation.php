<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Model;

use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\StoreManagerInterface;
use Yu\SocialLogin\Model\Data\SocialProfile;
use Yu\SocialLogin\Model\ResourceModel\PendingRegistration;

/**
 * One-time links that prove the customer owns an email before an account is created for it.
 */
class EmailConfirmation
{
    /** Lifetime of a confirmation link, seconds; the link also needs the requesting session, which is short-lived. */
    public const LINK_LIFETIME = 3600;

    /** The same request (social account + email) is not re-sent within this many seconds. */
    private const RESEND_DELAY = 60;

    /** At most EMAIL_LIMIT emails to one address per EMAIL_WINDOW seconds, from all social accounts. */
    private const EMAIL_LIMIT = 3;
    private const EMAIL_WINDOW = 3600;

    public function __construct(
        private readonly PendingRegistration $resource,
        private readonly Json $json,
        private readonly TransportBuilder $transportBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config,
        private readonly StateInterface $inlineTranslation
    ) {
    }

    /**
     * Store the registration request and email a confirmation link to $email.
     *
     * The same request repeated moments later is dropped silently: its earlier
     * link is still valid. A different email from the same social account (a typo
     * fixed) replaces the earlier request. Requests of other accounts for the same
     * address are independent, so nobody can suppress someone else's link.
     *
     * @param SocialProfile $profile Profile returned by the provider
     * @param string $email Address to confirm
     * @return void
     * @throws LocalizedException too many requests for the address, or the email cannot be sent
     */
    public function send(SocialProfile $profile, string $email): void
    {
        if ($this->resource->hasRecentRequest(
            $profile->getProvider(),
            $profile->getSocialId(),
            $email,
            self::RESEND_DELAY
        )) {
            return;
        }
        if ($this->resource->countRecentForEmail($email, self::EMAIL_WINDOW) >= self::EMAIL_LIMIT) {
            throw new LocalizedException(
                __('Too many confirmation requests for this email address. Please try again later.')
            );
        }
        $this->resource->deleteExpired(self::LINK_LIFETIME);
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $store = $this->storeManager->getStore();
        $storeId = (int)$store->getId();
        // Only the hash is stored: a leaked table yields no working links.
        $this->resource->replace([
            'token_hash' => $tokenHash,
            'provider' => $profile->getProvider(),
            'social_id' => $profile->getSocialId(),
            'email' => $email,
            'profile' => $this->json->serialize($profile->toArray()),
            'store_id' => $storeId,
        ]);
        $this->inlineTranslation->suspend();
        try {
            $this->transportBuilder
                ->setTemplateIdentifier($this->config->getConfirmEmailTemplate($storeId))
                ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                ->setTemplateVars([
                    'store' => $store,
                    'token' => $token,
                    'email' => $email,
                    'provider' => $this->config->getProviderLabel($profile->getProvider()),
                ])
                ->setFromByScope($this->config->getConfirmEmailIdentity($storeId), $storeId)
                ->addTo($email)
                ->getTransport()
                ->sendMessage();
        } catch (\Throwable $e) {
            // Otherwise the resend delay would swallow the retry and no email would ever arrive.
            $this->resource->deleteByTokenHash($tokenHash);
            throw $e;
        } finally {
            $this->inlineTranslation->resume();
        }
    }

    /**
     * Look at a request without spending its token — for the confirmation page.
     *
     * @param string $token Token from the link
     * @return array{profile: SocialProfile, email: string}|null null when the link is invalid or expired
     */
    public function find(string $token): ?array
    {
        $row = $this->loadRow($token);

        return $row ? $this->toRequest($row) : null;
    }

    /**
     * Spend the token and return its request; a token works only once.
     *
     * @param string $token Token from the link
     * @return array{profile: SocialProfile, email: string}|null null when the link is invalid, expired or spent
     */
    public function consume(string $token): ?array
    {
        $row = $this->loadRow($token);
        if (!$row || !$this->resource->deleteById((int)$row['entity_id'])) {
            return null;
        }

        return $this->toRequest($row);
    }

    /**
     * Unexpired row for the token, created on the current website.
     *
     * @param string $token Token from the link
     * @return array<string, string>|null
     */
    private function loadRow(string $token): ?array
    {
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            return null;
        }
        $row = $this->resource->loadByTokenHash(hash('sha256', $token), self::LINK_LIFETIME);
        if (!$row) {
            return null;
        }
        // Customers are website-scoped: the account must be created where it was requested.
        $requestedWebsite = (int)$this->storeManager->getStore((int)$row['store_id'])->getWebsiteId();
        if ($requestedWebsite !== (int)$this->storeManager->getStore()->getWebsiteId()) {
            return null;
        }

        return $row;
    }

    /**
     * Turn a stored row back into the request.
     *
     * @param array $row Table row
     * @return array{profile: SocialProfile, email: string}
     */
    private function toRequest(array $row): array
    {
        return [
            'profile' => SocialProfile::fromArray((array)$this->json->unserialize($row['profile'])),
            'email' => (string)$row['email'],
        ];
    }
}

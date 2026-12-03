<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Registrations waiting for the customer to confirm the email address.
 * Ages are compared against the database clock, the same one that fills created_at.
 */
class PendingRegistration extends AbstractDb
{
    /**
     * Initialize the main table and its primary key.
     *
     * @return void
     */
    protected function _construct()
    {
        $this->_init('yu_social_login_pending', 'entity_id');
    }

    /**
     * Store a request, replacing an earlier one of the same social account.
     *
     * @param array<string, string|int> $data Row: token_hash, provider, social_id, email, profile, store_id
     * @return void
     */
    public function replace(array $data): void
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();
        try {
            $connection->delete($this->getMainTable(), [
                'provider = ?' => $data['provider'],
                'social_id = ?' => $data['social_id'],
            ]);
            $connection->insert($this->getMainTable(), $data);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Whether this social account stored a request for this email less than $seconds ago.
     *
     * @param string $provider Provider code
     * @param string $socialId User id on the provider's side
     * @param string $email Email to confirm
     * @param int $seconds Age limit
     * @return bool
     */
    public function hasRecentRequest(string $provider, string $socialId, string $email, int $seconds): bool
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['entity_id'])
            ->where('provider = ?', $provider)
            ->where('social_id = ?', $socialId)
            ->where('email = ?', $email)
            ->where($this->youngerThan($seconds))
            ->limit(1);

        return (bool)$connection->fetchOne($select);
    }

    /**
     * Number of requests for this email stored less than $seconds ago, by any social account.
     *
     * @param string $email Email to confirm
     * @param int $seconds Age limit
     * @return int
     */
    public function countRecentForEmail(string $email, int $seconds): int
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable(), ['COUNT(*)'])
            ->where('email = ?', $email)
            ->where($this->youngerThan($seconds));

        return (int)$connection->fetchOne($select);
    }

    /**
     * Remove requests older than $seconds.
     *
     * @param int $seconds Lifetime of a request
     * @return void
     */
    public function deleteExpired(int $seconds): void
    {
        $this->getConnection()->delete(
            $this->getMainTable(),
            'created_at < DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND)'
        );
    }

    /**
     * Unexpired request with the given token hash.
     *
     * @param string $tokenHash SHA-256 of the token from the link
     * @param int $seconds Lifetime of a request
     * @return array<string, string>|null
     */
    public function loadByTokenHash(string $tokenHash, int $seconds): ?array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where('token_hash = ?', $tokenHash)
            ->where($this->youngerThan($seconds));
        $row = $connection->fetchRow($select);

        return $row ?: null;
    }

    /**
     * Delete a request by id.
     *
     * @param int $entityId Row id
     * @return bool false when another request already deleted it — the token is spent
     */
    public function deleteById(int $entityId): bool
    {
        return $this->getConnection()->delete($this->getMainTable(), ['entity_id = ?' => $entityId]) === 1;
    }

    /**
     * Delete a request by its token hash.
     *
     * @param string $tokenHash SHA-256 of the token
     * @return void
     */
    public function deleteByTokenHash(string $tokenHash): void
    {
        $this->getConnection()->delete($this->getMainTable(), ['token_hash = ?' => $tokenHash]);
    }

    /**
     * SQL condition "created less than $seconds ago".
     *
     * @param int $seconds Age limit
     * @return string
     */
    private function youngerThan(int $seconds): string
    {
        return 'created_at >= DATE_SUB(NOW(), INTERVAL ' . $seconds . ' SECOND)';
    }
}

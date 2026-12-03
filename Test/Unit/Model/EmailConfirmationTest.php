<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Test\Unit\Model;

use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Yu\SocialLogin\Model\Config;
use Yu\SocialLogin\Model\Data\SocialProfile;
use Yu\SocialLogin\Model\EmailConfirmation;
use Yu\SocialLogin\Model\ResourceModel\PendingRegistration;

class EmailConfirmationTest extends TestCase
{
    private PendingRegistration|MockObject $resource;
    private TransportBuilder|MockObject $transportBuilder;
    private TransportInterface|MockObject $transport;
    /** @var array<string, mixed> Template variables of the last email */
    private array $mailedVars = [];
    private EmailConfirmation $service;

    /**
     * Build the service: current store 1 on website 1, store 2 on website 2.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->resource = $this->createMock(PendingRegistration::class);
        $this->transport = $this->createMock(TransportInterface::class);
        $this->transportBuilder = $this->createMock(TransportBuilder::class);
        foreach (['setTemplateIdentifier', 'setTemplateOptions', 'setFromByScope', 'addTo'] as $method) {
            $this->transportBuilder->method($method)->willReturnSelf();
        }
        $this->transportBuilder->method('setTemplateVars')
            ->willReturnCallback(function (array $vars) {
                $this->mailedVars = $vars;

                return $this->transportBuilder;
            });
        $this->transportBuilder->method('getTransport')->willReturn($this->transport);

        $stores = [1 => $this->mockStore(1, 1), 2 => $this->mockStore(2, 2)];
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')
            ->willReturnCallback(fn($id = null) => $stores[$id ?? 1]);

        $config = $this->createMock(Config::class);
        $config->method('getConfirmEmailTemplate')->willReturn('template_id');
        $config->method('getConfirmEmailIdentity')->willReturn('general');
        $config->method('getProviderLabel')->willReturn('Facebook');

        $this->service = new EmailConfirmation(
            $this->resource,
            new Json(),
            $this->transportBuilder,
            $storeManager,
            $config,
            $this->createMock(StateInterface::class)
        );
    }

    /**
     * Store mock with the given ids.
     *
     * @param int $storeId Store id
     * @param int $websiteId Website id
     * @return Store|MockObject
     */
    private function mockStore(int $storeId, int $websiteId): Store|MockObject
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn($storeId);
        $store->method('getWebsiteId')->willReturn($websiteId);

        return $store;
    }

    /**
     * Sample unverified Facebook profile.
     *
     * @return SocialProfile
     */
    private function profile(): SocialProfile
    {
        return new SocialProfile('facebook', 'fb-1', 'user@example.com', 'John', 'Doe', false);
    }

    /**
     * Stored row for the profile, created on the given store.
     *
     * @param int $storeId Store the request came from
     * @return array<string, string>
     */
    private function row(int $storeId = 1): array
    {
        return [
            'entity_id' => '5',
            'email' => 'user@example.com',
            'profile' => (new Json())->serialize($this->profile()->toArray()),
            'store_id' => (string)$storeId,
        ];
    }

    /**
     * The link carries the token, the table only its hash.
     *
     * @return void
     */
    public function testSendStoresOnlyTokenHashAndMailsToken(): void
    {
        $stored = null;
        $this->resource->expects($this->once())->method('replace')
            ->willReturnCallback(function (array $data) use (&$stored) {
                $stored = $data;
            });
        $this->transportBuilder->expects($this->once())->method('addTo')
            ->with('typed@example.com')->willReturnSelf();
        $this->transport->expects($this->once())->method('sendMessage');

        $this->service->send($this->profile(), 'typed@example.com');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->mailedVars['token']);
        $this->assertSame(hash('sha256', $this->mailedVars['token']), $stored['token_hash']);
        $this->assertNotSame($this->mailedVars['token'], $stored['token_hash']);
        $this->assertSame('typed@example.com', $stored['email']);
        $this->assertSame('fb-1', $stored['social_id']);
        $this->assertSame(1, $stored['store_id']);
    }

    /**
     * A second request of the same social account moments later sends nothing.
     *
     * @return void
     */
    public function testSendSkipsAccountThatGotLinkRecently(): void
    {
        $this->resource->method('hasRecentRequest')
            ->with('facebook', 'fb-1', 'user@example.com')->willReturn(true);
        $this->resource->expects($this->never())->method('replace');
        $this->transport->expects($this->never())->method('sendMessage');

        $this->service->send($this->profile(), 'user@example.com');
    }

    /**
     * Someone else's recent request for the same address does not suppress this one;
     * the throttle is per social account, the per-address check is only a count cap.
     *
     * @return void
     */
    public function testSendIgnoresOtherAccountsRequestForSameEmail(): void
    {
        $this->resource->method('hasRecentRequest')->willReturn(false);
        $this->resource->method('countRecentForEmail')->willReturn(1);
        $this->resource->expects($this->once())->method('replace');
        $this->transport->expects($this->once())->method('sendMessage');

        $this->service->send($this->profile(), 'user@example.com');
    }

    /**
     * Too many requests for one address are refused openly, not dropped silently.
     *
     * @return void
     */
    public function testSendRefusesFloodedAddress(): void
    {
        $this->resource->method('countRecentForEmail')->willReturn(3);
        $this->resource->expects($this->never())->method('replace');
        $this->transport->expects($this->never())->method('sendMessage');

        $this->expectException(LocalizedException::class);
        $this->service->send($this->profile(), 'user@example.com');
    }

    /**
     * When the email cannot be sent, the request is removed so a retry sends again.
     *
     * @return void
     */
    public function testSendRemovesRequestWhenMailFails(): void
    {
        $stored = null;
        $this->resource->method('replace')
            ->willReturnCallback(function (array $data) use (&$stored) {
                $stored = $data;
            });
        $this->transport->method('sendMessage')->willThrowException(new MailException(__('smtp down')));
        $this->resource->expects($this->once())->method('deleteByTokenHash')
            ->willReturnCallback(function (string $hash) use (&$stored) {
                $this->assertSame($stored['token_hash'], $hash);
            });

        $this->expectException(MailException::class);
        $this->service->send($this->profile(), 'user@example.com');
    }

    /**
     * A malformed token never reaches the database.
     *
     * @return void
     */
    public function testFindRejectsMalformedToken(): void
    {
        $this->resource->expects($this->never())->method('loadByTokenHash');

        $this->assertNull($this->service->find('not-a-token'));
    }

    /**
     * A valid token is looked up by its hash and returns the request.
     *
     * @return void
     */
    public function testFindReturnsRequestByTokenHash(): void
    {
        $token = str_repeat('ab', 32);
        $this->resource->expects($this->once())->method('loadByTokenHash')
            ->with(hash('sha256', $token), EmailConfirmation::LINK_LIFETIME)
            ->willReturn($this->row());
        $this->resource->expects($this->never())->method('deleteById');

        $request = $this->service->find($token);

        $this->assertSame('user@example.com', $request['email']);
        $this->assertSame('fb-1', $request['profile']->getSocialId());
    }

    /**
     * A link requested on another website does not work here.
     *
     * @return void
     */
    public function testFindRejectsRequestFromAnotherWebsite(): void
    {
        $this->resource->method('loadByTokenHash')->willReturn($this->row(2));

        $this->assertNull($this->service->find(str_repeat('ab', 32)));
    }

    /**
     * Consume deletes the request and returns it.
     *
     * @return void
     */
    public function testConsumeSpendsToken(): void
    {
        $this->resource->method('loadByTokenHash')->willReturn($this->row());
        $this->resource->expects($this->once())->method('deleteById')->with(5)->willReturn(true);

        $this->assertSame('user@example.com', $this->service->consume(str_repeat('ab', 32))['email']);
    }

    /**
     * When a parallel request spent the token first, consume returns nothing.
     *
     * @return void
     */
    public function testConsumeFailsWhenTokenAlreadySpent(): void
    {
        $this->resource->method('loadByTokenHash')->willReturn($this->row());
        $this->resource->method('deleteById')->willReturn(false);

        $this->assertNull($this->service->consume(str_repeat('ab', 32)));
    }
}

<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Test\Unit\Controller\Social;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Yu\SocialLogin\Controller\Social\ConfirmPost;
use Yu\SocialLogin\Model\SocialLogin;

class ConfirmPostTest extends TestCase
{
    private CustomerSession|MockObject $session;
    private SocialLogin|MockObject $socialLogin;
    private Redirect|MockObject $redirect;
    private ConfirmPost $controller;

    /**
     * Build the controller; the session holds the token and the requesting social account.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->session = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->addMethods([
                'getYuSocialConfirmToken',
                'getYuSocialConfirmAccount',
                'unsYuSocialConfirmToken',
                'unsYuSocialConfirmAccount',
            ])
            ->onlyMethods(['isLoggedIn', 'loginById'])
            ->getMock();
        $this->session->method('getYuSocialConfirmToken')->willReturn('token');
        $this->session->method('getYuSocialConfirmAccount')->willReturn('facebook:fb-1');
        $this->socialLogin = $this->createMock(SocialLogin::class);
        $this->redirect = $this->createMock(Redirect::class);
        $this->redirect->method('setPath')->willReturnSelf();
        $redirectFactory = $this->createMock(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($this->redirect);

        $this->controller = new ConfirmPost(
            $redirectFactory,
            $this->session,
            $this->socialLogin,
            $this->createMock(ManagerInterface::class),
            $this->createMock(LoggerInterface::class)
        );
    }

    /**
     * The confirmation uses the session's token and requesting account, then logs the customer in.
     *
     * @return void
     */
    public function testConfirmedRequestLogsCustomerIn(): void
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(9);
        $this->socialLogin->expects($this->once())->method('confirmRegistration')
            ->with('token', 'facebook:fb-1')->willReturn($customer);
        $this->session->expects($this->once())->method('loginById')->with(9);
        $this->redirect->expects($this->once())->method('setPath')->with('customer/account');

        $this->controller->execute();
    }

    /**
     * A refused confirmation (wrong browser, expired link) logs nobody in.
     *
     * @return void
     */
    public function testRefusedConfirmationLogsNobodyIn(): void
    {
        $this->socialLogin->method('confirmRegistration')
            ->willThrowException(new LocalizedException(__('refused')));
        $this->session->expects($this->never())->method('loginById');
        $this->redirect->expects($this->once())->method('setPath')->with('customer/account/login');

        $this->controller->execute();
    }

    /**
     * A signed-in customer creates nothing and stays who they are.
     *
     * @return void
     */
    public function testLoggedInCustomerCreatesNothing(): void
    {
        $this->session->method('isLoggedIn')->willReturn(true);
        $this->socialLogin->expects($this->never())->method('confirmRegistration');
        $this->session->expects($this->never())->method('loginById');

        $this->controller->execute();
    }
}

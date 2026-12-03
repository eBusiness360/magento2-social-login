<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Controller\Social;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;
use Yu\SocialLogin\Model\SocialLogin;

class ConfirmPost implements HttpPostActionInterface
{
    public function __construct(
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly CustomerSession $customerSession,
        private readonly SocialLogin $socialLogin,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Create the account from the confirmed link and log the customer in.
     *
     * The link works only in the browser that asked for it (see SocialLogin::confirmRegistration()).
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        if ($this->customerSession->isLoggedIn()) {
            return $resultRedirect->setPath('customer/account');
        }
        try {
            $customer = $this->socialLogin->confirmRegistration(
                (string)$this->customerSession->getYuSocialConfirmToken(),
                (string)$this->customerSession->getYuSocialConfirmAccount()
            );
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());

            return $resultRedirect->setPath('customer/account/login');
        } catch (\Throwable $e) {
            $this->logger->error('[Yu_SocialLogin] confirm: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Unable to complete registration. Please try again.'));

            return $resultRedirect->setPath('customer/account/login');
        }
        $this->customerSession->unsYuSocialConfirmToken();
        $this->customerSession->unsYuSocialConfirmAccount();
        $this->customerSession->loginById((int)$customer->getId());
        $this->messageManager->addSuccessMessage(__('Your account has been created.'));

        return $resultRedirect->setPath('customer/account');
    }
}

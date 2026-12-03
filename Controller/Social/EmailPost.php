<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Controller\Social;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;
use Yu\SocialLogin\Exception\EmailInUseException;
use Yu\SocialLogin\Model\Data\SocialProfile;
use Yu\SocialLogin\Model\SocialLogin;

class EmailPost implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly CustomerSession $customerSession,
        private readonly SocialLogin $socialLogin,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Email a confirmation link to the manually entered address.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        $pending = $this->customerSession->getYuSocialPendingProfile();
        if (!$pending) {
            return $resultRedirect->setPath('customer/account/login');
        }
        $email = trim((string)$this->request->getParam('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->messageManager->addErrorMessage(__('Please enter a valid email address.'));

            return $resultRedirect->setPath('yu_social_login/social/emailform');
        }
        $profile = SocialProfile::fromArray((array)$pending);
        try {
            $this->socialLogin->requestRegistration($profile, $email);
        } catch (EmailInUseException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            $this->customerSession->unsYuSocialPendingProfile();

            return $resultRedirect->setPath('customer/account/login');
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());

            return $resultRedirect->setPath('yu_social_login/social/emailform');
        } catch (\Throwable $e) {
            $this->logger->error('[Yu_SocialLogin] emailpost: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addErrorMessage(__('Unable to complete registration. Please try again.'));

            return $resultRedirect->setPath('customer/account/login');
        }
        $this->customerSession->unsYuSocialPendingProfile();
        $this->customerSession->setYuSocialConfirmAccount($profile->getAccountKey());
        $this->messageManager->addNoticeMessage(__(
            'We have sent a confirmation link to %1. Open it in this browser within an hour to finish creating your account.',
            $email
        ));

        return $resultRedirect->setPath('customer/account/login');
    }
}

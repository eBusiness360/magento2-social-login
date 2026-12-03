<?php
declare(strict_types=1);

namespace Yu\SocialLogin\Controller\Social;

use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\View\Result\PageFactory;
use Yu\SocialLogin\Model\EmailConfirmation;

/**
 * Landing page of the confirmation link. It only shows a button: mail scanners
 * open links on their own, so the token is spent by the POST that follows.
 */
class Confirm implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly PageFactory $pageFactory,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly CustomerSession $customerSession,
        private readonly EmailConfirmation $emailConfirmation,
        private readonly ManagerInterface $messageManager
    ) {
    }

    /**
     * Move the token from the URL into the session, then render the confirmation page.
     *
     * The token must not stay in the address bar, where analytics scripts and
     * the Referer header would carry it to third parties.
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $token = (string)$this->request->getParam('token');
        if ($token !== '') {
            if ($this->emailConfirmation->find($token) === null) {
                return $this->rejectLink();
            }
            $this->customerSession->setYuSocialConfirmToken($token);

            return $this->resultRedirectFactory->create()->setPath('yu_social_login/social/confirm');
        }
        if ($this->emailConfirmation->find((string)$this->customerSession->getYuSocialConfirmToken()) === null) {
            return $this->rejectLink();
        }
        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->set(__('Confirm Email Address'));

        return $page;
    }

    /**
     * Send an invalid or expired link to the login page.
     *
     * @return ResultInterface
     */
    private function rejectLink(): ResultInterface
    {
        $this->customerSession->unsYuSocialConfirmToken();
        $this->messageManager->addErrorMessage(__('This confirmation link is invalid or has expired.'));

        return $this->resultRedirectFactory->create()->setPath('customer/account/login');
    }
}

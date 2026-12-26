<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Guest;

use KramKit\RequestQuote\Model\Guest\Identity;
use KramKit\RequestQuote\Model\PrintableOffer;
use KramKit\RequestQuote\Model\ProposalPdf\Download;
use KramKit\RequestQuote\Model\Query;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Store\Model\StoreManagerInterface;

class PrintOffer extends Portal implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Identity $identity,
        private readonly Query $query,
        private readonly PrintableOffer $printableOffer,
        private readonly StoreManagerInterface $stores,
        private readonly Download $pdf
    ) {
        parent::__construct($context, $identity);
    }

    public function execute(): ResultInterface
    {
        if (!$this->identity->isVerified()) {
            return $this->redirect();
        }

        $http = $this->context->getRequest();
        $id = $this->positiveInt($http->getParam('id'));
        $version = $this->positiveInt($http->getParam('version'));
        if ($id === null || $version === null) {
            throw new NotFoundException(__('Quote offer not found.'));
        }

        try {
            $quote = $this->query->getForGuest($id);
            $storeName = (string)$this->stores->getStore((int)$quote['store_id'])->getFrontendName();
            $offer = $this->printableOffer->build($quote, $version, $storeName, gmdate('Y-m-d H:i:s'));
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote offer not found.'), $exception);
        } catch (AuthorizationException) {
            return $this->redirect();
        } catch (LocalizedException) {
            $this->context->getMessageManager()->addErrorMessage(
                __('The printable offer could not be prepared. Please review your quote request.')
            );
            return $this->redirect('requestquote/guest/view', ['id' => $id]);
        }

        $pdfRequested = $http->getParam('format') === 'pdf';
        if ($pdfRequested && ($result = $this->pdf->create($offer)) !== null) {
            return $result;
        }

        return $this->page(__('Quote Proposal #%1, Version %2', $id, $version), [
            'printable_offer' => $offer,
            'offer_pdf_unavailable' => $pdfRequested,
        ])->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
    }
}

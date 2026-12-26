<?php

declare(strict_types=1);

namespace KramKit\RequestQuote\Controller\Request;

use KramKit\RequestQuote\Model\Config;
use KramKit\RequestQuote\Model\PrintableOffer;
use KramKit\RequestQuote\Model\ProposalPdf\Download;
use KramKit\RequestQuote\Model\Query;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Exception\NotFoundException;
use Magento\Store\Model\StoreManagerInterface;

class PrintOffer extends Account implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        Config $config,
        Session $customerSession,
        private readonly Query $query,
        private readonly PrintableOffer $printableOffer,
        private readonly StoreManagerInterface $stores,
        private readonly Download $pdf
    ) {
        parent::__construct($context, $config, $customerSession);
    }

    public function execute(): ResultInterface|ResponseInterface
    {
        if (!$this->authenticate()) {
            $response = $this->context->getResponse();
            if ($response instanceof HttpInterface) {
                $response->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
            }
            return $response;
        }

        $http = $this->context->getRequest();
        $id = $this->positiveInt($http->getParam('id'));
        $version = $this->positiveInt($http->getParam('version'));
        if ($id === null || $version === null) {
            throw new NotFoundException(__('Quote offer not found.'));
        }

        try {
            $request = $this->query->getForBuyer($id);
            $storeName = (string)$this->stores->getStore((int)$request['store_id'])->getFrontendName();
            $offer = $this->printableOffer->build($request, $version, $storeName, gmdate('Y-m-d H:i:s'));
        } catch (NoSuchEntityException $exception) {
            throw new NotFoundException(__('Quote offer not found.'), $exception);
        } catch (LocalizedException) {
            $this->context->getMessageManager()->addErrorMessage(
                __('The printable offer could not be prepared. Please review your quote request.')
            );
            return $this->redirect('requestquote/request/view', ['id' => $id, '_secure' => true, '_nosid' => true])
                ->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0', true);
        }

        $pdfRequested = $http->getParam('format') === 'pdf';
        if ($pdfRequested && ($result = $this->pdf->create($offer)) !== null) {
            return $result;
        }

        $page = $this->page(__('Quote Proposal #%1, Version %2', $id, $version), [
            'printable_offer' => $offer,
            'offer_pdf_unavailable' => $pdfRequested,
        ]);
        $page->setHeader('Referrer-Policy', 'same-origin', true);
        $page->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
        return $page;
    }
}

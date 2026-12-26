<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Api;

use KramKit\RequestQuote\Api\Data\CartPreviewInterface;
use KramKit\RequestQuote\Api\Data\RequestInterface;
use KramKit\RequestQuote\Api\Data\RequestPageInterface;

interface BuyerRequestsInterface
{
    /**
     * @param int $page
     * @return \KramKit\RequestQuote\Api\Data\RequestPageInterface
     */
    public function getList(int $page = 1): RequestPageInterface;

    /**
     * @param int $requestId
     * @return \KramKit\RequestQuote\Api\Data\RequestInterface
     */
    public function get(int $requestId): RequestInterface;

    /** @return \KramKit\RequestQuote\Api\Data\CartPreviewInterface */
    public function previewCart(): CartPreviewInterface;

    /**
     * @param string $fingerprint
     * @param string $idempotencyKey
     * @param string $message
     * @return \KramKit\RequestQuote\Api\Data\RequestInterface
     */
    public function submit(string $fingerprint, string $idempotencyKey, string $message = ''): RequestInterface;

    /**
     * @param int $requestId
     * @param int $version
     * @param string $action
     * @param string $message
     * @param \KramKit\RequestQuote\Api\Data\CounterLineInterface[] $counterLines
     * @return \KramKit\RequestQuote\Api\Data\RequestInterface
     */
    public function respond(
        int $requestId,
        int $version,
        string $action,
        string $message = '',
        array $counterLines = []
    ): RequestInterface;
}

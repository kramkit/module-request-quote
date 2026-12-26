<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Buyer;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Block\Product\AwareInterface;
use Magento\Framework\View\Element\Template;

class ListAction extends Template implements AwareInterface
{
    private ?ProductInterface $product = null;
    private ?string $quoteActionUrl = null;
    private ?string $addLabel = null;
    /** @var array<string, string|false> */
    private array $templateFiles = [];

    public function setProduct(ProductInterface $product): self
    {
        $this->product = $product;
        return $this;
    }

    public function getProduct(): ?ProductInterface
    {
        return $this->product;
    }

    public function toHtml(): string
    {
        if (!$this->getTemplate() || !in_array($this->product?->getTypeId(), ['simple', 'virtual', 'configurable'], true)) {
            return '';
        }
        return parent::toHtml();
    }

    /** A list reuses one block for every product. Resolve the theme override once for that block. */
    protected function _toHtml(): string
    {
        $template = $this->getTemplate();
        if (!$template) {
            return '';
        }
        $file = $this->templateFiles[$template] ??= $this->getTemplateFile();
        return $this->fetchView($file);
    }

    public function getAddLabel(): string
    {
        return $this->addLabel ??= (string)__('Add to Quote List');
    }

    /** JSON for a single-quoted data-post attribute. Encode HTML delimiters in the same pass. */
    public function getQuotePostData(int $productId): string
    {
        return json_encode(
            [
                'action' => $this->getQuoteActionUrl(),
                'data' => ['quote_action' => 'product', 'product' => $productId],
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_TAG | JSON_HEX_QUOT
        );
    }

    public function getQuoteActionUrl(): string
    {
        return $this->quoteActionUrl ??= $this->getUrl('requestquote/request/edit', ['_secure' => true]);
    }
}

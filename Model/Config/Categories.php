<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Config;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\Data\OptionSourceInterface;

class Categories implements OptionSourceInterface
{
    public function __construct(private readonly CollectionFactory $categories)
    {
    }

    public function toOptionArray(): array
    {
        $collection = $this->categories->create()->addAttributeToSelect('name')
            ->addFieldToFilter('level', ['gt' => 0])->setOrder('path', 'ASC');
        $names = [];
        $options = [];
        foreach ($collection as $category) {
            $names[$category->getId()] = (string)$category->getName();
            $parts = [];
            foreach ($category->getPathIds() as $id) {
                if (isset($names[$id])) {
                    $parts[] = $names[$id];
                }
            }
            $options[] = [
                'value' => (int)$category->getId(),
                'label' => __('%1 (#%2)', implode(' / ', $parts), $category->getId()),
            ];
        }
        return $options;
    }
}

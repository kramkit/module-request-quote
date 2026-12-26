<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Model\Config;

use KramKit\RequestQuote\Model\Admin\ReplyTemplates;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class ReplyTemplate extends Value
{
    public function beforeSave()
    {
        $text = ReplyTemplates::normalize($this->getValue());
        if ($text === null) {
            throw new LocalizedException(__('Enter a plain-text reply template of up to 2,000 characters.'));
        }
        $this->setValue($text);
        return parent::beforeSave();
    }
}

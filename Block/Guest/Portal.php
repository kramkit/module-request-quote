<?php
declare(strict_types=1);

namespace KramKit\RequestQuote\Block\Guest;

use KramKit\RequestQuote\Block\Buyer\QuotePage;

class Portal extends QuotePage
{
    public function portalUrl(string $action = 'index', array $params = []): string
    {
        return $this->getUrl('requestquote/guest/' . $action, ['_secure' => true, '_nosid' => true] + $params);
    }

    public function signInUrl(): string
    {
        return $this->portalUrl('signin');
    }

    public function guestActions(string $status): array
    {
        return array_values(array_diff($this->buyerActions($status), ['accept']));
    }
}

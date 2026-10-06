<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Page;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Switcher\RenderedStore;

/**
 * Records the store each page is rendered for, so the switcher bar marks the store a response was
 * rendered for even when store emulation has ended before the response is sent. Keyed on page
 * rendering rather than on emulation, because emulation also wraps work that renders no page (such
 * as sending an email) and must not change which store the bar marks.
 */
class RecordRenderedStore
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly RenderedStore $renderedStore
    ) {
    }

    /**
     * @param Page $subject
     * @param mixed $result
     * @param ResponseInterface $response
     * @return mixed
     */
    public function afterRenderResult(Page $subject, $result, ResponseInterface $response)
    {
        $this->renderedStore->set((int) $this->storeManager->getStore()->getId());

        return $result;
    }
}

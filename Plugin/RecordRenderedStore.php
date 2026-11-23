<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\View\Result\Page;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Switcher\RenderedStore;

/**
 * Records the store each page is rendered for, so the switcher bar marks the store a response was
 * rendered for even when store emulation has ended before the response is sent. Keyed on page
 * rendering rather than on emulation, because emulation also wraps work that renders no page (such
 * as sending an email) and must not change which store the bar marks.
 *
 * The store is also written into the page as a comment. Full Page Cache stores the body at this point,
 * so a cache hit carries the store its HTML was built for, which the request (the store cookie) can differ from.
 */
class RecordRenderedStore
{
    public const MARKER_PATTERN = '/<!--siteation-seed-store:(\d+)-->/';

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
        $storeId = (int) $this->storeManager->getStore()->getId();
        $this->renderedStore->set($storeId);

        if ($response instanceof HttpResponse) {
            $body = $response->getBody();
            if (is_string($body) && str_contains($body, '</body>') && !preg_match(self::MARKER_PATTERN, $body)) {
                $response->setBody(str_replace('</body>', '<!--siteation-seed-store:' . $storeId . '-->' . '</body>', $body));
            }
        }

        return $result;
    }
}

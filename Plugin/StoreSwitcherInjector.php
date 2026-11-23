<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Escaper;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Switcher\RenderedStore;

/**
 * Injects a dev "super sample site" switcher bar before </body> on every rendered storefront page.
 *
 * Injected in a before-sendResponse plugin (not layout, not a render plugin) on purpose:
 *  - the NFT base-layout-reset strips module <block> directives, so a layout block never renders;
 *  - doing it at send time runs on every request, Full Page Cache hit OR miss, so it never depends on
 *    being cached (which caused it to appear only on cache misses).
 * A marker comment guards against double injection.
 */
class StoreSwitcherInjector
{
    private const MARKER = '<!--siteation-seed-switcher-->';

    /** Stable hook for scan harnesses to exclude the bar, for example axe `exclude: ['[data-nebula-dev-bar]']`. */
    public const BAR_ATTRIBUTE = 'data-nebula-dev-bar';

    public const CONFIG_STORE_BAR = 'siteation_seed/dev/store_bar';

    /** Keeps every link at least 24x24 CSS px (WCAG 2.2 target size). */
    private const PILL = 'display:inline-flex;align-items:center;box-sizing:border-box;min-height:24px;min-width:24px;'
        . 'padding:6px 12px;border-radius:999px;';

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly Escaper $escaper,
        private readonly RenderedStore $renderedStore,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function beforeSendResponse(HttpResponse $subject): void
    {
        if (!$this->scopeConfig->isSetFlag(self::CONFIG_STORE_BAR, ScopeInterface::SCOPE_STORE)) {
            return;
        }

        $body = $subject->getBody();
        if (!is_string($body) || str_contains($body, self::MARKER) || !str_contains($body, '</body>')) {
            return;
        }
        if (!$this->isHtml($subject)) {
            return;
        }

        $html = $this->buildHtml($this->pageStoreId($body));
        if ($html !== '') {
            $subject->setBody(str_replace('</body>', self::MARKER . $html . '</body>', $body));
        }
    }

    private function isHtml(HttpResponse $response): bool
    {
        $header = $response->getHeader('Content-Type');

        return !$header || str_contains((string) $header->getFieldValue(), 'text/html');
    }

    /**
     * The store the HTML was built for: the marker cached with the page, else the store rendered in this request.
     * Null when neither is known, because the request store (the store cookie) can differ from a cached page's.
     *
     * @param string $body
     * @return int|null
     */
    private function pageStoreId(string $body): ?int
    {
        if (preg_match(RecordRenderedStore::MARKER_PATTERN, $body, $match)) {
            return (int) $match[1];
        }

        return $this->renderedStore->get();
    }

    private function buildHtml(?int $currentId): string
    {
        $links = [];
        foreach ($this->storeManager->getStores() as $store) {
            if (!$store->getIsActive()) {
                continue;
            }
            $name = $this->escaper->escapeHtml((string) $store->getName());
            if ((int) $store->getId() === $currentId) {
                $links[] = '<span style="' . self::PILL . 'background:#b05a30;color:#fff;font-weight:700">'
                    . $name . '</span>';
            } else {
                $url = $this->escaper->escapeUrl((string) $store->getBaseUrl());
                $links[] = '<a href="' . $url . '" style="' . self::PILL
                    . 'background:#2e5d4b;color:#fff;text-decoration:none">' . $name . '</a>';
            }
        }

        if (count($links) < 2) {
            return '';
        }

        return '<div ' . self::BAR_ATTRIBUTE . ' style="position:fixed;left:0;right:0;bottom:0;z-index:99999;'
            . 'display:flex;flex-wrap:wrap;'
            . "align-items:center;gap:8px;padding:8px 14px;background:#1b2924;color:#f6f3ec;"
            . "font:12px/1.4 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;"
            . 'box-shadow:0 -6px 18px -12px rgba(0,0,0,.6)">'
            . '<strong style="letter-spacing:.06em;text-transform:uppercase;font-size:11px;opacity:.8">'
            . 'Sample stores</strong>' . implode('', $links) . '</div>';
    }
}

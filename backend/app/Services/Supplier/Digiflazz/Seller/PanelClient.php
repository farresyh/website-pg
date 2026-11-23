<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * ADR-146 decision 12: the Digiflazz buyer panel's own JSON API, read with
 * the founder's pasted session cookie (decision 8). Shapes read live
 * 2026-11-23. Every call, GET included, needs the page's CSRF token, so the
 * client reads it from the product page first. Calls are paced; a 429 backs
 * off a bounded number of times; anything else unexpected throws
 * (decision 11). Read-only in Phase 1.
 */
final class PanelClient
{
    public const BASE_URL = 'https://member.digiflazz.com';

    public const GAMES_CATEGORY = 'Games';

    private const PER_PAGE = 100;

    private const PACE_MS = 500;

    private const BACKOFF_SECONDS = [5, 15, 45];

    private ?string $csrf = null;

    public function __construct(private readonly string $cookie) {}

    /**
     * Every SKU in the panel's Games category (all our Digiflazz packages
     * sit there, checked on prod 2026-11-23).
     *
     * @return list<array{id: string, code: string, product: string, seller: string, sellerSkuId: ?string, price: int, enabled: bool}>
     */
    public function gameProducts(): array
    {
        $category = collect($this->data('/api/v1/buyer/product/category'))->firstWhere('name', self::GAMES_CATEGORY);

        if (! is_array($category) || ! is_string($category['id'] ?? null)) {
            throw PanelException::shape('category list', 'no "'.self::GAMES_CATEGORY.'" category');
        }

        $products = [];
        $page = 1;

        do {
            $body = $this->get("/api/v1/buyer/product/category/{$category['id']}/page", ['page' => $page, 'per_page' => self::PER_PAGE]);
            $last = $body['meta']['last_page'] ?? null;

            if (! is_int($last) || ! is_array($body['data'] ?? null)) {
                throw PanelException::shape('product list', 'no `data` list or `meta.last_page`');
            }

            foreach ($body['data'] as $row) {
                // A product slot with no SKU: empty code, seller "-", null price (6 of 1,595 rows on
                // 2026-11-23). Nothing can be ours or held, so it is not a SKU. Every other row stays strict.
                if (is_array($row) && ($row['code'] ?? null) === '') {
                    continue;
                }

                if (! is_string($row['id'] ?? null) || ! is_string($row['code'] ?? null) || ! is_string($row['seller'] ?? null) || ! is_numeric($row['price'] ?? null) || ! is_bool($row['status'] ?? null) || ! is_string($row['product_id'] ?? null)) {
                    throw PanelException::shape('product list', 'a row without id, code, product_id, seller, price or status');
                }

                // `product_id` is the denomination both codes of a pair belong to; `seller_sku_id` is the
                // seller SKU chosen (one seller can list several); `status` is the buyer's own
                // on/off switch for the code in the panel.
                $products[] = [
                    'id' => $row['id'], 'code' => $row['code'], 'product' => $row['product_id'], 'seller' => $row['seller'],
                    'sellerSkuId' => is_string($row['seller_sku_id'] ?? null) && $row['seller_sku_id'] !== '' ? $row['seller_sku_id'] : null,
                    'price' => (int) $row['price'], 'enabled' => $row['status'],
                ];
            }
        } while ($page++ < $last);

        return $products;
    }

    /** @return list<SellerOffer> */
    public function sellers(string $productId): array
    {
        return array_map(fn ($row) => SellerOffer::fromPanel(is_array($row) ? $row : []), $this->data("/api/v1/buyer/product/seller/{$productId}"));
    }

    /** @return list<mixed> */
    private function data(string $path): array
    {
        $data = $this->get($path)['data'] ?? null;

        if (! is_array($data) || ! array_is_list($data)) {
            throw PanelException::shape($path, 'no `data` list');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function get(string $path, array $query = []): array
    {
        $this->csrf ??= $this->readCsrf();

        foreach ([...self::BACKOFF_SECONDS, null] as $backoff) {
            Sleep::for(self::PACE_MS)->milliseconds();

            $response = $this->request()->withHeaders(['X-CSRF-TOKEN' => $this->csrf, 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
                ->get(self::BASE_URL.$path, $query);

            if ($response->status() !== 429 || $backoff === null) {
                break;
            }

            Sleep::for($backoff)->seconds();
        }

        $this->guard($response, $path);

        $body = $response->json();

        if (! is_array($body)) {
            throw PanelException::shape($path, 'not JSON');
        }

        return $body;
    }

    private function readCsrf(): string
    {
        $response = $this->request()->get(self::BASE_URL.'/buyer-area/product');
        $this->guard($response, 'product page');

        // Attribute order is the page's choice.
        if (! preg_match('/<meta(?=[^>]*\bname=["\']csrf-token["\'])[^>]*\bcontent=["\']([^"\']+)["\']/i', $response->body(), $m)) {
            throw PanelException::shape('product page', 'no csrf-token meta');
        }

        return $m[1];
    }

    private function guard(Response $response, string $step): void
    {
        $status = $response->status();

        // Laravel answers an expired session with 401/419 on the API and a redirect to login on a page.
        if (in_array($status, [401, 419], true) || $response->redirect()) {
            throw PanelException::sessionExpired($status);
        }

        if (! $response->successful()) {
            throw PanelException::shape($step, "HTTP {$status}");
        }
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders(['Cookie' => $this->cookie])->withoutRedirecting()->timeout(30);
    }
}

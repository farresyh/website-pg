<?php

namespace App\Services\Supplier\Digiflazz\Seller;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * ADR-146 decision 12: the Digiflazz buyer panel's own JSON API, read with
 * the founder's pasted session cookie (decision 8). Shapes read live
 * 2026-11-23. Every call, GET included, needs the page's CSRF token, so the
 * client reads it from the product page first. Calls are paced; a 429 backs
 * off a bounded number of times; anything else unexpected throws
 * (decision 11). Phase 2 saves a seller the way the panel's own "Pilih
 * Seller" does (its `selectSeller`, read from the public bundle
 * 2026-11-29): the product row as listed, its seller fields replaced by the
 * chosen seller SKU's row, POSTed to `update/multiple`. GET and POST share
 * one paced request path (S6), since Digiflazz allows automated use only
 * when it is not called too fast (S4).
 *
 * The panel renews its 48-hour session on every page with fresh cookies
 * (laravel_token, session, XSRF; checked live 2026-11-28). The client keeps
 * them like a browser does, and `cookie()` hands them back for the
 * optimizer to store, so the session lasts as long as the runs keep going.
 */
final class PanelClient
{
    public const BASE_URL = 'https://member.digiflazz.com';

    public const GAMES_CATEGORY = 'Games';

    private const PER_PAGE = 100;

    private const PACE_MS = 500;

    private const BACKOFF_SECONDS = [5, 15, 45];

    private ?string $csrf = null;

    /** @var array<string, string> cookie name => value, in the order first seen */
    private array $cookies = [];

    public function __construct(string $cookie)
    {
        foreach (explode(';', $cookie) as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');

            if ($name !== '') {
                $this->cookies[$name] = $value;
            }
        }
    }

    /** The cookies as they stand now, renewals included, as a Cookie header. */
    public function cookie(): string
    {
        return implode('; ', array_map(fn ($name, $value) => "{$name}={$value}", array_keys($this->cookies), $this->cookies));
    }

    /**
     * Every SKU in the panel's Games category (all our Digiflazz packages
     * sit there, checked on prod 2026-11-23).
     *
     * @return list<array{id: string, code: string, product: string, seller: string, sellerSkuId: ?string, price: int, enabled: bool, raw: array<string, mixed>}>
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
                    'price' => (int) $row['price'], 'enabled' => $row['status'], 'raw' => $row,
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

    /**
     * One product row's seller list as the panel sends it, for a save: its
     * fields go into the payload untouched (S1, read just before the save).
     *
     * @return list<array<string, mixed>>
     */
    public function sellerRows(string $productId): array
    {
        return array_values(array_filter($this->data("/api/v1/buyer/product/seller/{$productId}"), 'is_array'));
    }

    /**
     * Saves one product row onto one seller SKU. Returns null when the panel
     * took it, or the panel's errors on a 422 (a seller the pair holds:
     * "Produk dan Seller sudah ada sebelumnya"). Anything else throws.
     *
     * @param  array<string, mixed>  $product  the row as `gameProducts()` listed it (`raw`)
     * @param  array<string, mixed>  $seller  the chosen row from `sellerRows()`
     * @return list<string>|null
     */
    public function save(array $product, array $seller): ?array
    {
        foreach (['id', 'id_int', 'seller', 'seller_sku_code', 'connectionType', 'price'] as $key) {
            if (! array_key_exists($key, $seller)) {
                throw PanelException::shape('seller list', "missing `{$key}` for a save");
            }
        }

        $item = [...$product,
            'seller' => $seller['seller'], 'seller_sku_id' => $seller['id'], 'seller_sku_id_int' => $seller['id_int'],
            'seller_connection_type' => $seller['connectionType'], 'seller_sku_code' => $seller['seller_sku_code'],
            'seller_sku_desc' => $seller['deskripsi'] ?? null, 'price' => $seller['price'], 'stock' => $seller['stock'] ?? 0,
            'unlimited_stock' => $seller['unlimited_stock'] ?? false, 'seller_details' => $seller['seller_details'] ?? null,
            'status_sellerSku' => $seller['status_sellerSku'] ?? null, 'faktur' => $seller['faktur'] ?? false,
            'start_cut_off' => $seller['start_cut_off'] ?? null, 'end_cut_off' => $seller['end_cut_off'] ?? null,
            // As the panel does: a jabber seller is never multi.
            'multi' => $seller['connectionType'] !== 'jabber' && (bool) ($seller['multi'] ?? false),
            'multi_counter' => $seller['multi_counter'] ?? null, 'change' => true,
        ];

        $response = $this->send('post', '/api/v1/buyer/product/update/multiple', ['products' => [$item]], refuse: 422);

        if ($response->status() === 422) {
            $errors = $response->json('errors');

            return is_array($errors) ? array_values(array_map(fn ($e) => is_string($e) ? $e : json_encode($e), Arr::flatten($errors))) : ['HTTP 422'];
        }

        return null;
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
        $body = $this->send('get', $path, $query)->json();

        if (! is_array($body)) {
            throw PanelException::shape($path, 'not JSON');
        }

        return $body;
    }

    /**
     * The one paced, backed-off API call, GET or POST. `$refuse` is a status
     * the caller handles itself (422 on a save); any other failure throws.
     */
    private function send(string $method, string $path, array $data = [], ?int $refuse = null): Response
    {
        $this->csrf ??= $this->readCsrf();

        foreach ([...self::BACKOFF_SECONDS, null] as $backoff) {
            Sleep::for(self::PACE_MS)->milliseconds();

            $request = $this->request()->withHeaders(['X-CSRF-TOKEN' => $this->csrf, 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
            $response = $method === 'post' ? $request->post(self::BASE_URL.$path, $data) : $request->get(self::BASE_URL.$path, $data);

            if ($response->status() !== 429 || $backoff === null) {
                break;
            }

            Sleep::for($backoff)->seconds();
        }

        if ($refuse !== null && $response->status() === $refuse) {
            $this->keepCookies($response);

            return $response;
        }

        $this->guard($response, $path);

        return $response;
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
        $this->keepCookies($response);
        $status = $response->status();

        // Laravel answers an expired session with 401/419 on the API and a redirect to login on a page.
        if (in_array($status, [401, 419], true) || $response->redirect()) {
            throw PanelException::sessionExpired($status);
        }

        if (! $response->successful()) {
            throw PanelException::shape($step, "HTTP {$status}");
        }
    }

    /**
     * ponytail: one host, every cookie on path `/`, so a name => value map is
     * the whole jar. A cookie set to expire (Max-Age <= 0, or an Expires in
     * the past) is dropped, as a browser would.
     */
    private function keepCookies(Response $response): void
    {
        foreach ($response->toPsrResponse()->getHeader('Set-Cookie') as $header) {
            $parts = explode(';', $header);
            [$name, $value] = array_pad(explode('=', trim(array_shift($parts)), 2), 2, '');

            if ($name === '') {
                continue;
            }

            $expired = false;

            foreach ($parts as $attribute) {
                [$key, $arg] = array_pad(explode('=', trim($attribute), 2), 2, '');
                $key = strtolower($key);

                if ($key === 'max-age') {
                    $expired = (int) $arg <= 0;
                    break; // Max-Age wins over Expires.
                }

                if ($key === 'expires' && ($at = strtotime($arg)) !== false) {
                    $expired = $at <= time();
                }
            }

            if ($expired) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $value;
            }
        }
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders(['Cookie' => $this->cookie()])->withoutRedirecting()->timeout(30);
    }
}

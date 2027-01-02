<?php

declare(strict_types=1);

namespace App\Extensions\ChatbotEcommerce\System\Services;

use App\Extensions\Chatbot\System\Models\Chatbot;
use App\Extensions\ChatbotEcommerce\System\Tools\ShopifyToolHandler;
use App\Extensions\ChatbotEcommerce\System\Tools\WooCommerceToolHandler;
use App\Extensions\ChatbotEcommerce\System\Tools\SallaToolHandler;
use Illuminate\Support\Facades\Log;

class EcommerceToolService
{
    /**
     * Handle an OpenAI-format tool call.
     * $call['function']['arguments'] is a JSON string.
     */
    public function handleToolCall(Chatbot $chatbot, string $function, array $call): ?string
    {
        $functionArgs = (array) json_decode($call['function']['arguments']);

        return $this->resolveToolCall($chatbot, $function, $functionArgs);
    }

    /**
     * Handle an Anthropic-format tool call.
     * $input is already a parsed array.
     */
    public function handleAnthropicToolCall(Chatbot $chatbot, string $function, array $input): ?string
    {
        return $this->resolveToolCall($chatbot, $function, $input);
    }

    /**
     * Handle a Gemini-format function call.
     * $args is already a parsed array.
     */
    public function handleGeminiToolCall(Chatbot $chatbot, string $function, array $args): ?string
    {
        return $this->resolveToolCall($chatbot, $function, $args);
    }

    /**
     * Core tool call logic shared across all providers.
     *
     * @param  array<string, mixed>  $functionArgs
     */
    private function resolveToolCall(Chatbot $chatbot, string $function, array $functionArgs): ?string
    {
        // Shopify Tools
        if (
            $chatbot->is_shop &&
            $chatbot->shop_source == 'shopify' &&
            in_array($function, ['getProducts', 'getPaymentGateway'])
        ) {
            $shopifyToolHandler = new ShopifyToolHandler(
                $chatbot->shopify_domain,
                $chatbot->shopify_access_token
            );

            switch ($function) {
                case 'getProducts':
                    $sRes = $shopifyToolHandler->handleToolCall($function, $functionArgs);

                    if (empty($sRes['products'])) {
                        $sRes = $shopifyToolHandler->handleToolCall('getProducts', ['']);

                        return '<p>Didn\'t find a perfect match, but these could be just what you need!</p>' . strval($shopifyToolHandler->parseProducts($sRes['products'] ?? []));
                    }

                    return strval($shopifyToolHandler->parseProducts($sRes['products'] ?? []));
                case 'getPaymentGateway':
                    $gateway = $functionArgs['gateway'] ?? '';
                    $getGateway = $shopifyToolHandler->getPaymentGateways($gateway);

                    if (empty($getGateway['message'])) {
                        return 'We are sorry, but the requested payment gateway is not available in our store. Please choose from the available payment methods.';
                    }

                    return $getGateway['message'];
            }
        }

        // WooCommerce Tools
        if (
            $chatbot->is_shop &&
            $chatbot->shop_source == 'woocommerce' &&
            in_array($function, ['getProducts', 'getPaymentGateway', 'getShippingMethods', 'getCoupons', 'getProductReviews'])
        ) {
            $wooToolHandler = new WooCommerceToolHandler(
                $chatbot->woocommerce_domain,
                $chatbot->woocommerce_consumer_key,
                $chatbot->woocommerce_consumer_secret
            );

            switch ($function) {
                case 'getProducts':
                    $args = [
                        'search'        => $functionArgs['query'] ?? '',
                        'search_fields' => ['name', 'description', 'short_description'],
                        'orderby'       => $functionArgs['orderby'] ?? 'date',
                        'order'         => $functionArgs['order'] ?? 'desc',
                        'per_page'      => 5,
                        'min_price'     => $functionArgs['min_price'] ?? '',
                        'max_price'     => $functionArgs['max_price'] ?? '',
                    ];

                    if (isset($functionArgs['stock_status']) && $functionArgs['stock_status'] === 'instock') {
                        $args['stock_status'] = 'instock';
                    }

                    $products = $wooToolHandler->getProducts($args);

                    Log::info(print_r($args, true));

                    if (empty($products)) {
                        $products = $wooToolHandler->getProducts([
                            'orderby'  => 'popularity',
                            'order'    => 'desc',
                            'per_page' => 5,
                        ]);

                        return '<p>Didn\'t find a perfect match, but these could be just what you need!</p>' . strval($wooToolHandler->parseProducts($products));
                    }

                    return strval($wooToolHandler->parseProducts($products));
                case 'getPaymentGateway':
                    $gateway = $functionArgs['gateway'] ?? '';
                    $getGateway = $wooToolHandler->getPaymentGateways($gateway);

                    if (empty($getGateway)) {
                        return 'We are sorry, but the requested payment gateway is not available in our store. Please choose from the available payment methods.';
                    }

                    return $getGateway;
                case 'getShippingMethods':
                    $getMethod = $wooToolHandler->getShippingMethods();

                    if (empty($getMethod)) {
                        return 'We are sorry, but there are no shipping methods available in our store at the moment.';
                    }

                    return $getMethod;
                case 'getCoupons':
                    $getCoupon = $wooToolHandler->getCoupons();

                    if (empty($getCoupon)) {
                        return 'We are sorry, but there are no shipping methods available in our store at the moment.';
                    }

                    return $getCoupon;
                case 'getProductReviews':
                    $product_id = $functionArgs['productID'] ?? '';
                    $getReview = $wooToolHandler->getProductReviews($product_id);

                    if (empty($getReview)) {
                        return 'No reviews available for this product at the moment.';
                    }

                    return $getReview;
            }
        }

        // Salla Tools
        if (
            $chatbot->is_shop &&
            $chatbot->shop_source == 'salla' &&
            $chatbot->sallaConnection &&
            in_array($function, ['getProducts', 'getCategories', 'getOrders'])
        ) {
            $sallaToolHandler = new SallaToolHandler($chatbot->sallaConnection);

            switch ($function) {
                case 'getProducts':
                    $rawQuery = $functionArgs['query'] ?? '';
                    $orderby  = $functionArgs['orderby'] ?? 'popularity';
                    $order    = $functionArgs['order'] ?? 'desc';

                    // Strip generic catalog words — Salla returns 0 for them
                    $keyword = $this->sanitizeSallaKeyword($rawQuery);

                    $result   = $sallaToolHandler->handleToolCall($function, [$keyword, $orderby, $order]);
                    $products = $result['products'] ?? [];

                    // If a real keyword search returned nothing, fall back to catalog
                    if (empty($products) && $keyword !== '') {
                        $fallback = $sallaToolHandler->handleToolCall($function, ['', 'popularity', 'desc']);
                        $products = $fallback['products'] ?? [];
                    }

                    if (empty($products)) {
                        return '<p>Didn\'t find a perfect match, but these could be just what you need!</p>' . strval($sallaToolHandler->parseProducts($products));
                    }

                    return strval($sallaToolHandler->parseProducts($products));
                case 'getCategories':
                    $result = $sallaToolHandler->handleToolCall('getCategories', []);
                    $categories = $result['categories'] ?? [];

                    if (empty($categories)) {
                        return 'No categories available in your store.';
                    }

                    $categoryList = implode(', ', array_column($categories, 'name'));
                    return "Available categories: {$categoryList}";
                case 'getOrders':
                    return $this->sallaOrderLookup($sallaToolHandler, $functionArgs);
            }
        }

        return null;
    }

    /**
     * Handle an OpenAI-format tool call, returning structured data with optional UI rendering.
     *
     * @return array{ai_content: string, ui: string|null}|null
     */
    public function handleToolCallWithUi(Chatbot $chatbot, string $function, array $call): ?array
    {
        $functionArgs = (array) json_decode($call['function']['arguments']);

        return $this->resolveToolCallWithUi($chatbot, $function, $functionArgs);
    }

    /**
     * Handle an Anthropic-format tool call, returning structured data with optional UI rendering.
     *
     * @return array{ai_content: string, ui: string|null}|null
     */
    public function handleAnthropicToolCallWithUi(Chatbot $chatbot, string $function, array $input): ?array
    {
        return $this->resolveToolCallWithUi($chatbot, $function, $input);
    }

    /**
     * Handle a Gemini-format function call, returning structured data with optional UI rendering.
     *
     * @return array{ai_content: string, ui: string|null}|null
     */
    public function handleGeminiToolCallWithUi(Chatbot $chatbot, string $function, array $args): ?array
    {
        return $this->resolveToolCallWithUi($chatbot, $function, $args);
    }

    /**
     * Core tool call logic that returns both AI-consumable text and optional UI rendering.
     *
     * @param  array<string, mixed>  $functionArgs
     *
     * @return array{ai_content: string, ui: string|null}|null
     */
    private function resolveToolCallWithUi(Chatbot $chatbot, string $function, array $functionArgs): ?array
    {
        // Shopify Tools
        if (
            $chatbot->is_shop &&
            $chatbot->shop_source == 'shopify' &&
            in_array($function, ['getProducts', 'getPaymentGateway'])
        ) {
            $shopifyToolHandler = new ShopifyToolHandler(
                $chatbot->shopify_domain,
                $chatbot->shopify_access_token
            );

            switch ($function) {
                case 'getProducts':
                    $sRes = $shopifyToolHandler->handleToolCall($function, $functionArgs);
                    $products = $sRes['products'] ?? [];
                    $noExactMatch = false;

                    if (empty($products)) {
                        $sRes = $shopifyToolHandler->handleToolCall('getProducts', ['']);
                        $products = $sRes['products'] ?? [];
                        $noExactMatch = true;
                    }

                    return [
                        'ai_content' => $noExactMatch
                            ? "تنبيه: لا يوجد تطابق دقيق والمنتج المطلوب غير متوفر بهذه المواصفات. القائمة التالية اقتراحات فقط وليست مطابقة:\n" . $this->productsToText($products)
                            : $this->productsToText($products),
                        'ui' => strval($shopifyToolHandler->parseProducts($products)),
                    ];
                case 'getPaymentGateway':
                    $gateway = $functionArgs['gateway'] ?? '';
                    $getGateway = $shopifyToolHandler->getPaymentGateways($gateway);
                    $message = $getGateway['message'] ?? 'We are sorry, but the requested payment gateway is not available in our store.';

                    return ['ai_content' => $message, 'ui' => null];
            }
        }

        // WooCommerce Tools
        if (
            $chatbot->is_shop &&
            $chatbot->shop_source == 'woocommerce' &&
            in_array($function, ['getProducts', 'getPaymentGateway', 'getShippingMethods', 'getCoupons', 'getProductReviews'])
        ) {
            $wooToolHandler = new WooCommerceToolHandler(
                $chatbot->woocommerce_domain,
                $chatbot->woocommerce_consumer_key,
                $chatbot->woocommerce_consumer_secret
            );

            switch ($function) {
                case 'getProducts':
                    $args = [
                        'search'        => $functionArgs['query'] ?? '',
                        'search_fields' => ['name', 'description', 'short_description'],
                        'orderby'       => $functionArgs['orderby'] ?? 'date',
                        'order'         => $functionArgs['order'] ?? 'desc',
                        'per_page'      => 5,
                        'min_price'     => $functionArgs['min_price'] ?? '',
                        'max_price'     => $functionArgs['max_price'] ?? '',
                    ];

                    if (isset($functionArgs['stock_status']) && $functionArgs['stock_status'] === 'instock') {
                        $args['stock_status'] = 'instock';
                    }

                    $products = $wooToolHandler->getProducts($args);
                    $noExactMatch = false;

                    if (empty($products)) {
                        $products = $wooToolHandler->getProducts([
                            'orderby'  => 'popularity',
                            'order'    => 'desc',
                            'per_page' => 5,
                        ]);
                        $noExactMatch = true;
                    }

                    return [
                        'ai_content' => $noExactMatch
                            ? "تنبيه: لا يوجد تطابق دقيق والمنتج المطلوب غير متوفر بهذه المواصفات. القائمة التالية اقتراحات فقط وليست مطابقة:\n" . $this->productsToText($products)
                            : $this->productsToText($products),
                        'ui' => strval($wooToolHandler->parseProducts($products)),
                    ];
                case 'getPaymentGateway':
                    $gateway = $functionArgs['gateway'] ?? '';
                    $getGateway = $wooToolHandler->getPaymentGateways($gateway);
                    $message = is_string($getGateway) ? $getGateway : 'We are sorry, but the requested payment gateway is not available in our store.';

                    return ['ai_content' => $message, 'ui' => null];
                case 'getShippingMethods':
                    $getMethod = $wooToolHandler->getShippingMethods();
                    $message = empty($getMethod) ? 'We are sorry, but there are no shipping methods available in our store at the moment.' : $getMethod;

                    return ['ai_content' => $message, 'ui' => null];
                case 'getCoupons':
                    $getCoupon = $wooToolHandler->getCoupons();
                    $message = empty($getCoupon) ? 'We are sorry, but there are no coupons available in our store at the moment.' : $getCoupon;

                    return ['ai_content' => $message, 'ui' => null];
                case 'getProductReviews':
                    $product_id = $functionArgs['productID'] ?? '';
                    $getReview = $wooToolHandler->getProductReviews($product_id);
                    $message = empty($getReview) ? 'No reviews available for this product at the moment.' : $getReview;

                    return ['ai_content' => $message, 'ui' => null];
            }
        }

        // Salla Tools
        if (
            $chatbot->is_shop &&
            $chatbot->shop_source == 'salla' &&
            $chatbot->sallaConnection &&
            in_array($function, ['getProducts', 'getCategories', 'getOrders'])
        ) {
            $sallaToolHandler = new SallaToolHandler($chatbot->sallaConnection);

            switch ($function) {
                case 'getProducts':
                    $rawQuery = (string) ($functionArgs['query'] ?? '');
                    $orderby  = $functionArgs['orderby'] ?? 'popularity';
                    $order    = $functionArgs['order'] ?? 'desc';
                    $categoryId = $functionArgs['category_id'] ?? null;
                    $lang = $this->detectLang($rawQuery);

                    $keyword      = $this->sanitizeSallaKeyword($rawQuery);
                    $noExactMatch = false;

                    $result   = $sallaToolHandler->handleToolCall($function, [$keyword, $orderby, $order, $categoryId]);
                    $products = $result['products'] ?? [];

                    if (empty($products) && $keyword !== '') {
                        $fallback = $sallaToolHandler->handleToolCall($function, ['', 'popularity', 'desc', $categoryId]);
                        $products = $fallback['products'] ?? [];
                        $noExactMatch = true;
                    }

                    if (empty($products)) {
                        return [
                            'ai_content' => $lang === 'en'
                                ? 'No products are currently available in the store. Tell the customer honestly that the requested item is not available.'
                                : 'لا توجد منتجات متاحة حاليًا في المتجر. أخبر العميل بصراحة أن المنتج المطلوب غير متوفر.',
                            'ui'         => null,
                        ];
                    }

                    // Requested colour/size not present in any variant/title => unavailable.
                    if (! $noExactMatch && $this->requestedAttributesMissing($rawQuery, $products)) {
                        $noExactMatch = true;
                    }

                    [$products, $note] = $this->sortFilterProducts($products, $functionArgs, $rawQuery, $lang);

                    if (empty($products)) {
                        return [
                            'ai_content' => $lang === 'en'
                                ? 'No products match the requested price range. Tell the customer honestly; do not invent products.'
                                : 'لا توجد منتجات ضمن نطاق السعر المطلوب. أخبر العميل بصراحة ولا تخترع منتجات.',
                            'ui' => null,
                        ];
                    }

                    $prefix = '';
                    if ($noExactMatch) {
                        $prefix = $lang === 'en'
                            ? "IMPORTANT: There is NO exact match — the requested item/specification is NOT available. You MUST tell the customer this explicitly first. The following are SUGGESTIONS only (اقتراحات), not matches:\n"
                            : "تنبيه مهم: لا يوجد تطابق دقيق — المنتج أو المواصفات المطلوبة غير متوفرة. يجب إخبار العميل بذلك صراحة أولًا. القائمة التالية اقتراحات فقط وليست مطابقة للطلب:\n";
                    }
                    if ($note !== '') {
                        $prefix .= $note . "\n";
                    }

                    return [
                        'ai_content' => $prefix . $this->productsToText($products, $lang),
                        'ui' => strval($sallaToolHandler->parseProducts($products)),
                    ];
                case 'getCategories':
                    $result = $sallaToolHandler->handleToolCall('getCategories', []);
                    $categories = $result['categories'] ?? [];

                    if (empty($categories)) {
                        $message = 'No categories available in your store.';
                    } else {
                        $categoryList = implode(', ', array_column($categories, 'name'));
                        $message = "Available categories: {$categoryList}";
                    }

                    return ['ai_content' => $message, 'ui' => null];
                case 'getOrders':
                    return ['ai_content' => $this->sallaOrderLookup($sallaToolHandler, $functionArgs), 'ui' => null];
            }
        }

        return null;
    }

    /**
     * Returns true when the query is a generic broad catalog request with no real search intent.
     * Words like "product", "products", "item", "items" etc. match everything literally in Salla
     * and return 0 results. We detect and strip them so the API returns the default catalog.
     */
    private function isBroadCatalogQuery(string $query): bool
    {
        if (empty(trim($query))) {
            return true;
        }

        $broadTerms = [
            'product', 'products', 'item', 'items', 'all', 'everything',
            'anything', 'catalog', 'catalogue', 'stuff', 'thing', 'things',
            'منتج', 'منتجات', 'كل', 'الكل', 'البضائع', 'بضاعة',
        ];

        $normalized = mb_strtolower(trim($query));

        return in_array($normalized, $broadTerms, true);
    }

    /**
     * Sanitize a Salla keyword: returns an empty string when the query is broad/generic
     * so the API falls back to returning the default catalog instead of 0 results.
     */
    private function sanitizeSallaKeyword(string $query): string
    {
        if ($this->isBroadCatalogQuery($query)) {
            Log::info('EcommerceToolService: broad catalog query — sending no keyword to Salla', [
                'original_query' => $query,
            ]);

            return '';
        }

        // Store product names are often Arabic while the model may send an
        // English query (dress/pants) which Salla matches literally -> 0.
        $map = [
            'فسطان' => 'فستان', 'فساتين' => 'فستان', 'فستانات' => 'فستان',
            'أحذية' => 'حذاء', 'احذية' => 'حذاء', 'جزمة' => 'حذاء', 'شوز' => 'حذاء',
            'بنطلونات' => 'بنطلون', 'بلوزات' => 'بلوزة',
            'dress' => 'فستان', 'dresses' => 'فستان',
            'pants' => 'بنطلون', 'trousers' => 'بنطلون', 'jeans' => 'بنطلون',
            'blouse' => 'بلوزة', 'shirt' => 'قميص', 'jacket' => 'جاكيت',
            'skirt' => 'تنورة', 'shoes' => 'حذاء', 'bag' => 'شنطة',
        ];
        // Drop price/intent words (incl. the common typo سهر for سعر) — they
        // are not product keywords and make Salla return 0 results.
        $drop = ['كم', 'سعر', 'سهر', 'ثمن', 'بكام', 'بكم', 'price', 'cost', 'how', 'much',
            'أرخص', 'ارخص', 'أغلى', 'اغلى', 'cheapest', 'expensive', 'cheaper',
            'عندك', 'عندكم', 'في', 'هل', 'يوجد', 'متوفر', 'أريد', 'اريد', 'عايز', 'عاوز'];
        $words = preg_split('/\s+/', trim($query)) ?: [];
        $words = array_values(array_filter($words, fn ($w) => ! in_array(mb_strtolower($w), $drop, true)));
        $words = array_map(fn ($w) => $map[mb_strtolower($w)] ?? $w, $words);

        return implode(' ', $words);
    }

    /**
     * Converts a products array into a plain-text summary for AI consumption.
     *
     * @param  array<int, array<string, mixed>>  $products
     */
    private function productsToText(array $products, string $lang = 'ar'): string
    {
        if (empty($products)) {
            return $lang === 'en' ? 'No products were found.' : 'لم يتم العثور على منتجات.';
        }

        $lines = [$lang === 'en'
            ? 'I found ' . count($products) . ' product(s) in the store:'
            : 'وجدت لك ' . count($products) . ' منتجًا من المتجر:'];
        foreach ($products as $product) {
            $line = '- ' . ($product['title'] ?? ($lang === 'en' ? 'Product' : 'منتج'));
            if (! empty($product['price'])) {
                $line .= ($lang === 'en' ? ' — Price: ' : ' — السعر: ') . $product['price'];
            }
            foreach ($product['options'] ?? [] as $option) {
                if (! empty($option['values'])) {
                    $line .= ' — ' . ($option['name'] ?? '') . ': ' . implode('/', $option['values']);
                }
            }
            if (! empty($product['url'])) {
                $line .= ' — ' . $product['url'];
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    private function detectLang(string $text): string
    {
        return preg_match('/\p{Arabic}/u', $text) ? 'ar' : 'en';
    }

    private function priceValue(array $product): float
    {
        return (float) preg_replace('/[^0-9.]/', '', (string) ($product['price'] ?? '0'));
    }

    /**
     * Sort by price for cheapest/most-expensive intents (single answer),
     * apply min/max price filter client-side.
     *
     * @return array{0: array, 1: string} [products, note for the model]
     */
    private function sortFilterProducts(array $products, array $args, string $rawQuery, string $lang): array
    {
        $note = '';
        $min = isset($args['min_price']) && $args['min_price'] !== '' ? (float) $args['min_price'] : null;
        $max = isset($args['max_price']) && $args['max_price'] !== '' ? (float) $args['max_price'] : null;
        if ($min !== null || $max !== null) {
            $products = array_values(array_filter($products, function ($p) use ($min, $max) {
                $price = $this->priceValue($p);
                return ($min === null || $price >= $min) && ($max === null || $price <= $max);
            }));
            $note = $lang === 'en' ? 'Price filter applied.' : 'تم تطبيق فلتر السعر المطلوب.';
        }

        $q = mb_strtolower($rawQuery);
        $cheapest = str_contains($q, 'أرخص') || str_contains($q, 'ارخص') || str_contains($q, 'cheapest')
            || str_contains($q, 'lowest') || (($args['orderby'] ?? '') === 'price' && ($args['order'] ?? '') === 'asc');
        $priciest = str_contains($q, 'أغلى') || str_contains($q, 'اغلى') || str_contains($q, 'most expensive')
            || str_contains($q, 'highest') || (($args['orderby'] ?? '') === 'price' && ($args['order'] ?? '') === 'desc' && (str_contains($q, 'expensive') || str_contains($q, 'غلى')));

        if ($cheapest || $priciest) {
            usort($products, fn ($a, $b) => $this->priceValue($a) <=> $this->priceValue($b));
            if ($priciest) {
                $products = array_reverse($products);
            }
            $products = array_slice($products, 0, 1);
            $note = trim($note . ' ' . ($lang === 'en'
                ? 'This is the single ' . ($cheapest ? 'cheapest' : 'most expensive') . ' product — answer with this one only.'
                : 'هذا هو المنتج ' . ($cheapest ? 'الأرخص' : 'الأغلى') . ' — أجب بهذا المنتج فقط.'));
        }

        return [array_slice($products, 0, 5), $note];
    }

    /** True when a requested colour/size appears in no product title/options. */
    private function requestedAttributesMissing(string $rawQuery, array $products): bool
    {
        $colors = [
            'بنفسجي' => ['بنفسجي', 'purple'], 'purple' => ['بنفسجي', 'purple'],
            'أحمر' => ['أحمر', 'احمر', 'red'], 'red' => ['أحمر', 'احمر', 'red'],
            'أزرق' => ['أزرق', 'ازرق', 'blue'], 'blue' => ['أزرق', 'ازرق', 'blue'],
            'أخضر' => ['أخضر', 'اخضر', 'green'], 'green' => ['أخضر', 'اخضر', 'green'],
            'أصفر' => ['أصفر', 'اصفر', 'yellow'], 'yellow' => ['أصفر', 'اصفر', 'yellow'],
            'وردي' => ['وردي', 'pink'], 'pink' => ['وردي', 'pink'],
            'برتقالي' => ['برتقالي', 'orange'], 'orange' => ['برتقالي', 'orange'],
        ];
        $sizes = ['xxxl', 'xxl', '3xl', '4xl', '5xl'];
        $q = mb_strtolower($rawQuery);
        $wanted = [];
        foreach ($colors as $word => $variants) {
            if (str_contains($q, $word)) {
                $wanted[] = $variants;
            }
        }
        foreach ($sizes as $size) {
            if (preg_match('/\b' . $size . '\b/i', $rawQuery)) {
                $wanted[] = [$size, strtoupper($size)];
            }
        }
        if ($wanted === []) {
            return false;
        }

        $haystack = '';
        foreach ($products as $product) {
            $haystack .= ' ' . mb_strtolower((string) ($product['title'] ?? '') . ' ' . (string) ($product['description'] ?? ''));
            foreach ($product['options'] ?? [] as $option) {
                $haystack .= ' ' . mb_strtolower(implode(' ', $option['values'] ?? []));
            }
            foreach ($product['variants'] ?? [] as $variant) {
                $haystack .= ' ' . mb_strtolower((string) ($variant['title'] ?? ''));
            }
        }

        foreach ($wanted as $variants) {
            $found = false;
            foreach ($variants as $variant) {
                if (str_contains($haystack, mb_strtolower($variant))) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return true;
            }
        }

        return false;
    }

    /**
     * Order lookup with privacy: never enumerate orders. Require the order
     * reference (and verify phone when both are available) before revealing
     * anything about an order.
     */
    private function sallaOrderLookup(SallaToolHandler $handler, array $args): string
    {
        $reference = trim((string) ($args['reference_id'] ?? $args['order_reference'] ?? $args['reference'] ?? ''));
        $phone = trim((string) ($args['phone'] ?? ''));

        if ($reference === '') {
            return 'PRIVACY: Do NOT reveal any order information. Ask the customer for their order reference number (رقم الطلب) and the phone number used in the order, then look it up. Never list recent orders.';
        }

        $result = $handler->handleToolCall('getOrders', ['', 50]);
        $orders = $result['orders'] ?? [];

        foreach ($orders as $order) {
            if ((string) ($order['reference_id'] ?? '') === $reference || (string) ($order['id'] ?? '') === $reference) {
                $orderPhone = preg_replace('/\D/', '', (string) ($order['phone'] ?? ''));
                $givenPhone = preg_replace('/\D/', '', $phone);
                if ($orderPhone !== '' && $givenPhone !== '' && ! str_ends_with($orderPhone, substr($givenPhone, -9))) {
                    return 'PRIVACY: The phone number does not match this order. Do not reveal order details; ask the customer to verify the phone number used in the order.';
                }
                if ($orderPhone !== '' && $givenPhone === '') {
                    return 'PRIVACY: Ask the customer for the phone number used in the order to verify identity before revealing order details.';
                }
                return "Order #{$order['reference_id']} - Status: {$order['status']} - Total: {$order['total']} {$order['currency']}";
            }
        }

        return 'No order found with that reference. Ask the customer to double-check the order reference number; do not reveal any other orders.';
    }

    /**
     * OpenAI tool definitions format.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getToolDefinitions(Chatbot $chatbot): array
    {
        if (! $chatbot->is_shop) {
            return [];
        }

        $tools = [];

        $tools[] = [
            'type'     => 'function',
            'function' => $this->getProductsDeclaration(),
        ];

        if (is_array($chatbot->shop_features) && in_array('getPaymentGateway', $chatbot->shop_features, true)) {
            $tools[] = [
                'type'     => 'function',
                'function' => $this->getPaymentGatewayDeclaration(),
            ];
        }

        if ($chatbot->shop_source == 'woocommerce') {
            foreach ($this->getWooCommerceDeclarations($chatbot) as $declaration) {
                $tools[] = ['type' => 'function', 'function' => $declaration];
            }
        }

        if ($chatbot->shop_source == 'salla') {
            foreach ($this->getSallaDeclarations($chatbot) as $declaration) {
                $tools[] = ['type' => 'function', 'function' => $declaration];
            }
        }

        return $tools;
    }

    /**
     * Anthropic tool definitions format (uses input_schema instead of parameters).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAnthropicToolDefinitions(Chatbot $chatbot): array
    {
        if (! $chatbot->is_shop) {
            return [];
        }

        $tools = [];

        $tools[] = $this->toAnthropicFormat($this->getProductsDeclaration());

        if (is_array($chatbot->shop_features) && in_array('getPaymentGateway', $chatbot->shop_features, true)) {
            $tools[] = $this->toAnthropicFormat($this->getPaymentGatewayDeclaration());
        }

        if ($chatbot->shop_source == 'woocommerce') {
            foreach ($this->getWooCommerceDeclarations($chatbot) as $declaration) {
                $tools[] = $this->toAnthropicFormat($declaration);
            }
        }

        if ($chatbot->shop_source == 'salla') {
            foreach ($this->getSallaDeclarations($chatbot) as $declaration) {
                $tools[] = $this->toAnthropicFormat($declaration);
            }
        }

        return $tools;
    }

    /**
     * Gemini function declarations format (no outer wrapper, uses parameters key).
     * Returns declarations only — to be merged into functionDeclarations[].
     *
     * @return array<int, array<string, mixed>>
     */
    public function getGeminiToolDefinitions(Chatbot $chatbot): array
    {
        if (! $chatbot->is_shop) {
            return [];
        }

        $declarations = [];

        $declarations[] = $this->toGeminiFormat($this->getProductsDeclaration());

        if (is_array($chatbot->shop_features) && in_array('getPaymentGateway', $chatbot->shop_features, true)) {
            $declarations[] = $this->toGeminiFormat($this->getPaymentGatewayDeclaration());
        }

        if ($chatbot->shop_source == 'woocommerce') {
            foreach ($this->getWooCommerceDeclarations($chatbot) as $declaration) {
                $declarations[] = $this->toGeminiFormat($declaration);
            }
        }

        if ($chatbot->shop_source == 'salla') {
            foreach ($this->getSallaDeclarations($chatbot) as $declaration) {
                $declarations[] = $this->toGeminiFormat($declaration);
            }
        }

        return $declarations;
    }

    /**
     * Convert an OpenAI-style function declaration to Anthropic format.
     * Renames 'parameters' to 'input_schema'.
     *
     * @param  array<string, mixed>  $declaration
     *
     * @return array<string, mixed>
     */
    private function toAnthropicFormat(array $declaration): array
    {
        return [
            'name'         => $declaration['name'],
            'description'  => $declaration['description'],
            'input_schema' => $declaration['parameters'],
        ];
    }

    /**
     * Convert an OpenAI-style function declaration to Gemini format.
     * Converts type strings to uppercase and ensures proper schema structure.
     *
     * @param  array<string, mixed>  $declaration
     *
     * @return array<string, mixed>
     */
    private function toGeminiFormat(array $declaration): array
    {
        $parameters = $declaration['parameters'] ?? [];

        // Convert types to uppercase
        $parameters['type'] = isset($parameters['type']) ? strtoupper($parameters['type']) : 'OBJECT';

        // Convert property types to uppercase and ensure properties is an object/map
        if (isset($parameters['properties']) && is_array($parameters['properties'])) {
            $propertiesObject = new \stdClass();
            foreach ($parameters['properties'] as $paramName => $paramDef) {
                if (isset($paramDef['type'])) {
                    $paramDef['type'] = strtoupper($paramDef['type']);
                }
                $propertiesObject->{$paramName} = $paramDef;
            }
            $parameters['properties'] = $propertiesObject;
        } else {
            // Ensure properties is always an object, even if empty
            $parameters['properties'] = new \stdClass();
        }

        // Ensure required is an array
        if (!isset($parameters['required'])) {
            $parameters['required'] = [];
        }

        return [
            'name'        => $declaration['name'],
            'description' => $declaration['description'],
            'parameters'  => $parameters,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getProductsDeclaration(): array
    {
        return [
            'name'        => 'getProducts',
            'description' => 'Finds products in the store based on a keyword or search query. This is useful when the user asks for products.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'query' => [
                        'type'        => 'string',
                        'description' => 'A concise search query starting with the singular product name, followed by factual attributes or preferences only (such as color, size, or material). Ignore subjective or price-related words such as "cheap", "expensive", "under", "below", "less than", or numeric price values. Always use singular form for the product type. Examples: "t-shirt cotton", "t-shirt comfort", "hoodie M", "dress red L". Example input: "find hoodie under 70" → query should be "hoodie".',
                    ],
                    'orderby' => [
                        'type'        => 'string',
                        'enum'        => ['date', 'modified', 'id', 'title', 'slug', 'price', 'popularity', 'rating'],
                        'description' => 'Determines how products should be sorted. Default is "date".',
                        'default'     => 'popularity',
                    ],
                    'order' => [
                        'type'        => 'string',
                        'enum'        => ['asc', 'desc'],
                        'description' => 'Specifies the sort direction. Default is "desc".',
                        'default'     => 'desc',
                    ],
                    'min_price' => [
                        'type'        => 'string',
                        'description' => 'The minimum price limit for filtering products. Extract numeric value from user queries like "above 50", "over 100", or "min 20". Remove the decimals, example: 100.00 → 100',
                    ],
                    'max_price' => [
                        'type'        => 'string',
                        'description' => 'The maximum price limit for filtering products. Extract numeric value from user queries like "under 70", "below 100", or "max 200". Remove the decimals, example: 100.00 → 100',
                    ],
                    'category_id' => [
                        'type'        => 'string',
                        'description' => 'Optional category ID (from getCategories) to restrict the product search to one category.',
                    ],
                    'stock_status' => [
                        'type'        => 'string',
                        'description' => 'Optional. Use "instock" if the user specifically requests to show only available or in-stock products.',
                    ],
                ],
                'required' => ['query', 'orderby', 'order'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getPaymentGatewayDeclaration(): array
    {
        return [
            'name'        => 'getPaymentGateway',
            'description' => 'Use this function whenever the user asks about payment methods — for example, whether a specific payment method like PayPal, Stripe, or Mollie is accepted, or when they ask for all available payment methods. Use this function for product-related matters: example: show me alternative products, show me cheaper ones, etc.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'gateway' => [
                        'type'        => 'string',
                        'description' => 'The payment gateway name or keyword. Use "all" if the user asks about all payment methods. Examples: "paypal", "stripe", "mollie", "all".',
                    ],
                ],
                'required' => ['gateway'],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getWooCommerceDeclarations(Chatbot $chatbot): array
    {
        $declarations = [];

        if (is_array($chatbot->shop_features) && in_array('getShippingMethods', $chatbot->shop_features, true)) {
            $declarations[] = [
                'name'        => 'getShippingMethods',
                'description' => 'Use this function whenever the user asks about shipping, delivery options, shipping costs, or available shipping methods. For example: "Do you offer free shipping?" or "What are your shipping options?".',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'method' => [
                            'type'        => 'string',
                            'enum'        => ['free', 'all'],
                            'description' => 'Specify "free" if the user asks about free shipping, or "all" if they ask generally about available shipping options.',
                        ],
                    ],
                    'required' => ['method'],
                ],
            ];
        }

        if (is_array($chatbot->shop_features) && in_array('getCoupons', $chatbot->shop_features, true)) {
            $declarations[] = [
                'name'        => 'getCoupons',
                'description' => 'Use this function whenever the user asks about discount codes, promo codes, or coupons. For example: "Do you have any discounts?", "Is there a coupon code?", or "Can I get a promo code?".',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'type' => [
                            'type'        => 'string',
                            'description' => 'The specific coupon type or name if the user mentions one, or "all" if they ask generally about available coupons.',
                        ],
                    ],
                    'required' => [],
                ],
            ];
        }

        if (is_array($chatbot->shop_features) && in_array('getProductReviews', $chatbot->shop_features, true)) {
            $declarations[] = [
                'name'        => 'getProductReviews',
                'description' => 'Use this function **only** when the user asks about product reviews, ratings, or feedback. For example: "Show reviews for a T-Shirt", "Any ratings for hoodie M?", "What do people say about this product?". Ask the user for the product name if not specified, then find the corresponding product ID from previously added products in productAddToCart($PRODUCT_ID).',
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => [
                        'productID' => [
                            'type'        => 'string',
                            'description' => 'The ID of the product for which reviews are requested. Retrieve it by matching the product name provided by the user to a previously added product in productAddToCart.',
                        ],
                    ],
                    'required' => ['productID'],
                ],
            ];
        }

        return $declarations;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getSallaDeclarations(Chatbot $chatbot): array
    {
        $declarations = [];

        // Note: getProducts is registered via the generic getProductsDeclaration()
        // and routed to SallaToolHandler based on shop_source='salla'
        // searchProducts is a duplicate of getProducts, so we don't register it

        $declarations[] = [
            'name'        => 'getCategories',
            'description' => 'Retrieves product categories from the Salla store. Use ONLY when the user explicitly asks about categories, departments, or product sections — NOT when they ask about products themselves. For product requests, always use getProducts first.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => new \stdClass,
                'required'   => [],
            ],
        ];

        $declarations[] = [
            'name'        => 'getOrders',
            'description' => 'Looks up ONE Salla order by its reference number. Privacy: NEVER call this without the customer-provided order reference; if the customer has not given a reference number, ask for it (and their phone) instead of calling. Never list or enumerate orders.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'reference_id' => [
                        'type'        => 'string',
                        'description' => 'The order reference number provided by the customer (رقم الطلب). Required.',
                    ],
                    'phone' => [
                        'type'        => 'string',
                        'description' => 'The phone number the customer used in the order, for identity verification.',
                    ],
                    'status' => [
                        'type'        => 'string',
                        'description' => 'Optional status filter.',
                    ],
                ],
                'required' => ['reference_id'],
            ],
        ];

        return $declarations;
    }
}

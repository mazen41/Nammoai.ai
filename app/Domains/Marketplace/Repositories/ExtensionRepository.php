<?php

namespace App\Domains\Marketplace\Repositories;

use App\Domains\Marketplace\Repositories\Contracts\ExtensionRepositoryInterface;
use Illuminate\Support\Facades\Log;
use App\Helpers\Classes\Helper;
use App\Models\Extension;
use App\Models\SettingTwo;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RachidLaasri\LaravelInstaller\Repositories\ApplicationStatusRepository;

class ExtensionRepository implements ExtensionRepositoryInterface
{
    private ?array $cachedAllResponse = null;

    public ?array $banners = [];

    public const APP_VERSION = 7.2;

    public const API_URL = 'https://liquidlabs.uk/market/api/';

    public function deleteCoupon(): array
    {
        $response = $this->request(
            'get',
            'cart/coupon' . DIRECTORY_SEPARATOR . $this->domainKey() . '/delete'
        );

        if ($response->successful()) {
            return $response->json();
        }

        return ['status' => 'error', 'message' => trans('An error occurred while applying the coupon.')];
    }

    public function storeCoupon(string $couponCode): array
    {
        $response = $this->request(
            'post',
            'cart/coupon' . DIRECTORY_SEPARATOR . $this->domainKey(),
            [
                'coupon_code' => $couponCode,
            ]
        );

        if ($response->successful()) {
            return $response->json();
        }

        return ['status' => 'error', 'message' => trans('An error occurred while applying the coupon.')];
    }

    public function licensed(array $data): array
    {
        return collect($data)->filter(function ($extension) {
            return ($extension['licensed'] ?? false) && ! Str::contains($extension['slug'] ?? '', ['only-show']);
        })->toArray();
    }

    public function paidExtensions(): array
    {
        return collect($this->themes())
            ->sortBy('id')
            ->merge($this->extensions())
            ->where('price', '>', 0)->toArray();
    }

    public function banners(): ?array
    {
        if (is_array($this->banners)) {
            return $this->banners ?: [];
        }

        $this->all();

        return $this->banners ?: [];
    }

    public function supportExtensions(): array
    {
        $appVersion = $this->appVersion();

        $response = $this->request('get', 'extension-support/no-version', [
            'is_theme'    => false,
            'is_beta'     => true,
            'app_version' => $appVersion ?: 6.5,
        ]);

        if ($response->ok()) {

            $data = $response->json('data');

            $this->banners = $response->json('banners') ?: [];

            $this->updateExtensionsTable($data);

            return $this->mergedInstalled($data);
        }

        Log::warning('Marketplace extension-support API failed', [
            'status'      => $response->status(),
            'app_version' => $appVersion,
            'body'        => mb_substr((string) $response->body(), 0, 500),
        ]);

        return $this->installedExtensionsFallback();
    }

    /**
     * When the vendor API is unreachable/rejecting, list what is actually
     * installed locally (extension.json files) instead of a blank page.
     */
    public function installedExtensionsFallback(): array
    {
        $items = [];
        $icon = 'data:image/svg+xml;utf8,' . rawurlencode(
            '<svg xmlns="http://www.w3.org/2000/svg" width="53" height="53"><rect width="53" height="53" rx="12" fill="#e5e7eb"/><text x="50%" y="58%" font-size="22" text-anchor="middle" fill="#6b7280">+</text></svg>'
        );

        foreach (glob(app_path('Extensions/*/extension.json')) ?: [] as $file) {
            $meta = json_decode((string) file_get_contents($file), true);

            if (! is_array($meta)) {
                continue;
            }

            $folder = basename(dirname($file));
            $version = $meta['version'] ?? null;

            // Full shape the marketplace index/licensed blades access
            // unconditionally (price, badge, icon, type, review, ...).
            // A partial item here 500s both pages on undefined keys.
            $items[] = [
                'id'                      => 900000 + count($items),
                'slug'                    => $folder,
                'extension_folder'        => $folder,
                'name'                    => $meta['name'] ?? $folder,
                'description'             => $meta['description'] ?? '',
                'version'                 => $version,
                'db_version'              => $version,
                'price'                   => 0,
                'badge'                   => '',
                'icon'                    => $icon,
                'youtube'                 => null,
                'type'                    => 'single',
                'is_theme'                => false,
                'is_featured'             => false,
                'review'                  => 0,
                'categories'              => [],
                'only_show'               => false,
                'only_premium'            => false,
                'is_buy'                  => false,
                'check_subscription'      => false,
                'bundle_discount_percent' => 0,
                'installed'               => true,
                'licensed'                => true,
                'upgradable'              => false,
                'support'                 => ['support' => true],
                'routes'                  => ['paymentSupport' => '#'],
            ];
        }

        usort($items, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $items;
    }

    public function extensions(): array
    {
        return $this->all();
    }

    public function themes(): array
    {
        return $this->all(true);
    }

    public function all(bool $isTheme = false): array
    {
        // Fetch and cache full data once
        if ($this->cachedAllResponse === null) {
            $appVersion = $this->appVersion();
            $response = $this->request('get', 'extension', [
                'is_theme'    => $isTheme,
                'is_beta'     => true,
                'app_version' => $appVersion ?: 6.5,
            ]);

            if ($response->ok()) {
                $data = $response->json('data');
                $this->banners = $response->json('banners') ?: [];

                // Cache full dataset
                $this->cachedAllResponse = $data;

                // Sync with DB
                $this->updateExtensionsTable($data);
            } else {
                $this->cachedAllResponse = [];
                $this->banners = [];
            }
        }

        // Filter cached data by type
        return collect($this->cachedAllResponse)
            ->where('is_theme', $isTheme)
            ->sortBy('id')
            ->toArray();
    }

    public function findId(int $id)
    {
        return collect($this->extensions())->where('id', $id)->first();
    }

    public function findSupport(string $slug): array
    {
        $response = $this->request('get', "extension-support/{$slug}");

        if ($response->ok()) {

            $data = $response->json('data');

            $extension = Extension::query()->firstWhere('slug', $slug);

            return array_merge($data, [
                'only_show'  => Str::contains($data['slug'], ['only-show']),
                'db_version' => $extension?->version,
                'installed'  => (bool) $extension?->installed,
                'upgradable' => $extension?->version !== $data['version'],
            ]);
        }

        return [];
    }

    public function find(string $slug): array
    {
        $response = $this->request('get', "extension/{$slug}");

        if ($response->ok()) {

            $data = $response->json('data');

            $extension = Extension::query()->where('slug', $slug)->firstOrFail();

            return array_merge($data, [
                'only_show'  => Str::contains($extension['slug'], ['only-show']),
                'db_version' => $extension?->version,
                'installed'  => (bool) $extension?->installed,
                'upgradable' => $extension?->version !== $data['version'],
            ]);
        }

        return [];
    }

    public function install(string $slug, string $version)
    {
        return $this->request('post', "extension/{$slug}/install/{$version}");
    }

    public function request(string $method, string $route, array $body = [], $fullUrl = null)
    {
        $fullUrl = $fullUrl ?? self::API_URL . $route;

        return Http::withHeaders([
            'Accept'         => 'application/json',
            'Content-Type'   => 'application/json',
            'x-domain'       => request()?->getHost(),
            'x-domain-key'   => $this->domainKey(),
            'x-license-type' => $this->licenseType(),
            'x-app-key'      => $this->appKey(),
            'x-app-version'  => (string) $this->appVersion(),
        ])->when($method === 'post', function ($http) use ($fullUrl, $body) {
            return $http->post($fullUrl, $body);
        }, function ($http) use ($fullUrl, $body) {
            return $http->get($fullUrl, $body);
        });
    }

    public function check($request, Closure $next)
    {
        $domain = $request->getHost();

        $check = Cache::remember('check_license_domain_' . $domain, 60 * 60 * 24, function () {
            return $this
                ->request('post', 'check')
                ->json('licensed');
        });

        if (! $check) {
            if (Storage::disk('local')->exists('portal')) {
                Storage::disk('local')->delete('portal');
            }

            SettingTwo::getCache()->update(['liquid_license_domain_key' => null]);

            Cache::delete('check_license_domain_' . $domain);

            return redirect()->route('LaravelInstaller::license')->with(['message' => 'License for this domain is invalid. Please contact support.']);
        }

        return $next($request);
    }

    public function mergedInstalled(array $data): array
    {
        $extensions = Extension::getCache(
            static fn () => Extension::query()->get(),
            '_all'
        );

        return collect($data)->map(function ($extension) use ($extensions) {
            $value = $extensions->firstWhere('slug', $extension['slug']);

            return array_merge($extension, [
                'only_show'  => Str::contains($extension['slug'], ['only-show']),
                'db_version' => $value?->version,
                'installed'  => (bool) $value?->installed,
                'upgradable' => $value?->version !== $extension['version'],
            ]);
        })->toArray();
    }

    private function updateExtensionsTable(array $data): void
    {
        $extensionsData = Extension::getCache(
            static fn () => Extension::query()
                ->get(['slug', 'is_theme'])
                ->mapWithKeys(fn ($ext) => [$ext->slug . '|' . (int) $ext->is_theme => true])
                ->toArray(),
            'extensions:data'
        );

        $toInsert = [];

        foreach ($data as $extension) {
            $key = $extension['slug'] . '|' . (int) $extension['is_theme'];
            if (! isset($extensionsData[$key])) {
                $toInsert[] = [
                    'slug'       => $extension['slug'],
                    'is_theme'   => $extension['is_theme'],
                    'version'    => $extension['version'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $extensionsData[$key] = true;
            }
        }

        if (! empty($toInsert)) {
            Extension::insert($toInsert);
            Extension::forgetCache();
        }
    }

    private function dbExtensionCount(bool $isTheme = false): int
    {
        return Extension::query()
            ->where('is_theme', $isTheme)
            ->count();
    }

    public function appKey()
    {
        return md5(config('app.key'));
    }

    public function licenseType()
    {
        return app(ApplicationStatusRepository::class)->getVariable('liquid_license_type') ?: Helper::settingTwo('liquid_license_type');
    }

    public function domainKey()
    {
        return app(ApplicationStatusRepository::class)->getVariable('liquid_license_domain_key') ?: Helper::settingTwo('liquid_license_domain_key');
    }

    public function subscription()
    {
        return $this->request('get', 'subscription');
    }

    public function subscriptionPayment()
    {
        return Cache::remember('subscription_payment', 60 * 60 * 24, function () {

            if ($this->subscription()->json('payment')) {
                return $this->subscription()->json('payment');
            }

            return '';
        });
    }

    public function appVersion(): bool|string|int
    {
        $file = base_path('version.txt');

        if (file_exists($file)) {
            return trim(file_get_contents($file));
        }

        return self::APP_VERSION;
    }

    public function cart(): ?array
    {
        $response = $this->request('get', 'cart' . DIRECTORY_SEPARATOR . $this->domainKey());

        if ($response->successful()) {

            return $response->json();
        }

        return [];
    }

    public function findBySlugInDb(string $slug): Model|Builder|null
    {
        return Extension::query()->where('slug', $slug)->firstOrFail();
    }

    public function blacklist(): bool
    {
        return $this
            ->request('post', 'blacklist')
            ->json('blacklist');
    }
}

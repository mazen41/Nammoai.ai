<?php

namespace App\Extensions\SocialMedia\System\Http\Controllers\Oauth;

use App\Extensions\SocialMedia\System\Enums\PlatformEnum;
use App\Extensions\SocialMedia\System\Helpers\Facebook;
use App\Extensions\SocialMedia\System\Http\Controllers\Oauth\Traits\HasBackRoute;
use App\Extensions\SocialMedia\System\Http\Controllers\Oauth\Traits\HasSaveImage;
use App\Extensions\SocialMedia\System\Models\SocialMediaPlatform;
use App\Extensions\SocialMediaAutomation\System\Services\WebhookProcessor;
use App\Helpers\Classes\Helper;
use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class FacebookController extends Controller
{
    use HasBackRoute;
    use HasSaveImage;

    private function cacheKey(): string
    {
        return 'platforms.' . Auth::id() . '.facebook';
    }

    public function redirect(Request $request): RedirectResponse
    {
        if (Helper::appIsDemo()) {
            return back()->with([
                'type'    => 'error',
                'message' => trans('This feature is disabled in demo mode.'),
            ]);
        }

        $this->setBackCacheRoute();

        if (setting('FACEBOOK_APP_ID') && setting('FACEBOOK_APP_SECRET')) {

            if ($request->has('platform_id') && $request->get('platform_id')) {
                Cache::remember($this->cacheKey(), 60, function () use ($request) {
                    return $request->get('platform_id');
                });
            }

            return Facebook::authRedirect([
                'pages_manage_posts',
                'pages_show_list',
                'pages_read_user_content',
                'pages_read_engagement',
                'pages_messaging',
                'pages_manage_metadata',
                'read_insights',
            ]);
        }

        return back()->with([
            'type'    => 'error',
            'message' => 'Facebook app id and secret not set. Please contact the administrator.',
        ]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $fb = new Facebook;

        $code = $request->get('code');

        if (! $code) {
            return redirect()->route($this->getBackCacheRoute())
                ->with([
                    'type'    => 'error',
                    'message' => 'Something went wrong, please try again.',
                ]);
        }

        try {
            $token = $fb->getAccessToken($code)->throw()->json('access_token');

            $fb->setToken($token);

            $pages = collect($fb->getPagesInfo(['name,username,picture,access_token,followers_count,fan_count'])->throw()->json('data'))
                ->filter(fn ($page) => data_get($page, 'id') && data_get($page, 'access_token'))
                ->values()
                ->all();

            if (! $pages) {
                return redirect()->route($this->getBackCacheRoute())
                    ->with([
                        'type'    => 'error',
                        'message' => 'Something went wrong, please try again.',
                    ]);
            }
        } catch (Exception $exception) {
            return redirect()->route($this->getBackCacheRoute())
                ->with([
                    'type'    => 'error',
                    'message' => 'Something went wrong, please try again.',
                ]);
        }

        $platformId = Cache::get($this->cacheKey());
        $backRoute = $this->getBackCacheRoute();

        // More than one Page: let the user pick instead of silently
        // connecting the first Page Facebook returns. Page access
        // tokens stay in the server-side session only.
        if (count($pages) > 1) {
            session()->put($this->pageSelectionSessionKey(), [
                'pages'       => $pages,
                'platform_id' => $platformId,
                'back_route'  => $backRoute,
                'expires_at'  => now()->addMinutes(10)->timestamp,
            ]);

            return redirect()->route('social-media.oauth.select.facebook');
        }

        $this->savePage(Arr::first($pages), $platformId);
        Cache::forget($this->cacheKey());

        return redirect()->route($backRoute)
            ->with([
                'type'    => 'success',
                'message' => trans('Facebook account connected successfully.'),
            ]);
    }

    public function selectPage(): mixed
    {
        $selection = $this->pendingPageSelection();

        if (! $selection) {
            return redirect()->route('dashboard.user.social-media.platforms')
                ->with([
                    'type'    => 'error',
                    'message' => 'Something went wrong, please try again.',
                ]);
        }

        // Never expose Page access tokens to the view.
        $pages = collect($selection['pages'])->map(fn ($page) => [
            'id'              => data_get($page, 'id'),
            'name'            => data_get($page, 'name'),
            'username'        => data_get($page, 'username'),
            'picture'         => data_get($page, 'picture.data.url'),
            'followers_count' => (int) (data_get($page, 'followers_count') ?? data_get($page, 'fan_count') ?? 0),
        ])->all();

        return view('social-media::oauth.facebook-select-page', [
            'pages'      => $pages,
            'back_route' => $selection['back_route'] ?? 'dashboard.user.social-media.platforms',
        ]);
    }

    public function storeSelectedPage(Request $request): RedirectResponse
    {
        $selection = $this->pendingPageSelection();

        if (! $selection) {
            return redirect()->route('dashboard.user.social-media.platforms')
                ->with([
                    'type'    => 'error',
                    'message' => 'Something went wrong, please try again.',
                ]);
        }

        $pageId = (string) $request->input('page_id');

        $page = collect($selection['pages'])
            ->first(fn ($page) => (string) data_get($page, 'id') === $pageId);

        if (! $page) {
            return redirect()->route('social-media.oauth.select.facebook')
                ->with([
                    'type'    => 'error',
                    'message' => 'Something went wrong, please try again.',
                ]);
        }

        $this->savePage($page, $selection['platform_id'] ?? null);

        session()->forget($this->pageSelectionSessionKey());
        Cache::forget($this->cacheKey());

        return redirect()->route($selection['back_route'] ?? 'dashboard.user.social-media.platforms')
            ->with([
                'type'    => 'success',
                'message' => trans('Facebook account connected successfully.'),
            ]);
    }

    private function pageSelectionSessionKey(): string
    {
        return 'facebook_page_selection.' . Auth::id();
    }

    private function pendingPageSelection(): ?array
    {
        $selection = session()->get($this->pageSelectionSessionKey());

        if (! is_array($selection) || empty($selection['pages'])) {
            return null;
        }

        if (($selection['expires_at'] ?? 0) < now()->timestamp) {
            session()->forget($this->pageSelectionSessionKey());

            return null;
        }

        return $selection;
    }

    private function savePage(array $page, mixed $platformId): void
    {
        $followersCount = (int) (
            data_get($page, 'followers_count')
            ?? data_get($page, 'fan_count')
            ?? 0
        );

        $pageAccessToken = data_get($page, 'access_token');
        $pageId = data_get($page, 'id');

        $credentials = [
            'type'                    => 'user',
            'platform_id'             => $pageId,
            'name'                    => data_get($page, 'name'),
            'username'                => data_get($page, 'username'),
            'picture'                 => self::downloadImageToStorage(data_get($page, 'picture.data.url')),

            'access_token'           => $pageAccessToken,
            'access_token_expire_at' => config('social-media.facebook.access_token_expire_at', now()->addDay()),

            'refresh_token'           => $pageAccessToken,
            'refresh_token_expire_at' => config('social-media.facebook.access_token_expire_at', now()->addDay()),
        ];

        if ($platformId && is_numeric($platformId)) {
            $platform = SocialMediaPlatform::query()
                ->where('id', $platformId)
                ->where('user_id', Auth::id())
                ->where('platform', PlatformEnum::facebook->value)
                ->first();

            if ($platform) {
                $platform->update([
                    'credentials'     => $credentials,
                    'connected_at'    => now(),
                    'expires_at'      => config('social-media.facebook.access_token_expire_at', now()->addDay()),
                    'followers_count' => $followersCount,
                ]);

                $this->subscribePageToWebhook($pageId, $pageAccessToken);
            }

            return;
        }

        SocialMediaPlatform::query()->create([
            'user_id'         => Auth::id(),
            'platform'        => PlatformEnum::facebook->value,
            'credentials'     => $credentials,
            'connected_at'    => now(),
            'expires_at'      => config('social-media.facebook.access_token_expire_at', now()->addDay()),
            'followers_count' => $followersCount,
        ]);

        $this->subscribePageToWebhook($pageId, $pageAccessToken);
    }

    public function webhook(Request $request)
    {
        Log::info('[FB WEBHOOK] REQUEST RECEIVED', [
            'method' => $request->method(),
            'url' => $request->fullUrl(),
            'ip' => $request->ip(),
            'has_payload' => $request->hasContent(),
        ]);

        // GET: Verification handshake
        if ($request->isMethod('GET')) {
            $verify_token = setting('FACEBOOK_WEBHOOK_SECRET', 'default-password');

            Log::info('[FB WEBHOOK] Verification attempt', [
                'hub_mode'         => $request->get('hub_mode'),
                'hub_verify_token' => $request->get('hub_verify_token'),
                'expected_token'   => $verify_token,
                'match'            => $request->get('hub_verify_token') === $verify_token,
            ]);

            if ($request->get('hub_mode') === 'subscribe' && $request->get('hub_verify_token') === $verify_token) {
                return response($request->get('hub_challenge'), 200)
                    ->header('Content-Type', 'text/plain');
            }

            return response('Token invalid', 403);
        }

        // POST: Process incoming webhook events
        if ($request->isMethod('POST')) {
            Log::info('[FB WEBHOOK] POST received', [
                'payload' => $request->json()->all(),
            ]);

            try {
                if (class_exists(WebhookProcessor::class)) {
                    $processor = app(WebhookProcessor::class);

                    $appSecret = setting('FACEBOOK_APP_SECRET');

                    if ($appSecret && ! $processor->verifySignature($request, $appSecret)) {
                        Log::warning('[FB WEBHOOK] Signature verification failed', [
                            'signature_header' => $request->header('X-Hub-Signature-256'),
                        ]);

                        return response('Invalid signature', 403);
                    }

                    $processor->processFacebookPayload($request->json()->all());
                } else {
                    Log::warning('[FB WEBHOOK] SocialMediaAutomation extension not found');
                }
            } catch (Throwable $e) {
                Log::error('[FB WEBHOOK] Processing failed', [
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }

            return response('EVENT_RECEIVED', 200);
        }

        return response('Method not allowed', 405);
    }

    private function subscribePageToWebhook(string $pageId, string $pageAccessToken): void
    {
        try {
            $fb = new Facebook(null, $pageAccessToken);
            $response = $fb->subscribePageToWebhook($pageId);

            if ($response->failed()) {
                Log::warning('Facebook page webhook subscription failed', [
                    'page_id' => $pageId,
                    'status'  => $response->status(),
                    'body'    => $response->body(),
                ]);
            } else {
                Log::info('Facebook page subscribed to webhook', [
                    'page_id'  => $pageId,
                    'response' => $response->json(),
                ]);
            }
        } catch (Throwable $e) {
            Log::error('Facebook page webhook subscription exception', [
                'page_id' => $pageId,
                'error'   => $e->getMessage(),
            ]);
        }
    }
}

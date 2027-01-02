<?php

namespace App\Extensions\ChatbotMessenger\System\Http\Controllers\Webhook;

use App\Extensions\Chatbot\System\Models\ChatbotChannel;
use App\Extensions\Chatbot\System\Models\ChatbotChannelWebhook;
use App\Extensions\Chatbot\System\Models\ChatbotHistory;
use App\Extensions\ChatbotMessenger\System\Services\MessengerConversationService;
use App\Http\Controllers\Controller;
use App\Models\ConnectedAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ChatbotMessengerWebhookController extends Controller
{
    public function __construct(
        public MessengerConversationService $service
    ) {}

    public function test()
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Webhook endpoint is accessible',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Fail-closed X-Hub-Signature-256 verification (HMAC-SHA256 of the raw body).
     */
    public static function verifySignature(Request $request): bool
    {
        $secret = setting('FACEBOOK_APP_SECRET') ?: env('FACEBOOK_APP_SECRET');

        if (! $secret) {
            Log::error('Messenger webhook: FACEBOOK_APP_SECRET not configured — rejecting (fail-closed)');
            return false;
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if ($signature === '') {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), (string) $secret);

        return hash_equals($expected, $signature);
    }

    public function handleGlobal(Request $request)
    {
        if ($request->isMethod('get')) {
            return $this->verifyWebhookSubscription($request);
        }

        if (! self::verifySignature($request)) {
            Log::warning('Messenger webhook: signature verification failed — rejected');
            return response('Forbidden', 403);
        }

        if ($request->input('object') !== 'page') {
            return response('OK', 200);
        }

        $entries = $request->input('entry', []);

        // Feed/comment events -> SocialMediaAutomation (once for the whole payload).
        $hasFeed = false;
        foreach ($entries as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? '') === 'feed') {
                    $hasFeed = true;
                    break 2;
                }
            }
        }
        if ($hasFeed && class_exists(\App\Extensions\SocialMediaAutomation\System\Services\WebhookProcessor::class)) {
            try {
                app(\App\Extensions\SocialMediaAutomation\System\Services\WebhookProcessor::class)
                    ->processFacebookPayload($request->json()->all());
            } catch (\Throwable $e) {
                Log::error('Messenger webhook: SocialMediaAutomation processing failed', ['error' => $e->getMessage()]);
            }
        }

        // Messaging events: iterate ALL entries and ALL messaging events.
        foreach ($entries as $entry) {
            $pageId = $entry['id'] ?? null;
            foreach ($entry['messaging'] ?? [] as $messaging) {
                if (! $pageId) {
                    continue;
                }
                $resolved = $this->resolveChannel((string) $pageId);
                if (! $resolved) {
                    continue;
                }
                [$chatbotId, $channelId] = $resolved;
                $this->processMessagingEvent($chatbotId, $channelId, $request, $messaging);
            }
        }

        return response('OK', 200);
    }

    /** @return array{0:int,1:int}|null [chatbotId, channelId] */
    private function resolveChannel(string $pageId): ?array
    {
        $account = ConnectedAccount::query()
            ->where('platform', 'messenger')
            ->where('account_identifier', $pageId)
            ->where('connection_status', 'connected')
            ->first();

        if (! $account) {
            Log::warning('Messenger webhook: no ConnectedAccount found for page', ['page_id' => $pageId]);
            return null;
        }

        $allChatbots = $account->extChatbots()->get();
        $chatbots = $allChatbots->where('active', true);
        if ($chatbots->isEmpty()) {
            $chatbots = $allChatbots;
        }
        if ($chatbots->isEmpty()) {
            Log::warning('Messenger webhook: account has NO linked chatbots', ['page_id' => $pageId]);
            return null;
        }

        $chatbot = $chatbots->sortByDesc('updated_at')->first();

        $credentials = [
            'page_id'              => $pageId,
            'connected_account_id' => $account->id,
            'access_token'         => $account->access_token,
        ];

        $channel = ChatbotChannel::query()
            ->where('chatbot_id', $chatbot->id)
            ->where('channel', 'messenger')
            ->first();

        if (! $channel) {
            $channel = ChatbotChannel::create([
                'user_id'      => $chatbot->user_id,
                'chatbot_id'   => $chatbot->id,
                'channel'      => 'messenger',
                'credentials'  => $credentials,
                'connected_at' => now(),
            ]);
        } else {
            $channel->update(['credentials' => $credentials]);
        }

        return [(int) $chatbot->id, (int) $channel->id];
    }

    protected function verifyWebhookSubscription(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        $expectedToken = env('MESSENGER_WEBHOOK_VERIFY_TOKEN')
            ?: setting('MESSENGER_WEBHOOK_VERIFY_TOKEN')
            ?: setting('MESSENGER_VERIFY_TOKEN')
            ?: setting('INSTAGRAM_VERIFY_TOKEN');

        if (! $expectedToken) {
            Log::error('Messenger webhook verification failed: verify token not configured');
            return response('Webhook verification token not configured', 500);
        }

        if ($mode === 'subscribe' && is_string($token) && hash_equals((string) $expectedToken, $token)) {
            return response($challenge, 200);
        }

        Log::warning('Messenger webhook verification failed', ['mode' => $mode]);

        return response('Forbidden', 403);
    }

    /** Legacy channel-based webhook handler (backward compatibility). */
    public function handle(int $chatbotId, int $channelId, Request $request)
    {
        if ($request->isMethod('get')) {
            return $this->verifyWebhookSubscription($request);
        }

        if (! self::verifySignature($request)) {
            Log::warning('Messenger webhook (legacy): signature verification failed — rejected');
            return response('Forbidden', 403);
        }

        return $this->processWebhook($chatbotId, $channelId, $request);
    }

    private function processWebhook(int $chatbotId, int $channelId, Request $request)
    {
        try {
            ChatbotChannelWebhook::query()->create([
                'chatbot_id'         => $chatbotId,
                'chatbot_channel_id' => $channelId,
                'payload'            => $request->all(),
                'created_at'         => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Messenger webhook: could not persist webhook payload', ['error' => $e->getMessage()]);
        }

        foreach ($request->input('entry', []) as $entry) {
            foreach ($entry['messaging'] ?? [] as $messaging) {
                $this->processMessagingEvent($chatbotId, $channelId, $request, $messaging);
            }
        }

        return response('OK', 200);
    }

    private function processMessagingEvent(int $chatbotId, int $channelId, Request $request, array $messaging): void
    {
        // Echo / delivery / read receipts: ignore.
        if (data_get($messaging, 'message.is_echo') || isset($messaging['delivery']) || isset($messaging['read'])) {
            return;
        }

        // Opt-in events: acknowledge silently, no reply, no "unsupported" message.
        if (isset($messaging['optin'])) {
            Log::info('Messenger webhook: optin acknowledged silently', ['chatbot_id' => $chatbotId]);
            return;
        }

        $senderId = data_get($messaging, 'sender.id');
        if (! $senderId) {
            return;
        }

        // Dedupe by message.mid (Meta retries deliveries).
        $mid = data_get($messaging, 'message.mid') ?? data_get($messaging, 'postback.mid');
        if ($mid && ChatbotHistory::query()->where('message_id', $mid)->where('role', 'user')->exists()) {
            Log::info('Messenger webhook: duplicate mid skipped', ['chatbot_id' => $chatbotId]);
            return;
        }

        $directReply = null;
        $messageText = data_get($messaging, 'message.text');

        // Postback (e.g. Get Started).
        if (isset($messaging['postback'])) {
            $payload = (string) data_get($messaging, 'postback.payload', '');
            $title = (string) data_get($messaging, 'postback.title', '');
            if (in_array(strtoupper($payload), ['GET_STARTED', 'GET_STARTED_PAYLOAD', 'START'], true) || $payload === '') {
                $messageText = $title !== '' ? $title : 'ابدأ';
                $directReply = "أهلًا بيك 👋\nأنا مساعد المتجر، أقدر أساعدك في:\n• أسعار المنتجات والفساتين\n• مواعيد العمل والشحن والاسترجاع\n• حالة طلبك (ابعتلنا رقم الطلب)\nاكتب سؤالك وهنرد عليك على طول.";
            } else {
                $messageText = $this->payloadToIntent($payload, $title);
            }
            // Give postbacks a mid for dedupe/history if Meta sent one.
            if ($mid) {
                $messaging['message']['mid'] = $mid;
            }
        }

        // Quick reply: payload carries the intent.
        $quickPayload = data_get($messaging, 'message.quick_reply.payload');
        if (is_string($quickPayload) && $quickPayload !== '') {
            $messageText = $this->payloadToIntent($quickPayload, (string) $messageText);
        }

        // Attachment without text: graceful Arabic reply, keep the URL in history.
        $attachments = data_get($messaging, 'message.attachments', []);
        if ((is_string($messageText) && trim($messageText) !== '') === false && ! empty($attachments)) {
            $urls = [];
            foreach ($attachments as $attachment) {
                $url = data_get($attachment, 'payload.url');
                if (is_string($url) && $url !== '') {
                    $urls[] = $url;
                }
            }
            $messageText = '[مرفق]' . ($urls ? ' ' . implode(' ', $urls) : '');
            $directReply = 'وصلنا المرفق، شكرًا ليك 🙏 لو تقدر تكتب لنا وصف بسيط للي بتدور عليه (اسم المنتج أو المقاس أو اللون) هنساعدك على طول.';
        }

        if (! is_string($messageText) || trim($messageText) === '') {
            return;
        }

        $messaging['message']['text'] = $messageText;

        try {
            $this->service
                ->setIpAddress()
                ->setChatbotId($chatbotId)
                ->setChannelId($channelId)
                ->setPayload($messaging);

            $conversation = $this->service->storeConversation();
            $chatbot = $this->service->getChatbot();

            $this->service->insertMessage(
                conversation: $conversation,
                message: $messageText,
                role: 'user',
                model: $chatbot->getAttribute('ai_model')
            );

            if ($directReply !== null) {
                $this->service->sendDirectReply($conversation, $directReply);
            } else {
                $this->service->handle();
            }
        } catch (\Throwable $e) {
            Log::error('Messenger webhook: error during message processing', [
                'chatbot_id' => $chatbotId,
                'channel_id' => $channelId,
                'error'      => $e->getMessage(),
                'file'       => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
    }

    private function payloadToIntent(string $payload, string $fallbackText): string
    {
        $map = [
            'PRICE' => 'كم سعر الفستان؟',
            'PRICES' => 'ما هي أسعار المنتجات؟',
            'SHIPPING' => 'كم يستغرق الشحن؟',
            'HOURS' => 'ما هي مواعيد العمل؟',
            'HUMAN' => 'أريد التحدث مع موظف بشري',
            'HUMAN_AGENT' => 'أريد التحدث مع موظف بشري',
            'ORDER' => 'أريد معرفة حالة طلبي',
            'ORDER_STATUS' => 'أريد معرفة حالة طلبي',
        ];
        $key = strtoupper(trim($payload));
        if (isset($map[$key])) {
            return $map[$key];
        }
        // Payloads containing Arabic or spaces are human intents — use as-is.
        if (preg_match('/\p{Arabic}|\s/u', $payload)) {
            return $payload;
        }
        return trim($fallbackText) !== '' ? $fallbackText : $payload;
    }
}

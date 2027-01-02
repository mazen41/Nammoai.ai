<?php

namespace App\Extensions\ChatbotMessenger\System\Services;

use App\Extensions\Chatbot\System\Enums\InteractionType;
use App\Extensions\Chatbot\System\Models\Chatbot;
use App\Extensions\Chatbot\System\Models\ChatbotChannel;
use App\Extensions\Chatbot\System\Models\ChatbotConversation;
use App\Extensions\Chatbot\System\Models\ChatbotHistory;
use App\Extensions\Chatbot\System\Services\GeneratorService;
use App\Extensions\ChatbotAgent\System\Services\ChatbotForPanelEventAbly;
use App\Helpers\Classes\Helper;
use App\Helpers\Classes\MarketplaceHelper;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class MessengerConversationService
{
    protected ?ChatbotConversation $conversation = null;

    protected ?ChatbotHistory $history = null;

    protected ?Chatbot $chatbot = null;

    protected string $humanAgentCommand = 'humanagent';

    protected int $chatbotId;

    protected int $channelId;

    protected ?string $ipAddress = null;

    protected ?array $payload = null;

    protected bool $existMessage = false;

    public function handle(): void
    {
        $chatbotChannel = ChatbotChannel::find($this->channelId);

        if (!$chatbotChannel) {
            Log::error('MessengerConversationService::handle — ChatbotChannel not found', [
                'channel_id' => $this->channelId,
            ]);
            return;
        }

        $messenger = app(MessengerService::class)->setChatbotChannel($chatbotChannel);

        $recipient   = data_get($this->payload, 'sender.id');
        $messageType = data_get($this->payload, 'MessageType') ?: 'text';
        $messageBody = data_get($this->payload, 'message.text');

        Log::info('MessengerConversationService::handle', [
            'chatbot_id'      => $this->chatbotId,
            'channel_id'      => $this->channelId,
            'recipient'       => $recipient,
            'message_type'    => $messageType,
            'has_message_body' => !empty($messageBody),
        ]);

        $conversation = $this->conversation;
        $chatbot      = $conversation->chatbot;

        if ($conversation->connect_agent_at) {
            if ($conversation->last_activity_at->diffInMinutes() > 10) {
                $this->closeInactiveConversation($conversation, $messenger, $recipient);
            }
            // Conversation is in human-agent mode; do not auto-reply
            return;
        }

        $conversation->update(['last_activity_at' => now()]);

        try {
            if ($messageType === 'text' && is_string($messageBody)) {
                $this->processTextMessage($messageBody, $conversation, $chatbot, $messenger, $recipient);
            } else {
                $this->sendUnsupportedMessageType($conversation, $chatbot, $messenger, $recipient);
            }
        } catch (\Throwable $e) {
            Log::error('MessengerConversationService::handle — exception during processing', [
                'chatbot_id' => $this->chatbotId,
                'error'      => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);
        }
    }

    protected function closeInactiveConversation(ChatbotConversation $conversation, MessengerService $messenger, string $recipient): void
    {
        $conversation->update(['connect_agent_at' => null]);
        $message = trans('The conversation has been closed due to inactivity.');
        $this->insertMessage($conversation, $message, 'assistant', $conversation->chatbot->ai_model);
        $messenger->sendText($message, $recipient);
    }

    protected function processTextMessage(string $messageBody, ChatbotConversation $conversation, Chatbot $chatbot, MessengerService $messenger, string $recipient): void
    {
        if ($this->isHumanAgentCommand($chatbot, $messageBody)) {
            $this->connectToHumanAgent($chatbot, $conversation, $messenger, $recipient);

            return;
        }

        $result    = $this->generateResponseStructured($messageBody);
        $response  = $result['text'] ?? trans("Sorry, I can't answer right now.");
        $imageUrls = $result['image_urls'] ?? [];

        if (! $conversation->connect_agent_at && $chatbot->interaction_type === InteractionType::SMART_SWITCH && MarketplaceHelper::isRegistered('chatbot-agent')) {
            $response .= "\n\n\nTo speak with a live support agent, please enter the #{$this->humanAgentCommand} command.";
        }

        // Meta Messenger hard-rejects messages above 2000 chars — enforce a 1900-char safety cap
        if (mb_strlen($response) > 1900) {
            $response = mb_substr($response, 0, 1897) . '...';
        }

        // Send the text reply first
        $messenger->sendText($response, $recipient);
        $this->insertMessage($conversation, $response, 'assistant', $chatbot->ai_model);

        // Then send product images one by one (Messenger requires separate messages per attachment)
        foreach ($imageUrls as $imageUrl) {
            $messenger->sendImage($imageUrl, $recipient);
            // Small delay to respect Messenger's rate limits and preserve message order
            usleep(300000); // 300ms
        }

        if (!empty($imageUrls)) {
            Log::info('MessengerConversationService: sent product images', [
                'recipient'   => $recipient,
                'image_count' => count($imageUrls),
            ]);
        }
    }

    /** Send a fixed reply (postback greeting, attachment ack) and record it. */
    public function sendDirectReply(ChatbotConversation $conversation, string $message): void
    {
        $chatbotChannel = ChatbotChannel::find($this->channelId);
        if (! $chatbotChannel) {
            return;
        }
        $messenger = app(MessengerService::class)->setChatbotChannel($chatbotChannel);
        $recipient = data_get($this->payload, 'sender.id');
        $this->insertMessage($conversation, $message, 'assistant', $conversation->chatbot->ai_model);
        if ($recipient) {
            $messenger->sendText($message, $recipient);
        }
    }

    protected function sendUnsupportedMessageType(ChatbotConversation $conversation, Chatbot $chatbot, MessengerService $messenger, string $recipient): void
    {
        $message = 'وصلتنا رسالتك، شكرًا ليك 🙏 لو تقدر تكتب سؤالك كنص هنقدر نساعدك أسرع.';
        $this->insertMessage($conversation, $message, 'assistant', $chatbot->ai_model);
        $messenger->sendText($message, $recipient);
    }

    protected function connectToHumanAgent(Chatbot $chatbot, ChatbotConversation $conversation, MessengerService $messenger, string $recipient): void
    {
        $conversation->update(['connect_agent_at' => now()]);

        $connectMessage = $chatbot->connect_message
            ?: 'تمام، تم تحويلك لموظف بشري من خدمة العملاء وسيتواصل معك في أقرب وقت. شكرًا لانتظارك 🙏';
        $chatbotHistory = $this->insertMessage($conversation, $connectMessage, 'assistant', $chatbot->ai_model, true);
        $messenger->sendText($connectMessage, $recipient);
        $this->dispatchAgentEvent($chatbot, $conversation, $chatbotHistory);
    }

    protected function dispatchAgentEvent(Chatbot $chatbot, ChatbotConversation $conversation, ?ChatbotHistory $chatbotHistory): void
    {
        if (MarketplaceHelper::isRegistered('chatbot-agent')) {
            try {
                ChatbotForPanelEventAbly::dispatch($chatbot, $conversation->load('lastMessage'), $chatbotHistory);
            } catch (Exception $e) {
                Log::error($e->getMessage());
            }
        }
    }

    protected function isHumanAgentCommand(Chatbot $chatbot, string $message): bool
    {
        if (str_contains($message, $this->humanAgentCommand)) {
            return true;
        }
        // Natural-language human requests (Arabic + English), any interaction type.
        $patterns = [
            'موظف بشري', 'موظف حقيقي', 'شخص حقيقي', 'إنسان حقيقي', 'انسان حقيقي',
            'خدمة العملاء', 'خدمه العملاء', 'الدعم الفني', 'اتكلم مع حد', 'أكلم حد',
            'اكلم حد', 'كلمني حد', 'عايز موظف', 'عاوز موظف', 'أريد موظف',
            'human agent', 'real person', 'talk to a human', 'speak to a human',
            'customer service representative', 'live agent',
        ];
        $lower = mb_strtolower($message);
        foreach ($patterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Generate a response and return a structured result:
     *   ['text' => string, 'image_urls' => string[]]
     *
     * When the generator returns an ecommerce carousel (AI text + HTML separated
     * by the <!--ECOMMERCE_UI--> sentinel), we extract:
     *   - the plain AI text (e.g. "I found 5 products for you. Take a look!")
     *   - the product image URLs from the HTML carousel src attributes
     *
     * Everything else (knowledge base answers, plain text) goes through as-is.
     */
    protected function generateResponseStructured(string $prompt): array
    {
        $raw = app(GeneratorService::class)
            ->setChatbot($this->conversation->chatbot)
            ->setConversation($this->conversation)
            ->setPrompt($prompt)
            ->generate();

        if ($raw === null) {
            return ['text' => null, 'image_urls' => []];
        }

        $imageUrls = [];

        // Check for the ecommerce sentinel that separates AI text from carousel HTML
        if (str_contains($raw, '<!--ECOMMERCE_UI-->')) {
            [$aiPart, $htmlPart] = explode('<!--ECOMMERCE_UI-->', $raw, 2);

            // Clean the AI text part — it's already plain text from the generator
            $text = strip_tags($aiPart);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(preg_replace('/\s+/', ' ', $text));

            // Extract product image URLs from the carousel HTML
            // Matches: src="https://..." inside <img> tags
            if (preg_match_all('/src=["\']([^"\'>]+)["\']/', $htmlPart, $matches)) {
                foreach ($matches[1] as $url) {
                    $url = trim($url);
                    // Only real http(s) image URLs, skip data: URIs and empty
                    if (str_starts_with($url, 'http') && !empty($url)) {
                        $imageUrls[] = $url;
                    }
                }
                // Cap at 5 images — Messenger rate-limits bursts
                $imageUrls = array_slice(array_unique($imageUrls), 0, 5);
            }

            Log::info('MessengerConversationService: ecommerce response parsed', [
                'text_preview'  => mb_substr($text, 0, 80),
                'image_count'   => count($imageUrls),
            ]);
        } else {
            // Plain text / knowledge base response — strip any incidental HTML
            $text = strip_tags($raw);
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(preg_replace('/\s+/', ' ', $text));
        }

        // Hard-truncate to Messenger's 1900-char safety limit
        if (mb_strlen($text) > 1900) {
            $text = mb_substr($text, 0, 1897) . '...';
        }

        return [
            'text'       => $text ?: null,
            'image_urls' => $imageUrls,
        ];
    }

    /** @deprecated Use generateResponseStructured() */
    protected function generateResponse(string $prompt): ?string
    {
        return $this->generateResponseStructured($prompt)['text'];
    }

    public function insertMessage(ChatbotConversation $conversation, string $message, string $role, string $model, bool $forcePanelEvent = false)
    {
        $chatbot = $conversation->getAttribute('chatbot');

        $chatbotHistory = ChatbotHistory::query()->create([
            'chatbot_id'      => $conversation->getAttribute('chatbot_id'),
            'conversation_id' => $conversation->getAttribute('id'),
            'message_id'      => data_get($this->payload, 'message.mid'),
            'role'            => $role,
            'model'           => Helper::setting('openai_default_model'),
            'message'         => $message,
            'message_type'    => data_get($this->payload, 'MessageType') ?? 'text',
            'content_type'    => data_get($this->payload, 'MediaContentType0') ?? 'text',
            'created_at'      => now(),
            'read_at'         => $conversation->getAttribute('connect_agent_at') ? null : now(),
        ]);

        $this->history = $chatbotHistory;

        $sendEvent = $conversation->getAttribute('connect_agent_at') && $chatbot->getAttribute('interaction_type') !== InteractionType::AUTOMATIC_RESPONSE && $role === 'user';

        if ($sendEvent || $forcePanelEvent) {
            $conversation->touch();
            if (MarketplaceHelper::isRegistered('chatbot-agent')) {
                try {
                    ChatbotForPanelEventAbly::dispatch(
                        $chatbot,
                        $conversation->load('lastMessage'),
                        $chatbotHistory
                    );
                } catch (Exception $e) {
                    Log::error($e->getMessage());
                }
            }
        }

        return $chatbotHistory;
    }

    public function storeHistory(Builder|Model|null $conversation = null): void
    {
        $conversation ??= $this->conversation;

        $this->existMessage = ChatbotHistory::query()
            ->where('conversation_id', $conversation?->getKey())
            ->exists();

        $this->history = ChatbotHistory::create([
            'chatbot_id'      => $conversation?->getAttribute('chatbot_id'),
            'conversation_id' => $conversation?->getKey(),
            'message_id'      => data_get($this->payload, 'message.mid'),
            'role'            => 'user',
            'model'           => Helper::setting('openai_default_model'),
            'message'         => data_get($this->payload, 'message.text', ''),
            'message_type'    => data_get($this->payload, 'MessageType'),
            'content_type'    => data_get($this->payload, 'MediaContentType0') ?? 'text',
            'read_at'         => $conversation?->getAttribute('connect_agent_at') ? null : now(),
            'created_at'      => now(),
        ]);
    }

    public function storeConversation(): Builder|Model|ChatbotConversation
    {
        $this->chatbot = Chatbot::find($this->chatbotId);

        $this->conversation = ChatbotConversation::firstOrCreate([
            'chatbot_id'          => $this->chatbotId,
            'chatbot_channel'     => 'messenger',
            'chatbot_channel_id'  => $this->channelId,
            'customer_channel_id' => $this->getCustomerChannelId(),
        ], [
            'session_id'        => md5(uniqid(mt_rand(), true)),
            'conversation_name' => data_get($this->payload, 'sender.id'),
            'ip_address'        => $this->ipAddress,
            'connect_agent_at'  => $this->chatbot->getAttribute('interaction_type') === InteractionType::HUMAN_SUPPORT ? now() : null,
            'last_activity_at'  => now(),
            'customer_payload'  => [
                'From'       => $this->getCustomerChannelId(),
            ],
        ]);

        $this->existMessage = ChatbotHistory::query()
            ->where('conversation_id', $this->conversation->getKey())
            ->exists();

        $this->conversation->setRelation('chatbot', $this->chatbot);

        return $this->conversation;
    }

    public function getCustomerChannelId(): ?string
    {
        return data_get($this->payload, 'sender.id');
    }

    public function getChatbotId(): int
    {
        return $this->chatbotId;
    }

    public function setChatbotId(int $chatbotId): self
    {
        $this->chatbotId = $chatbotId;

        return $this;
    }

    public function getChannelId(): int
    {
        return $this->channelId;
    }

    public function setChannelId(int $channelId): self
    {
        $this->channelId = $channelId;

        return $this;
    }

    public function setIpAddress(?int $ipAddress = null): self
    {
        if ($ipAddress) {
            $this->ipAddress = $ipAddress;
        } else {
            $this->ipAddress = request()?->header('cf-connecting-ip') ?? request()?->ip();
        }

        return $this;
    }

    public function getPayload(): ?array
    {
        return $this->payload;
    }

    public function setPayload(?array $payload): self
    {
        $this->payload = $payload;

        return $this;
    }

    public function getChatbot(): Model|Builder|Chatbot|null
    {
        return $this->chatbot;
    }
}

<?php

namespace App\Extensions\Chatbot\System\Generators;

use App\Extensions\Chatbot\System\Tools\KnowledgeBase;
use App\Extensions\ChatbotEcommerce\System\Services\EcommerceToolService;
use App\Helpers\Classes\ApiHelper;
use App\Helpers\Classes\MarketplaceHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Groq chat via its OpenAI-compatible endpoint (api.groq.com).
 *
 * Groq has no embeddings API, so trained Q&A / knowledge-base
 * content is keyword-ranked and injected into the prompt instead
 * of being retrieved through the knowledge_base tool. Ecommerce
 * tools (e.g. Salla product search) still work as tool calls.
 */
class GroqGenerator extends OpenAIGenerator
{
    private int $lastStatus = 0;

    public function generate(): string
    {
        if (! ApiHelper::setGroqKey()) {
            return 'عذرًا، لم يتم إعداد مفتاح Groq في الإعدادات بعد.';
        }

        $result = parent::generate();

        if ($this->lastStatus >= 400 && str_starts_with($result, 'Sorry')) {
            return 'عذرًا، تعذّر الرد الآن. يرجى المحاولة مرة أخرى بعد لحظات.';
        }

        return $result;
    }

    public function chat(array $data): PromiseInterface|Response
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . ApiHelper::setGroqKey(),
            'Content-Type'  => 'application/json',
        ])
            ->timeout(60)
            ->post('https://api.groq.com/openai/v1/chat/completions', $data);

        // Daily quota (RPD) exhausted on primary model: fall back to smaller model.
        if ($response->status() === 429 && ($data['model'] ?? null) !== 'openai/gpt-oss-20b') {
            Log::warning('GroqGenerator: 429 on primary, falling back to gpt-oss-20b', ['model' => $data['model'] ?? null]);
            $data['model'] = 'openai/gpt-oss-20b';
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . ApiHelper::setGroqKey(),
                'Content-Type'  => 'application/json',
            ])->timeout(60)->post('https://api.groq.com/openai/v1/chat/completions', $data);
        }

        // Retry with backoff on rate-limit / transient server errors.
        for ($attempt = 0; $attempt < 2 && in_array($response->status(), [429, 500, 502, 503], true); $attempt++) {
            $retryAfter = (int) $response->header('Retry-After');
            sleep(max(2, min($retryAfter ?: (3 * ($attempt + 1)), 20)));
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . ApiHelper::setGroqKey(),
                'Content-Type'  => 'application/json',
            ])
                ->timeout(60)
                ->post('https://api.groq.com/openai/v1/chat/completions', $data);
        }

        $this->lastStatus = $response->status();

        if ($response->failed()) {
            Log::warning('GroqGenerator: API error', [
                'status' => $response->status(),
                'error'  => $response->json('error.message'),
                'model'  => $data['model'] ?? null,
            ]);
        }

        return $response;
    }

    public function buildHistories(array $histories): array
    {
        $histories = parent::buildHistories($histories);

        $query = trim((string) ($this->prompt ?? ''));

        if ($query === '') {
            foreach (array_reverse($histories) as $history) {
                if (($history['role'] ?? null) === 'user' && is_string($history['content'] ?? null)) {
                    $query = $history['content'];
                    break;
                }
            }
        }

        $context = app(KnowledgeBase::class)
            ->setChatbot($this->chatbot)
            ->keywordFallback($query, 8);

        $context = array_filter(array_map('trim', $context));

        if ($context) {
            $text = mb_substr(implode("\n---\n", $context), 0, 6000);
            $histories[] = [
                'role'    => 'system',
                'content' => "معلومات مدرّبة من قاعدة معرفة المتجر (استخدمها إذا كانت ذات صلة بسؤال العميل، وأجب بنفس لغة العميل، ولا تخترع أسعارًا أو سياسات غير موجودة فيها). عند التعارض بين معلومة عامة ومعلومة خاصة/استثناء (مثل مواعيد يوم الجمعة أو الضمان) اعتمد المعلومة الخاصة الأكثر تفصيلًا ولا تقل إن الفرع مغلق إذا وُجدت مواعيد لذلك اليوم:\n" . $text,
            ];
        }

        return $histories;
    }

    public function tools(): array
    {
        // No knowledge_base / embedding_search / web_scrap tools:
        // trained content is already injected in buildHistories().
        if (! MarketplaceHelper::isRegistered('chatbot-ecommerce')) {
            return [];
        }

        $tools = app(EcommerceToolService::class)->getToolDefinitions($this->chatbot);

        if (! $tools) {
            return [];
        }

        return [
            'tools'       => $tools,
            'tool_choice' => 'auto',
        ];
    }
}

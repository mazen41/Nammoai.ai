<?php

namespace App\Extensions\Chatbot\System\Embedders;

use App\Domains\Entity\Facades\Entity;
use App\Extensions\Chatbot\System\Embedders\Contracts\Embedder;
use App\Helpers\Classes\ApiHelper;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Embeddings via the Gemini API (gemini-embedding-001), so chatbot
 * training / knowledge retrieval works without an OpenAI key.
 *
 * Returns an object shaped like the OpenAI embeddings response
 * (->embeddings[] each with ->index and ->embedding) so existing
 * callers (EmbedingService, KnowledgeBase) work unchanged.
 */
class GeminiEmbedder extends Embedder
{
    public function generate(): object
    {
        $inputs = is_array($this->getInput()) ? array_values($this->getInput()) : [$this->getInput()];
        $isQuery = ! is_array($this->getInput());

        $driver = Entity::driver($this->getEntity())
            ->forUser($this->getUser())
            ->input(implode(',', $inputs))
            ->calculateCredit();

        try {
            $driver->redirectIfNoCreditBalance();
        } catch (Exception $e) {
            throw ValidationException::withMessages(['message' => $e->getMessage()]);
        }

        $apiKey = ApiHelper::setGeminiKey();

        if (! $apiKey) {
            throw ValidationException::withMessages([
                'message' => __('Gemini API key is not configured in settings.'),
            ]);
        }

        $model = $this->getEntity()->value;

        // Legacy Gemini embedding slugs no longer exist on the API.
        if (in_array($model, ['text-embedding-004', 'gemini-embedding-exp'], true)) {
            $model = 'gemini-embedding-001';
        }

        $requests = array_map(fn ($text) => [
            'model'                => 'models/' . $model,
            'content'              => ['parts' => [['text' => (string) $text]]],
            'taskType'             => $isQuery ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT',
            'outputDimensionality' => 768,
        ], $inputs);

        $response = Http::timeout(120)->post(
            "https://generativelanguage.googleapis.com/v1beta/models/{$model}:batchEmbedContents?key={$apiKey}",
            ['requests' => $requests]
        );

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'message' => __('Gemini embedding failed (HTTP :status): :error', [
                    'status' => $response->status(),
                    'error'  => $response->json('error.message') ?: $response->body(),
                ]),
            ]);
        }

        $embeddings = [];

        foreach ($response->json('embeddings', []) as $index => $embedding) {
            $embeddings[] = (object) [
                'index'     => $index,
                'embedding' => $embedding['values'] ?? [],
            ];
        }

        if (count($embeddings) !== count($inputs)) {
            throw ValidationException::withMessages([
                'message' => __('Gemini embedding returned an unexpected number of vectors.'),
            ]);
        }

        $driver->decreaseCredit();

        return (object) ['embeddings' => $embeddings];
    }
}

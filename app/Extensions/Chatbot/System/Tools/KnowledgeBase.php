<?php

namespace App\Extensions\Chatbot\System\Tools;

use App\Domains\Entity\Enums\EntityEnum;
use App\Extensions\Chatbot\System\Embedders\Contracts\EmbedderInterface;
use App\Domains\Engine\Enums\EngineEnum;
use App\Extensions\Chatbot\System\Embedders\GeminiEmbedder;
use App\Extensions\Chatbot\System\Embedders\OpenAIEmbedder;
use App\Extensions\Chatbot\System\Models\Chatbot;
use Illuminate\Support\Collection;
use JsonException;

class KnowledgeBase
{
    public Chatbot $chatbot;

    /**
     * @throws JsonException
     */
    public function call(
        EntityEnum $entityEnum,
        string $query,
        Collection $knowledgeBase,
    ): string {

        try {
            $generator = $this
                ->generator($entityEnum)
                ->setInput($query)
                ->generate();

            $queryEmbedding = $generator->embeddings[0]->embedding ?? null;
        } catch (\Throwable) {
            $queryEmbedding = null;
        }

        if (! $queryEmbedding) {
            return json_encode($this->keywordFallback($query), JSON_THROW_ON_ERROR);
        }

        $results = [];

        foreach ($knowledgeBase as $embedding) {

            if (! $embedding['embedding']) {
                continue;
            }

            foreach ($embedding['embedding'] as $em) {
                $similarity = $this->cosineSimilarity(
                    $em['embedding'],
                    $queryEmbedding
                );

                $results[] = [
                    'content'    => $em['content'],
                    'similarity' => $similarity,
                ];
            }
        }

        usort($results, function ($a, $b) {
            return $b['similarity'] <=> $a['similarity'];
        });

        $results = array_slice($results, 0, 5);
        $texts = array_map(function ($r) {
            return $r['content'];
        }, $results);

        return json_encode($texts, JSON_THROW_ON_ERROR);
    }

    /**
     * Keyword-ranked trained content, used when no embedding
     * provider is available (Groq has none; Gemini may be blocked).
     */
    public function keywordFallback(string $query, int $limit = 5): array
    {
        $rows = $this->chatbot->embeddings()
            ->whereNotNull('trained_at')
            ->get();

        $terms = array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', self::normalizeArabic(mb_strtolower($query))) ?: [],
            fn ($t) => mb_strlen($t) > 2
        ));

        $scored = $rows->map(function ($row) use ($terms) {
            $normalized = self::normalizeArabic(mb_strtolower((string) $row->title . ' ' . (string) $row->content));
            // Arabic PDF extraction often yields presentation forms in visual
            // (reversed) order — also search the reversed text so ضمان/الجمعة match.
            $haystack = $normalized . ' ' . self::reverseString($normalized);
            $score = 0;
            foreach ($terms as $term) {
                $score += substr_count($haystack, $term);
            }

            return ['content' => self::readableArabic((string) $row->content), 'score' => $score];
        })->sortByDesc('score');

        // Only inject trained content that actually matches the query.
        // Injecting everything on no-match made greetings/product
        // questions answer with an irrelevant shipping/returns dump.
        $picked = $scored->filter(fn ($r) => $r['score'] > 0)->take($limit);

        return $picked->pluck('content')->values()->all();
    }

    /** NFKC (presentation forms -> standard letters) + Arabic letter unification. */
    public static function normalizeArabic(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }
        $text = str_replace(
            ['ة', 'ى', 'إ', 'أ', 'آ', 'ؤ', 'ئ', 'ـ'],
            ['ه', 'ي', 'ا', 'ا', 'ا', 'و', 'ي', ''],
            $text
        );
        // Strip Arabic diacritics.
        return preg_replace('/[\x{064B}-\x{0652}]/u', '', $text) ?? $text;
    }

    public static function reverseString(string $text): string
    {
        return implode('', array_reverse(mb_str_split($text)));
    }

    /**
     * Make extracted Arabic PDF text readable: presentation-form lines are
     * stored in visual order, so reverse Arabic-heavy lines back to logical.
     */
    public static function readableArabic(string $text): string
    {
        if (! preg_match('/[\x{FB50}-\x{FEFF}]/u', $text)) {
            return $text;
        }
        $lines = explode("\n", $text);
        foreach ($lines as &$line) {
            $normalized = class_exists(\Normalizer::class)
                ? (\Normalizer::normalize($line, \Normalizer::FORM_KC) ?: $line)
                : $line;
            $arabic = preg_match_all('/\p{Arabic}/u', $normalized);
            $latin = preg_match_all('/[A-Za-z]/', $normalized);
            if ($arabic > 0 && $arabic >= $latin) {
                $line = self::reverseString($normalized);
            } else {
                $line = $normalized;
            }
        }
        return implode("\n", $lines);
    }

    public function generator(EntityEnum $entityEnum): EmbedderInterface
    {
        $embedder = $entityEnum->engine() === EngineEnum::GEMINI
            ? GeminiEmbedder::class
            : OpenAIEmbedder::class;

        return app($embedder)->setEntity($entityEnum)->setUser($this->chatbot->user);
    }

    private function cosineSimilarity($vec1, $vec2)
    {
        $dot_product = 0.0;
        $vec1_magnitude = 0.0;
        $vec2_magnitude = 0.0;

        // Vectors from a different embedding model/dimension cannot be compared.
        if (count($vec1) !== count($vec2)) {
            return 0.0;
        }

        $length = count($vec1);

        for ($i = 0; $i < $length; $i++) {
            $dot_product += $vec1[$i] * $vec2[$i];
            $vec1_magnitude += $vec1[$i] * $vec1[$i];
            $vec2_magnitude += $vec2[$i] * $vec2[$i];
        }

        $vec1_magnitude = sqrt($vec1_magnitude);
        $vec2_magnitude = sqrt($vec2_magnitude);

        if ($vec1_magnitude == 0.0 || $vec2_magnitude == 0.0) {
            return 0.0;
        }

        return $dot_product / ($vec1_magnitude * $vec2_magnitude);
    }

    public function getChatbot(): Chatbot
    {
        return $this->chatbot;
    }

    public function setChatbot(Chatbot $chatbot): self
    {
        $this->chatbot = $chatbot;

        return $this;
    }
}

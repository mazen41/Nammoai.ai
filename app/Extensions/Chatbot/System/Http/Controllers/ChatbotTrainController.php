<?php

namespace App\Extensions\Chatbot\System\Http\Controllers;

use App\Domains\Engine\Enums\EngineEnum;
use App\Domains\Entity\Enums\EntityEnum;
use App\Extensions\Chatbot\System\Enums\EmbeddingTypeEnum;
use App\Extensions\Chatbot\System\Http\Requests\Train\DataRequest;
use App\Extensions\Chatbot\System\Http\Requests\Train\EmbedingRequest;
use App\Extensions\Chatbot\System\Http\Requests\Train\FileRequest;
use App\Extensions\Chatbot\System\Http\Requests\Train\QaRequest;
use App\Extensions\Chatbot\System\Http\Requests\Train\TextRequest;
use App\Extensions\Chatbot\System\Http\Requests\Train\TrainUrlRequest;
use App\Extensions\Chatbot\System\Http\Resources\Admin\ChatbotEmbeddingResource;
use App\Extensions\Chatbot\System\Models\Chatbot;
use App\Extensions\Chatbot\System\Models\ChatbotEmbedding;
use App\Extensions\Chatbot\System\Parsers\ExcelParser;
use App\Extensions\Chatbot\System\Parsers\LinkParser;
use App\Extensions\Chatbot\System\Parsers\PdfParser;
use App\Extensions\Chatbot\System\Parsers\TextParser;
use App\Extensions\Chatbot\System\Services\ChatbotService;
use App\Extensions\Chatbot\System\Services\OpenAI\EmbedingService;
use App\Helpers\Classes\Helper;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;

class ChatbotTrainController extends Controller
{
    public function __construct(public ChatbotService $service) {}

    public function train(Chatbot $chatbot): View
    {
        $this->authorize('view', $chatbot);

        return view('chatbot::train', [
            'chatbot' => $chatbot,
        ]);
    }

    public function trainData(DataRequest $request): AnonymousResourceCollection
    {
        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        return ChatbotEmbeddingResource::collection(
            $chatbot
                ->embeddings()
                ->when($request->validated('type'), fn ($query) => $query->where('type', $request->validated('type')))
                ->get()
        );
    }

    public function deleteEmbedding(EmbedingRequest $request): JsonResponse
    {
        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        $rows = $chatbot->embeddings()->whereIn('id', $request->validated('data'))->get();
        foreach ($rows as $row) {
            if ($row->file) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($row->file);
            }
            $row->delete();
        }

        return response()->json([
            'message' => __('Embedding deleted successfully'),
            'status'  => 200,
        ]);
    }

    public function generateEmbedding(EmbedingRequest $request): JsonResponse|AnonymousResourceCollection
    {
        if (Helper::appIsDemo()) {
            return response()->json([
                'type'    => 'error',
                'message' => __('This feature is disabled in Demo version.'),
            ], 403);
        }

        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        ini_set('max_execution_time', -1);

        $data = $request->validated('data');

        // Explicit IDs = force retrain, even if already trained.
        $embeddings = ChatbotEmbedding::query()
            ->where('chatbot_id', $chatbot->getKey())
            ->whereIn('id', $data)
            ->get();

        $aiEmbeddingModel = EntityEnum::tryFrom((string) $chatbot->getAttribute('ai_embedding_model'))
            ?? EntityEnum::GEMINI_EMBEDDING_001;

        if ($chatbot->getAttribute('ai_embedding_model') !== $aiEmbeddingModel->value) {
            $chatbot->update([
                'ai_embedding_model' => $aiEmbeddingModel->value,
            ]);
        }

        foreach ($embeddings as $embedding) {
            try {
                $embeddingJson = app(EmbedingService::class)
                    ->setChatbot($chatbot)
                    ->setEntity($aiEmbeddingModel)
                    ->generateEmbedding($embedding->getAttribute('content'));

                $embedding->update([
                    'embedding'    => $embeddingJson->toArray(),
                    'trained_at'   => now(),
                ]);
            } catch (\Throwable $e) {
                // No working embedding provider (e.g. Gemini billing
                // blocked, Groq has no embeddings): train in keyword
                // fallback mode. Content is injected into the prompt
                // at answer time, so the bot still answers from it.
                \Log::warning('[CHATBOT TRAIN] Embedding unavailable, keyword fallback training', [
                    'chatbot_id' => $chatbot->getKey(),
                    'message'    => $e->getMessage(),
                ]);

                $embedding->update([
                    'embedding'    => null,
                    'trained_at'   => now(),
                ]);
            }
        }

        return ChatbotEmbeddingResource::collection($chatbot->embeddings()->get());
    }

    public function trainText(TextRequest $request): JsonResponse|AnonymousResourceCollection
    {
        if (Helper::appIsDemo()) {
            return response()->json([
                'type'    => 'error',
                'message' => __('This feature is disabled in Demo version.'),
            ], 403);
        }

        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        ChatbotEmbedding::query()->updateOrCreate(
            [
                'id'         => $request->validated('embedding_id') ?: 0,
                'chatbot_id' => $chatbot->getKey(),
            ],
            [
                'type'       => EmbeddingTypeEnum::text,
                'url'        => null,
                'file'       => null,
                'engine'     => EngineEnum::OPEN_AI->value,
                'title'      => $request->validated('title'),
                'content'    => $request->validated('content'),
                'embedding'  => null,
                'trained_at' => null,
            ]
        );

        return ChatbotEmbeddingResource::collection(
            $chatbot->embeddings()
                ->wherenull('file')
                ->whereNull('url')->get()
        );
    }

    public function trainQa(QaRequest $request): JsonResponse|AnonymousResourceCollection
    {
        if (Helper::appIsDemo()) {
            return response()->json([
                'type'    => 'error',
                'message' => __('This feature is disabled in Demo version.'),
            ], 403);
        }

        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        // Edit in place when embedding_id is given — no duplicates.
        ChatbotEmbedding::query()->updateOrCreate(
            [
                'id'         => $request->validated('embedding_id') ?: 0,
                'chatbot_id' => $chatbot->getKey(),
            ],
            [
                'type'       => EmbeddingTypeEnum::qa,
                'url'        => null,
                'file'       => null,
                'engine'     => EngineEnum::OPEN_AI->value,
                'title'      => $request->validated('question'),
                'content'    => $request->validated('question') . ' : ' . $request->validated('answer'),
                'embedding'  => null,
                'trained_at' => null,
            ]
        );

        return ChatbotEmbeddingResource::collection(
            $chatbot->embeddings()
                ->wherenull('file')
                ->whereNull('url')->get()
        );
    }

    public function trainUrl(TrainUrlRequest $request): JsonResponse|AnonymousResourceCollection
    {
        if (Helper::appIsDemo()) {
            return response()->json([
                'type'    => 'error',
                'message' => __('This feature is disabled in Demo version.'),
            ], 403);
        }

        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        $chatbot->setAttribute('engine', EngineEnum::OPEN_AI->value);

        app(LinkParser::class)
            ->setBaseUrl($request->validated('url'))
            ->crawl((bool) $request->validated('single'))
            ->insertEmbeddings($chatbot);

        return ChatbotEmbeddingResource::collection(
            $chatbot->embeddings()->whereNotNull('url')->get()
        );
    }

    public function trainFile(FileRequest $request)
    {
        if (Helper::appIsDemo()) {
            return response()->json([
                'type'    => 'error',
                'message' => __('This feature is disabled in Demo version.'),
            ], 403);
        }

        $chatbot = $this->service->query()->findOrFail($request->validated('id'));

        $this->authorize('train', $chatbot);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        $extension = $file->guessExtension();

        $defaultDisk = 'public';

        $path = $file->store('chatbot', ['disk' => $defaultDisk]);

        $name = $file->getClientOriginalName();

        $storagePath = config('filesystems.disks.' . $defaultDisk . '.root') . '/' . $path;

        $parser = match (true) {
            in_array($extension, ['xlsx', 'xls', 'csv']) => app(ExcelParser::class),
            in_array($extension, ['txt', 'json'])        => app(TextParser::class),
            default                                      => app(PdfParser::class),
        };

        $text = $parser->setPath($storagePath)->parse();

        ChatbotEmbedding::query()
            ->firstOrCreate([
                'type'       => EmbeddingTypeEnum::file,
                'chatbot_id' => $chatbot->getKey(),
                'url'        => null,
                'file'       => $path,
                'engine'     => EngineEnum::OPEN_AI->value,
            ], [
                'title'    => $name,
                'content'  => $text,
            ]);

        return ChatbotEmbeddingResource::collection(
            $chatbot->embeddings()->whereNotNull('file')->get()
        );
    }
}

<?php

namespace App\Http\Controllers\Relay;

use App\Http\Controllers\Controller;
use App\Services\Relay\GeminiImageService;
use App\Services\Relay\ProtocolService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtocolController extends Controller
{
    public function __construct(
        private readonly ProtocolService $service,
        private readonly GeminiImageService $geminiImages
    ) {
    }

    public function audioSpeech(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'audio.speech');
    }

    public function audioTranscriptions(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'audio.transcriptions');
    }

    public function audioTranslations(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'audio.translations');
    }

    public function rerank(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'rerank');
    }

    public function moderations(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'moderations');
    }

    public function filesIndex(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'files');
    }

    public function filesStore(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'files');
    }

    public function filesShow(Request $request, string $id): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'files', null, $id);
    }

    public function filesContent(Request $request, string $id): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'files', null, $id, 'content');
    }

    public function filesDestroy(Request $request, string $id): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'files', null, $id);
    }

    public function batchesIndex(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'batches');
    }

    public function batchesStore(Request $request): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'batches');
    }

    public function batchesShow(Request $request, string $id): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'batches', null, $id);
    }

    public function batchesCancel(Request $request, string $id): Response
    {
        return $this->service->handle($request, $request->attributes->get('relay_token'), 'batches', null, $id, 'cancel');
    }

    public function imageEdits(Request $request): Response
    {
        $token = $request->attributes->get('relay_token');
        $model = (string) $request->input('model', '');

        if ($model !== '' && $this->geminiImages->supports($model)) {
            return $this->geminiImages->edit($request, $token, $request->except(['image', 'mask']), false);
        }

        return $this->service->handle($request, $token, 'images.edit');
    }

    public function imageVariations(Request $request): Response
    {
        $token = $request->attributes->get('relay_token');
        $model = (string) $request->input('model', '');

        if ($model !== '' && $this->geminiImages->supports($model)) {
            return $this->geminiImages->edit($request, $token, $request->except(['image', 'mask']), true);
        }

        return $this->service->handle($request, $token, 'images.variation');
    }
}

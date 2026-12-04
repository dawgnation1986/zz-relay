<?php

use App\Http\Controllers\Relay\AnthropicController;
use App\Http\Controllers\Relay\ProtocolController;
use App\Http\Controllers\Relay\RelayController;
use App\Http\Controllers\Relay\ResponsesController;
use Illuminate\Support\Facades\Route;

Route::post('chat/completions', [RelayController::class, 'chat']);
Route::post('responses', [ResponsesController::class, 'create']);
Route::post('messages/count_tokens', [AnthropicController::class, 'countTokens']);
Route::post('messages', [AnthropicController::class, 'messages']);
Route::post('completions', [RelayController::class, 'completions']);
Route::post('embeddings', [RelayController::class, 'embeddings']);
Route::post('images/generations', [RelayController::class, 'images']);
Route::post('images/edits', [ProtocolController::class, 'imageEdits']);
Route::post('images/variations', [ProtocolController::class, 'imageVariations']);
Route::post('audio/speech', [ProtocolController::class, 'audioSpeech']);
Route::post('audio/transcriptions', [ProtocolController::class, 'audioTranscriptions']);
Route::post('audio/translations', [ProtocolController::class, 'audioTranslations']);
Route::post('rerank', [ProtocolController::class, 'rerank']);
Route::post('moderations', [ProtocolController::class, 'moderations']);
Route::get('files', [ProtocolController::class, 'filesIndex']);
Route::post('files', [ProtocolController::class, 'filesStore']);
Route::get('files/{id}/content', [ProtocolController::class, 'filesContent']);
Route::get('files/{id}', [ProtocolController::class, 'filesShow']);
Route::delete('files/{id}', [ProtocolController::class, 'filesDestroy']);
Route::get('batches', [ProtocolController::class, 'batchesIndex']);
Route::post('batches', [ProtocolController::class, 'batchesStore']);
Route::post('batches/{id}/cancel', [ProtocolController::class, 'batchesCancel']);
Route::get('batches/{id}', [ProtocolController::class, 'batchesShow']);
Route::get('models', [RelayController::class, 'models']);

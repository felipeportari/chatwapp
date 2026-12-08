<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Services\Media\MediaStorage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /app/media/{message}: serves a message's file from the private disk,
 * authorized by the conversation policy. The message is resolved through the
 * tenant scope, so another company's id simply does not exist (404).
 */
class MediaController extends Controller
{
    public function __invoke(Request $request, int $message, MediaStorage $storage): StreamedResponse
    {
        $record = Message::query()->findOrFail($message);

        Gate::authorize('view', $record);

        abort_unless(
            $record->media_status === Message::MEDIA_READY
            && $record->media_path
            && $storage->belongsToTenant($record->media_path, $record->tenant_id)
            && Storage::disk(MediaStorage::DISK)->exists($record->media_path),
            404,
        );

        $name = $record->media_name ?: basename($record->media_path);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return Storage::disk(MediaStorage::DISK)->response($record->media_path, $name, [
            'Content-Type' => $record->media_mime ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'",
        ], $disposition);
    }
}

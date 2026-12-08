<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\MimeTypes;

/**
 * Private media storage, always under tenants/{tenantId}/media/...
 * Files are only served through the authorized media route.
 */
class MediaStorage
{
    public const DISK = 'local';

    public function store(int $tenantId, string $contents, string $mime, ?string $originalName = null): string
    {
        $extension = $this->extension($mime, $originalName);
        $path = sprintf('tenants/%d/media/%s/%s.%s', $tenantId, now()->format('Y/m'), Str::uuid7(), $extension);

        Storage::disk(self::DISK)->put($path, $contents);

        return $path;
    }

    public function belongsToTenant(string $path, int $tenantId): bool
    {
        return str_starts_with($path, "tenants/{$tenantId}/") && ! str_contains($path, '..');
    }

    private function extension(string $mime, ?string $name): string
    {
        $fromName = $name ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '';

        if ($fromName !== '' && preg_match('/^[a-z0-9]{1,8}$/', $fromName)) {
            return $fromName;
        }

        return MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin';
    }
}

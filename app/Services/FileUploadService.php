<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FileUploadService
{
    private static function base(): string
    {
        return rtrim(config('services.supabase.url'), '/') . '/storage/v1/object';
    }

    private static function client()
    {
        $key = config('services.supabase.key');

        return Http::withToken($key)->withHeaders(['apikey' => $key]);
    }

    public static function uploadFile(UploadedFile $file, string $path = 'user-profile-avatar'): ?string
    {
        try {
            $bucket   = config('services.supabase.bucket');
            $filename = uniqid() . '_' . Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) . '.' . $file->getClientOriginalExtension();
            $objectPath = trim($path, '/') . '/' . $filename;

            $response = self::client()
                ->withHeaders(['x-upsert' => 'true'])
                ->withBody(file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream')
                ->post(self::base() . "/{$bucket}/{$objectPath}");

            if ($response->successful()) {
                return self::base() . "/public/{$bucket}/{$objectPath}";
            }

            Log::error('Supabase upload failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return null;
        } catch (\Throwable $e) {
            Log::error('Supabase upload exception: ' . $e->getMessage());

            return null;
        }
    }

    public static function uploadMultiple(array $files, string $path = 'user-profile-images'): array
    {
        $urls = [];
        foreach ($files as $file) {
            if ($file instanceof UploadedFile && ($url = self::uploadFile($file, $path))) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    public static function delete(string $fileUrl): bool
    {
        try {
            $bucket  = config('services.supabase.bucket');
            $prefix  = self::base() . "/public/{$bucket}/";

            if (! str_starts_with($fileUrl, $prefix)) {
                return false;
            }

            $filePath = substr($fileUrl, strlen($prefix));

            $response = self::client()->delete(self::base() . "/{$bucket}/{$filePath}");

            if (! $response->successful()) {
                Log::warning('Supabase delete failed', ['status' => $response->status(), 'body' => $response->body()]);
            }

            return $response->successful();
        } catch (\Throwable $e) {
            Log::error('Supabase delete exception: ' . $e->getMessage());

            return false;
        }
    }
}
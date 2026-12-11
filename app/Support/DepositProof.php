<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class DepositProof
{
    public const DIRECTORY = 'deposit-proofs';

    public const MAX_KILOBYTES = 5120;

    public static function response(?string $path): BinaryFileResponse
    {
        $proof = self::verifiedFile($path);
        abort_unless($proof !== null, 404);

        return response()->file($proof['path'], [
            'Content-Type' => $proof['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function verifiedFile(?string $path): ?array
    {
        if (!$path || !preg_match('~\A(deposit-proofs|deposits)/[A-Za-z0-9_-]+\.(?:jpe?g|png)\z~i', $path, $matches)) {
            return null;
        }

        $disk = Storage::disk($matches[1] === self::DIRECTORY ? 'local' : 'public');
        $root = realpath($disk->path(''));
        $resolved = realpath($disk->path($path));
        if ($root === false || $resolved !== $root.DIRECTORY_SEPARATOR.$path || !is_file($resolved)) {
            return null;
        }

        $size = filesize($resolved);
        if ($size === false || $size <= 0 || $size > self::MAX_KILOBYTES * 1024) {
            return null;
        }

        $mime = @getimagesize($resolved)['mime'] ?? null;

        return in_array($mime, ['image/jpeg', 'image/png'], true) ? ['path' => $resolved, 'mime' => $mime] : null;
    }
}

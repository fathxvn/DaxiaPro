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
        abort_unless($path && preg_match('~\A(deposit-proofs|deposits)/[A-Za-z0-9_-]+\.(?:jpe?g|png)\z~i', $path, $matches), 404);

        $disk = Storage::disk($matches[1] === self::DIRECTORY ? 'local' : 'public');
        $root = realpath($disk->path(''));
        $file = $disk->path($path);
        $resolved = realpath($file);
        abort_unless($root !== false && $resolved === $root.DIRECTORY_SEPARATOR.$path && is_file($resolved), 404);

        $size = filesize($resolved);
        abort_unless($size > 0 && $size <= self::MAX_KILOBYTES * 1024, 404);
        $mime = @getimagesize($resolved)['mime'] ?? null;
        abort_unless(in_array($mime, ['image/jpeg', 'image/png'], true), 404);

        return response()->file($resolved, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

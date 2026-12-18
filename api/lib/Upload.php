<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/Response.php';

final class Upload
{
    private const IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private const VIDEO_MIMES = [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
    ];

    private const DOC_MIMES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public static function handle(array $file, string $kind): array
    {
        if (empty($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Response::error('File upload failed or no file provided.', 400);
        }

        $maxBytes = match ($kind) {
            'image' => Env::int('MAX_IMAGE_SIZE_BYTES', 5242880),
            'video' => Env::int('MAX_VIDEO_SIZE_BYTES', 26214400),
            'document' => Env::int('MAX_DOC_SIZE_BYTES', 10485760),
            default => Response::error('Unsupported upload category.', 400),
        };

        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $mb = round($maxBytes / 1048576, 1);
            Response::error("File exceeds maximum allowed size of {$mb} MB.", 400);
        }

        $tmp = (string)($file['tmp_name'] ?? '');
        if (!is_file($tmp)) {
            Response::error('Uploaded file is missing.', 400);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmp);
        $allowed = match ($kind) {
            'image' => self::IMAGE_MIMES,
            'video' => self::VIDEO_MIMES,
            'document' => self::DOC_MIMES,
        };

        if (!isset($allowed[$mime])) {
            Response::error("Disallowed file type ({$mime}). Allowed: " . implode(', ', array_values($allowed)), 400);
        }

        $ext = $allowed[$mime];
        $randomName = bin2hex(random_bytes(16)) . '.' . $ext;
        $root = dirname(__DIR__, 2);

        $subDir = $kind === 'document'
            ? 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'private_docs'
            : 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'properties';

        $targetDir = $root . DIRECTORY_SEPARATOR . $subDir;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $dest = $targetDir . DIRECTORY_SEPARATOR . $randomName;
        $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : rename($tmp, $dest);
        if (!$moved) {
            Response::error('Could not store uploaded file safely.', 500);
        }

        return [
            'originalName' => Response::cleanStr($file['name'] ?? $randomName, 200),
            'storedName' => $randomName,
            'mimeType' => $mime,
            'size' => $size,
            'publicUrl' => $kind === 'document' ? null : ('storage/uploads/properties/' . $randomName),
        ];
    }
}

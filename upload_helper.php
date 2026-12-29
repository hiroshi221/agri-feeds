<?php
function get_image_upload_extension(string $temporaryPath, string $originalName, int $maxBytes = 5242880): ?string {
    if (!is_readable($temporaryPath)) {
        return null;
    }
    $size = filesize($temporaryPath);
    if ($size === false || $size < 1 || $size > $maxBytes) {
        return null;
    }

    $allowedMime = [
        'image/jpeg' => ['extensions' => ['jpg', 'jpeg', 'jpe', 'jfif'], 'canonical' => 'jpg'],
        'image/png' => ['extensions' => ['png'], 'canonical' => 'png'],
        'image/gif' => ['extensions' => ['gif'], 'canonical' => 'gif'],
        'image/webp' => ['extensions' => ['webp'], 'canonical' => 'webp'],
        'image/avif' => ['extensions' => ['avif'], 'canonical' => 'avif'],
        'image/bmp' => ['extensions' => ['bmp'], 'canonical' => 'bmp'],
        'image/x-ms-bmp' => ['extensions' => ['bmp'], 'canonical' => 'bmp'],
        'image/vnd.microsoft.icon' => ['extensions' => ['ico'], 'canonical' => 'ico'],
        'image/x-icon' => ['extensions' => ['ico'], 'canonical' => 'ico'],
    ];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

    if (!isset($allowedMime[$mime])
        || !in_array($extension, $allowedMime[$mime]['extensions'], true)
        || @getimagesize($temporaryPath) === false) {
        return null;
    }

    return $allowedMime[$mime]['canonical'];
}

function get_valid_image_upload_extension(string $temporaryPath, string $originalName, int $maxBytes = 5242880): ?string {
    if (!is_uploaded_file($temporaryPath)) {
        return null;
    }

    return get_image_upload_extension($temporaryPath, $originalName, $maxBytes);
}

function is_valid_image_upload(string $temporaryPath, string $originalName, int $maxBytes = 5242880): bool {
    return get_valid_image_upload_extension($temporaryPath, $originalName, $maxBytes) !== null;
}

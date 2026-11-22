<?php

function resolveSchoolSubmissionFile(string $storedPath): ?string
{
    $base = dirname(__DIR__);
    $root = realpath($base . '/api/uploads/school_submissions');
    $path = realpath($base . '/' . $storedPath);
    if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) {
        return null;
    }
    return $path;
}

function streamSchoolSubmissionFile(string $path, string $name, bool $download): void
{
    $mime = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    $disposition = $download || $mime === 'application/octet-stream' ? 'attachment' : 'inline';
    header('Content-Type: ' . $mime);
    header("Content-Disposition: {$disposition}; filename*=UTF-8''" . rawurlencode($name));
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

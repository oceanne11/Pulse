<?php
/**
 * preview.php — Stream video file for browser preview
 * Supports HTTP Range requests (required for HTML5 video seeking)
 */

$filename = basename($_GET['file'] ?? '');
$filename = preg_replace('/[^a-zA-Z0-9._\-]/', '', $filename);

$paths = [
    __DIR__ . '/../processed/' . $filename,
    __DIR__ . '/../uploads/' . $filename,
];

$filepath = null;
foreach ($paths as $p) {
    if (file_exists($p)) { $filepath = $p; break; }
}

if (!$filepath) {
    http_response_code(404);
    echo 'File not found';
    exit;
}

$mimeTypes = [
    'mp4'  => 'video/mp4',
    'webm' => 'video/webm',
    'mov'  => 'video/quicktime',
    'avi'  => 'video/x-msvideo',
    'mkv'  => 'video/x-matroska',
];
$ext  = strtolower(pathinfo($filepath, PATHINFO_EXTENSION));
$mime = $mimeTypes[$ext] ?? 'video/mp4';
$size = filesize($filepath);

// Handle Range requests for video seeking
$start = 0;
$end   = $size - 1;

if (isset($_SERVER['HTTP_RANGE'])) {
    preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $matches);
    $start = (int)$matches[1];
    $end   = isset($matches[2]) && $matches[2] !== '' ? (int)$matches[2] : $size - 1;
    $end   = min($end, $size - 1);

    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
}

header("Content-Type: {$mime}");
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($end - $start + 1));
header('Cache-Control: no-cache');

$fp = fopen($filepath, 'rb');
fseek($fp, $start);
$remaining = $end - $start + 1;
$chunkSize = 1024 * 256; // 256KB chunks

while ($remaining > 0 && !feof($fp)) {
    $read = min($chunkSize, $remaining);
    echo fread($fp, $read);
    $remaining -= $read;
    flush();
}
fclose($fp);
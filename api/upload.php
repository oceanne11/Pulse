<?php
/**
 * upload.php — Handles video file uploads
 * VidForge Video Editor
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

// Config
define('UPLOAD_DIR', __DIR__ . '/../uploads/');
define('MAX_SIZE_MB', 500);
define('ALLOWED_TYPES', ['video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska', 'video/webm', 'video/mpeg']);

// Create directories
foreach ([UPLOAD_DIR, __DIR__ . '/../processed/', __DIR__ . '/../tmp/'] as $dir) {
    if (!is_dir($dir)) mkdir($dir, 0755, true);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!isset($_FILES['video'])) {
    echo json_encode(['success' => false, 'error' => 'No file uploaded']);
    exit;
}

$file = $_FILES['video'];

// Check upload errors
if ($file['error'] !== UPLOAD_ERR_OK) {
    $errors = [
        UPLOAD_ERR_INI_SIZE   => 'File exceeds server limit',
        UPLOAD_ERR_FORM_SIZE  => 'File exceeds form limit',
        UPLOAD_ERR_PARTIAL    => 'File only partially uploaded',
        UPLOAD_ERR_NO_FILE    => 'No file uploaded',
        UPLOAD_ERR_NO_TMP_DIR => 'Missing temp directory',
        UPLOAD_ERR_CANT_WRITE => 'Failed to write file',
    ];
    echo json_encode(['success' => false, 'error' => $errors[$file['error']] ?? 'Upload error']);
    exit;
}

// Check file size
$maxBytes = MAX_SIZE_MB * 1024 * 1024;
if ($file['size'] > $maxBytes) {
    echo json_encode(['success' => false, 'error' => 'File too large (max ' . MAX_SIZE_MB . 'MB)']);
    exit;
}

// Validate MIME type using finfo
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($file['tmp_name']);

if (!in_array($mimeType, ALLOWED_TYPES)) {
    echo json_encode(['success' => false, 'error' => 'Invalid file type: ' . $mimeType]);
    exit;
}

// Generate unique filename
$ext = pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'mp4';
$ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $ext));
$filename = uniqid('vid_', true) . '.' . $ext;
$destPath = UPLOAD_DIR . $filename;

if (!move_uploaded_file($file['tmp_name'], $destPath)) {
    echo json_encode(['success' => false, 'error' => 'Failed to save file']);
    exit;
}

// Get video duration and metadata using FFprobe
$duration = getVideoDuration($destPath);
$dimensions = getVideoDimensions($destPath);

echo json_encode([
    'success'    => true,
    'filename'   => $filename,
    'path'       => 'uploads/' . $filename,
    'original'   => $file['name'],
    'size'       => $file['size'],
    'duration'   => $duration,
    'width'      => $dimensions['width'],
    'height'     => $dimensions['height'],
    'mime'       => $mimeType,
]);

/* ---- Helpers ---- */

function getVideoDuration(string $filepath): float {
    $cmd = sprintf(
        'ffprobe -v quiet -print_format json -show_format %s 2>/dev/null',
        escapeshellarg($filepath)
    );
    $output = shell_exec($cmd);
    if ($output) {
        $data = json_decode($output, true);
        return (float)($data['format']['duration'] ?? 0);
    }
    return 0;
}

function getVideoDimensions(string $filepath): array {
    $cmd = sprintf(
        'ffprobe -v quiet -print_format json -show_streams %s 2>/dev/null',
        escapeshellarg($filepath)
    );
    $output = shell_exec($cmd);
    if ($output) {
        $data = json_decode($output, true);
        foreach (($data['streams'] ?? []) as $stream) {
            if ($stream['codec_type'] === 'video') {
                return ['width' => (int)$stream['width'], 'height' => (int)$stream['height']];
            }
        }
    }
    return ['width' => 1920, 'height' => 1080];
}
<?php
/**
 * export.php — Queue final video export job using FFmpeg
 * Runs the full pipeline: trim → filters → text overlays → audio
 * VidForge Video Editor
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

define('UPLOADS_DIR',   __DIR__ . '/../uploads/');
define('PROCESSED_DIR', __DIR__ . '/../processed/');
define('TMP_DIR',       __DIR__ . '/../tmp/');
define('JOBS_DIR',      __DIR__ . '/../tmp/jobs/');

foreach ([PROCESSED_DIR, TMP_DIR, JOBS_DIR] as $d) {
    if (!is_dir($d)) mkdir($d, 0755, true);
}

$body = json_decode(file_get_contents('php://input'), true);
if (!$body) {
    echo json_encode(['success' => false, 'error' => 'Invalid request']);
    exit;
}

$filename = preg_replace('/[^a-zA-Z0-9._\-]/', '', basename($body['filename'] ?? ''));
$inputPath = UPLOADS_DIR . $filename;
if (!file_exists($inputPath)) $inputPath = PROCESSED_DIR . $filename;
if (!file_exists($inputPath)) {
    echo json_encode(['success' => false, 'error' => 'Source file not found']);
    exit;
}

// Parse export options
$format     = in_array($body['format'] ?? 'mp4', ['mp4', 'webm', 'mov']) ? $body['format'] : 'mp4';
$resolution = preg_match('/^\d+x\d+$/', $body['resolution'] ?? '') ? $body['resolution'] : '1920x1080';
$quality    = max(18, min(35, (int)($body['quality'] ?? 23)));
$trim       = $body['trim']        ?? ['start' => 0, 'end' => 0];
$overlays   = $body['overlays']    ?? [];
$audio      = $body['audio']       ?? [];
$filter     = $body['filter']      ?? 'none';
$adj        = $body['adjustments'] ?? [];

// Generate job ID
$jobId      = uniqid('job_', true);
$outputFile = PROCESSED_DIR . $jobId . '.' . $format;
$jobFile    = JOBS_DIR . $jobId . '.json';

// Save job state
file_put_contents($jobFile, json_encode([
    'status'   => 'queued',
    'progress' => 0,
    'created'  => time(),
]));

// Build FFmpeg command
$vfFilters   = [];
$audioFilter = [];

// 1. Resolution scaling
[$w, $h] = explode('x', $resolution);
$vfFilters[] = "scale={$w}:{$h}:force_original_aspect_ratio=decrease,pad={$w}:{$h}:(ow-iw)/2:(oh-ih)/2";

// 2. Video filter preset
switch ($filter) {
    case 'grayscale': $vfFilters[] = 'hue=s=0'; break;
    case 'sepia':     $vfFilters[] = 'colorchannelmixer=.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131'; break;
    case 'vignette':  $vfFilters[] = 'vignette=PI/4'; break;
    case 'sharpen':   $vfFilters[] = 'unsharp=5:5:1.5:5:5:0'; break;
    case 'blur':      $vfFilters[] = 'gblur=sigma=2'; break;
    case 'vintage':   $vfFilters[] = 'curves=vintage'; break;
}

// 3. Adjustments
$brightness = max(0, min(2, (float)($adj['brightness'] ?? 1)));
$contrast   = max(0, min(2, (float)($adj['contrast'] ?? 1)));
$saturation = max(0, min(3, (float)($adj['saturation'] ?? 1)));
$hueRot     = (int)($adj['hueRotate'] ?? 0);
$vfFilters[] = "eq=brightness=" . ($brightness - 1) . ":contrast={$contrast}:saturation={$saturation}";
if ($hueRot !== 0) $vfFilters[] = "hue=h={$hueRot}";

// 4. Text overlays
foreach ($overlays as $ov) {
    $text      = addslashes($ov['text'] ?? '');
    $fontSize  = max(10, min(200, (int)($ov['fontSize'] ?? 32)));
    $color     = '0x' . strtoupper(ltrim($ov['color'] ?? '#ffffff', '#')) . 'FF';
    $startTime = (float)($ov['startTime'] ?? 0);
    $endTime   = (float)($ov['endTime'] ?? 5);
    $pos       = $ov['position'] ?? 'center';
    $pad       = 20;

    $positions = [
        'center'       => ["(w-text_w)/2", "(h-text_h)/2"],
        'top'          => ["(w-text_w)/2", (string)$pad],
        'bottom'       => ["(w-text_w)/2", "h-text_h-{$pad}"],
        'top-left'     => [(string)$pad, (string)$pad],
        'top-right'    => ["w-text_w-{$pad}", (string)$pad],
        'bottom-left'  => [(string)$pad, "h-text_h-{$pad}"],
        'bottom-right' => ["w-text_w-{$pad}", "h-text_h-{$pad}"],
    ];
    [$x, $y] = $positions[$pos] ?? $positions['center'];

    if (($ov['background'] ?? 'none') === 'black') {
        $vfFilters[] = "drawbox=x={$x}-10:y={$y}-10:w=text_w+20:h=text_h+20:color=black@0.55:t=fill:enable='between(t,{$startTime},{$endTime})'";
    }
    $vfFilters[] = "drawtext=text='{$text}':fontsize={$fontSize}:fontcolor={$color}:x={$x}:y={$y}:enable='between(t,{$startTime},{$endTime})'";
}

// 5. Audio
$volume  = max(0, min(3, (float)($audio['volume'] ?? 1)));
$muted   = (bool)($audio['muted'] ?? false);
$fadeIn  = max(0, (float)($audio['fadeIn'] ?? 0));
$fadeOut = max(0, (float)($audio['fadeOut'] ?? 0));
$dur     = getVideoDuration($inputPath);

if ($muted) {
    $audioFilter[] = 'volume=0';
} else {
    $audioFilter[] = "volume={$volume}";
    if ($fadeIn > 0)  $audioFilter[] = "afade=t=in:st=0:d={$fadeIn}";
    if ($fadeOut > 0) $audioFilter[] = "afade=t=out:st=" . max(0, $dur - $fadeOut) . ":d={$fadeOut}";
}

// Build codec options
$codecOpts = match($format) {
    'webm' => '-c:v libvpx-vp9 -b:v 0 -crf ' . $quality . ' -c:a libopus',
    'mov'  => '-c:v libx264 -crf ' . $quality . ' -c:a aac',
    default => '-c:v libx264 -crf ' . $quality . ' -c:a aac -movflags +faststart',
};

// Trim args
$trimArgs = '';
$trimDur  = '';
if (isset($trim['start'], $trim['end']) && $trim['end'] > $trim['start']) {
    $trimArgs = '-ss ' . escapeshellarg($trim['start']);
    $trimDur  = '-t '  . escapeshellarg($trim['end'] - $trim['start']);
}

// Compose full command
$vfStr = implode(',', $vfFilters);
$afStr = !empty($audioFilter) ? '-af ' . escapeshellarg(implode(',', $audioFilter)) : '';

$cmd = trim(sprintf(
    'ffmpeg -y %s -i %s %s -vf %s %s %s %s 2>&1',
    $trimArgs,
    escapeshellarg($inputPath),
    $trimDur,
    escapeshellarg($vfStr),
    $afStr,
    $codecOpts,
    escapeshellarg($outputFile)
));

// Run async using background process
$logFile = TMP_DIR . $jobId . '.log';
$bgCmd   = "({$cmd} > " . escapeshellarg($logFile) . " 2>&1; echo $? > " . escapeshellarg(TMP_DIR . $jobId . '.exit') . ") &";

// Update job to 'processing'
file_put_contents($jobFile, json_encode([
    'status'   => 'processing',
    'progress' => 0,
    'created'  => time(),
    'cmd'      => $cmd,
]));

// Launch in background
if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
    // Windows: use start /B
    pclose(popen("start /B " . $cmd . " > " . $logFile . " 2>&1", 'r'));
} else {
    exec($bgCmd);
}

echo json_encode([
    'success' => true,
    'job_id'  => $jobId,
    'format'  => $format,
]);

function getVideoDuration(string $filepath): float {
    $cmd = sprintf('ffprobe -v quiet -print_format json -show_format %s 2>/dev/null', escapeshellarg($filepath));
    $out = shell_exec($cmd);
    if ($out) {
        $data = json_decode($out, true);
        return (float)($data['format']['duration'] ?? 0);
    }
    return 0;
}
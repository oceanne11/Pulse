<?php
/**
 * process.php — Apply edits via FFmpeg (trim, text overlay, audio, filters)
 * VidForge Video Editor
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

define('UPLOADS_DIR',   __DIR__ . '/../uploads/');
define('PROCESSED_DIR', __DIR__ . '/../processed/');
define('TMP_DIR',       __DIR__ . '/../tmp/');

foreach ([PROCESSED_DIR, TMP_DIR] as $d) {
    if (!is_dir($d)) mkdir($d, 0755, true);
}

$body = json_decode(file_get_contents('php://input'), true);
if (!$body) {
    echo json_encode(['success' => false, 'error' => 'Invalid request body']);
    exit;
}

$action   = $body['action'] ?? '';
$filename = sanitizeFilename($body['filename'] ?? '');
$inputPath = UPLOADS_DIR . $filename;

// Allow processed files as input too
if (!file_exists($inputPath)) {
    $inputPath = PROCESSED_DIR . $filename;
}

if (!file_exists($inputPath)) {
    echo json_encode(['success' => false, 'error' => 'Source file not found']);
    exit;
}

$outputFilename = uniqid('proc_', true) . '.mp4';
$outputPath     = PROCESSED_DIR . $outputFilename;

switch ($action) {

    // ---- TRIM ----
    case 'trim':
        $start    = max(0, (float)($body['start'] ?? 0));
        $end      = (float)($body['end'] ?? 0);
        $duration = $end - $start;

        if ($duration <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid trim range']);
            exit;
        }

        $cmd = sprintf(
            'ffmpeg -y -ss %s -i %s -t %s -c:v libx264 -c:a aac -movflags +faststart %s 2>&1',
            escapeshellarg($start),
            escapeshellarg($inputPath),
            escapeshellarg($duration),
            escapeshellarg($outputPath)
        );
        runFFmpeg($cmd, $outputFilename);
        break;

    // ---- TEXT OVERLAY ----
    case 'text_overlay':
        $ov         = $body['overlay'] ?? [];
        $text       = addslashes($ov['text'] ?? 'Text');
        $fontSize   = max(10, min(200, (int)($ov['fontSize'] ?? 32)));
        $color      = hexToFFmpegColor($ov['color'] ?? '#ffffff');
        $position   = $ov['position'] ?? 'center';
        $startTime  = (float)($ov['startTime'] ?? 0);
        $endTime    = (float)($ov['endTime'] ?? 5);
        $background = $ov['background'] ?? 'none';

        [$x, $y] = getDrawtextPosition($position, $fontSize);

        $bgFilter = '';
        if ($background === 'black') {
            $bgFilter = "drawbox=x={$x}-10:y={$y}-10:w=text_w+20:h=text_h+20:color=black@0.55:t=fill,";
        }

        $enableExpr = "between(t,{$startTime},{$endTime})";

        $drawtext = sprintf(
            "%sdrawtext=text='%s':fontsize=%d:fontcolor=%s:x=%s:y=%s:enable='%s'",
            $bgFilter, $text, $fontSize, $color, $x, $y, $enableExpr
        );

        $cmd = sprintf(
            'ffmpeg -y -i %s -vf %s -c:a copy -movflags +faststart %s 2>&1',
            escapeshellarg($inputPath),
            escapeshellarg($drawtext),
            escapeshellarg($outputPath)
        );
        runFFmpeg($cmd, $outputFilename);
        break;

    // ---- AUDIO ----
    case 'audio':
        $audio   = $body['audio'] ?? [];
        $volume  = max(0, min(3, (float)($audio['volume'] ?? 1)));
        $muted   = (bool)($audio['muted'] ?? false);
        $fadeIn  = max(0, (float)($audio['fadeIn'] ?? 0));
        $fadeOut = max(0, (float)($audio['fadeOut'] ?? 0));

        $duration = getVideoDuration($inputPath);

        if ($muted) {
            $audioFilter = 'volume=0';
        } else {
            $filters = ["volume={$volume}"];
            if ($fadeIn > 0)  $filters[] = "afade=t=in:st=0:d={$fadeIn}";
            if ($fadeOut > 0) $filters[] = "afade=t=out:st=" . max(0, $duration - $fadeOut) . ":d={$fadeOut}";
            $audioFilter = implode(',', $filters);
        }

        $cmd = sprintf(
            'ffmpeg -y -i %s -vcodec copy -af %s -movflags +faststart %s 2>&1',
            escapeshellarg($inputPath),
            escapeshellarg($audioFilter),
            escapeshellarg($outputPath)
        );
        runFFmpeg($cmd, $outputFilename);
        break;

    // ---- FILTER ----
    case 'filter':
        $filter      = $body['filter'] ?? 'none';
        $adj         = $body['adjustments'] ?? [];
        $brightness  = max(0, min(2, (float)($adj['brightness'] ?? 1)));
        $contrast    = max(0, min(2, (float)($adj['contrast'] ?? 1)));
        $saturation  = max(0, min(3, (float)($adj['saturation'] ?? 1)));
        $hueRotate   = (int)($adj['hueRotate'] ?? 0);

        $vfFilters = [];

        // Preset filter
        switch ($filter) {
            case 'grayscale': $vfFilters[] = 'hue=s=0'; break;
            case 'sepia':     $vfFilters[] = 'colorchannelmixer=.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131'; break;
            case 'vignette':  $vfFilters[] = 'vignette=PI/4'; break;
            case 'sharpen':   $vfFilters[] = 'unsharp=5:5:1.5:5:5:0'; break;
            case 'blur':      $vfFilters[] = 'gblur=sigma=2'; break;
            case 'vintage':   $vfFilters[] = 'curves=vintage'; break;
            case 'cool':      $vfFilters[] = 'colortemperature=temperature=4000'; break;
        }

        // Adjustments
        $vfFilters[] = "eq=brightness=" . ($brightness - 1) . ":contrast={$contrast}:saturation={$saturation}";
        if ($hueRotate !== 0) $vfFilters[] = "hue=h={$hueRotate}";

        $cmd = sprintf(
            'ffmpeg -y -i %s -vf %s -c:a copy -movflags +faststart %s 2>&1',
            escapeshellarg($inputPath),
            escapeshellarg(implode(',', $vfFilters)),
            escapeshellarg($outputPath)
        );
        runFFmpeg($cmd, $outputFilename);
        break;

    default:
        echo json_encode(['success' => false, 'error' => 'Unknown action: ' . $action]);
        exit;
}

/* ==============================
   HELPERS
============================== */

function runFFmpeg(string $cmd, string $outputFilename): void {
    exec($cmd, $output, $returnCode);
    if ($returnCode !== 0 || !file_exists(PROCESSED_DIR . $outputFilename)) {
        echo json_encode([
            'success' => false,
            'error'   => 'FFmpeg error',
            'details' => implode("\n", array_slice($output, -10)),
        ]);
        exit;
    }
    echo json_encode([
        'success'      => true,
        'output_file'  => $outputFilename,
        'output_path'  => 'processed/' . $outputFilename,
    ]);
    exit;
}

function sanitizeFilename(string $name): string {
    return preg_replace('/[^a-zA-Z0-9._\-]/', '', basename($name));
}

function hexToFFmpegColor(string $hex): string {
    $hex = ltrim($hex, '#');
    return '0x' . strtoupper($hex) . 'FF';
}

function getDrawtextPosition(string $pos, int $fontSize): array {
    $pad = 20;
    $positions = [
        'center'       => ["(w-text_w)/2", "(h-text_h)/2"],
        'top'          => ["(w-text_w)/2", (string)$pad],
        'bottom'       => ["(w-text_w)/2", "h-text_h-{$pad}"],
        'top-left'     => [(string)$pad, (string)$pad],
        'top-right'    => ["w-text_w-{$pad}", (string)$pad],
        'bottom-left'  => [(string)$pad, "h-text_h-{$pad}"],
        'bottom-right' => ["w-text_w-{$pad}", "h-text_h-{$pad}"],
    ];
    return $positions[$pos] ?? $positions['center'];
}

function getVideoDuration(string $filepath): float {
    $cmd = sprintf('ffprobe -v quiet -print_format json -show_format %s 2>/dev/null', escapeshellarg($filepath));
    $out = shell_exec($cmd);
    if ($out) {
        $data = json_decode($out, true);
        return (float)($data['format']['duration'] ?? 0);
    }
    return 0;
}
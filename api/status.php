<?php
/**
 * status.php — Poll export job status
 * VidForge Video Editor
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

define('JOBS_DIR',      __DIR__ . '/../tmp/jobs/');
define('TMP_DIR',       __DIR__ . '/../tmp/');
define('PROCESSED_DIR', __DIR__ . '/../processed/');

$jobId = preg_replace('/[^a-zA-Z0-9._\-]/', '', $_GET['job_id'] ?? '');
if (!$jobId) {
    echo json_encode(['success' => false, 'error' => 'Missing job_id']);
    exit;
}

$jobFile  = JOBS_DIR . $jobId . '.json';
$logFile  = TMP_DIR . $jobId . '.log';
$exitFile = TMP_DIR . $jobId . '.exit';

if (!file_exists($jobFile)) {
    echo json_encode(['success' => false, 'error' => 'Job not found']);
    exit;
}

$job = json_decode(file_get_contents($jobFile), true);

// Check if process has finished
if (file_exists($exitFile)) {
    $exitCode = trim(file_get_contents($exitFile));

    // Find output file
    $outputFiles = glob(PROCESSED_DIR . $jobId . '.*');
    $outputFile  = $outputFiles ? basename($outputFiles[0]) : null;

    if ($exitCode === '0' && $outputFile) {
        $job['status']       = 'done';
        $job['progress']     = 100;
        $job['download_url'] = 'processed/' . $outputFile;
        file_put_contents($jobFile, json_encode($job));
        unlink($exitFile); // Clean up
    } else {
        $job['status']   = 'error';
        $job['progress'] = 0;
        $job['error']    = 'FFmpeg failed (exit code ' . $exitCode . ')';
        // Include last few lines of log for debugging
        if (file_exists($logFile)) {
            $lines = file($logFile);
            $job['details'] = implode('', array_slice($lines, -5));
        }
        file_put_contents($jobFile, json_encode($job));
    }

} elseif ($job['status'] === 'processing') {
    // Estimate progress from FFmpeg output log
    $job['progress'] = estimateProgress($logFile, $jobId);
}

echo json_encode(array_merge(['success' => true], $job));

/**
 * Parse FFmpeg log to estimate progress percentage
 */
function estimateProgress(string $logFile, string $jobId): int {
    if (!file_exists($logFile)) return 5;

    // Read last 2KB of log
    $handle = fopen($logFile, 'r');
    fseek($handle, -2048, SEEK_END);
    $tail = fread($handle, 2048);
    fclose($handle);

    // FFmpeg outputs: time=HH:MM:SS.MS
    preg_match_all('/time=(\d+):(\d+):(\d+\.\d+)/', $tail, $matches);
    if (empty($matches[0])) return 10;

    // Get latest timecode
    $last = count($matches[0]) - 1;
    $currentSecs = (int)$matches[1][$last] * 3600
                 + (int)$matches[2][$last] * 60
                 + (float)$matches[3][$last];

    // Get total duration from job metadata if we stored it, else use FFprobe
    $jobData = json_decode(file_get_contents(JOBS_DIR . $jobId . '.json'), true);
    $totalDur = (float)($jobData['duration'] ?? 0);

    if ($totalDur <= 0) return min(95, max(10, (int)($currentSecs * 2)));
    return min(95, (int)(($currentSecs / $totalDur) * 100));
}
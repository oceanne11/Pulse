/**
 * api.js — All communication with the PHP backend
 * VidForge Video Editor
 */

const API = {
  upload:   'api/upload.php',
  process:  'api/process.php',
  preview:  'api/preview.php',
  export_:  'api/export.php',
  status:   'api/status.php',
};

/**
 * Upload a video file to the server with progress tracking.
 * @param {File} file
 * @param {Function} onProgress - callback(percent)
 * @returns {Promise<{success, filename, path, duration}>}
 */
async function apiUploadVideo(file, onProgress) {
  return new Promise((resolve, reject) => {
    const formData = new FormData();
    formData.append('video', file);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', API.upload);

    xhr.upload.addEventListener('progress', (e) => {
      if (e.lengthComputable) {
        const pct = Math.round((e.loaded / e.total) * 100);
        if (onProgress) onProgress(pct);
      }
    });

    xhr.addEventListener('load', () => {
      try {
        const data = JSON.parse(xhr.responseText);
        if (data.success) resolve(data);
        else reject(new Error(data.error || 'Upload failed'));
      } catch {
        reject(new Error('Invalid server response'));
      }
    });

    xhr.addEventListener('error', () => reject(new Error('Network error during upload')));
    xhr.send(formData);
  });
}

/**
 * Apply trim to a video
 * @param {string} filename
 * @param {number} start - seconds
 * @param {number} end - seconds
 * @returns {Promise<{success, output_file}>}
 */
async function apiTrimVideo(filename, start, end) {
  const res = await fetch(API.process, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'trim', filename, start, end }),
  });
  return res.json();
}

/**
 * Add text overlay to a video
 * @param {string} filename
 * @param {Object} overlay - { text, fontSize, color, position, startTime, endTime, background }
 * @returns {Promise<{success, output_file}>}
 */
async function apiAddTextOverlay(filename, overlay) {
  const res = await fetch(API.process, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'text_overlay', filename, overlay }),
  });
  return res.json();
}

/**
 * Apply audio settings
 * @param {string} filename
 * @param {Object} audio - { volume, mute, fadeIn, fadeOut }
 * @returns {Promise<{success, output_file}>}
 */
async function apiApplyAudio(filename, audio) {
  const res = await fetch(API.process, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'audio', filename, audio }),
  });
  return res.json();
}

/**
 * Apply a filter to a video
 * @param {string} filename
 * @param {string} filter - e.g. 'grayscale', 'sepia', 'vignette'
 * @param {Object} adjustments - { brightness, contrast, saturation, hueRotate }
 * @returns {Promise<{success, output_file}>}
 */
async function apiApplyFilter(filename, filter, adjustments) {
  const res = await fetch(API.process, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'filter', filename, filter, adjustments }),
  });
  return res.json();
}

/**
 * Export final video
 * @param {string} filename
 * @param {Object} options - { format, resolution, quality, overlays, trim, audio, filter }
 * @returns {Promise<{success, job_id}>}
 */
async function apiExportVideo(filename, options) {
  const res = await fetch(API.export_, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ filename, ...options }),
  });
  return res.json();
}

/**
 * Poll job status until complete
 * @param {string} jobId
 * @param {Function} onProgress - callback(percent, status)
 * @returns {Promise<{success, download_url}>}
 */
async function apiPollJobStatus(jobId, onProgress) {
  return new Promise((resolve, reject) => {
    const interval = setInterval(async () => {
      try {
        const res = await fetch(`${API.status}?job_id=${jobId}`);
        const data = await res.json();
        if (onProgress) onProgress(data.progress || 0, data.status);
        if (data.status === 'done') {
          clearInterval(interval);
          resolve(data);
        } else if (data.status === 'error') {
          clearInterval(interval);
          reject(new Error(data.error || 'Processing failed'));
        }
      } catch (e) {
        clearInterval(interval);
        reject(e);
      }
    }, 1500);
  });
}
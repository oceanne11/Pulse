/**
 * player.js — Preview player, timeline playhead, timecodes
 * VidForge Video Editor
 */

const player = {
  video: null,
  isPlaying: false,
  duration: 0,
  timelineZoom: 80, // px per second
  rafId: null,
};

function initPlayer() {
  player.video = document.getElementById('previewPlayer');
  const vid = player.video;

  vid.addEventListener('loadedmetadata', () => {
    player.duration = vid.duration;
    document.getElementById('totalTime').textContent = formatTime(vid.duration);
    document.getElementById('noVideoMsg').style.display = 'none';
    document.getElementById('trimEnd').value = vid.duration.toFixed(1);
    document.getElementById('overlayEndTime').value = Math.min(5, vid.duration).toFixed(1);
    buildTimecodeRuler();
    renderTimelineClip();
    renderAudioTrack();
    updatePlayhead();
  });

  vid.addEventListener('timeupdate', () => {
    document.getElementById('currentTime').textContent = formatTime(vid.currentTime);
    updatePlayhead();
    updateOverlaysForTime(vid.currentTime);
  });

  vid.addEventListener('ended', () => {
    player.isPlaying = false;
    updatePlayBtn(false);
  });

  vid.addEventListener('play',  () => { player.isPlaying = true;  updatePlayBtn(true);  });
  vid.addEventListener('pause', () => { player.isPlaying = false; updatePlayBtn(false); });
}

function loadVideoIntoPlayer(url, filename) {
  const vid = player.video;
  vid.src = url;
  vid.load();
  document.getElementById('noVideoMsg').style.display = 'none';
}

function togglePlay() {
  const vid = player.video;
  if (!vid.src) { showToast('Upload a video first'); return; }
  vid.paused ? vid.play() : vid.pause();
}

function skipTime(secs) {
  const vid = player.video;
  if (!vid.src) return;
  vid.currentTime = Math.max(0, Math.min(vid.duration, vid.currentTime + secs));
}

function setVolume(val) {
  player.video.volume = val;
}

function updatePlayBtn(playing) {
  document.getElementById('playIcon').innerHTML = playing
    ? '<path d="M6 19h4V5H6v14zm8-14v14h4V5h-4z"/>'
    : '<path d="M8 5v14l11-7z"/>';
}

function formatTime(secs) {
  if (isNaN(secs)) return '0:00';
  const m = Math.floor(secs / 60);
  const s = Math.floor(secs % 60).toString().padStart(2, '0');
  return `${m}:${s}`;
}

/* ---- Timeline ---- */

function buildTimecodeRuler() {
  const ruler = document.getElementById('timecodeRuler');
  const dur = player.duration || 60;
  const width = dur * player.timelineZoom;
  ruler.style.minWidth = width + 'px';
  ruler.innerHTML = '';

  const step = player.timelineZoom >= 60 ? 1 : (player.timelineZoom >= 20 ? 5 : 10);
  for (let t = 0; t <= dur; t += step) {
    const tick = document.createElement('div');
    tick.className = 'ruler-tick';
    tick.style.left = (t * player.timelineZoom) + 'px';
    tick.innerHTML = `<div class="ruler-tick-line"></div>${formatTime(t)}`;
    tick.style.position = 'absolute';
    ruler.appendChild(tick);
  }
}

function renderTimelineClip() {
  const track = document.getElementById('videoTrack');
  const dur = player.duration || 60;
  const width = dur * player.timelineZoom;
  track.style.minWidth = width + 'px';
  track.innerHTML = '';

  if (!player.video || !player.video.src) return;

  const clip = document.createElement('div');
  clip.className = 'timeline-clip';
  clip.style.left = '0px';
  clip.style.width = (dur * player.timelineZoom) + 'px';
  clip.textContent = editor.activeClipName || 'Clip';
  track.appendChild(clip);

  // Trim region overlay
  const ts = parseFloat(document.getElementById('trimStart').value) || 0;
  const te = parseFloat(document.getElementById('trimEnd').value) || dur;
  const trimOverlay = document.createElement('div');
  trimOverlay.id = 'timelineTrimOverlay';
  trimOverlay.style.cssText = `
    position:absolute; top:4px; bottom:4px;
    left:${ts * player.timelineZoom}px;
    width:${(te - ts) * player.timelineZoom}px;
    border: 2px solid #fbbf24;
    border-radius:4px;
    pointer-events:none;
    box-sizing:border-box;
  `;
  track.appendChild(trimOverlay);
}

function renderAudioTrack() {
  const track = document.getElementById('audioTrack');
  const dur = player.duration || 60;
  const width = dur * player.timelineZoom;
  track.style.minWidth = width + 'px';
  track.innerHTML = '';

  if (!player.video || !player.video.src) return;

  const bar = document.createElement('div');
  bar.className = 'timeline-clip timeline-clip-audio';
  bar.style.left = '0px';
  bar.style.width = (dur * player.timelineZoom) + 'px';
  bar.textContent = '♪ Audio';
  track.appendChild(bar);
}

function updatePlayhead() {
  const vid = player.video;
  if (!vid || !vid.duration) return;
  const pct = vid.currentTime / vid.duration;
  const width = vid.duration * player.timelineZoom;
  document.getElementById('playhead').style.left = (pct * width) + 'px';
}

function seekFromTimeline(e) {
  const vid = player.video;
  if (!vid || !vid.src) return;
  const track = document.getElementById('videoTrack');
  const rect = track.getBoundingClientRect();
  const x = e.clientX - rect.left;
  const t = x / player.timelineZoom;
  vid.currentTime = Math.max(0, Math.min(vid.duration, t));
}

function zoomTimeline(dir) {
  player.timelineZoom = Math.max(20, Math.min(200, player.timelineZoom + dir * 20));
  buildTimecodeRuler();
  renderTimelineClip();
  renderAudioTrack();
  updatePlayhead();
}

/* ---- Canvas text overlay preview ---- */

function updateOverlaysForTime(t) {
  const canvas = document.getElementById('overlayCanvas');
  const ctx = canvas.getContext('2d');
  const vid = player.video;

  canvas.width = vid.videoWidth || 1920;
  canvas.height = vid.videoHeight || 1080;
  ctx.clearRect(0, 0, canvas.width, canvas.height);

  for (const ov of editor.overlays) {
    if (t >= ov.startTime && t <= ov.endTime) {
      drawTextOverlay(ctx, ov, canvas.width, canvas.height);
    }
  }
}

function drawTextOverlay(ctx, ov, w, h) {
  const fontSize = Math.round((ov.fontSize / 1080) * h);
  ctx.font = `bold ${fontSize}px DM Sans, sans-serif`;
  ctx.fillStyle = ov.color;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'middle';

  const metrics = ctx.measureText(ov.text);
  let x = w / 2, y = h / 2;
  const pad = 16;

  switch (ov.position) {
    case 'top':           x = w / 2;  y = fontSize + pad; break;
    case 'bottom':        x = w / 2;  y = h - fontSize - pad; break;
    case 'top-left':      x = metrics.width / 2 + pad;  y = fontSize + pad; break;
    case 'top-right':     x = w - metrics.width / 2 - pad; y = fontSize + pad; break;
    case 'bottom-left':   x = metrics.width / 2 + pad;  y = h - fontSize - pad; break;
    case 'bottom-right':  x = w - metrics.width / 2 - pad; y = h - fontSize - pad; break;
  }

  if (ov.background === 'black') {
    ctx.fillStyle = 'rgba(0,0,0,0.55)';
    ctx.fillRect(x - metrics.width / 2 - 10, y - fontSize / 2 - 8, metrics.width + 20, fontSize + 16);
    ctx.fillStyle = ov.color;
  }

  ctx.fillText(ov.text, x, y);
}

// Init on load
window.addEventListener('DOMContentLoaded', initPlayer);
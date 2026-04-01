/**
 * editor.js — Main editor state, tool switching, feature logic
 * VidForge Video Editor
 */

const editor = {
  activeClip: null,        // { filename, url, duration }
  activeClipName: '',
  clips: [],
  overlays: [],
  trimStart: 0,
  trimEnd: 0,
  audio: { volume: 1, muted: false, fadeIn: 0, fadeOut: 0 },
  filter: 'none',
  adjustments: { brightness: 1, contrast: 1, saturation: 1, hueRotate: 0 },
  currentTool: 'upload',
  muted: false,
  projectName: 'untitled-project',
};

/* ==============================
   TOOL SWITCHING
============================== */
function setTool(tool) {
  editor.currentTool = tool;

  // Update sidebar icons
  document.querySelectorAll('.tool-btn').forEach(b => b.classList.remove('active'));
  document.getElementById(`tool-${tool}`)?.classList.add('active');

  // Show/hide panels
  ['upload','trim','text','audio','filters'].forEach(p => {
    const el = document.getElementById(`panel-${p}`);
    if (el) el.classList.toggle('hidden', p !== tool);
  });
}

/* ==============================
   UPLOAD
============================== */
function handleFileSelect(input) {
  const file = input.files[0];
  if (!file) return;
  uploadVideo(file);
}

// Drag and drop
window.addEventListener('DOMContentLoaded', () => {
  const zone = document.getElementById('uploadZone');
  if (!zone) return;

  zone.addEventListener('dragover', e => { e.preventDefault(); zone.classList.add('drag-over'); });
  zone.addEventListener('dragleave', () => zone.classList.remove('drag-over'));
  zone.addEventListener('drop', e => {
    e.preventDefault();
    zone.classList.remove('drag-over');
    const file = e.dataTransfer.files[0];
    if (file && file.type.startsWith('video/')) uploadVideo(file);
    else showToast('Please drop a video file');
  });
});

async function uploadVideo(file) {
  showUploadProgress(file.name);
  try {
    const data = await apiUploadVideo(file, (pct) => {
      document.getElementById('uploadBar').style.width = pct + '%';
      document.getElementById('uploadPercent').textContent = pct + '%';
    });

    // Add to clip list
    const clip = { filename: data.filename, path: data.path, duration: data.duration, name: file.name };
    editor.clips.push(clip);
    renderClipsList();
    loadClip(clip);
    showToast('✓ Upload complete');
  } catch (err) {
    showToast('Upload failed: ' + err.message);
  } finally {
    document.getElementById('uploadProgress').classList.add('hidden');
  }
}

function showUploadProgress(name) {
  document.getElementById('uploadProgress').classList.remove('hidden');
  document.getElementById('uploadFileName').textContent = truncate(name, 22);
  document.getElementById('uploadBar').style.width = '0%';
  document.getElementById('uploadPercent').textContent = '0%';
}

function loadClip(clip) {
  editor.activeClip = clip;
  editor.activeClipName = clip.name;
  editor.trimStart = 0;
  editor.trimEnd = clip.duration;
  document.getElementById('trimStart').value = '0';
  document.getElementById('trimEnd').value = clip.duration?.toFixed(1) || '0';

  // Serve from processed/ or uploads/
  loadVideoIntoPlayer(`api/preview.php?file=${encodeURIComponent(clip.filename)}`, clip.name);

  document.querySelectorAll('.clip-item').forEach(el =>
    el.classList.toggle('active-clip', el.dataset.filename === clip.filename)
  );
}

function renderClipsList() {
  const list = document.getElementById('clipsList');
  list.innerHTML = editor.clips.map(c => `
    <div class="clip-item" data-filename="${c.filename}" onclick="loadClip(${JSON.stringify(c).replace(/"/g, '&quot;')})">
      <svg class="w-4 h-4 text-orange-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.069A1 1 0 0121 8.82v6.36a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/>
      </svg>
      <span class="truncate flex-1">${truncate(c.name, 20)}</span>
      <span class="text-gray-600">${formatTime(c.duration)}</span>
    </div>
  `).join('');
}

/* ==============================
   TRIM
============================== */
function applyTrim() {
  if (!editor.activeClip) { showToast('No clip loaded'); return; }
  const start = parseFloat(document.getElementById('trimStart').value) || 0;
  const end = parseFloat(document.getElementById('trimEnd').value) || editor.activeClip.duration;

  if (start >= end) { showToast('Start must be before end'); return; }

  editor.trimStart = start;
  editor.trimEnd = end;
  renderTimelineClip();

  showToast(`Trim set: ${formatTime(start)} → ${formatTime(end)}`);
  // Seek to trim start for preview
  player.video.currentTime = start;
}

// Trim bar drag
let trimDragging = null;
function startTrimDrag(side, e) {
  trimDragging = side;
  e.preventDefault();
  document.addEventListener('mousemove', onTrimDrag);
  document.addEventListener('mouseup', () => {
    trimDragging = null;
    document.removeEventListener('mousemove', onTrimDrag);
  }, { once: true });
}

function onTrimDrag(e) {
  if (!trimDragging) return;
  const bar = document.getElementById('trimBar');
  const rect = bar.getBoundingClientRect();
  const pct = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
  const t = pct * (player.duration || 1);

  if (trimDragging === 'left') {
    document.getElementById('trimStart').value = Math.min(t, editor.trimEnd - 0.1).toFixed(1);
  } else {
    document.getElementById('trimEnd').value = Math.max(t, editor.trimStart + 0.1).toFixed(1);
  }
  updateTrimVisual();
}

function updateTrimVisual() {
  const dur = player.duration || 1;
  const ts = parseFloat(document.getElementById('trimStart').value) || 0;
  const te = parseFloat(document.getElementById('trimEnd').value) || dur;
  const sel = document.getElementById('trimSelection');
  const lh  = document.getElementById('trimHandleLeft');
  const rh  = document.getElementById('trimHandleRight');
  sel.style.left  = (ts / dur * 100) + '%';
  sel.style.width = ((te - ts) / dur * 100) + '%';
  lh.style.left   = (ts / dur * 100) + '%';
  rh.style.left   = (te / dur * 100) + '%';
}

document.addEventListener('DOMContentLoaded', () => {
  ['trimStart','trimEnd'].forEach(id =>
    document.getElementById(id)?.addEventListener('input', updateTrimVisual)
  );
});

/* ==============================
   TEXT OVERLAYS
============================== */
function addTextOverlay() {
  const text = document.getElementById('overlayText').value.trim();
  if (!text) { showToast('Enter some text first'); return; }

  const ov = {
    id: Date.now(),
    text,
    fontSize: parseInt(document.getElementById('overlayFontSize').value) || 32,
    color: document.getElementById('overlayColor').value,
    position: document.getElementById('overlayPosition').value,
    startTime: parseFloat(document.getElementById('overlayStartTime').value) || 0,
    endTime: parseFloat(document.getElementById('overlayEndTime').value) || 5,
    background: document.getElementById('overlayBg').value,
  };

  editor.overlays.push(ov);
  renderOverlayList();
  showToast('Text overlay added');
}

function removeOverlay(id) {
  editor.overlays = editor.overlays.filter(o => o.id !== id);
  renderOverlayList();
}

function renderOverlayList() {
  const list = document.getElementById('overlayList');
  list.innerHTML = editor.overlays.map(o => `
    <div class="overlay-item">
      <div>
        <div class="text-white text-xs truncate max-w-[140px]">"${truncate(o.text, 18)}"</div>
        <div class="text-gray-500" style="font-size:10px">${formatTime(o.startTime)} → ${formatTime(o.endTime)}</div>
      </div>
      <button onclick="removeOverlay(${o.id})">✕</button>
    </div>
  `).join('');
}

/* ==============================
   AUDIO
============================== */
function updateMasterVolume(val) {
  player.video.volume = Math.min(1, val);
  editor.audio.volume = val;
  document.getElementById('masterVolLabel').textContent = Math.round(val * 100) + '%';
}

function toggleMute() {
  editor.muted = !editor.muted;
  player.video.muted = editor.muted;
  const btn = document.getElementById('muteBtn');
  btn.classList.toggle('on', editor.muted);
}

function applyAudioSettings() {
  editor.audio.fadeIn  = parseFloat(document.getElementById('fadeIn').value) || 0;
  editor.audio.fadeOut = parseFloat(document.getElementById('fadeOut').value) || 0;
  editor.audio.muted   = editor.muted;
  showToast('Audio settings saved');
}

/* ==============================
   FILTERS
============================== */
function selectFilter(name) {
  editor.filter = name;
  document.querySelectorAll('.filter-btn').forEach(b =>
    b.classList.toggle('active', b.dataset.filter === name)
  );
  applyLiveFilter();
}

// Presets: map filter name to CSS filter string
const FILTER_PRESETS = {
  none:      '',
  grayscale: 'grayscale(1)',
  sepia:     'sepia(0.85)',
  vignette:  'contrast(1.1) brightness(0.85)',
  sharpen:   'contrast(1.4)',
  blur:      'blur(2px)',
  vintage:   'sepia(0.5) contrast(1.1) brightness(0.9)',
  cool:      'hue-rotate(180deg) saturate(1.2)',
};

function applyLiveFilter() {
  const vid = player.video;
  const brightness  = document.getElementById('brightness').value;
  const contrast    = document.getElementById('contrast').value;
  const saturation  = document.getElementById('saturation').value;
  const hueRotate   = document.getElementById('hueRotate').value;

  editor.adjustments = { brightness, contrast, saturation, hueRotate };

  const preset = FILTER_PRESETS[editor.filter] || '';
  const adj = `brightness(${brightness}) contrast(${contrast}) saturate(${saturation}) hue-rotate(${hueRotate}deg)`;
  vid.style.filter = [preset, adj].filter(Boolean).join(' ');
}

/* ==============================
   EXPORT
============================== */
function showExportModal() {
  if (!editor.activeClip) { showToast('Upload a video first'); return; }
  document.getElementById('exportModal').classList.remove('hidden');
  document.getElementById('exportProgressWrap').classList.add('hidden');
}

function hideExportModal() {
  document.getElementById('exportModal').classList.add('hidden');
}

async function startExport() {
  if (!editor.activeClip) return;

  const btn = document.getElementById('exportBtn');
  btn.disabled = true;
  btn.textContent = 'Processing...';
  document.getElementById('exportProgressWrap').classList.remove('hidden');

  const payload = {
    format:      document.getElementById('exportFormat').value,
    resolution:  document.getElementById('exportRes').value,
    quality:     document.getElementById('exportQuality').value,
    trim:        { start: editor.trimStart, end: editor.trimEnd },
    overlays:    editor.overlays,
    audio:       editor.audio,
    filter:      editor.filter,
    adjustments: editor.adjustments,
  };

  try {
    const res = await apiExportVideo(editor.activeClip.filename, payload);
    if (!res.success) throw new Error(res.error || 'Export failed');

    // Poll for completion
    await apiPollJobStatus(res.job_id, (pct, status) => {
      document.getElementById('exportBar').style.width = pct + '%';
      document.getElementById('exportStatus').textContent = status || 'Processing...';
    });

    // Trigger download
    const link = document.createElement('a');
    link.href = `processed/${res.job_id}.${payload.format}`;
    link.download = `vidforge-export.${payload.format}`;
    link.click();

    showToast('✓ Export complete!');
    hideExportModal();
  } catch (err) {
    showToast('Export failed: ' + err.message);
    document.getElementById('exportStatus').textContent = 'Error: ' + err.message;
  } finally {
    btn.disabled = false;
    btn.textContent = 'Export';
  }
}

/* ==============================
   PROJECT SAVE (localStorage)
============================== */
function saveProject() {
  const state = {
    clips: editor.clips,
    overlays: editor.overlays,
    trimStart: editor.trimStart,
    trimEnd: editor.trimEnd,
    audio: editor.audio,
    filter: editor.filter,
    adjustments: editor.adjustments,
    activeClip: editor.activeClip,
  };
  localStorage.setItem('vidforge_project', JSON.stringify(state));
  showToast('Project saved locally');
}

function loadSavedProject() {
  try {
    const raw = localStorage.getItem('vidforge_project');
    if (!raw) return;
    const state = JSON.parse(raw);
    Object.assign(editor, state);
    renderClipsList();
    renderOverlayList();
    if (state.activeClip) loadClip(state.activeClip);
  } catch {}
}

/* ==============================
   UTILITIES
============================== */
function showToast(msg) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.classList.remove('hidden');
  setTimeout(() => t.classList.add('hidden'), 3000);
}

function truncate(str, n) {
  return str.length > n ? str.slice(0, n - 1) + '…' : str;
}

window.addEventListener('DOMContentLoaded', () => {
  loadSavedProject();
  setTool('upload');
});
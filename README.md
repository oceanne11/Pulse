# VidForge — Online Video Editor
**Stack:** HTML + Tailwind CSS + Vanilla JS + PHP + FFmpeg

---

## Requirements

- PHP 8.0+
- FFmpeg + FFprobe installed on the server
- Web server (Apache/Nginx) or `php -S`

---

## Quick Start

### 1. Install FFmpeg

**Ubuntu/Debian:**
```bash
sudo apt update && sudo apt install ffmpeg -y
```

**macOS (Homebrew):**
```bash
brew install ffmpeg
```

**Windows:**
Download from https://ffmpeg.org/download.html and add to PATH.

---

### 2. Set Up Directory Permissions

The PHP backend needs write access to these folders:
```
uploads/
processed/
tmp/
tmp/jobs/
```

```bash
chmod -R 755 uploads/ processed/ tmp/
```

---

### 3. Run Locally

```bash
# From the project root:
php -S localhost:8080
```

Then open: **http://localhost:8080**

---

### 4. Apache / Nginx

**Apache** — place in your web root or configure a VirtualHost:
```apache
<VirtualHost *:80>
    DocumentRoot /var/www/video-editor
    ServerName yourdomain.com
    <Directory /var/www/video-editor>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

**Nginx:**
```nginx
server {
    listen 80;
    root /var/www/video-editor;
    index index.html;

    location /api/ {
        try_files $uri $uri/ =404;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_index index.php;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }

    # Increase upload size in nginx.conf too:
    client_max_body_size 500M;
}
```

---

### 5. PHP Configuration

In your `php.ini`:
```ini
upload_max_filesize = 500M
post_max_size       = 500M
max_execution_time  = 300
memory_limit        = 256M
```

---

## Project Structure

```
video-editor/
├── index.html              # Main UI
├── assets/
│   ├── css/style.css       # Custom styles
│   └── js/
│       ├── api.js          # Backend API calls
│       ├── player.js       # Video player + timeline
│       └── editor.js       # Editor state + UI logic
├── api/
│   ├── upload.php          # File upload handler
│   ├── process.php         # FFmpeg processing (trim/text/audio/filter)
│   ├── preview.php         # Video streaming with Range support
│   ├── export.php          # Full export pipeline
│   └── status.php          # Job progress polling
├── uploads/                # Raw uploaded videos
├── processed/              # Processed/exported videos
└── tmp/                    # FFmpeg logs + job state
    └── jobs/               # Job status JSON files
```

---

## Features

| Feature        | How it works                                              |
|----------------|-----------------------------------------------------------|
| Upload         | XHR with progress bar → PHP validates + saves             |
| Preview        | PHP streams video with HTTP Range support (seeking works) |
| Trim           | FFmpeg `-ss` + `-t` for precise cutting                   |
| Text Overlay   | FFmpeg `drawtext` filter with position + timing           |
| Audio Control  | FFmpeg `volume` + `afade` filters                         |
| Filters        | FFmpeg `eq`, `hue`, `vignette`, `gblur`, etc.             |
| Export         | Full pipeline run async → job status polled every 1.5s    |
| Live Preview   | CSS filters + Canvas overlay (instant, no FFmpeg needed)  |
| Timeline       | Canvas-rendered playhead + clip blocks                    |
| Project Save   | localStorage JSON snapshot                                |

---

## Adding More Features

### Additional Filters
Add to `FILTER_PRESETS` in `editor.js` and the switch in `process.php`.

### Multiple Clips / Concat
Use FFmpeg concat demuxer:
```bash
ffmpeg -f concat -safe 0 -i filelist.txt -c copy output.mp4
```

### Speed Change
```php
$vfFilters[] = 'setpts=0.5*PTS';  // 2x speed
$audioFilter[] = 'atempo=2.0';
```

### Watermark / Logo
```php
$cmd = "ffmpeg -i input.mp4 -i logo.png -filter_complex 'overlay=10:10' output.mp4";
```

---

## Security Notes

- File type validated with `finfo` (not just extension)
- All filenames sanitized with regex
- Shell arguments escaped with `escapeshellarg()`
- Consider adding authentication before production deployment
- Rate-limit the upload endpoint in production
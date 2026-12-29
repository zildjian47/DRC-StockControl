@props(['backUrl' => null])
@php
    $scanUser          = Auth::user();
    $isPpicUser        = $scanUser && $scanUser->isPpic();
    $resolvedBackUrl   = $isPpicUser ? ($backUrl ?: route('dashboard')) : route('scanner.portal');
    $resolvedBackLabel = $isPpicUser ? 'Desktop' : 'Portal Scanner';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $header ?? 'Mobile Scanner' }} · DRC Stock Control</title>

    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" type="image/x-icon" href="{{ asset('favicon.ico') }}">
    <x-local-fonts />

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="{{ asset('vendor/html5-qrcode/html5-qrcode.min.js') }}" type="text/javascript"></script>

    <style>
        body {
            font-family: var(--font-body);
            background: var(--bg);
            color: var(--ink);
            touch-action: manipulation;
        }
        .scanner-header {
            position: sticky;
            top: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            height: 52px;
            padding: 0 12px;
            background: var(--side);
            color: #fff;
            border-bottom: 2px solid var(--accent);
        }
        .scanner-header .ttl {
            font: 600 14px var(--font-head);
            letter-spacing: -0.01em;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            text-align: right;
        }
        .scanner-header a {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            flex-shrink: 0;
            white-space: nowrap;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--side-ink);
            padding: 6px 8px;
            border-radius: var(--r);
        }
        .scanner-header a:hover {
            background: var(--side-hover);
            color: #fff;
        }

        /* Nonaktifkan sticky .panel-head di layar HP agar tidak bertabrakan dengan .scanner-header */
        .panel-head {
            position: static;
            z-index: auto;
        }

        /* Area Kamera Persegi (1:1 Square Scope) Ramah iOS & Android */
        .camera-box {
            position: relative;
            width: 100%;
            max-width: 300px;
            aspect-ratio: 1 / 1;
            margin: 0 auto;
            overflow: hidden;
            background: #0B1524;
            border: 1px solid var(--line2);
            border-radius: var(--r);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        #qr-reader {
            width: 100% !important;
            height: 100% !important;
            border: none !important;
            position: relative !important;
        }
        #qr-reader__scan_region {
            width: 100% !important;
            height: 100% !important;
            min-height: 100% !important;
            display: flex !important;
            align-items: center;
            justify-content: center;
        }
        #qr-reader__scan_region > img,
        #qr-reader__scan_region > br {
            display: none !important;
        }
        #qr-reader video {
            width: 100% !important;
            height: 100% !important;
            object-fit: cover !important;
        }
        #qr-reader__dashboard {
            display: none !important;
        }

        /* Indikator Status Pemindaian di Tepi Atas Kamera */
        .cam-status-pill {
            position: absolute;
            top: 7px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 20;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            height: 20px;
            padding: 0 9px;
            border-radius: 999px;
            background: rgba(11, 21, 36, 0.78);
            border: 1px solid rgba(255, 255, 255, 0.24);
            color: #FFFFFF;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            white-space: nowrap;
            pointer-events: none;
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
            transition: background-color 0.15s ease, border-color 0.15s ease;
        }
        .cam-status-pill.is-detected {
            background: rgba(21, 128, 61, 0.92);
            border-color: rgba(134, 239, 172, 0.9);
        }
        .cam-status-pill.is-error {
            background: rgba(185, 28, 28, 0.92);
            border-color: rgba(252, 165, 165, 0.9);
        }
        .cam-status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #22C55E;
            box-shadow: 0 0 6px rgba(34, 197, 94, 0.9);
            animation: drcLiveDot 1.15s ease-in-out infinite;
        }
        .cam-status-pill.is-detected .cam-status-dot {
            background: #BBF7D0;
            animation: drcLiveDot 0.35s ease-in-out infinite;
        }
        .cam-status-pill.is-error .cam-status-dot {
            background: #FECACA;
            box-shadow: 0 0 6px rgba(239, 68, 68, 0.9);
            animation: drcLiveDot 0.35s ease-in-out infinite;
        }
        @keyframes drcLiveDot {
            0%, 100% { opacity: 1; transform: scale(1); }
            50%      { opacity: 0.35; transform: scale(0.75); }
        }

        /* Tombol Bantu Kamera (Foto QR & Ganti Lensa Multi-Kamera iPhone) */
        .cam-tools {
            position: absolute;
            left: 8px;
            right: 8px;
            bottom: 8px;
            z-index: 20;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            pointer-events: none;
        }
        .cam-tool-btn {
            pointer-events: auto;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            height: 28px;
            padding: 0 10px;
            border: 1px solid rgba(255, 255, 255, 0.28);
            border-radius: 3px;
            background: rgba(11, 21, 36, 0.78);
            color: #FFFFFF;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            backdrop-filter: blur(4px);
            -webkit-backdrop-filter: blur(4px);
        }
        .cam-tool-btn:active {
            background: rgba(11, 92, 173, 0.9);
        }

        /* Bingkai 4 Sudut Siku-Siku 90 Derajat Lurus + Garis Scan + Kedip Hijau/Merah */
        .scan-scope-guide {
            --scope-color: #FFFFFF;
            position: absolute;
            inset: 32px 26px 42px 26px;
            pointer-events: none;
            z-index: 10;
            border: 1px solid rgba(255, 255, 255, 0.22);
            border-radius: 2px;
            overflow: visible;
            transition: border-color 0.15s ease, background-color 0.15s ease, box-shadow 0.15s ease;
        }
        .scan-scope-guide::before {
            content: '';
            position: absolute;
            inset: -2px;
            background:
                linear-gradient(var(--scope-color), var(--scope-color)) 0 0 / 24px 3px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 0 0 / 3px 24px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 100% 0 / 24px 3px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 100% 0 / 3px 24px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 0 100% / 24px 3px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 0 100% / 3px 24px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 100% 100% / 24px 3px no-repeat,
                linear-gradient(var(--scope-color), var(--scope-color)) 100% 100% / 3px 24px no-repeat;
        }
        .scan-scope-guide::after {
            content: '';
            position: absolute;
            left: 8px;
            right: 8px;
            top: 8px;
            height: 2px;
            border-radius: 2px;
            background: linear-gradient(90deg, transparent 0%, rgba(34, 197, 94, 0.92) 50%, transparent 100%);
            box-shadow: 0 0 8px rgba(34, 197, 94, 0.7);
            animation: drcScanLine 2.1s ease-in-out infinite;
        }
        .scan-scope-guide.is-detected {
            --scope-color: #22C55E;
            border-color: rgba(34, 197, 94, 0.9);
            background: rgba(34, 197, 94, 0.18);
            box-shadow: inset 0 0 18px rgba(34, 197, 94, 0.35), 0 0 0 2px rgba(34, 197, 94, 0.38);
            animation: drcScopeBlink 0.34s ease-in-out 3;
        }
        .scan-scope-guide.is-detected::after {
            opacity: 0;
            animation: none;
        }
        .scan-scope-guide.is-error {
            --scope-color: #EF4444;
            border-color: rgba(239, 68, 68, 0.9);
            background: rgba(239, 68, 68, 0.18);
            box-shadow: inset 0 0 16px rgba(239, 68, 68, 0.32), 0 0 0 2px rgba(239, 68, 68, 0.35);
            animation: drcScopeBlink 0.3s ease-in-out 2;
        }
        .scan-scope-guide.is-error::after {
            opacity: 0;
            animation: none;
        }
        @keyframes drcScanLine {
            0%, 100% { top: 8px; opacity: 0.45; }
            50%      { top: calc(100% - 10px); opacity: 0.95; }
        }
        @keyframes drcScopeBlink {
            0%, 100% { opacity: 1; }
            50%      { opacity: 0.38; }
        }

        /* Visual Stepper Modern */
        .scan-stepper {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
            padding: 8px 10px;
            background: var(--sunk);
            border: 1px solid var(--line);
            border-radius: var(--r);
        }
        .scan-step {
            display: flex;
            align-items: center;
            gap: 6px;
            flex: 1;
            min-width: 0;
            padding: 5px 8px;
            border-radius: 3px;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--mut);
            background: transparent;
        }
        .scan-step-num {
            width: 20px;
            height: 20px;
            border-radius: 3px;
            display: grid;
            place-items: center;
            font-size: 11px;
            font-weight: 700;
            background: #E2E8F0;
            color: var(--ink2);
            flex: none;
        }
        .scan-step.active {
            background: var(--info-bg);
            color: var(--accent);
            border: 1px solid #C5D9EE;
        }
        .scan-step.active .scan-step-num {
            background: var(--accent);
            color: #fff;
        }
        .scan-step.done {
            background: var(--good-bg);
            color: var(--good);
        }
        .scan-step.done .scan-step-num {
            background: var(--good);
            color: #fff;
        }

        /* Floating Toast Pop-up Atas (Single-Slot, Anti-Menumpuk, Tanpa Menggeser Layout) */
        .drc-toast-host {
            position: fixed;
            top: calc(62px + env(safe-area-inset-top));
            left: 12px;
            right: 12px;
            z-index: 70;
            display: flex;
            justify-content: center;
            pointer-events: none;
        }
        .drc-toast {
            position: relative;
            width: 100%;
            max-width: 480px;
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 10px 12px 12px;
            border-radius: var(--r);
            color: #FFFFFF;
            pointer-events: auto;
            overflow: hidden;
            box-shadow: 0 10px 25px -5px rgba(15, 30, 51, 0.28), 0 4px 10px -4px rgba(15, 30, 51, 0.18);
            opacity: 0;
            transform: translateY(-10px) scale(0.98);
            transition: opacity 0.18s ease, transform 0.2s cubic-bezier(0.2, 0.8, 0.2, 1);
            visibility: hidden;
        }
        .drc-toast.is-open {
            opacity: 1;
            transform: translateY(0) scale(1);
            visibility: visible;
        }
        .drc-toast.toast-good {
            background: var(--good);
        }
        .drc-toast.toast-crit {
            background: var(--crit);
        }
        .drc-toast.is-bump {
            animation: drcToastBump 0.24s ease;
        }
        @keyframes drcToastBump {
            0%   { transform: translateY(0) scale(1); }
            45%  { transform: translateY(-2px) scale(1.015); }
            100% { transform: translateY(0) scale(1); }
        }
        .drc-toast-ic {
            width: 24px;
            height: 24px;
            flex: 0 0 24px;
            border-radius: 3px;
            background: rgba(255, 255, 255, 0.16);
            display: grid;
            place-items: center;
        }
        .drc-toast-ic > .ic {
            width: 15px;
            height: 15px;
            flex: 0 0 15px;
        }
        .drc-toast-msg {
            flex: 1 1 auto;
            min-width: 0;
            font-size: 12.5px;
            font-weight: 600;
            line-height: 1.35;
            word-break: break-word;
        }
        .drc-toast-close {
            width: 28px;
            height: 28px;
            flex: 0 0 28px;
            border: 0;
            border-radius: 3px;
            background: transparent;
            color: rgba(255, 255, 255, 0.85);
            display: grid;
            place-items: center;
            cursor: pointer;
            transition: background-color 0.12s ease, color 0.12s ease;
        }
        .drc-toast-close:hover {
            background: rgba(255, 255, 255, 0.16);
            color: #FFFFFF;
        }
        .drc-toast-close > .ic {
            width: 15px;
            height: 15px;
            flex: 0 0 15px;
        }
        .drc-toast-bar {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            height: 3px;
            background: rgba(255, 255, 255, 0.45);
            transform-origin: left center;
            transform: scaleX(0);
        }
        @keyframes drcToastTimer {
            from { transform: scaleX(1); }
            to   { transform: scaleX(0); }
        }
    </style>

    <script>
        window.DRCScanner = {
            instance: null,
            activeElementId: null,
            activeOnDecode: null,
            activeOnError: null,
            rearCameras: [],
            activeCamIndex: -1,
            toolsEl: null,
            statusPillEl: null,
            statusLabelEl: null,
            scopeTimer: null,
            lastFlashAt: 0,

            isIOS() {
                const ua = navigator.userAgent || '';
                return /iPad|iPhone|iPod/i.test(ua)
                    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
            },
            isPermitted() {
                // iOS WebKit memerlukan ketukan pengguna (user gesture) agar video stream tidak membeku
                if (this.isIOS()) return false;
                try {
                    return localStorage.getItem('drc_cam_permitted') === '1';
                } catch (e) {
                    return false;
                }
            },
            setPermitted() {
                try {
                    localStorage.setItem('drc_cam_permitted', '1');
                } catch (e) {}
            },
            clearPermitted() {
                try {
                    localStorage.removeItem('drc_cam_permitted');
                } catch (e) {}
            },
            buildQrConfig() {
                const cfg = {
                    verbose: false,
                    experimentalFeatures: { useBarCodeDetectorIfSupported: true }
                };
                if (typeof Html5QrcodeSupportedFormats !== 'undefined') {
                    cfg.formatsToSupport = [Html5QrcodeSupportedFormats.QR_CODE];
                }
                return cfg;
            },
            getScopeGuideEl() {
                if (!this.activeElementId) return null;
                const readerEl = document.getElementById(this.activeElementId);
                const camBox = readerEl ? readerEl.closest('.camera-box') : null;
                return camBox ? camBox.querySelector('.scan-scope-guide') : null;
            },
            resetScopeVisual() {
                if (this.scopeTimer) {
                    clearTimeout(this.scopeTimer);
                    this.scopeTimer = null;
                }
                const guide = this.getScopeGuideEl();
                if (guide) {
                    guide.classList.remove('is-detected', 'is-error');
                }
                if (this.statusPillEl) {
                    this.statusPillEl.classList.remove('is-detected', 'is-error');
                }
                if (this.statusLabelEl) {
                    this.statusLabelEl.textContent = 'MEMINDAI QR';
                }
            },
            flashDetected() {
                const now = Date.now();
                if (now - this.lastFlashAt < 350) return;
                this.lastFlashAt = now;

                if (this.scopeTimer) {
                    clearTimeout(this.scopeTimer);
                    this.scopeTimer = null;
                }

                const guide = this.getScopeGuideEl();
                if (guide) {
                    guide.classList.remove('is-detected', 'is-error');
                    void guide.offsetWidth;
                    guide.classList.add('is-detected');
                }
                if (this.statusPillEl) {
                    this.statusPillEl.classList.remove('is-error');
                    this.statusPillEl.classList.add('is-detected');
                }
                if (this.statusLabelEl) {
                    this.statusLabelEl.textContent = 'QR TERDETEKSI';
                }

                try {
                    if (navigator.vibrate) navigator.vibrate(25);
                } catch (e) {}

                this.scopeTimer = setTimeout(() => this.resetScopeVisual(), 1000);
            },
            flashError() {
                if (!this.instance) return;
                if (this.scopeTimer) {
                    clearTimeout(this.scopeTimer);
                    this.scopeTimer = null;
                }

                const guide = this.getScopeGuideEl();
                if (guide) {
                    guide.classList.remove('is-detected', 'is-error');
                    void guide.offsetWidth;
                    guide.classList.add('is-error');
                }
                if (this.statusPillEl) {
                    this.statusPillEl.classList.remove('is-detected');
                    this.statusPillEl.classList.add('is-error');
                }
                if (this.statusLabelEl) {
                    this.statusLabelEl.textContent = 'KODE DITOLAK';
                }

                this.scopeTimer = setTimeout(() => this.resetScopeVisual(), 900);
            },
            removeTools() {
                this.resetScopeVisual();
                if (this.toolsEl && this.toolsEl.parentNode) {
                    this.toolsEl.parentNode.removeChild(this.toolsEl);
                }
                if (this.statusPillEl && this.statusPillEl.parentNode) {
                    this.statusPillEl.parentNode.removeChild(this.statusPillEl);
                }
                this.toolsEl = null;
                this.statusPillEl = null;
                this.statusLabelEl = null;
            },
            async detectRearCameras() {
                try {
                    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) {
                        return [];
                    }
                    const devices = await navigator.mediaDevices.enumerateDevices();
                    const videos = devices.filter(d => d.kind === 'videoinput' && d.deviceId);
                    const back = videos.filter(d => /back|rear|environment|belakang|wide|ultra/i.test(d.label || ''));
                    return back.length > 0 ? back : videos;
                } catch (e) {
                    return [];
                }
            },
            mountTools(elementId) {
                this.removeTools();
                const readerEl = document.getElementById(elementId);
                const camBox = readerEl ? readerEl.closest('.camera-box') : null;
                if (!camBox) return;

                // Indikator status pemindaian aktif (titik hijau berkedip + label)
                const pill = document.createElement('div');
                pill.className = 'cam-status-pill';
                const dot = document.createElement('span');
                dot.className = 'cam-status-dot';
                const lbl = document.createElement('span');
                lbl.textContent = 'MEMINDAI QR';
                pill.appendChild(dot);
                pill.appendChild(lbl);
                camBox.appendChild(pill);
                this.statusPillEl = pill;
                this.statusLabelEl = lbl;

                const bar = document.createElement('div');
                bar.className = 'cam-tools';

                if (this.rearCameras.length > 1) {
                    const switchBtn = document.createElement('button');
                    switchBtn.type = 'button';
                    switchBtn.className = 'cam-tool-btn';
                    switchBtn.textContent = 'Ganti Lensa';
                    switchBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        this.switchLens();
                    });
                    bar.appendChild(switchBtn);
                }

                const photoBtn = document.createElement('button');
                photoBtn.type = 'button';
                photoBtn.className = 'cam-tool-btn';
                photoBtn.textContent = 'Foto QR';
                photoBtn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    const fileInput = document.getElementById('drc-qr-photo-input');
                    if (fileInput) {
                        fileInput.value = '';
                        fileInput.click();
                    }
                });
                bar.appendChild(photoBtn);

                camBox.appendChild(bar);
                this.toolsEl = bar;
            },
            async switchLens() {
                if (!this.activeElementId || this.rearCameras.length < 2) return;
                this.activeCamIndex = (this.activeCamIndex + 1) % this.rearCameras.length;
                const cam = this.rearCameras[this.activeCamIndex];
                await this.start(
                    this.activeElementId,
                    this.activeOnDecode,
                    this.activeOnError,
                    cam ? cam.deviceId : null
                );
            },
            async normalizePhotoForScan(file) {
                return new Promise((resolve) => {
                    try {
                        const url = URL.createObjectURL(file);
                        const img = new Image();
                        img.onload = () => {
                            try {
                                const maxEdge = 1600;
                                const w = img.naturalWidth || img.width;
                                const h = img.naturalHeight || img.height;
                                if (w <= maxEdge && h <= maxEdge) {
                                    URL.revokeObjectURL(url);
                                    resolve(file);
                                    return;
                                }
                                const scale = maxEdge / Math.max(w, h);
                                const canvas = document.createElement('canvas');
                                canvas.width = Math.max(1, Math.round(w * scale));
                                canvas.height = Math.max(1, Math.round(h * scale));
                                const ctx = canvas.getContext('2d');
                                ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                                URL.revokeObjectURL(url);
                                canvas.toBlob((blob) => {
                                    if (!blob) {
                                        resolve(file);
                                        return;
                                    }
                                    resolve(new File([blob], 'qr-scan.jpg', { type: 'image/jpeg' }));
                                }, 'image/jpeg', 0.9);
                            } catch (e) {
                                URL.revokeObjectURL(url);
                                resolve(file);
                            }
                        };
                        img.onerror = () => {
                            URL.revokeObjectURL(url);
                            resolve(file);
                        };
                        img.src = url;
                    } catch (e) {
                        resolve(file);
                    }
                });
            },
            async scanImageFile(file) {
                if (!file || typeof Html5Qrcode === 'undefined') return;
                const tmpEl = document.getElementById('drc-qr-file-tmp');
                if (!tmpEl) return;

                let fileScanner = null;
                try {
                    const readyFile = await this.normalizePhotoForScan(file);
                    fileScanner = new Html5Qrcode('drc-qr-file-tmp', this.buildQrConfig());
                    const decodedText = await fileScanner.scanFile(readyFile, false);
                    if (decodedText && typeof this.activeOnDecode === 'function') {
                        this.flashDetected();
                        this.activeOnDecode(decodedText);
                    }
                } catch (err) {
                    if (window.DRCToast) {
                        window.DRCToast.show('QR tidak terbaca pada foto. Pastikan QR fokus, terang, dan tidak terpotong.', 'crit');
                    }
                } finally {
                    if (fileScanner) {
                        try { fileScanner.clear(); } catch (e) {}
                    }
                }
            },
            tuneActiveVideo(elementId) {
                const container = document.getElementById(elementId);
                if (!container) return;
                const video = container.querySelector('video');
                if (!video) return;

                video.setAttribute('playsinline', 'true');
                video.setAttribute('webkit-playsinline', 'true');
                video.playsInline = true;
                video.muted = true;
                if (video.paused) {
                    video.play().catch(() => {});
                }

                try {
                    const stream = video.srcObject;
                    const track = stream && stream.getVideoTracks ? stream.getVideoTracks()[0] : null;
                    if (track && track.applyConstraints) {
                        const caps = track.getCapabilities ? track.getCapabilities() : {};
                        if (caps && Array.isArray(caps.focusMode) && caps.focusMode.includes('continuous')) {
                            track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).catch(() => {});
                        }
                    }
                } catch (e) {}
            },
            async stop() {
                this.removeTools();
                if (this.instance) {
                    try {
                        if (this.instance.isScanning) {
                            await this.instance.stop();
                        }
                        this.instance.clear();
                    } catch (e) {}
                    this.instance = null;
                }
            },
            async start(elementId, onDecode, onErrorMsg, preferredDeviceId = null) {
                await this.stop();
                this.activeElementId = elementId;
                this.activeOnDecode = onDecode;
                this.activeOnError = onErrorMsg;

                const isLocalHost = ['localhost', '127.0.0.1'].includes(window.location.hostname);
                if (!window.isSecureContext && !isLocalHost) {
                    if (typeof onErrorMsg === 'function') {
                        onErrorMsg('Kamera HP memerlukan koneksi HTTPS. Pastikan mengakses lewat tautan HTTPS.');
                    }
                    return false;
                }

                const el = document.getElementById(elementId);
                if (!el || typeof Html5Qrcode === 'undefined') {
                    if (typeof onErrorMsg === 'function') {
                        onErrorMsg('Pustaka kamera QR lokal belum termuat. Silakan muat ulang halaman.');
                    }
                    return false;
                }

                const isIOS = this.isIOS();
                const baseFps = isIOS ? 8 : 10;

                const decodeHandler = (decodedText) => {
                    this.flashDetected();
                    if (typeof onDecode === 'function') {
                        onDecode(decodedText);
                    }
                };

                // Parameter pertama html5-qrcode wajib tepat 1 key (deviceId string atau { facingMode });
                // resolusi HD diletakkan di config.videoConstraints & tanpa qrbox/aspectRatio agar iOS WebKit akurat full-frame
                const attempts = preferredDeviceId
                    ? [
                        {
                            cam: preferredDeviceId,
                            cfg: {
                                fps: baseFps,
                                disableFlip: false,
                                videoConstraints: {
                                    deviceId: { exact: preferredDeviceId },
                                    width: { ideal: 1280 },
                                    height: { ideal: 720 }
                                }
                            }
                        },
                        {
                            cam: preferredDeviceId,
                            cfg: { fps: baseFps, disableFlip: false }
                        }
                    ]
                    : [
                        {
                            cam: { facingMode: 'environment' },
                            cfg: {
                                fps: baseFps,
                                disableFlip: false,
                                videoConstraints: {
                                    facingMode: { ideal: 'environment' },
                                    width: { ideal: 1280 },
                                    height: { ideal: 720 }
                                }
                            }
                        },
                        {
                            cam: { facingMode: 'environment' },
                            cfg: { fps: baseFps, disableFlip: false }
                        }
                    ];

                let started = false;
                for (let i = 0; i < attempts.length; i++) {
                    const qr = new Html5Qrcode(elementId, this.buildQrConfig());
                    try {
                        this.instance = qr;
                        await qr.start(attempts[i].cam, attempts[i].cfg, decodeHandler, () => {});
                        started = true;
                        break;
                    } catch (err) {
                        try {
                            if (qr.isScanning) await qr.stop();
                            qr.clear();
                        } catch (e) {}
                    }
                }

                if (started) {
                    this.setPermitted();
                    this.tuneActiveVideo(elementId);
                    this.rearCameras = await this.detectRearCameras();
                    if (this.rearCameras.length > 0 && this.activeCamIndex < 0) {
                        this.activeCamIndex = 0;
                    }
                    this.mountTools(elementId);
                    return true;
                }

                this.instance = null;
                this.clearPermitted();

                if (typeof onErrorMsg === 'function') {
                    onErrorMsg('Kamera tidak dapat diakses. Aktifkan izin kamera pada browser Anda.');
                }
                return false;
            }
        };

        window.addEventListener('pagehide', () => {
            if (window.DRCScanner) window.DRCScanner.stop();
        });
        window.addEventListener('beforeunload', () => {
            if (window.DRCScanner) window.DRCScanner.stop();
        });
    </script>
</head>
<body class="min-h-screen pb-10">
    <header class="scanner-header">
        <a href="{{ $resolvedBackUrl }}">
            <x-icon name="chevron-left" /> {{ $resolvedBackLabel }}
        </a>
        <div class="ttl">{{ $header ?? 'Mobile Scanner' }}</div>
    </header>

    {{-- SINGLE-SLOT FLOATING TOAST ATAS (WARNING & SUKSES) --}}
    <div class="drc-toast-host" aria-live="polite" aria-atomic="true">
        <div id="drc-toast" class="drc-toast toast-good" role="status">
            <span id="drc-toast-ic-good" class="drc-toast-ic" style="display: none;">
                <x-icon name="check" />
            </span>
            <span id="drc-toast-ic-crit" class="drc-toast-ic" style="display: none;">
                <x-icon name="alert" />
            </span>
            <span id="drc-toast-msg" class="drc-toast-msg"></span>
            <button type="button" id="drc-toast-close" class="drc-toast-close" aria-label="Tutup notifikasi">
                <x-icon name="x" />
            </button>
            <span id="drc-toast-bar" class="drc-toast-bar"></span>
        </div>
    </div>

    <main class="max-w-lg mx-auto p-3 sm:p-3.5 space-y-3.5">
        {{ $slot }}
    </main>

    {{-- FALLBACK SCAN FOTO QR (UNTUK IPHONE / KONDISI FOKUS SULIT) --}}
    <input type="file" id="drc-qr-photo-input" accept="image/*" capture="environment" style="display: none;">
    <div id="drc-qr-file-tmp" style="display: none;"></div>

    {{-- GLOBAL SEARCHABLE DROPDOWN ENGINE (UNTUK SEMUA <SELECT> DI MOBILE SCANNER) --}}
    <div id="drc-sselect-popover" class="sselect-popover" style="display: none;">
        <div class="sselect-search-wrap">
            <input type="text" id="drc-sselect-input" class="sselect-search" placeholder="Ketik untuk mencari..." autocomplete="off">
        </div>
        <div id="drc-sselect-list" class="sselect-list"></div>
    </div>

    <script>
        (function () {
            const photoInput = document.getElementById('drc-qr-photo-input');
            if (photoInput) {
                photoInput.addEventListener('change', (e) => {
                    const file = e.target.files && e.target.files[0] ? e.target.files[0] : null;
                    if (file && window.DRCScanner) {
                        window.DRCScanner.scanImageFile(file);
                    }
                    e.target.value = '';
                });
            }
        })();

        window.DRCToast = (function () {
            const box = document.getElementById('drc-toast');
            const icGood = document.getElementById('drc-toast-ic-good');
            const icCrit = document.getElementById('drc-toast-ic-crit');
            const msgEl = document.getElementById('drc-toast-msg');
            const closeBtn = document.getElementById('drc-toast-close');
            const barEl = document.getElementById('drc-toast-bar');

            let hideTimer = null;
            let activeMsg = '';
            let activeType = '';
            let isOpen = false;

            function restartProgress(ms) {
                if (!barEl) return;
                barEl.style.animation = 'none';
                void barEl.offsetWidth;
                barEl.style.animation = `drcToastTimer ${ms}ms linear forwards`;
            }

            function hide() {
                if (hideTimer) {
                    clearTimeout(hideTimer);
                    hideTimer = null;
                }
                isOpen = false;
                activeMsg = '';
                activeType = '';
                if (box) {
                    box.classList.remove('is-open', 'is-bump');
                }
                if (barEl) {
                    barEl.style.animation = 'none';
                }
            }

            function show(message, type = 'crit', duration = null) {
                const text = String(message || '').trim();
                if (!text || !box) return;

                const kind = type === 'good' ? 'good' : 'crit';
                const ms = Number(duration) > 0 ? Number(duration) : (kind === 'good' ? 4000 : 4500);
                const isSameActive = isOpen && activeMsg === text && activeType === kind;

                if (kind === 'crit' && window.DRCScanner && window.DRCScanner.instance) {
                    window.DRCScanner.flashError();
                }

                if (hideTimer) {
                    clearTimeout(hideTimer);
                    hideTimer = null;
                }

                if (isSameActive) {
                    box.classList.remove('is-bump');
                    void box.offsetWidth;
                    box.classList.add('is-bump');
                    restartProgress(ms);
                    hideTimer = setTimeout(hide, ms);
                    return;
                }

                activeMsg = text;
                activeType = kind;
                isOpen = true;

                box.classList.remove('toast-good', 'toast-crit', 'is-bump');
                box.classList.add(kind === 'good' ? 'toast-good' : 'toast-crit');
                box.setAttribute('role', kind === 'good' ? 'status' : 'alert');

                if (icGood) icGood.style.display = kind === 'good' ? 'grid' : 'none';
                if (icCrit) icCrit.style.display = kind === 'crit' ? 'grid' : 'none';
                if (msgEl) msgEl.textContent = text;

                box.classList.add('is-open');
                restartProgress(ms);
                hideTimer = setTimeout(hide, ms);

                try {
                    if (navigator.vibrate) {
                        navigator.vibrate(kind === 'crit' ? [45, 35, 45] : 30);
                    }
                } catch (e) {}
            }

            if (closeBtn) {
                closeBtn.addEventListener('click', hide);
            }

            return { show, hide };
        })();

        @if (session('success'))
            window.DRCToast.show({{ Js::from(session('success')) }}, 'good');
        @elseif (session('error'))
            window.DRCToast.show({{ Js::from(session('error')) }}, 'crit');
        @elseif ($errors->any())
            window.DRCToast.show({{ Js::from($errors->first()) }}, 'crit');
        @endif

        (function () {
            const popover = document.getElementById('drc-sselect-popover');
            const searchInput = document.getElementById('drc-sselect-input');
            const listEl = document.getElementById('drc-sselect-list');
            let activeSelect = null;
            let filteredOptions = [];
            let highlightIndex = 0;

            function isEnhancedSelect(sel) {
                return Boolean(
                    sel
                    && sel.tagName === 'SELECT'
                    && !sel.disabled
                    && sel.dataset.nativeSelect !== '1'
                    && !sel.hasAttribute('data-native-select')
                );
            }

            function closePopover() {
                if (!activeSelect) return;
                popover.style.display = 'none';
                activeSelect = null;
            }

            function updatePosition() {
                if (!activeSelect) return;
                if (!document.body.contains(activeSelect) || activeSelect.offsetParent === null) {
                    closePopover();
                    return;
                }
                const rect = activeSelect.getBoundingClientRect();
                const popW = Math.min(Math.max(rect.width, 240), window.innerWidth - 16);
                popover.style.width = popW + 'px';
                popover.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - popW - 8)) + 'px';

                const spaceBelow = window.innerHeight - rect.bottom;
                const popH = Math.min(260, popover.offsetHeight || 220);
                if (spaceBelow < popH && rect.top > popH) {
                    popover.style.top = Math.max(8, rect.top - popH - 4) + 'px';
                } else {
                    popover.style.top = Math.min(window.innerHeight - 60, rect.bottom + 4) + 'px';
                }
            }

            function renderOptions() {
                if (!activeSelect) return;
                const q = (searchInput.value || '').trim().toLowerCase();
                const allOpts = Array.from(activeSelect.options).filter(o => !o.disabled || o.value === '');

                filteredOptions = allOpts.filter(opt => {
                    if (!q) return true;
                    return (opt.text || '').toLowerCase().includes(q) || (opt.value || '').toLowerCase().includes(q);
                });

                if (highlightIndex >= filteredOptions.length) {
                    highlightIndex = Math.max(0, filteredOptions.length - 1);
                }

                listEl.innerHTML = '';
                if (filteredOptions.length === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'sselect-empty';
                    empty.textContent = 'Pilihan tidak ditemukan.';
                    listEl.appendChild(empty);
                    return;
                }

                filteredOptions.forEach((opt, idx) => {
                    const item = document.createElement('div');
                    const isSelected = String(opt.value) === String(activeSelect.value);
                    item.className = 'sselect-opt' + (idx === highlightIndex ? ' active' : '') + (isSelected ? ' selected' : '');

                    const lblSpan = document.createElement('span');
                    lblSpan.className = 'truncate';
                    lblSpan.textContent = (opt.text || '').trim();
                    item.appendChild(lblSpan);

                    if (isSelected) {
                        const ns = 'http://www.w3.org/2000/svg';
                        const svg = document.createElementNS(ns, 'svg');
                        svg.setAttribute('viewBox', '0 0 24 24');
                        svg.setAttribute('fill', 'none');
                        svg.setAttribute('stroke', 'currentColor');
                        svg.setAttribute('stroke-width', '2');
                        svg.setAttribute('stroke-linecap', 'round');
                        svg.setAttribute('stroke-linejoin', 'round');
                        svg.setAttribute('class', 'ic w-3.5 h-3.5 text-accent flex-none');
                        const path = document.createElementNS(ns, 'path');
                        path.setAttribute('d', 'M4 12l5 5L20 6');
                        svg.appendChild(path);
                        item.appendChild(svg);
                    }

                    item.addEventListener('mouseenter', () => {
                        highlightIndex = idx;
                    });
                    item.addEventListener('click', (e) => {
                        e.preventDefault();
                        selectOption(opt);
                    });
                    listEl.appendChild(item);
                });
            }

            function selectOption(opt) {
                if (!activeSelect || !opt) return;
                const target = activeSelect;
                target.value = opt.value;
                target.dispatchEvent(new Event('input', { bubbles: true }));
                target.dispatchEvent(new Event('change', { bubbles: true }));
                closePopover();
            }

            function openForSelect(selectEl) {
                if (!isEnhancedSelect(selectEl)) return;
                if (document.activeElement === selectEl) {
                    selectEl.blur();
                }
                activeSelect = selectEl;
                searchInput.value = '';
                const allOpts = Array.from(selectEl.options).filter(o => !o.disabled || o.value === '');
                highlightIndex = Math.max(0, allOpts.findIndex(o => String(o.value) === String(selectEl.value)));
                renderOptions();
                popover.style.display = 'flex';
                updatePosition();

                const isDesktopPointer = window.matchMedia && window.matchMedia('(pointer: fine)').matches;
                if (isDesktopPointer || allOpts.length > 8) {
                    setTimeout(() => {
                        if (activeSelect) {
                            searchInput.focus({ preventScroll: true });
                        }
                    }, 10);
                }
            }

            document.addEventListener('mousedown', (e) => {
                const sel = e.target.closest('select');
                if (isEnhancedSelect(sel)) {
                    e.preventDefault();
                    return;
                }
                if (activeSelect && !popover.contains(e.target)) {
                    closePopover();
                }
            }, true);

            document.addEventListener('click', (e) => {
                const sel = e.target.closest('select');
                if (isEnhancedSelect(sel)) {
                    e.preventDefault();
                    e.stopPropagation();
                    if (activeSelect === sel) closePopover();
                    else openForSelect(sel);
                    return;
                }
                if (activeSelect && !popover.contains(e.target)) {
                    closePopover();
                }
            }, true);

            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && activeSelect) {
                    closePopover();
                    return;
                }
                const sel = document.activeElement;
                if (!isEnhancedSelect(sel)) return;
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') {
                    e.preventDefault();
                    openForSelect(sel);
                }
            });

            searchInput.addEventListener('input', () => {
                highlightIndex = 0;
                renderOptions();
                updatePosition();
            });

            searchInput.addEventListener('keydown', (e) => {
                if (!activeSelect) return;
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (filteredOptions.length > 0) {
                        highlightIndex = Math.min(filteredOptions.length - 1, highlightIndex + 1);
                        renderOptions();
                    }
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (filteredOptions.length > 0) {
                        highlightIndex = Math.max(0, highlightIndex - 1);
                        renderOptions();
                    }
                } else if (e.key === 'Enter') {
                    e.preventDefault();
                    const opt = filteredOptions[highlightIndex];
                    if (opt) selectOption(opt);
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    closePopover();
                }
            });

            window.addEventListener('scroll', (e) => {
                if (!activeSelect) return;
                if (popover.contains(e.target)) return;
                updatePosition();
            }, true);

            window.addEventListener('resize', () => {
                if (activeSelect) updatePosition();
            });
        })();

        // Nonaktifkan saran ketikan / riwayat input browser di seluruh form & input scanner
        (function () {
            function disableAutocomplete(root) {
                if (!root || !root.querySelectorAll) return;
                root.querySelectorAll('form').forEach(f => f.setAttribute('autocomplete', 'off'));
                root.querySelectorAll('input:not([type="hidden"]):not([type="password"]), textarea').forEach(el => {
                    el.setAttribute('autocomplete', 'off');
                    el.setAttribute('autocorrect', 'off');
                    el.setAttribute('spellcheck', 'false');
                });
            }
            document.addEventListener('DOMContentLoaded', () => disableAutocomplete(document));
            document.addEventListener('focusin', (e) => {
                const el = e.target;
                if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') && el.type !== 'password') {
                    el.setAttribute('autocomplete', 'off');
                    if (el.form) el.form.setAttribute('autocomplete', 'off');
                }
            }, true);
        })();
    </script>
</body>
</html>
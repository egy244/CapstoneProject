import jsQR from 'jsqr';

const SCAN_ERRORS = {
    NotAllowedError: 'Izin kamera ditolak. Aktifkan izin kamera di pengaturan browser untuk memindai QRIS.',
    NotFoundError: 'Kamera tidak ditemukan pada perangkat ini.',
    NotReadableError: 'Kamera sedang digunakan aplikasi lain. Tutup aplikasi tersebut lalu coba lagi.',
    SecurityError: 'Kamera hanya dapat diakses lewat HTTPS atau localhost.',
};

export const describeScanError = (error) => SCAN_ERRORS[error?.name] || error?.message || 'Kamera tidak dapat diaktifkan.';

const stopStream = (stream) => {
    stream?.getTracks().forEach((track) => track.stop());
};

export async function startQrisScanner({ video, canvas, onDetect, onStatus = null }) {
    if (!navigator.mediaDevices?.getUserMedia) {
        throw new Error(SCAN_ERRORS.SecurityError);
    }

    const stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
        audio: false,
    });

    let cancelled = false;
    let frameId = 0;
    const context = canvas.getContext('2d', { willReadFrequently: true });

    video.setAttribute('playsinline', '');
    video.muted = true;
    video.srcObject = stream;
    await video.play().catch(() => {});

    const stop = () => {
        if (cancelled) return;
        cancelled = true;
        cancelAnimationFrame(frameId);
        stopStream(stream);
        video.srcObject = null;
    };

    const tick = () => {
        if (cancelled) return;

        if (!video.isConnected) {
            stop();
            return;
        }

        if (video.readyState < 2 || !video.videoWidth) {
            frameId = requestAnimationFrame(tick);
            return;
        }

        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        context.drawImage(video, 0, 0, canvas.width, canvas.height);

        try {
            const image = context.getImageData(0, 0, canvas.width, canvas.height);
            const result = jsQR(image.data, image.width, image.height, { inversionAttempts: 'dontInvert' });

            if (result?.data) {
                stop();
                onDetect(result.data);
                return;
            }
        } catch {
            onStatus?.('Gambarnya buram, coba geser sedikit.');
        }

        frameId = requestAnimationFrame(tick);
    };

    frameId = requestAnimationFrame(tick);

    return { stop };
}

// Decision D-08 (M4 PR 2d): the creator's profile photo, on "Set up your page". The photo
// goes from the browser straight to private storage in parts (as Studio uploads do) and is
// scanned before it is published; the page says so, and shows it once it is ready.

export function initPhotoUploads() {
    document.querySelectorAll('[data-photo-upload]').forEach((root) => {
        const input = root.querySelector('input[type="file"]');
        const status = root.querySelector('[data-photo-status]');
        const settings = JSON.parse(root.dataset.photoUpload);
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

        if (!input || !status || root.dataset.ready === '1') {
            return;
        }

        root.dataset.ready = '1';

        const api = async (url, body) => {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(body),
            });
            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(data.title || 'Something went wrong. Try again.');
            }

            return data;
        };

        const put = (url, blob) =>
            new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('PUT', url);
                xhr.onload = () => {
                    const etag = xhr.getResponseHeader('ETag');
                    xhr.status >= 200 && xhr.status < 300 && etag ? resolve(etag) : reject(new Error('part refused'));
                };
                xhr.onerror = () => reject(new Error('network'));
                xhr.send(blob);
            });

        input.addEventListener('change', async () => {
            const file = input.files?.[0];
            input.value = '';

            if (!file) {
                return;
            }

            status.textContent = 'Uploading your photo…';

            try {
                const started = await api(settings.start, { filename: file.name, size: file.size, purpose: 'avatar' });
                const etags = [];

                for (let part = 1; part <= started.part_count; part++) {
                    const signed = await api(`${settings.base}/${started.id}/parts`, { parts: [part] });
                    const blob = file.slice((part - 1) * started.part_bytes, part * started.part_bytes);
                    etags.push({ part, etag: await put(signed.urls[0].url, blob) });
                }

                await api(`${settings.base}/${started.id}/complete`, { parts: etags });
                status.textContent = "Uploaded. We're checking it now. It usually passes within a minute: refresh the page to see it.";
            } catch (error) {
                status.textContent = error.message === 'network' || error.message === 'part refused'
                    ? "The upload didn't finish. Check your connection and try again."
                    : error.message;
            }
        });
    });
}

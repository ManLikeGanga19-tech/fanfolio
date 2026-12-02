// Canvas StudioUpload (M4 PR 1): sends files from the browser straight to the private
// ingest bucket in parts (spec "Direct upload"), so they never pass through the app.
// The app starts each upload, signs part URLs just before they are needed (D-29), and
// joins the parts at the end. Uses only the browser's own APIs.

const CONCURRENCY = 4;
const RETRIES = 3;

export function initStudioUpload() {
    const input = document.querySelector('[data-media-upload]');

    if (!input || input.dataset.ready === '1') {
        return;
    }

    input.dataset.ready = '1';

    const settings = JSON.parse(input.dataset.mediaUpload);
    const drop = document.querySelector('[data-media-drop]');
    const live = document.querySelector('[data-media-live]');
    const message = document.querySelector('[data-media-message]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const active = new Set();

    const say = (text) => {
        message.textContent = text;
    };

    async function api(method, url, body) {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
            body: body === undefined ? undefined : JSON.stringify(body),
        });

        if (response.status === 204) {
            return null;
        }

        const data = await response.json().catch(() => ({}));

        if (!response.ok) {
            const error = new Error(data.title || 'Something went wrong. Try again.');
            error.status = response.status;
            error.fromServer = true;
            throw error;
        }

        return data;
    }

    function sizeLabel(bytes) {
        const units = ['bytes', 'KB', 'MB', 'GB'];
        let value = bytes;
        let unit = 0;

        while (value >= 1024 && unit < 3) {
            value /= 1024;
            unit++;
        }

        return unit === 0 || value >= 100 ? `${Math.round(value)} ${units[unit]}` : `${Math.round(value * 10) / 10} ${units[unit]}`;
    }

    function element(tag, className, text) {
        const node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text !== undefined) {
            node.textContent = text;
        }

        return node;
    }

    // One card per file, as on the canvas: name, size, progress, and a way to stop it.
    function row(file, kind) {
        const item = element('li', 'flex flex-col gap-3 rounded-lg border border-border bg-surface p-5');
        const head = element('div', 'flex items-center gap-3');
        const badge = element('span', 'flex size-12 flex-none items-center justify-center rounded-md bg-surface-raised text-small font-semibold text-ink-muted', settings.limits[kind].label.slice(0, 5));
        badge.setAttribute('aria-hidden', 'true');
        const text = element('div', 'min-w-0 flex-1');
        text.append(element('strong', 'block truncate', file.name), element('p', 'text-small text-ink-muted', sizeLabel(file.size)));
        const button = element('button', 'min-h-11 rounded-md px-3 font-semibold text-ink-muted hover:text-ink', 'Cancel');
        button.type = 'button';
        button.setAttribute('aria-label', `Cancel ${file.name}`);
        head.append(badge, text, button);

        const track = element('div', 'h-2 overflow-hidden rounded-full bg-surface-raised');
        track.setAttribute('role', 'progressbar');
        track.setAttribute('aria-label', `Uploading ${file.name}`);
        track.setAttribute('aria-valuemin', '0');
        track.setAttribute('aria-valuemax', '100');
        track.setAttribute('aria-valuenow', '0');
        const bar = element('div', 'h-full w-0 rounded-full bg-brand transition-[width]');
        track.append(bar);
        const status = element('p', 'text-small text-ink-muted', 'Starting…');

        item.append(head, track, status);
        live.prepend(item);

        return {
            item,
            button,
            progress(percent) {
                bar.style.width = `${percent}%`;
                track.setAttribute('aria-valuenow', String(percent));
                status.textContent = `Uploading ${percent}%`;
            },
            finishing() {
                status.textContent = 'Finishing…';
            },
            failed(text) {
                track.remove();
                status.className = 'text-small text-danger';
                status.textContent = text;
                button.textContent = 'Dismiss';
                button.setAttribute('aria-label', `Dismiss ${file.name}`);
            },
        };
    }

    function putPart(url, blob, job, onProgress) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            job.requests.add(xhr);
            xhr.open('PUT', url);
            xhr.upload.onprogress = (event) => onProgress(event.loaded);
            xhr.onload = () => {
                job.requests.delete(xhr);
                const etag = xhr.getResponseHeader('ETag');

                if (xhr.status >= 200 && xhr.status < 300 && etag) {
                    resolve(etag);
                } else {
                    const error = new Error('part refused');
                    error.status = xhr.status;
                    reject(error);
                }
            };
            xhr.onerror = () => {
                job.requests.delete(xhr);
                reject(new Error('network'));
            };
            xhr.onabort = () => {
                job.requests.delete(xhr);
                reject(new Error('cancelled'));
            };
            xhr.send(blob);
        });
    }

    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    async function upload(file) {
        const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
        const kind = settings.types[extension];

        if (!kind) {
            say(`${file.name}: this file type is not supported. Upload a video, photo or audio file.`);
            return;
        }

        if (file.size === 0) {
            say(`${file.name} is empty.`);
            return;
        }

        if (file.size > settings.limits[kind].bytes) {
            say(`${file.name} is larger than ${settings.limits[kind].size}, the limit for a ${settings.limits[kind].label}.`);
            return;
        }

        if (active.size >= settings.maxAtOnce) {
            say(`You can upload ${settings.maxAtOnce} files at a time. Wait for some to finish.`);
            return;
        }

        const view = row(file, kind);
        const job = { id: null, cancelled: false, requests: new Set() };
        active.add(job);

        const cancel = async () => {
            job.cancelled = true;
            job.requests.forEach((xhr) => xhr.abort());

            if (job.id) {
                await api('DELETE', `${settings.base}/${job.id}`).catch(() => {});
            }
        };

        view.button.addEventListener('click', async () => {
            if (active.has(job)) {
                await cancel();
            }

            view.item.remove();
        });

        try {
            const started = await api('POST', settings.start, { filename: file.name, size: file.size });
            job.id = started.id;

            const count = started.part_count;
            const partBytes = started.part_bytes;
            const loaded = new Array(count + 1).fill(0);
            const etags = [];
            const urls = new Map();
            let nextToSign = 1;
            let nextToSend = 1;
            let signing = null;

            const report = () => {
                const sent = loaded.reduce((sum, bytes) => sum + bytes, 0);
                view.progress(Math.min(99, Math.floor((sent / file.size) * 100)));
            };

            // Signs the next batch of parts, one batch at a time. A URL close to expiry,
            // or one storage refused, is signed again on its own.
            const urlFor = async (part, fresh) => {
                if (fresh) {
                    const result = await api('POST', `${settings.base}/${job.id}/parts`, { parts: [part] });
                    return result.urls[0].url;
                }

                while (!urls.has(part)) {
                    if (!signing) {
                        const batch = [];

                        for (let p = nextToSign; p <= count && batch.length < settings.partsPerRequest; p++) {
                            batch.push(p);
                        }

                        nextToSign += batch.length;
                        signing = api('POST', `${settings.base}/${job.id}/parts`, { parts: batch })
                            .then((result) => {
                                const until = Date.now() + (result.expires_in - 60) * 1000;
                                result.urls.forEach(({ part: number, url }) => urls.set(number, { url, until }));
                            })
                            .finally(() => {
                                signing = null;
                            });
                    }

                    await signing;
                }

                const signed = urls.get(part);
                urls.delete(part);

                return signed.until > Date.now() ? signed.url : urlFor(part, true);
            };

            const sendPart = async (part) => {
                const blob = file.slice((part - 1) * partBytes, Math.min(part * partBytes, file.size));

                for (let attempt = 0; ; attempt++) {
                    if (job.cancelled) {
                        throw new Error('cancelled');
                    }

                    try {
                        const url = await urlFor(part, attempt > 0);
                        const etag = await putPart(url, blob, job, (bytes) => {
                            loaded[part] = bytes;
                            report();
                        });
                        loaded[part] = blob.size;
                        report();
                        etags.push({ part, etag });
                        return;
                    } catch (error) {
                        loaded[part] = 0;

                        if (job.cancelled || error.fromServer || attempt >= RETRIES) {
                            throw error;
                        }

                        await wait(1000 * 3 ** attempt);
                    }
                }
            };

            const worker = async () => {
                while (nextToSend <= count) {
                    await sendPart(nextToSend++);
                }
            };

            await Promise.all(Array.from({ length: Math.min(CONCURRENCY, count) }, worker));

            view.finishing();
            await api('POST', `${settings.base}/${job.id}/complete`, { parts: etags });

            active.delete(job);
            view.item.remove();
            window.Livewire?.dispatch('media-upload-finished', { id: job.id });
        } catch (error) {
            const cancelled = job.cancelled;
            active.delete(job);

            if (cancelled) {
                view.item.remove();
                return;
            }

            await cancel();
            view.failed(error.fromServer ? error.message : "The upload didn't finish. Check your connection and try again.");
        }
    }

    const take = (files) => {
        say('');
        Array.from(files).forEach((file) => upload(file));
    };

    input.addEventListener('change', () => {
        take(input.files);
        input.value = '';
    });

    drop.addEventListener('dragover', (event) => {
        event.preventDefault();
        drop.dataset.dragging = '';
    });
    drop.addEventListener('dragleave', () => {
        delete drop.dataset.dragging;
    });
    drop.addEventListener('drop', (event) => {
        event.preventDefault();
        delete drop.dataset.dragging;
        take(event.dataTransfer.files);
    });

    // Leaving the page stops the uploads still in progress.
    window.addEventListener('beforeunload', (event) => {
        if (active.size > 0) {
            event.preventDefault();
        }
    });
}

// Bulk gallery upload: sends one image per request, a few at a time, so a big
// album is not limited by PHP's post_max_size / max_file_uploads and one bad
// file does not fail the rest. The plain form post still works without JS.
const CONCURRENCY = 3;

export function initGalleryBulkUpload() {
    const form = document.querySelector('[data-gallery-upload]');
    if (!form) {
        return;
    }

    const input = form.querySelector('input[type="file"]');
    const button = form.querySelector('button[type="submit"]');
    const token = form.querySelector('input[name="_token"]');
    const endpoint = form.dataset.galleryUploadUrl;
    if (!input || !button || !token || !endpoint) {
        return;
    }

    const panel = form.querySelector('[data-upload-progress]');
    const bar = form.querySelector('[data-upload-bar]');
    const status = form.querySelector('[data-upload-status]');
    const failures = form.querySelector('[data-upload-failures]');
    const actions = form.querySelector('[data-upload-actions]');
    const retryButton = form.querySelector('[data-upload-retry]');
    const reloadButton = form.querySelector('[data-upload-reload]');

    let items = [];
    let pending = [];
    let running = false;
    let stopped = false;
    let stopMessage = '';

    form.addEventListener('submit', (event) => {
        const files = Array.from(input.files || []);
        if (files.length === 0) {
            // No JS intervention: let the server show its "choose an image" error
            return;
        }
        event.preventDefault();
        start(files.map((file) => ({ file, status: 'pending', error: '' })));
    });

    retryButton?.addEventListener('click', () => {
        const failed = items.filter((item) => item.status === 'failed');
        if (failed.length === 0) {
            return;
        }
        failures.innerHTML = '';
        start(failed.map((item) => ({ file: item.file, status: 'pending', error: '' })));
    });

    reloadButton?.addEventListener('click', () => window.location.reload());

    function start(nextItems) {
        items = nextItems;
        stopped = false;
        stopMessage = '';
        panel.classList.remove('d-none');
        actions.classList.add('d-none');
        button.disabled = true;
        update();

        if (!running) {
            runQueue();
        }
    }

    async function runQueue() {
        running = true;
        pending = items.filter((item) => item.status === 'pending');

        const workers = Array.from(
            { length: Math.min(CONCURRENCY, pending.length) },
            () => work(),
        );
        await Promise.all(workers);

        running = false;
        finish();
    }

    async function work() {
        while (!stopped && pending.length > 0) {
            const item = pending.shift();
            const result = await upload(item.file);

            if (result.ok) {
                item.status = 'done';
            } else {
                item.status = 'failed';
                item.error = result.message;
                addFailure(item);
                if (result.fatal) {
                    stopped = true;
                    stopMessage = result.message;
                }
            }

            update();
        }
    }

    function upload(file) {
        return new Promise((resolve) => {
            const request = new XMLHttpRequest();
            const data = new FormData();
            data.append('image', file, file.name);

            request.open('POST', endpoint);
            request.setRequestHeader('Accept', 'application/json');
            request.setRequestHeader('X-CSRF-TOKEN', token.value);

            request.onload = () => {
                if (request.status === 201) {
                    resolve({ ok: true });
                    return;
                }

                // Laravel sends 419 when the CSRF token no longer matches; an
                // expired session also lands on the login page after redirects
                if (request.status === 419 || /\/login(\?|$)/.test(request.responseURL)) {
                    resolve({ ok: false, fatal: true, message: 'Your session expired' });
                    return;
                }

                let message = 'Upload failed (' + request.status + ')';
                try {
                    const body = JSON.parse(request.responseText);
                    if (body.errors && body.errors.image && body.errors.image[0]) {
                        message = body.errors.image[0];
                    } else if (body.message) {
                        message = body.message;
                    }
                } catch (error) {
                    // Redirect or HTML error page: keep the status message
                }

                resolve({ ok: false, message });
            };

            request.onerror = () => resolve({ ok: false, message: 'Network error — check your connection' });
            request.send(data);
        });
    }

    function addFailure(item) {
        const row = document.createElement('li');
        row.textContent = item.file.name + ' — ' + item.error;
        failures.appendChild(row);
    }

    function update() {
        const total = items.length;
        const done = items.filter((item) => item.status === 'done').length;
        const failed = items.filter((item) => item.status === 'failed').length;
        const finished = done + failed;
        const percent = total === 0 ? 0 : Math.round((finished / total) * 100);

        bar.style.width = percent + '%';
        bar.setAttribute('aria-valuenow', String(percent));
        status.textContent = finished + ' of ' + total + ' — ' + done + ' uploaded, ' + failed + ' failed';
    }

    function finish() {
        const done = items.filter((item) => item.status === 'done').length;
        const failed = items.filter((item) => item.status === 'failed').length;
        const remaining = items.filter((item) => item.status === 'pending').length;

        button.disabled = false;

        if (stopped) {
            status.textContent = stopMessage + '. ' + remaining + ' image(s) not uploaded — reload the page and upload the rest again.';
        } else if (failed > 0) {
            status.textContent = done + ' uploaded, ' + failed + ' failed. Retry the failed files, or reload to see the uploaded ones.';
        } else if (done > 0) {
            status.textContent = 'Done — ' + done + ' image(s) uploaded. Reload to see them in the album.';
        }

        retryButton?.classList.toggle('d-none', stopped || failed === 0);
        reloadButton?.classList.toggle('d-none', done === 0);
        actions.classList.toggle('d-none', done === 0 && failed === 0);
    }
}

// Gallery lightbox: opens a[data-lightbox] links in a full-screen <dialog>.
// Our own code instead of a library, so there is nothing to go stale.
// Keys: left/right to move, Esc to close (native <dialog>). Swipe on touch screens.

export function initLightbox(links) {
    if (!links.length) {
        return;
    }

    const dialog = document.createElement('dialog');
    dialog.className = 'lightbox';
    dialog.setAttribute('aria-label', 'Photo viewer');
    dialog.innerHTML = `
        <div class="lightbox-stage">
            <img class="lightbox-image" alt="">
        </div>
        <div class="lightbox-counter" aria-live="polite"></div>
        <button type="button" class="lightbox-btn lightbox-close" aria-label="Close">&times;</button>
        <button type="button" class="lightbox-btn lightbox-prev" aria-label="Previous photo">&#8249;</button>
        <button type="button" class="lightbox-btn lightbox-next" aria-label="Next photo">&#8250;</button>
    `;
    document.body.appendChild(dialog);

    const image = dialog.querySelector('.lightbox-image');
    const counter = dialog.querySelector('.lightbox-counter');
    const prev = dialog.querySelector('.lightbox-prev');
    const next = dialog.querySelector('.lightbox-next');
    let index = 0;

    const preload = (i) => {
        const link = links[(i + links.length) % links.length];
        new Image().src = link.href;
    };

    const show = (i) => {
        index = (i + links.length) % links.length;
        const link = links[index];
        dialog.classList.add('is-loading');
        image.onload = () => dialog.classList.remove('is-loading');
        image.src = link.href;
        image.alt = link.querySelector('img')?.alt ?? '';
        counter.textContent = links.length > 1 ? `${index + 1} / ${links.length}` : '';
        if (links.length > 1) {
            preload(index + 1);
            preload(index - 1);
        }
    };

    const close = () => dialog.close();

    prev.hidden = next.hidden = links.length < 2;
    prev.addEventListener('click', () => show(index - 1));
    next.addEventListener('click', () => show(index + 1));
    dialog.querySelector('.lightbox-close').addEventListener('click', close);

    // A click on the dark area around the photo closes it
    dialog.addEventListener('click', (e) => {
        if (e.target === dialog || e.target.classList.contains('lightbox-stage')) {
            close();
        }
    });

    dialog.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowLeft') {
            show(index - 1);
        } else if (e.key === 'ArrowRight') {
            show(index + 1);
        }
    });

    // Swipe left/right on touch screens
    let startX = null;
    dialog.addEventListener('touchstart', (e) => {
        startX = e.touches.length === 1 ? e.touches[0].clientX : null;
    }, { passive: true });
    dialog.addEventListener('touchend', (e) => {
        if (startX === null) {
            return;
        }
        const dx = e.changedTouches[0].clientX - startX;
        startX = null;
        if (Math.abs(dx) > 50) {
            show(dx < 0 ? index + 1 : index - 1);
        }
    });

    // Return focus to the thumbnail that opened it
    dialog.addEventListener('close', () => {
        document.documentElement.classList.remove('lightbox-open');
        links[index].focus();
    });

    links.forEach((link, i) => {
        link.addEventListener('click', (e) => {
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) {
                return; // let new-tab clicks through
            }
            e.preventDefault();
            show(i);
            document.documentElement.classList.add('lightbox-open');
            dialog.showModal();
        });
    });
}

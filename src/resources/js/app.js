// Public site bundle: Bootstrap 5, colour mode and the Roboto font
import './bootstrap5';
import '@fontsource/roboto/300.css';
import '@fontsource/roboto/400.css';
import '@fontsource/roboto/700.css';

// Gallery lightbox, only fetched on pages with lightbox links
const lightboxLinks = [...document.querySelectorAll('a[data-lightbox]')];
if (lightboxLinks.length) {
    import('./gallery-lightbox').then(({ initLightbox }) => initLightbox(lightboxLinks));
}

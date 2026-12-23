(() => {
    'use strict';
    if (window.__trybeMediaFallbackReady) return;
    window.__trybeMediaFallbackReady = true;

    const variants = {
        news: ['news-photo-missing', 'Publisher photo unavailable'],
        calendar: ['calendar-flyer-missing', 'Flyer unavailable'],
    };
    function replaceFailedImage(image) {
        if (!(image instanceof HTMLImageElement) || !image.isConnected) return;
        const variant = variants[image.dataset.mediaFallback];
        if (!variant) return;
        const message = document.createElement('span');
        message.className = variant[0];
        message.dataset.mediaUnavailable = '';
        message.textContent = variant[1];
        image.replaceWith(message);
    }
    // Capture errors before an individual card needs a listener, including lazy images.
    document.addEventListener('error', event => replaceFailedImage(event.target), true);
    function findEarlierFailures() {
        document.querySelectorAll('img[data-media-fallback]').forEach(image => {
            if (image.complete && image.naturalWidth === 0 && (image.currentSrc || image.getAttribute('src'))) replaceFailedImage(image);
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', findEarlierFailures, { once: true });
    else findEarlierFailures();
})();

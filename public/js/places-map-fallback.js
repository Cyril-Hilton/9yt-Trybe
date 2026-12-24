(() => {
  const images = Array.from(document.querySelectorAll('[data-place-map][data-src]'));
  if (!images.length) return;

  const queue = [];
  const queued = new Set();
  let loading = false;

  const pump = () => {
    if (loading || !queue.length) return;
    const image = queue.shift();
    loading = true;
    const frame = image.closest('[data-place-map-frame]');
    const placeholder = frame?.querySelector('[data-place-map-placeholder]');
    const label = frame?.querySelector('[data-place-map-label]');
    if (placeholder) placeholder.textContent = 'Loading map preview…';

    let finished = false;
    let timer;
    const finish = (loaded) => {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      image.removeEventListener('load', onLoad);
      image.removeEventListener('error', onError);
      if (loaded) {
        image.hidden = false;
        if (placeholder) placeholder.hidden = true;
      } else {
        image.hidden = true;
        if (placeholder) placeholder.textContent = 'Map preview unavailable. Use View on map below.';
        if (label) label.textContent = 'Map unavailable';
      }
      // Geoapify can rate-limit simultaneous static-map requests. The saved
      // images and stable signed URLs handle repeat visits without new calls.
      setTimeout(() => { loading = false; pump(); }, 350);
    };
    const onLoad = () => finish(true);
    const onError = () => finish(false);
    image.addEventListener('load', onLoad, { once: true });
    image.addEventListener('error', onError, { once: true });
    timer = setTimeout(onError, 10000);
    image.src = image.dataset.src;
  };

  const enqueue = (image) => {
    if (!image) return;
    if (queued.has(image)) return;
    queued.add(image);
    queue.push(image);
    pump();
  };

  if (!('IntersectionObserver' in window)) {
    images.forEach(enqueue);
    return;
  }
  const observedImages = new Map();
  const observer = new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      if (!entry.isIntersecting) return;
      observer.unobserve(entry.target);
      enqueue(observedImages.get(entry.target));
      observedImages.delete(entry.target);
    });
  }, { rootMargin: '180px 0px' });
  images.forEach((image) => {
    const frame = image.closest('[data-place-map-frame]') || image;
    observedImages.set(frame, image);
    observer.observe(frame);
  });
})();

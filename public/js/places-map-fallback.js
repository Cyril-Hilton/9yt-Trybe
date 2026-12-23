document.querySelectorAll('[data-place-map]').forEach((image) => {
  image.addEventListener('error', () => {
    image.hidden = true;
    const container = image.parentElement;
    container.classList.add('min-h-48', 'bg-neutral-900');
    const label = container.querySelector('[data-place-map-label]');
    if (label) label.textContent = 'Map preview unavailable — open venue map below';
  }, { once: true });
});

const photos = document.querySelectorAll('[data-photo-motion]');

if (photos.length && 'IntersectionObserver' in window) {
  const visible = new Set();
  const observer = new IntersectionObserver((entries) => {
    for (const { target, isIntersecting } of entries) {
      if (isIntersecting) visible.add(target);
      else visible.delete(target);
      target.toggleAttribute('data-photo-motion-visible', isIntersecting && !document.hidden);
    }
  }, { threshold: 0.1 });

  photos.forEach((photo) => observer.observe(photo));
  document.addEventListener('visibilitychange', () => {
    for (const photo of visible) photo.toggleAttribute('data-photo-motion-visible', !document.hidden);
  });
}

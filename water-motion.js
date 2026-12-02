const scenes = {
  lake: {
    delay: 320, duration: 2500, color: '255, 246, 220', strength: 0.16, width: 2,
    // Coordinates follow the visible water behind the window frames.
    water: [
      [[24, 604], [157, 595], [158, 634], [31, 637]],
      [[212, 591], [490, 585], [491, 623], [350, 626], [285, 648], [215, 644]],
      [[600, 589], [679, 589], [679, 607], [600, 610]],
    ],
    ripples: [[93, 615, 84], [276, 618, 94], [360, 610, 120], [427, 600, 98], [640, 597, 60]],
  },
  pool: {
    delay: 460, duration: 3000, color: '218, 249, 246', strength: 0.16, width: 2.8,
    water: [[[295, 355], [478, 337], [1158, 481], [1101, 680], [718, 525], [346, 388]]],
    ripples: [[510, 398, 113], [630, 443, 156], [757, 481, 192], [873, 522, 168], [984, 574, 154]],
  },
};

const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const visibleThreshold = 0.35;
const photos = new Map();

function isVisible(photo) {
  return photo.visible && !document.hidden && !reducedMotion.matches;
}

function clearSurface(photo) {
  photo.context?.clearRect(0, 0, photo.canvas.width, photo.canvas.height);
}

function startRipple(photo) {
  photo.timer = 0;
  if (!isVisible(photo) || photo.played) return;
  photo.played = true;
  const context = photo.canvas.getContext('2d');
  if (!context) return;
  photo.context = context;
  const { water, ripples, color, strength, width, duration } = photo.settings;
  const clip = new Path2D();
  for (const [first, ...rest] of water) {
    clip.moveTo(...first);
    for (const point of rest) clip.lineTo(...point);
    clip.closePath();
  }
  const began = performance.now();

  function draw(now) {
    photo.frame = 0;
    clearSurface(photo);
    const progress = (now - began) / duration;
    if (progress >= 1 || !isVisible(photo)) return;
    context.save();
    context.clip(clip);
    const envelope = Math.sin(Math.PI * progress) ** 2;
    for (const [index, [x, y, length]] of ripples.entries()) {
      const offset = Math.sin(Math.PI * progress + index * 0.72);
      const center = x + (progress - 0.5) * 28;
      const height = y + offset * 4;
      const start = center - length / 2;
      const end = center + length / 2;
      const gradient = context.createLinearGradient(start, height, end, height);
      gradient.addColorStop(0, `rgba(${color}, 0)`);
      gradient.addColorStop(0.52, `rgba(${color}, ${strength * envelope * (0.65 + 0.35 * offset)})`);
      gradient.addColorStop(1, `rgba(${color}, 0)`);
      context.strokeStyle = gradient;
      context.lineWidth = width;
      context.beginPath();
      context.moveTo(start, height);
      context.bezierCurveTo(center - length * 0.18, height - 4, center + length * 0.2, height + 3, end, height + 1);
      context.stroke();
    }
    context.restore();
    photo.frame = requestAnimationFrame(draw);
  }

  photo.frame = requestAnimationFrame(draw);
}

function sync(photo) {
  if (!isVisible(photo)) {
    window.clearTimeout(photo.timer);
    cancelAnimationFrame(photo.frame);
    photo.timer = photo.frame = 0;
    clearSurface(photo);
    return;
  }
  if (photo.ready && !photo.played && !photo.timer) {
    photo.timer = window.setTimeout(() => startRipple(photo), photo.settings.delay);
  }
}

if ('IntersectionObserver' in window) {
  const observer = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      const photo = photos.get(entry.target);
      photo.visible = entry.isIntersecting && entry.intersectionRatio >= visibleThreshold;
      sync(photo);
    }
  }, { threshold: visibleThreshold });

  for (const figure of document.querySelectorAll('[data-water-motion]')) {
    const image = figure.querySelector('img');
    const photo = {
      canvas: figure.querySelector('.water-motion'), settings: scenes[figure.dataset.waterMotion],
      ready: image.complete && image.naturalWidth > 0, visible: false, played: false, timer: 0, frame: 0,
    };
    photos.set(figure, photo);
    if (!photo.ready) image.addEventListener('load', () => {
      photo.ready = true;
      sync(photo);
    }, { once: true });
    observer.observe(figure);
  }

  const syncPhotos = () => photos.forEach(sync);
  document.addEventListener('visibilitychange', syncPhotos);
  reducedMotion.addEventListener('change', syncPhotos);
}

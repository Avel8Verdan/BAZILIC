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
    delay: 460, duration: 4500, interval: 5800, color: '218, 249, 246', strength: 0.12, width: 2.8,
    size: [1200, 896], refraction: 1.6,
    water: [[[295, 355], [478, 337], [1158, 481], [1101, 680], [718, 525], [346, 388]]],
    ripples: [[510, 398, 113], [630, 443, 156], [757, 481, 192], [873, 522, 168], [984, 574, 154]],
  },
  'pool-sunset': {
    delay: 920, duration: 4200, interval: 7100, color: '210, 224, 255', strength: 0.13, width: 2.3,
    size: [900, 1200], refraction: 1.4,
    water: [[[16, 734], [660, 614], [891, 642], [871, 664], [240, 912], [175, 883], [18, 780]]],
    ripples: [[157, 750, 94], [286, 787, 125], [375, 750, 148], [492, 715, 143], [637, 679, 111]],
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

function bendWater(photo, progress, envelope, top, bottom) {
  const { canvas, context, image, settings } = photo;
  const imageWidth = image.naturalWidth;
  const imageHeight = image.naturalHeight;
  context.globalAlpha = envelope * 0.65;
  for (let y = top; y < bottom; y += 14) {
    const height = Math.min(14, bottom - y);
    const sourceY = y / canvas.height * imageHeight;
    const sourceHeight = height / canvas.height * imageHeight;
    const displacement = Math.sin(y / 16 - progress * 8) * settings.refraction * envelope;
    context.drawImage(image, 0, sourceY, imageWidth, sourceHeight, displacement, y, canvas.width, height);
  }
  context.globalAlpha = 1;
}

function startRipple(photo) {
  photo.timer = 0;
  if (!isVisible(photo) || photo.played) return;
  photo.played = true;
  const context = photo.canvas.getContext('2d');
  if (!context) return;
  photo.context = context;
  const { water, ripples, color, strength, width, duration, interval, refraction } = photo.settings;
  const clip = new Path2D();
  for (const [first, ...rest] of water) {
    clip.moveTo(...first);
    for (const point of rest) clip.lineTo(...point);
    clip.closePath();
  }
  const vertical = water.flat().map(([, y]) => y);
  const top = Math.min(...vertical);
  const bottom = Math.max(...vertical);
  const began = performance.now();
  let lastFrame = 0;

  function draw(now) {
    photo.frame = 0;
    const progress = (now - began) / duration;
    if (progress >= 1 || !isVisible(photo)) {
      clearSurface(photo);
      if (interval && isVisible(photo)) {
        photo.played = false;
        photo.timer = window.setTimeout(() => startRipple(photo), interval);
      }
      return;
    }
    photo.frame = requestAnimationFrame(draw);
    if (now - lastFrame < 33) return;
    lastFrame = now;
    clearSurface(photo);
    context.save();
    context.clip(clip);
    const envelope = Math.sin(Math.PI * progress) ** 2;
    if (refraction) bendWater(photo, progress, envelope, top, bottom);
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
  }

  photo.frame = requestAnimationFrame(draw);
}

function sync(photo) {
  if (!isVisible(photo)) {
    window.clearTimeout(photo.timer);
    cancelAnimationFrame(photo.frame);
    photo.timer = photo.frame = 0;
    clearSurface(photo);
    if (photo.settings.interval) photo.played = false;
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
      if (!photo) continue;
      photo.visible = entry.isIntersecting && entry.intersectionRatio >= visibleThreshold;
      sync(photo);
    }
  }, { threshold: visibleThreshold });

  function observe(figure) {
    if (photos.has(figure)) return;
    const settings = scenes[figure.dataset.waterMotion];
    const image = figure.querySelector('img');
    if (!settings || !image) return;
    let canvas = figure.querySelector('.water-motion');
    if (!canvas && settings.size) {
      canvas = document.createElement('canvas');
      canvas.className = 'water-motion';
      canvas.setAttribute('aria-hidden', 'true');
      [canvas.width, canvas.height] = settings.size;
      image.after(canvas);
    }
    if (!canvas) return;
    const photo = {
      image, canvas, settings, ready: image.complete && image.naturalWidth > 0,
      visible: false, played: false, timer: 0, frame: 0,
    };
    photos.set(figure, photo);
    if (!photo.ready) image.addEventListener('load', () => {
      photo.ready = true;
      sync(photo);
    }, { once: true });
    observer.observe(figure);
  }

  document.querySelectorAll('[data-water-motion]').forEach(observe);
  const gallery = document.getElementById('galleryGrid');
  if (gallery) {
    new MutationObserver((changes) => {
      for (const change of changes) {
        for (const figure of change.removedNodes) {
          const photo = photos.get(figure);
          if (!photo) continue;
          photo.visible = false;
          sync(photo);
          photos.delete(figure);
          observer.unobserve(figure);
        }
        for (const figure of change.addedNodes) {
          if (figure instanceof HTMLElement && figure.hasAttribute('data-water-motion')) observe(figure);
        }
      }
    }).observe(gallery, { childList: true });
  }

  const syncPhotos = () => photos.forEach(sync);
  document.addEventListener('visibilitychange', syncPhotos);
  reducedMotion.addEventListener('change', syncPhotos);
}

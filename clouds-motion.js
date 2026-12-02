const scenes = {
  // Source-image fractions above the birdhouse and the tree line.
  location: { full: 0.145, clear: 0.204, drift: 0.95, duration: 48000 },
  lake: { full: 0.378, clear: 0.413, drift: -0.75, duration: 56000 },
};

const motion = window.matchMedia('(prefers-reduced-motion: no-preference)');

function prepareClouds({ image, settings }) {
  const layer = document.createElement('span');
  layer.className = 'cloud-motion';
  layer.setAttribute('aria-hidden', 'true');
  Object.assign(layer.style, {
    position: 'absolute', inset: '0', overflow: 'hidden', pointerEvents: 'none',
    maskComposite: 'intersect',
  });

  const sky = document.createElement('img');
  sky.className = image.className;
  sky.alt = '';
  sky.decoding = 'async';
  sky.src = image.currentSrc;
  layer.append(sky);
  image.after(layer);

  const animation = sky.animate([
    { translate: '0 0' }, { translate: `${settings.drift}% 0` },
  ], { duration: settings.duration, iterations: Infinity, direction: 'alternate', easing: 'ease-in-out' });
  animation.pause();
  return { layer, sky, animation };
}

function syncClouds(scene) {
  const { image, settings, visible } = scene;
  if (!visible || document.hidden || !motion.matches || !image.naturalWidth) {
    scene.clouds?.animation.pause();
    if (scene.clouds && !motion.matches) scene.clouds.layer.hidden = true;
    return;
  }

  // Both opted-in photos use a centered object-fit: cover crop.
  const { clientWidth, clientHeight, naturalWidth, naturalHeight } = image;
  const renderedHeight = Math.max(clientHeight, clientWidth * naturalHeight / naturalWidth);
  const top = (clientHeight - renderedHeight) / 2;
  const full = Math.max(0, top + renderedHeight * settings.full);
  const clear = Math.max(0, top + renderedHeight * settings.clear);
  if (clear <= 4) {
    if (scene.clouds) {
      scene.clouds.animation.pause();
      scene.clouds.layer.hidden = true;
    }
    return;
  }

  scene.clouds ??= prepareClouds(scene);
  const { layer, sky, animation } = scene.clouds;
  if (sky.src !== image.currentSrc) sky.src = image.currentSrc;
  layer.style.maskImage = `linear-gradient(to bottom, black ${full}px, transparent ${clear}px), linear-gradient(to right, transparent, black 12%, black 90%, transparent)`;
  layer.hidden = false;
  animation.play();
}

if ('IntersectionObserver' in window && 'ResizeObserver' in window && CSS.supports('mask-composite', 'intersect')) {
  const photos = new Map();
  const visibility = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      const scene = photos.get(entry.target);
      scene.visible = entry.isIntersecting;
      syncClouds(scene);
    }
  });
  const sizing = new ResizeObserver((entries) => {
    for (const { target } of entries) syncClouds(photos.get(target));
  });

  for (const container of document.querySelectorAll('[data-cloud-motion]')) {
    const image = container.querySelector(':scope > img');
    const settings = scenes[container.dataset.cloudMotion];
    if (!image || !settings) continue;

    const scene = { image, settings, visible: false };
    photos.set(container, scene);
    visibility.observe(container);
    sizing.observe(container);
    image.addEventListener('load', () => syncClouds(scene));
  }

  const syncAll = () => photos.forEach(syncClouds);
  motion.addEventListener('change', syncAll);
  document.addEventListener('visibilitychange', syncAll);
}

const scene = document.querySelector('.hero-scene');
const hero = scene.closest('.hero');
const replay = document.querySelector('[data-hero-replay]');
const canvas = document.querySelector('.hero-shadows');
const context = canvas.getContext('2d');
const lights = document.querySelector('.hero-lights').getContext('2d');
const duskDuration = 8000;

if (context) {
  // These coordinates are relative to the 1080 × 608 crop of the hero photograph.
  const roof = mask([[[629, 95], [814, 210], [843, 239], [650, 124]]]);
  const windows = mask([
    [[605, 260], [632, 231], [632, 306], [605, 308]],
    [[642, 224], [679, 223], [679, 305], [642, 307]],
    [[696, 225], [725, 225], [726, 305], [696, 306]],
    [[732, 225], [743, 244], [746, 305], [733, 305]],
    [[604, 336], [638, 336], [638, 430], [604, 428]],
    [[646, 335], [679, 335], [679, 433], [646, 433]],
    [[697, 336], [728, 336], [728, 431], [697, 433]],
    [[735, 336], [745, 336], [745, 426], [735, 429]],
  ]);
  const leftWindows = mask([
    [[3, 338], [30, 338], [30, 411], [3, 410]],
    [[40, 338], [70, 339], [70, 411], [40, 411]],
    [[120, 343], [151, 343], [151, 419], [120, 419]],
    [[165, 344], [197, 345], [197, 419], [165, 419]],
    [[207, 345], [234, 346], [234, 418], [207, 419]],
  ]);

  function mask(polygons) {
    const path = new Path2D();
    for (const [first, ...rest] of polygons) {
      path.moveTo(...first);
      for (const point of rest) path.lineTo(...point);
      path.closePath();
    }
    return path;
  }

  function softOval(surface, x, y, width, height, opacity, color, angle = 0) {
    surface.save();
    surface.translate(x, y);
    surface.rotate(angle);
    surface.scale(width, height);
    const edge = surface.createRadialGradient(0, 0, 0.05, 0, 0, 1);
    edge.addColorStop(0, `rgba(${color}, ${opacity})`);
    edge.addColorStop(1, `rgba(${color}, 0)`);
    surface.fillStyle = edge;
    surface.fillRect(-1, -1, 2, 2);
    surface.restore();
  }

  if (lights) {
    const amber = '255, 169, 72';
    lights.save();
    lights.clip(windows);
    softOval(lights, 681, 383, 125, 103, 0.58, amber);
    softOval(lights, 701, 275, 86, 62, 0.42, '255, 192, 106');
    lights.restore();
    lights.save();
    lights.clip(leftWindows);
    softOval(lights, 132, 391, 119, 91, 0.59, amber);
    lights.restore();
  }

  const shadow = '15, 8, 16';
  const effects = [
    {
      area: roof, firstDelay: 1300, duration: 2700, rest: 15000,
      draw(progress, strength) {
        softOval(context, 633 + 204 * progress, 103 + 128 * progress, 47, 14, 0.38 * strength, shadow, 0.56);
      },
    },
    {
      area: windows, firstDelay: 3600, duration: 4700, rest: 17000,
      draw(progress, strength) {
        const x = 597 + 155 * progress;
        softOval(context, x, 389, 29, 47, 0.28 * strength, shadow);
        softOval(context, x - 4, 350, 15, 23, 0.15 * strength, shadow);
        softOval(context, x + 13, 276, 27, 38, 0.16 * strength, shadow);
      },
    },
  ];

  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  let photoReady = false;
  let onScreen = !('IntersectionObserver' in window);
  let active = false;
  let frame = 0;
  let duskStarted = false;
  let duskTimer;
  hero.style.setProperty('--dusk-duration', `${duskDuration}ms`);

  function schedule(effect, delay) {
    effect.timer = window.setTimeout(() => {
      effect.started = performance.now();
      if (!frame) frame = requestAnimationFrame(paint);
    }, delay);
  }

  function paint(now) {
    frame = 0;
    context.clearRect(0, 0, canvas.width, canvas.height);
    for (const effect of effects) {
      if (effect.started === undefined) continue;
      const progress = Math.max(0, (now - effect.started) / effect.duration);
      if (progress >= 1) {
        effect.started = undefined;
        schedule(effect, effect.rest + Math.random() * 9000);
        continue;
      }
      context.save();
      context.clip(effect.area);
      effect.draw(progress, Math.sin(Math.PI * progress));
      context.restore();
      if (!frame) frame = requestAnimationFrame(paint);
    }
  }

  function setShadowMotion(shouldAnimate) {
    if (shouldAnimate === active) return;
    active = shouldAnimate;
    if (active) {
      for (const effect of effects) schedule(effect, effect.firstDelay);
      return;
    }
    for (const effect of effects) {
      window.clearTimeout(effect.timer);
      effect.started = undefined;
    }
    cancelAnimationFrame(frame);
    frame = 0;
    context.clearRect(0, 0, canvas.width, canvas.height);
  }

  function finishDusk() {
    window.clearTimeout(duskTimer);
    scene.dataset.phase = 'night';
  }

  function startDusk() {
    duskStarted = true;
    replay.disabled = true;
    scene.dataset.phase = 'day';
    setShadowMotion(false);
    requestAnimationFrame(() => requestAnimationFrame(() => {
      if (reducedMotion.matches) {
        duskStarted = false;
        return;
      }
      scene.dataset.phase = 'dusk';
      duskTimer = window.setTimeout(completeDusk, duskDuration + 100);
    }));
  }

  function syncMotion() {
    const canAnimate = photoReady && onScreen && !document.hidden && !reducedMotion.matches;
    if (reducedMotion.matches && scene.dataset.phase === 'dusk') finishDusk();
    if (canAnimate && !duskStarted) startDusk();
    const night = scene.dataset.phase === 'night';
    replay.disabled = !night || reducedMotion.matches;
    setShadowMotion(canAnimate && night);
  }

  function completeDusk() {
    finishDusk();
    syncMotion();
  }

  replay.addEventListener('click', startDusk);
  scene.addEventListener('transitionend', (event) => {
    if (event.target === scene && event.propertyName === 'transform' && scene.dataset.phase === 'dusk') completeDusk();
  });
  reducedMotion.addEventListener('change', syncMotion);
  document.addEventListener('visibilitychange', syncMotion);
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(([entry]) => {
      onScreen = entry.isIntersecting;
      syncMotion();
    });
    observer.observe(hero);
  }

  document.querySelector('.hero-bg').decode().then(() => {
    photoReady = true;
    syncMotion();
  }, () => {});
}

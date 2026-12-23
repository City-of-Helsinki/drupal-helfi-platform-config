import Panzoom from '@panzoom/panzoom';

((Drupal, once) => {
  // Image size multipliers for the zoom levels 1× to 4×.
  const ZOOM_SCALES = [1, 2, 4, 8];
  const MIN_SCALE = ZOOM_SCALES[0];
  const MAX_SCALE = ZOOM_SCALES.at(-1);
  const MAX_LEVEL = ZOOM_SCALES.length;
  // Pixels the view moves per arrow key press.
  const PAN_STEP = 50;
  // Trackpad pinch zoom speed, higher values zoom faster.
  const PINCH_SPEED = 0.014;
  // Milliseconds without trackpad pinch events that end the pinch.
  const PINCH_END_DELAY = 150;
  // Touch pinch zoom speed, higher values zoom faster.
  const PINCH_EXPONENT = 0.7;
  // Mouse wheel zoom speed, higher values zoom faster.
  const WHEEL_STEP = 0.08;
  // Pinch and wheel zoom can stop slightly off the 1×, 2×, 3× or 4× levels.
  // Treat values within this distance of those levels as equal to them.
  // For example, 0.01 means 3.0009× is treated as 3× when handling zoom buttons
  // and panning. The actual zoom level stays unchanged.
  const SCALE_TOLERANCE = 0.01;
  // Drag resistance past the pan limit, lower values resist more.
  const OVERSCROLL_RESISTANCE = 0.55;
  // Pointer movement in pixels that still counts as a click.
  const CLICK_TOLERANCE = 5;
  // Touch pan speed kept per frame after release, lower values stop sooner.
  const MOMENTUM_DECAY = 0.95;
  // Touch pan speed in pixels per millisecond where the momentum stops.
  const MOMENTUM_MIN_SPEED = 0.02;
  // Milliseconds of touch pan movement used to measure the release speed.
  const MOMENTUM_WINDOW = 250;
  // Share of the screen width a swipe must move to change the image.
  const SWIPE_DISTANCE = 0.25;
  // Swipe speed in pixels per millisecond that changes the image.
  const SWIPE_SPEED = 0.5;
  // Milliseconds of the image slide animation.
  const SWIPE_DURATION = 250;

  // Skip zoom and pan animations for users who prefer reduced motion.
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

  // Move the view in the arrow direction.
  const PAN_KEYS = {
    ArrowLeft: [1, 0],
    ArrowRight: [-1, 0],
    ArrowUp: [0, 1],
    ArrowDown: [0, -1],
  };

  let dialog;
  let image;
  let caption;
  let info;
  let infoButton;
  let bottomBar;
  let level;
  let zoomInButton;
  let zoomOutButton;
  let hideControlsButton;
  let showControlsButton;
  let navigation;
  let counter;
  let previousButton;
  let nextButton;
  let triggers = [];
  let current = 0;
  let panzoom;
  let opener;
  let status;
  let announcer;
  let pointerStart;
  let stage;
  let dragging = false;
  let zooming = null;
  let pinched = false;
  let panSamples = [];
  let momentumFrame = null;
  let momentumInterrupted = false;
  // Touch points on the stage by pointer ID.
  const touches = new Map();
  let pinchStart;
  let swipe = null;

  /**
   * Show or hide the loading spinner.
   */
  const setLoading = (loading) => {
    status.innerHTML = loading
      ? `<div class="hds-loading-spinner"><div></div><div></div><div></div></div>
        <span class="visually-hidden">${Drupal.t('Loading image', {}, { context: 'Image viewer' })}</span>`
      : '';
  };

  /**
   * Keep the image size at 1× when the screen size changes.
   */
  const fixImageSize = () => {
    const { offsetWidth: width, offsetHeight: height } = image;
    Object.assign(image.style, {
      width: `${width}px`,
      height: `${height}px`,
      maxWidth: 'none',
      maxHeight: 'none',
      inset: '0 auto auto 0',
    });
    centerImage();
  };

  /**
   * Center the image with a fixed size on the screen.
   */
  const centerImage = () => {
    if (!image.style.width) return;

    const top = (stage.clientHeight - image.offsetHeight) / 2;
    const left = (stage.clientWidth - image.offsetWidth) / 2;
    image.style.margin = `${top}px 0 0 ${left}px`;
  };

  /**
   * Fit the image to the screen at 1×.
   */
  const fitImage = () => {
    for (const property of ['width', 'height', 'max-width', 'max-height', 'inset', 'margin']) {
      image.style.removeProperty(property);
    }
  };

  /**
   * Hide the spinner when the image is ready.
   */
  const onImageLoad = () => {
    if (!dialog.open) return;
    setLoading(false);
    image.style.removeProperty('opacity');
    fixImageSize();
  };

  /**
   * Show an error when the image fails to load.
   */
  const onImageError = () => {
    if (!dialog.open) return;
    status.textContent = Drupal.t('The image could not be loaded.', {}, { context: 'Image viewer' });
  };

  /**
   * Check if a button is disabled.
   */
  const isDisabled = (button) => button.getAttribute('aria-disabled') === 'true';

  /**
   * Convert an image scale to a zoom level.
   */
  const toLevel = (scale) => {
    const index = ZOOM_SCALES.findIndex((value) => value >= scale);
    if (index < 1) return index ? MAX_LEVEL : 1;

    const from = ZOOM_SCALES[index - 1];
    return index + (scale - from) / (ZOOM_SCALES[index] - from);
  };

  /**
   * Update the zoom level and button states.
   */
  const updateControls = () => {
    if (!panzoom) return;

    const zoomLevel = toLevel(panzoom.getScale());
    stage.classList.toggle('image-viewer__stage--zoomed', zoomLevel > 1 + SCALE_TOLERANCE);
    level.textContent = `${Math.round(zoomLevel * 10) / 10}×`;
    zoomOutButton.setAttribute('aria-disabled', String(zoomLevel <= 1 + SCALE_TOLERANCE));
    zoomInButton.setAttribute('aria-disabled', String(zoomLevel >= MAX_LEVEL - SCALE_TOLERANCE));
  };

  /**
   * Get the distance between the first two touch points.
   */
  const getTouchDistance = () => {
    const [first, second] = [...touches.values()];
    return Math.hypot(second.x - first.x, second.y - first.y);
  };

  /**
   * Zoom towards the point of the image nearest to the given screen point.
   */
  const zoomToPoint = (scale, clientX, clientY, event) => {
    const rect = stage.getBoundingClientRect();
    const current = panzoom.getScale();
    const pan = panzoom.getPan();
    const limit = (value, center, half) => Math.min(Math.max(value, center - half), center + half);
    const x = limit(
      clientX - rect.left - stage.clientLeft - image.offsetLeft - image.offsetWidth / 2,
      pan.x * current,
      (image.offsetWidth * current) / 2,
    );
    const y = limit(
      clientY - rect.top - stage.clientTop - image.offsetTop - image.offsetHeight / 2,
      pan.y * current,
      (image.offsetHeight * current) / 2,
    );
    panzoom.zoom(scale, { animate: false, focal: { x: x * scale, y: y * scale } }, event);
  };

  /**
   * Slide the image horizontally between two offsets.
   */
  const slideImage = (from, to) => {
    image.style.translate = to ? `${to}px 0` : '';
    if (reducedMotion.matches) return Promise.resolve();

    return image.animate([{ translate: `${from}px 0` }, { translate: `${to}px 0` }], {
      duration: SWIPE_DURATION,
      easing: 'ease-out',
    }).finished;
  };

  /**
   * Move the image with a horizontal swipe.
   */
  const moveSwipe = (event) => {
    const dx = event.clientX - swipe.x;
    const dy = event.clientY - swipe.y;
    if (swipe.horizontal === null && Math.hypot(dx, dy) > CLICK_TOLERANCE) {
      swipe.horizontal = Math.abs(dx) > Math.abs(dy);
    }
    if (!swipe.horizontal) return;

    // Resist the swipe past the first and last image.
    const atEnd = !triggers[current + (dx < 0 ? 1 : -1)];
    swipe.offset = atEnd ? dx * OVERSCROLL_RESISTANCE : dx;
    image.style.translate = `${swipe.offset}px 0`;
  };

  /**
   * Slide the current image out and the next one in.
   */
  const slideToImage = async (step, offset = 0) => {
    if (image.getAnimations().length) return;
    if (panzoom.getScale() > MIN_SCALE + SCALE_TOLERANCE) {
      navigate(step);
      return;
    }

    const width = stage.clientWidth;
    await slideImage(offset, -step * width);
    if (!dialog.open) return;

    navigate(step);
    slideImage(step * width, 0);
  };

  /**
   * Change the image or slide it back when the swipe ends.
   */
  const endSwipe = (event) => {
    const { offset } = swipe;
    const speed = Math.abs(event.clientX - swipe.x) / (performance.now() - swipe.time);
    swipe = null;
    if (!offset) return;

    const step = offset < 0 ? 1 : -1;
    const width = stage.clientWidth;
    const short = Math.abs(offset) < width * SWIPE_DISTANCE && speed < SWIPE_SPEED;
    if (event.type === 'pointercancel' || !triggers[current + step] || short) {
      slideImage(offset, 0);
      return;
    }

    slideToImage(step, offset);
  };

  /**
   * Store a touch point and the zoom at the start of a pinch.
   */
  const onTouchStart = (event) => {
    if (event.pointerType !== 'touch' || !panzoom) return;

    touches.set(event.pointerId, { x: event.clientX, y: event.clientY });

    // Swipe between gallery images at 1×.
    const atMinScale = panzoom.getScale() <= MIN_SCALE + SCALE_TOLERANCE;
    if (touches.size === 1 && triggers.length > 1 && atMinScale && !image.getAnimations().length) {
      swipe = { x: event.clientX, y: event.clientY, time: performance.now(), offset: 0, horizontal: null };
    }

    if (touches.size === 2) {
      if (swipe) slideImage(swipe.offset, 0);
      swipe = null;
      pinched = true;
      pinchStart = { distance: getTouchDistance(), scale: panzoom.getScale() };
    }
  };

  /**
   * Scale the zoom level by the change in finger distance.
   */
  const onTouchMove = (event) => {
    if (!touches.has(event.pointerId)) return;

    touches.set(event.pointerId, { x: event.clientX, y: event.clientY });
    if (swipe) {
      moveSwipe(event);
      return;
    }
    if (touches.size !== 2 || !pinchStart) return;

    // Zoom the touch pinch here instead of in Panzoom.
    event.stopPropagation();
    const distance = getTouchDistance();
    const scale = Math.min(
      Math.max(pinchStart.scale * (distance / pinchStart.distance) ** PINCH_EXPONENT, MIN_SCALE),
      MAX_SCALE,
    );
    if (scale === panzoom.getScale()) return;

    const [first, second] = [...touches.values()];
    zoomToPoint(scale, (first.x + second.x) / 2, (first.y + second.y) / 2, event);
  };

  /**
   * Forget a touch point and end the pinch.
   */
  const onTouchEnd = (event) => {
    if (swipe && touches.has(event.pointerId)) endSwipe(event);
    touches.delete(event.pointerId);
    pinchStart = null;
  };

  /**
   * Center the image at 1× and limit the pan when zoomed.
   */
  const clampPan = (x, y, scale, elastic = false) => {
    if (scale <= MIN_SCALE + SCALE_TOLERANCE) return { x: 0, y: 0 };

    const limit = (value, max, size) => {
      const overshoot = Math.abs(value) - max;
      if (overshoot <= 0) return value;

      // Let the drag go past the limit with resistance.
      const stretch = elastic ? size * (1 - 1 / ((overshoot * OVERSCROLL_RESISTANCE) / size + 1)) : 0;
      return Math.sign(value) * (max + stretch);
    };

    // Keep a smaller image inside the stage and a larger image covering it.
    const maxX = Math.abs(image.offsetWidth * scale - stage.clientWidth) / (2 * scale);
    const maxY = Math.abs(image.offsetHeight * scale - stage.clientHeight) / (2 * scale);

    return {
      x: limit(x, maxX, stage.clientWidth / scale),
      y: limit(y, maxY, stage.clientHeight / scale),
    };
  };

  /**
   * Render the image with the pan clamped.
   */
  const setTransform = (element, { x, y, scale }) => {
    // Follow the pinch freely.
    const pan = zooming || pinchStart ? { x, y } : clampPan(x, y, scale, dragging);
    element.style.transform = `scale(${scale}) translate(${pan.x}px, ${pan.y}px)`;
  };

  /**
   * Store the clamped pan in panzoom.
   */
  const constrainPan = (animate) => {
    if (!panzoom || dragging || zooming) return;

    const scale = panzoom.getScale();
    const { x, y } = panzoom.getPan();
    const pan = clampPan(x, y, scale);

    if (pan.x === x && pan.y === y) return;

    if (scale <= MIN_SCALE + SCALE_TOLERANCE) {
      panzoom.reset({ animate: !reducedMotion.matches });
      return;
    }

    panzoom.pan(pan.x, pan.y, { animate: animate && !reducedMotion.matches });
  };

  /**
   * Stop the pan momentum.
   */
  const stopMomentum = () => {
    cancelAnimationFrame(momentumFrame);
    momentumFrame = null;
  };

  /**
   * Keep panning with the release speed of a touch pan and slow down.
   */
  const startMomentum = () => {
    const now = performance.now();
    const samples = panSamples.filter(({ time }) => now - time <= MOMENTUM_WINDOW);
    if (reducedMotion.matches || samples.length < 2) return false;

    const scale = panzoom.getScale();
    const start = panzoom.getPan();
    const limited = clampPan(start.x, start.y, scale);
    // Let a pan past the edge spring back instead.
    if (limited.x !== start.x || limited.y !== start.y) return false;

    const first = samples[0];
    const last = samples.at(-1);
    const duration = last.time - first.time;
    if (!duration) return false;

    let speedX = (last.x - first.x) / duration;
    let speedY = (last.y - first.y) / duration;
    if (Math.hypot(speedX, speedY) < MOMENTUM_MIN_SPEED) return false;

    let previous = now;
    const step = (time) => {
      const elapsed = time - previous;
      previous = time;

      const { x, y } = panzoom.getPan();
      const nextX = x + speedX * elapsed;
      const nextY = y + speedY * elapsed;
      const next = clampPan(nextX, nextY, panzoom.getScale());

      // Stop at the edges.
      if (next.x !== nextX) speedX = 0;
      if (next.y !== nextY) speedY = 0;
      panzoom.pan(next.x, next.y, { animate: false });

      const decay = MOMENTUM_DECAY ** (elapsed / 16);
      speedX *= decay;
      speedY *= decay;
      momentumFrame = Math.hypot(speedX, speedY) < MOMENTUM_MIN_SPEED ? null : requestAnimationFrame(step);
    };
    momentumFrame = requestAnimationFrame(step);
    return true;
  };

  /**
   * Spring the image back within the pan limit after a drag.
   */
  const onDragEnd = (event) => {
    const touch = event.detail.originalEvent?.pointerType === 'touch';

    // Wait for the last drag frame to render.
    requestAnimationFrame(() => {
      dragging = false;
      if (!touch || pinched || !startMomentum()) {
        constrainPan(true);
      }
    });
  };

  /**
   * End the trackpad pinch and keep the image within the pan limit.
   */
  const endPinch = () => {
    clearTimeout(zooming);
    zooming = null;
    constrainPan(true);
  };

  /**
   * Zoom with the mouse wheel or a trackpad pinch.
   */
  const onWheel = (event) => {
    if (!panzoom) return;
    stopMomentum();

    // Zoom trackpad pinches in proportion to the gesture.
    if (event.ctrlKey) {
      event.preventDefault();
      const scale = Math.min(
        Math.max(panzoom.getScale() * Math.exp(-event.deltaY * PINCH_SPEED), MIN_SCALE),
        MAX_SCALE,
      );
      if (scale === panzoom.getScale()) return;

      clearTimeout(zooming);
      zooming = setTimeout(endPinch, PINCH_END_DELAY);
      zoomToPoint(scale, event.clientX, event.clientY, event);
      // End the pinch at the smallest and largest zoom.
      if (scale === MIN_SCALE || scale === MAX_SCALE) endPinch();
      return;
    }

    panzoom.zoomWithWheel(event, { step: WHEEL_STEP });
  };

  /**
   * Zoom to a whole zoom level.
   */
  const zoomToLevel = (zoomLevel) => {
    stopMomentum();
    const target = Math.min(Math.max(zoomLevel, 1), MAX_LEVEL);
    announcer.textContent = Drupal.t('Zoom level @level', { '@level': target }, { context: 'Image viewer' });

    if (target === 1) {
      panzoom.reset({ animate: !reducedMotion.matches });
      return;
    }
    panzoom.zoom(ZOOM_SCALES[target - 1], { animate: !reducedMotion.matches });
  };

  /**
   * Center the zoomed image to the clicked point.
   */
  const onStageClick = (event) => {
    // Let a tap that stops the momentum only stop it.
    if (!panzoom || !pointerStart || momentumInterrupted) return;

    const scale = panzoom.getScale();
    const moved = Math.hypot(event.clientX - pointerStart.x, event.clientY - pointerStart.y);
    if (scale <= MIN_SCALE + SCALE_TOLERANCE || moved > CLICK_TOLERANCE) return;

    const rect = stage.getBoundingClientRect();
    const dx = rect.left + rect.width / 2 - event.clientX;
    const dy = rect.top + rect.height / 2 - event.clientY;
    panzoom.pan(dx / scale, dy / scale, { animate: !reducedMotion.matches, relative: true });
  };

  /**
   * Move the focus from the last button to the first and back.
   */
  const trapFocus = (event) => {
    const buttons = [...dialog.querySelectorAll('button')].filter((button) =>
      button.checkVisibility({ visibilityProperty: true }),
    );
    const first = buttons[0];
    const last = buttons.at(-1);
    const active = document.activeElement;

    if (event.shiftKey && (active === first || !buttons.includes(active))) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && active === last) {
      event.preventDefault();
      first.focus();
    }
  };

  /**
   * Pan the zoomed image with the arrow keys.
   */
  const onKeydown = (event) => {
    if (event.key === 'Tab') {
      trapFocus(event);
      return;
    }

    const direction = PAN_KEYS[event.key];
    if (!direction || !panzoom || event.altKey || event.ctrlKey || event.metaKey) return;

    const scale = panzoom.getScale();
    if (scale <= MIN_SCALE + SCALE_TOLERANCE) {
      // Change the gallery image with the left and right arrows at 1×.
      const step = -direction[0];
      if (!step || !triggers[current + step]) return;

      event.preventDefault();
      slideToImage(step);
      return;
    }

    event.preventDefault();
    stopMomentum();
    panzoom.pan((direction[0] * PAN_STEP) / scale, (direction[1] * PAN_STEP) / scale, {
      animate: !reducedMotion.matches,
      relative: true,
    });
  };

  /**
   * Show the image of a trigger and reset the zoom.
   */
  const showImage = (index) => {
    current = index;
    const trigger = triggers[current];
    const { width, height, alt, caption: text, credit } = trigger.dataset;

    image.width = Number(width);
    image.height = Number(height);
    image.alt = alt ?? '';
    image.style.opacity = '0';
    fitImage();
    setLoading(true);
    image.src = trigger.href;

    const parts = [text, credit && `${Drupal.t('Photo', {}, { context: 'Image photographer' })}: ${credit}`].filter(
      Boolean,
    );
    caption.textContent = parts.join(' ');
    // Hide the info button when there is no caption or photographer.
    infoButton.hidden = !parts.length;
    if (!parts.length) {
      info.hidden = true;
      infoButton.setAttribute('aria-expanded', 'false');
    }

    counter.textContent = `${current + 1} / ${triggers.length}`;
    previousButton.setAttribute('aria-disabled', String(current === 0));
    nextButton.setAttribute('aria-disabled', String(current === triggers.length - 1));

    announcer.textContent = '';
    stopMomentum();
    panzoom.reset({ animate: false });
    updateControls();
  };

  /**
   * Show the previous or next image and announce its position.
   */
  const navigate = (step) => {
    showImage(current + step);
    announcer.textContent = Drupal.t(
      'Image @current of @total',
      { '@current': current + 1, '@total': triggers.length },
      { context: 'Image viewer' },
    );
  };

  /**
   * Hide or show the bars and move focus to the button that reverts it.
   */
  const setControlsHidden = (hidden) => {
    dialog.classList.toggle('image-viewer__dialog--controls-hidden', hidden);
    (hidden ? showControlsButton : hideControlsButton).focus();
  };

  /**
   * Clean up the image viewer and return focus.
   */
  const onClose = () => {
    stopMomentum();
    clearTimeout(zooming);
    zooming = null;
    panzoom?.reset({ animate: false });
    panzoom?.destroy();
    panzoom = null;
    dragging = false;
    touches.clear();
    pinchStart = null;
    swipe = null;
    for (const animation of image.getAnimations()) {
      animation.finish();
    }
    image.style.removeProperty('translate');
    image.removeAttribute('src');
    fitImage();
    setLoading(false);
    document.documentElement.style.removeProperty('overflow');
    opener?.focus();
  };

  /**
   * Create the image viewer dialog.
   */
  const createDialog = () => {
    dialog = document.createElement('dialog');
    dialog.className = 'image-viewer__dialog';
    dialog.tabIndex = -1;
    dialog.setAttribute('aria-label', Drupal.t('Enlarged image', {}, { context: 'Image viewer' }));
    dialog.innerHTML = `
      <div class="image-viewer__stage">
        <img class="image-viewer__image" alt="" tabindex="-1">
        <div class="image-viewer__status" role="status"></div>
      </div>
      <button type="button" class="image-viewer__button image-viewer__button--close">
        <span class="image-viewer__button-label">${Drupal.t('Close', {}, { context: 'Image viewer' })}</span>
      </button>
      <div class="visually-hidden" role="status"></div>
      <div class="image-viewer__info" id="image-viewer-info" hidden>
        <p class="image-viewer__caption"></p>
      </div>
      <div class="image-viewer__bar image-viewer__bar--bottom">
        <button type="button" class="image-viewer__button image-viewer__button--info" aria-expanded="false" aria-controls="image-viewer-info">
          <span class="visually-hidden">${Drupal.t('Image information', {}, { context: 'Image viewer' })}</span>
        </button>
        <div class="image-viewer__navigation">
          <button type="button" class="image-viewer__button image-viewer__button--previous">
            <span class="visually-hidden">${Drupal.t('Previous image', {}, { context: 'Image viewer' })}</span>
          </button>
          <span class="image-viewer__counter"></span>
          <button type="button" class="image-viewer__button image-viewer__button--next">
            <span class="visually-hidden">${Drupal.t('Next image', {}, { context: 'Image viewer' })}</span>
          </button>
        </div>
      </div>
      <div class="image-viewer__bar image-viewer__bar--top">
        <button type="button" class="image-viewer__button image-viewer__button--hide-controls">
          <span class="image-viewer__button-label">${Drupal.t('Hide controls', {}, { context: 'Image viewer' })}</span>
        </button>
        <button type="button" class="image-viewer__button image-viewer__button--zoom-out">
          <span class="visually-hidden">${Drupal.t('Zoom out', {}, { context: 'Image viewer' })}</span>
        </button>
        <span class="image-viewer__level"></span>
        <button type="button" class="image-viewer__button image-viewer__button--zoom-in">
          <span class="visually-hidden">${Drupal.t('Zoom in', {}, { context: 'Image viewer' })}</span>
        </button>
      </div>
      <button type="button" class="image-viewer__button image-viewer__button--show-controls">
        <span class="image-viewer__button-label">${Drupal.t('Show controls', {}, { context: 'Image viewer' })}</span>
      </button>
    `;

    stage = dialog.querySelector('.image-viewer__stage');
    image = dialog.querySelector('.image-viewer__image');
    caption = dialog.querySelector('.image-viewer__caption');
    info = dialog.querySelector('.image-viewer__info');
    infoButton = dialog.querySelector('.image-viewer__button--info');
    bottomBar = dialog.querySelector('.image-viewer__bar--bottom');
    status = dialog.querySelector('.image-viewer__status');
    announcer = dialog.querySelector('.visually-hidden[role="status"]');
    level = dialog.querySelector('.image-viewer__level');
    zoomInButton = dialog.querySelector('.image-viewer__button--zoom-in');
    zoomOutButton = dialog.querySelector('.image-viewer__button--zoom-out');
    hideControlsButton = dialog.querySelector('.image-viewer__button--hide-controls');
    showControlsButton = dialog.querySelector('.image-viewer__button--show-controls');
    navigation = dialog.querySelector('.image-viewer__navigation');
    counter = dialog.querySelector('.image-viewer__counter');
    previousButton = dialog.querySelector('.image-viewer__button--previous');
    nextButton = dialog.querySelector('.image-viewer__button--next');

    zoomInButton.addEventListener('click', () => {
      if (isDisabled(zoomInButton)) return;
      zoomToLevel(Math.floor(toLevel(panzoom.getScale()) + SCALE_TOLERANCE) + 1);
    });

    zoomOutButton.addEventListener('click', () => {
      if (isDisabled(zoomOutButton)) return;
      zoomToLevel(Math.ceil(toLevel(panzoom.getScale()) - SCALE_TOLERANCE) - 1);
    });

    infoButton.addEventListener('click', () => {
      const expanded = infoButton.getAttribute('aria-expanded') !== 'true';
      infoButton.setAttribute('aria-expanded', String(expanded));
      info.hidden = !expanded;
    });

    previousButton.addEventListener('click', () => {
      if (isDisabled(previousButton)) return;
      slideToImage(-1);
    });

    nextButton.addEventListener('click', () => {
      if (isDisabled(nextButton)) return;
      slideToImage(1);
    });

    hideControlsButton.addEventListener('click', () => setControlsHidden(true));
    showControlsButton.addEventListener('click', () => setControlsHidden(false));
    dialog.querySelector('.image-viewer__button--close').addEventListener('click', () => dialog.close());
    stage.addEventListener('wheel', onWheel, { passive: false });
    stage.addEventListener('pointerdown', (event) => {
      pointerStart = { x: event.clientX, y: event.clientY };
    });
    stage.addEventListener('pointerdown', onTouchStart);
    stage.addEventListener('pointermove', onTouchMove);
    stage.addEventListener('pointerup', onTouchEnd);
    stage.addEventListener('pointercancel', onTouchEnd);
    stage.addEventListener('click', onStageClick);
    image.addEventListener('panzoomchange', updateControls);
    // Animate only corrections that follow a button or key press.
    image.addEventListener('panzoomchange', (event) => constrainPan(!event.detail.originalEvent));
    image.addEventListener('panzoomstart', () => {
      dragging = true;
      momentumInterrupted = momentumFrame !== null;
      stopMomentum();
      panSamples = [];
      if (touches.size <= 1) pinched = false;
    });
    image.addEventListener('panzoomchange', ({ detail }) => {
      if (!dragging) return;
      panSamples.push({ x: detail.x, y: detail.y, time: performance.now() });
      panSamples = panSamples.slice(-10);
    });
    image.addEventListener('panzoomend', onDragEnd);
    window.addEventListener('resize', () => {
      centerImage();
      constrainPan(false);
    });
    image.addEventListener('load', onImageLoad);
    image.addEventListener('error', onImageError);
    dialog.addEventListener('keydown', onKeydown);
    dialog.addEventListener('close', onClose);

    document.body.append(dialog);
  };

  /**
   * Open the image viewer at a trigger of a list of triggers.
   */
  const open = (list, index) => {
    if (!dialog) createDialog();

    triggers = list;
    opener = triggers[index];
    // Hide the bottom bar when there is no caption, photographer or navigation.
    bottomBar.hidden = triggers.length < 2 && triggers.every(({ dataset }) => !dataset.caption && !dataset.credit);
    navigation.hidden = triggers.length < 2;
    info.hidden = true;
    infoButton.setAttribute('aria-expanded', 'false');
    dialog.classList.remove('image-viewer__dialog--controls-hidden');

    document.documentElement.style.overflow = 'hidden';
    dialog.showModal();

    panzoom = Panzoom(image, {
      canvas: true,
      cursor: '',
      maxScale: MAX_SCALE,
      minScale: MIN_SCALE,
      panOnlyWhenZoomed: true,
      setTransform,
    });
    showImage(index);
    // Focus the image when it has a text alternative.
    (image.alt ? image : dialog).focus();
  };

  Drupal.behaviors.imageViewer = {
    attach(context) {
      once('image-viewer', '.image-viewer__trigger', context).forEach((trigger) => {
        trigger.addEventListener('click', (event) => {
          event.preventDefault();
          // Browse the images of the same gallery.
          const gallery = trigger.closest('.image-gallery');
          const list = gallery ? [...gallery.querySelectorAll('.image-viewer__trigger')] : [trigger];
          open(list, list.indexOf(trigger));
        });
      });
    },
  };
})(Drupal, once);

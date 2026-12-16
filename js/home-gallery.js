(function () {
  'use strict';
  var gallery = document.querySelector('[data-home-gallery]');
  if (!gallery) return;
  var track = gallery.querySelector('.hero-gallery-track');
  var slides = Array.from(track.children);
  var images = slides.map(function (slide) { return slide.querySelector('img'); });
  var controls = gallery.querySelector('.hero-gallery-controls');
  var counter = gallery.querySelector('.hero-gallery-count');
  var dots = Array.from(gallery.querySelectorAll('[data-slide]'));
  var play = gallery.querySelector('[data-gallery-play]');
  var motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  var index = 0;
  var running = !motion.matches;
  var hovered = false;
  var focused = false;
  var visible = !('IntersectionObserver' in window);
  var timer = 0;
  var scrollTimer = 0;

  images.forEach(function (img) {
    var webp = img.previousElementSibling;
    function useJpeg() { webp.remove(); }
    img.addEventListener('error', useJpeg, { once: true });
    if (img.currentSrc && img.complete && !img.naturalWidth) useJpeg();
  });

  function preload(i) {
    if (images[i]) images[i].loading = 'eager';
  }

  function scrollToSlide(i, smooth) {
    var left = slides[i].offsetLeft;
    if (typeof track.scrollTo === 'function') {
      track.scrollTo({ left: left, behavior: smooth ? 'smooth' : 'auto' });
    } else {
      track.scrollLeft = left;
    }
  }

  function display(i) {
    index = i;
    preload(i);
    preload((i + 1) % slides.length);
    counter.textContent = String(i + 1).padStart(2, '0') + ' / ' + String(slides.length).padStart(2, '0');
    slides.forEach(function (slide, position) {
      slide.setAttribute('aria-hidden', position === i ? 'false' : 'true');
    });
    dots.forEach(function (dot, position) {
      if (position === i) dot.setAttribute('aria-current', 'true');
      else dot.removeAttribute('aria-current');
    });
  }

  function go(i) {
    var wraps = i < 0 || i >= slides.length;
    i = (i + slides.length) % slides.length;
    var skips = Math.abs(i - index) > 1;
    display(i);
    scrollToSlide(i, !wraps && !skips && !motion.matches);
    schedule();
  }

  function schedule() {
    window.clearTimeout(timer);
    if (!running || hovered || focused || !visible || document.hidden) return;
    timer = window.setTimeout(function () {
      var next = images[(index + 1) % images.length];
      if (next.complete && next.naturalWidth) go(index + 1);
      else schedule();
    }, 6500);
  }

  function setRunning(value) {
    running = value;
    play.setAttribute('aria-label', running ? 'Остановить автолистание' : 'Запустить автолистание');
    play.dataset.playing = running ? 'true' : 'false';
    schedule();
  }

  gallery.addEventListener('mouseenter', function () { hovered = true; schedule(); });
  gallery.addEventListener('mouseleave', function () { hovered = false; schedule(); });
  gallery.addEventListener('focusin', function () { focused = true; schedule(); });
  gallery.addEventListener('focusout', function (event) {
    focused = gallery.contains(event.relatedTarget);
    schedule();
  });

  gallery.addEventListener('keydown', function (event) {
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    setRunning(false);
    go(index + (event.key === 'ArrowRight' ? 1 : -1));
  });
  gallery.querySelector('[data-gallery-prev]').addEventListener('click', function () {
    setRunning(false);
    go(index - 1);
  });
  gallery.querySelector('[data-gallery-next]').addEventListener('click', function () {
    setRunning(false);
    go(index + 1);
  });
  dots.forEach(function (dot) {
    dot.addEventListener('click', function () {
      setRunning(false);
      go(Number(dot.dataset.slide));
    });
  });
  play.addEventListener('click', function () {
    if (!running) { hovered = false; focused = false; }
    setRunning(!running);
  });

  track.addEventListener('touchstart', function () {
    setRunning(false);
    preload(index - 1);
    preload(index + 1);
  }, { passive: true });
  track.addEventListener('scroll', function () {
    window.clearTimeout(scrollTimer);
    scrollTimer = window.setTimeout(function () {
      var nearest = Math.round(track.scrollLeft / track.clientWidth);
      if (nearest >= 0 && nearest < slides.length && nearest !== index) display(nearest);
    }, 140);
  }, { passive: true });

  window.addEventListener('resize', function () {
    scrollToSlide(index, false);
  });
  document.addEventListener('visibilitychange', schedule);
  function updateMotion(event) {
    if (event.matches) setRunning(false);
  }
  if (motion.addEventListener) motion.addEventListener('change', updateMotion);
  else motion.addListener(updateMotion);

  gallery.dataset.ready = 'true';
  controls.hidden = false;
  display(0);
  setRunning(running);
  if ('IntersectionObserver' in window) {
    var observer = new IntersectionObserver(function (entries) {
      visible = entries[0].isIntersecting;
      schedule();
    }, { threshold: 0.2 });
    observer.observe(gallery);
  }
})();

(() => {
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const root = document.documentElement;
  const header = document.querySelector('.site-header');

  if (header && !reduceMotion) {
    const syncHeader = () => header.classList.toggle('is-scrolled', window.scrollY > 8);
    syncHeader();
    window.addEventListener('scroll', syncHeader, {passive: true});
  }

  document.querySelectorAll('.recipe-card__media img').forEach((image) => {
    if (image.complete) {
      image.classList.add('is-loaded');
      return;
    }
    image.addEventListener('load', () => image.classList.add('is-loaded'), {once: true});
    image.addEventListener('error', () => image.classList.add('is-loaded'), {once: true});
  });

  if (reduceMotion) return;

  root.classList.add('fartura-motion');

  const selectors = [
    '.page-header',
    '.hero-discovery',
    '.discovery-section',
    '.discovery-actions',
    '.recipe-card',
    '.recipe-header',
    '.form-card',
    '.dashboard-card',
    '.personal-summary-card',
    '.personal-collection-card',
    '.profile-action',
    '.empty-state'
  ];

  const elements = [...document.querySelectorAll(selectors.join(','))];
  elements.forEach((element, index) => {
    element.classList.add('reveal-on-scroll');
    element.style.setProperty('--reveal-delay', String(Math.min(index * 45, 320)) + 'ms');
  });

  if (!('IntersectionObserver' in window)) {
    elements.forEach((element) => element.classList.add('is-visible'));
    return;
  }

  const observer = new IntersectionObserver((entries, currentObserver) => {
    entries.forEach((entry) => {
      if (!entry.isIntersecting) return;
      entry.target.classList.add('is-visible');
      currentObserver.unobserve(entry.target);
    });
  }, {
    threshold: 0.08,
    rootMargin: '0px 0px -8% 0px'
  });

  elements.forEach((element) => observer.observe(element));
})();

(() => {
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (reduceMotion) return;

  document.documentElement.classList.add('fartura-motion');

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

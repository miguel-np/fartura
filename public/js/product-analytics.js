(() => {
  const endpoint = '/api/analytics/events';
  const schemaVersion = 1;

  const readProperties = (element) => {
    const dataset = element.dataset;
    const properties = {};

    if (dataset.analyticsRecipeId) properties.recipe_id = dataset.analyticsRecipeId;
    if (dataset.analyticsCollectionId) properties.collection_id = dataset.analyticsCollectionId;
    if (dataset.analyticsSurface) properties.surface = dataset.analyticsSurface;
    if (dataset.analyticsLocale) properties.locale = dataset.analyticsLocale;
    if (dataset.analyticsRank) properties.rank = Number(dataset.analyticsRank);
    if (dataset.analyticsResultCount) properties.result_count = Number(dataset.analyticsResultCount);
    if (dataset.analyticsStepNumber) properties.step_number = Number(dataset.analyticsStepNumber);

    return properties;
  };

  const send = (eventName, properties) => {
    if (!eventName || typeof window.fetch !== 'function') return;

    const body = JSON.stringify({
      event: eventName,
      schema_version: schemaVersion,
      properties: properties || {},
    });

    try {
      const blob = new Blob([body], { type: 'application/json' });
      if (navigator.sendBeacon && navigator.sendBeacon(endpoint, blob)) return;
    } catch (error) {
      // Fall through to keepalive fetch.
    }

    void window.fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body,
      keepalive: true,
    }).catch(() => {});
  };

  window.FarturaAnalytics = {
    track: send,
  };

  const trackElement = (element, eventAttribute) => {
    if (!element) return;
    const eventName = element.dataset[eventAttribute];
    if (!eventName) return;
    send(eventName, readProperties(element));
  };

  document.querySelectorAll('[data-analytics-event-on-load]').forEach((element) => {
    if (element.dataset.analyticsLoaded === 'true') return;
    element.dataset.analyticsLoaded = 'true';
    trackElement(element, 'analyticsEventOnLoad');
  });

  document.querySelectorAll('form[data-analytics-submit-event]').forEach((form) => {
    form.addEventListener('submit', () => {
      send(form.dataset.analyticsSubmitEvent, readProperties(form));
    });
  });

  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target.closest('[data-analytics-event]') : null;
    if (!target) return;
    trackElement(target, 'analyticsEvent');
  });

  const impressionElements = document.querySelectorAll('[data-analytics-impression]');
  if (typeof window.IntersectionObserver === 'function') {
    const observer = new IntersectionObserver((entries, instance) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting || entry.target.dataset.analyticsImpressionSent === 'true') return;
        entry.target.dataset.analyticsImpressionSent = 'true';
        trackElement(entry.target, 'analyticsImpression');
        instance.unobserve(entry.target);
      });
    }, { threshold: 0.4 });

    impressionElements.forEach((element) => observer.observe(element));
  } else {
    impressionElements.forEach((element) => trackElement(element, 'analyticsImpression'));
  }

  document.querySelectorAll('[data-analytics-exit-event]').forEach((element) => {
    window.addEventListener('pagehide', () => {
      if (element.dataset.analyticsExitSent === 'true') return;
      element.dataset.analyticsExitSent = 'true';
      trackElement(element, 'analyticsExitEvent');
    }, { once: true });
  });
})();

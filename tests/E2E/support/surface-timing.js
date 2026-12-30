const observedPages = new WeakSet();

async function installSurfaceTiming(page) {
  if (observedPages.has(page)) return;
  await page.addInitScript(() => {
    const supported = PerformanceObserver.supportedEntryTypes || [];
    const metrics = {
      lcpMs: null,
      observedCls: supported.includes('layout-shift') ? 0 : null,
    };
    let windowStart = -Infinity;
    let lastShift = -Infinity;
    let windowValue = 0;
    const observers = [];

    function handleLcp(entries) {
      for (const entry of entries) metrics.lcpMs = entry.startTime;
    }
    function handleShifts(entries) {
      for (const entry of entries) {
        if (entry.hadRecentInput) continue;
        if (entry.startTime - lastShift >= 1000 || entry.startTime - windowStart >= 5000) {
          windowStart = entry.startTime;
          windowValue = 0;
        }
        windowValue += entry.value;
        lastShift = entry.startTime;
        metrics.observedCls = Math.max(metrics.observedCls, windowValue);
      }
    }
    function observe(type, handle) {
      if (!supported.includes(type)) return;
      const observer = new PerformanceObserver((list) => handle(list.getEntries()));
      observer.observe({ type, buffered: true });
      observers.push({ observer, handle });
    }
    observe('largest-contentful-paint', handleLcp);
    observe('layout-shift', handleShifts);

    // Keep only numeric lab evidence, never the entry names, DOM elements or URLs.
    window.__farturaSurfaceTiming = () => {
      for (const { observer, handle } of observers) handle(observer.takeRecords());
      return { ...metrics };
    };
  });
  observedPages.add(page);
}

async function readSurfaceTiming(page) {
  return page.evaluate(() => {
    const nav = performance.getEntriesByType('navigation')[0];
    const resources = performance.getEntriesByType('resource');
    const fcp = performance.getEntriesByName('first-contentful-paint', 'paint')[0];
    const observed = window.__farturaSurfaceTiming?.() || {};
    const ms = (value) => Number.isFinite(value) && value >= 0 ? Math.round(value * 10) / 10 : null;
    return {
      navigationTtfbMs: ms(nav?.responseStart),
      domContentLoadedMs: ms(nav?.domContentLoadedEventEnd),
      loadMs: ms(nav?.loadEventEnd),
      fcpMs: ms(fcp?.startTime),
      lcpMs: ms(observed.lcpMs),
      observedCls: Number.isFinite(observed.observedCls) ? Math.round(observed.observedCls * 10000) / 10000 : null,
      documentTransferBytes: nav?.transferSize ?? null,
      resourceCount: resources.length,
      resourceTransferBytes: resources.reduce((sum, entry) => sum + entry.transferSize, 0),
      zeroTransferResources: resources.filter((entry) => entry.transferSize === 0).length,
    };
  });
}

module.exports = { installSurfaceTiming, readSurfaceTiming };

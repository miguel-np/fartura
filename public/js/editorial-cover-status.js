(() => {
  const status = document.querySelector('[data-cover-poll-url]');
  if (!status) return;
  const { coverPollUrl, coverPendingId } = status.dataset;
  if (!coverPollUrl || !coverPendingId) return;

  // Manual refresh remains available; never reload, submit, or replace a user's form.
  let attempts = 0;
  const check = async () => {
    if (document.visibilityState === 'hidden') {
      window.setTimeout(check, 5000);
      return;
    }
    if (++attempts > 30) return;

    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch(coverPollUrl, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
        signal: controller.signal,
      });
      if (!response.ok) throw new Error('Status unavailable');
      const payload = await response.json();
      if (payload.pendingId !== coverPendingId) {
        status.textContent = status.dataset.coverChangedLabel;
        return;
      }

      const labels = {
        pending: status.dataset.coverPendingLabel,
        processing: status.dataset.coverProcessingLabel,
        ready: status.dataset.coverReadyLabel,
        failed: status.dataset.coverFailedLabel,
      };
      if (!Object.hasOwn(labels, payload.status)) throw new Error('Unknown status');
      const next = labels[payload.status];
      if (status.textContent !== next) status.textContent = next;
      if (payload.status === 'ready' || payload.status === 'failed') return;
      window.setTimeout(check, 3000);
    } catch {
      status.textContent = status.dataset.coverUnavailableLabel;
    } finally {
      clearTimeout(timeout);
    }
  };
  window.setTimeout(check, 3000);
})();

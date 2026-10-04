(() => {
  const updateLabel = (button) => {
    const copiedLabel = button.dataset.shareCopiedLabel;
    if (!copiedLabel) return;
    const original = button.textContent;
    button.textContent = copiedLabel;
    window.setTimeout(() => { button.textContent = original; }, 2200);
  };

  const copyFallback = async (button) => {
    const url = button.dataset.shareUrl || window.location.href;
    if (!navigator.clipboard?.writeText) return false;
    await navigator.clipboard.writeText(url);
    updateLabel(button);
    return true;
  };

  document.querySelectorAll('[data-share-recipe]').forEach((button) => {
    button.addEventListener('click', async () => {
      const url = button.dataset.shareUrl || window.location.href;
      const title = button.dataset.shareTitle || document.title;
      try {
        if (navigator.share) {
          await navigator.share({ title, url });
          return;
        }
        await copyFallback(button);
      } catch (error) {
        if (error && error.name === 'AbortError') return;
      }
    });
  });
})();

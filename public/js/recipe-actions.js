document.querySelectorAll('[data-share-recipe]').forEach((button) => {
  if (!navigator.share) {
    button.hidden = true;
    return;
  }

  button.addEventListener('click', async () => {
    try {
      await navigator.share({
        title: button.dataset.shareTitle || document.title,
        url: button.dataset.shareUrl || window.location.href,
      });
    } catch (error) {
      if (error && error.name === 'AbortError') return;
    }
  });
});

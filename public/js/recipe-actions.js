(() => {
  const copyText = async (text) => {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      await navigator.clipboard.writeText(text);
      return;
    }

    const helper = document.createElement('textarea');
    helper.value = text;
    helper.setAttribute('readonly', '');
    helper.className = 'visually-hidden';
    document.body.appendChild(helper);
    helper.select();

    const copied = document.execCommand('copy');
    helper.remove();

    if (!copied) {
      throw new Error('Clipboard unavailable');
    }
  };

  document.querySelectorAll('[data-share-recipe]').forEach((button) => {
    const status = document.querySelector('[data-share-status]');
    const url = button.dataset.shareUrl || window.location.href;

    const announce = (message) => {
      if (!status) return;
      status.textContent = message || '';
      status.hidden = !message;
    };

    const fallbackToClipboard = async () => {
      await copyText(url);
      announce(button.dataset.shareCopiedLabel || 'Enlace copiado');
    };

    button.addEventListener('click', async () => {
      try {
        if (navigator.share) {
          try {
            await navigator.share({
              title: button.dataset.shareTitle || document.title,
              url,
            });
            announce(button.dataset.shareSharedLabel || 'Receta compartida.');
            return;
          } catch (error) {
            if (error && error.name === 'AbortError') {
              announce('');
              return;
            }
          }
        }

        await fallbackToClipboard();
      } catch (error) {
        announce(button.dataset.shareErrorLabel || 'No se ha podido compartir ni copiar el enlace.');
      }
    });
  });
})();

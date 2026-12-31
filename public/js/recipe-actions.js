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
      announce(button.dataset.shareCopiedLabel || '');
    };

    button.addEventListener('click', async () => {
      announce('');
      try {
        if (navigator.share) {
          try {
            await navigator.share({
              title: button.dataset.shareTitle || document.title,
              url,
            });
            announce(button.dataset.shareSharedLabel || '');
            window.FarturaAnalytics?.track('recipe_shared', {
              recipe_id: button.dataset.analyticsRecipeId,
              locale: button.dataset.analyticsLocale || document.documentElement.lang || 'es',
            });
            return;
          } catch (error) {
            if (error && error.name === 'AbortError') {
              announce('');
              return;
            }
          }
        }

        await fallbackToClipboard();
        window.FarturaAnalytics?.track('recipe_shared', {
          recipe_id: button.dataset.analyticsRecipeId,
          locale: button.dataset.analyticsLocale || document.documentElement.lang || 'es',
        });
      } catch (error) {
        announce(button.dataset.shareErrorLabel || '');
      }
    });
  });

  const page = document.querySelector('.recipe-page');
  if (!page) return;

  const analyticsRecipeId = page.dataset.analyticsRecipeId;
  const analyticsLocale = page.dataset.analyticsLocale || document.documentElement.lang || 'es';
  const trackCookingEvent = (eventName, stepNumber = null) => {
    if (!analyticsRecipeId) return;
    const properties = {
      recipe_id: analyticsRecipeId,
      locale: analyticsLocale,
    };
    if (null !== stepNumber) properties.step_number = stepNumber;
    window.FarturaAnalytics?.track(eventName, properties);
  };

  const cookingMode = page.querySelector('[data-cooking-mode]');
  const steps = [...page.querySelectorAll('[data-recipe-step]')];
  const currentStep = page.querySelector('[data-cooking-current-step]');
  const progressBar = page.querySelector('[data-progress-bar]');
  const progressLabel = page.querySelector('[data-progress-label]');
  const modalProgressBar = page.querySelector('[data-cooking-modal-progress-bar]');
  const modalProgressLabel = page.querySelector('[data-cooking-modal-progress]');
  const prevButton = page.querySelector('[data-cooking-prev]');
  const nextButton = page.querySelector('[data-cooking-next]');
  const storageKey = `fartura:recipe-position:${window.location.pathname}`;
  const readStoredStep = () => {
    try {
      const stored = Number.parseInt(window.localStorage.getItem(storageKey) || '1', 10);
      return Number.isSafeInteger(stored) ? stored : 1;
    } catch {
      return 1;
    }
  };
  const persistStep = (step) => {
    try {
      window.localStorage.setItem(storageKey, String(step));
    } catch {
      // Cooking remains usable when the browser cannot persist progress.
    }
  };
  let activeStep = readStoredStep();

  const completed = new Set();
  const mark = page.querySelector('[data-cooking-step]');
  const renderMark = () => {
    const done = completed.has(activeStep);
    mark.setAttribute('aria-pressed', String(done));
    mark.textContent = done ? '✓ ' + page.dataset.cookingUnmarkLabel : page.dataset.cookingMarkLabel;
  };

  const renderStep = (savePosition = true) => {
    if (!steps.length || !currentStep) return;
    activeStep = Math.min(Math.max(activeStep, 1), steps.length);
    const source = steps[activeStep - 1];
    currentStep.replaceChildren(source.querySelector('div').cloneNode(true));
    renderMark();
    steps.forEach((step, index) => {
      step.classList.toggle('is-current', index + 1 === activeStep);
      step.setAttribute('aria-current', index + 1 === activeStep ? 'step' : 'false');
    });
    if (progressBar) progressBar.value = activeStep;
    if (progressLabel) {
      progressLabel.textContent = progressLabel.dataset.template
        ? progressLabel.dataset.template.replace('%current%', activeStep).replace('%total%', steps.length)
        : `${activeStep} / ${steps.length}`;
    }
    if (modalProgressBar) modalProgressBar.value = activeStep;
    if (modalProgressLabel) {
      const template = progressLabel?.dataset.template || '%current% / %total%';
      modalProgressLabel.textContent = template.replace('%current%', activeStep).replace('%total%', steps.length);
    }
    if (prevButton) prevButton.disabled = activeStep === 1;
    if (nextButton) nextButton.textContent = activeStep === steps.length ? nextButton.dataset.finishLabel : nextButton.dataset.nextLabel || '';
    if (savePosition) persistStep(activeStep);
  };

  // The dialog keeps its DOM between openings. Prepare it once without writing storage.
  renderStep(false);

  const ingredientList = page.querySelector('[data-recipe-servings]');
  const modalIngredients = cookingMode?.querySelector('[data-cooking-ingredients]');
  const ingredientDetails = modalIngredients?.closest('details');
  const syncIngredients = () => {
    if (!ingredientDetails?.open) return;
    modalIngredients.replaceChildren(...Array.from(ingredientList.children, (item) => item.cloneNode(true)));
  };
  ingredientDetails?.addEventListener('toggle', syncIngredients);

  const openCookingMode = () => {
    if (!cookingMode) return;
    syncIngredients();
    document.body.classList.add('is-cooking', 'cooking-mode');
    cookingMode.showModal();
    if (analyticsRecipeId) {
      // Keep beacon serialization and dispatch out of the dialog's first paint.
      window.requestAnimationFrame(() => window.setTimeout(() => trackCookingEvent('cooking_mode_started'), 0));
    }
  };

  cookingMode?.addEventListener('close', () => {
    document.body.classList.remove('is-cooking', 'cooking-mode');
    page.querySelector('[data-cooking-mode-open]')?.focus();
  });
  page.querySelector('[data-cooking-mode-open]')?.addEventListener('click', openCookingMode);
  page.querySelector('[data-cooking-mode-close]')?.addEventListener('click', () => cookingMode.close());
  mark?.addEventListener('click', () => {
    if (!completed.delete(activeStep)) {
      completed.add(activeStep);
      trackCookingEvent('cooking_step_completed', activeStep);
    }
    renderMark();
  });

  const changeStep = (offset) => {
    const next = activeStep + offset;
    if (next < 1 || next > steps.length) return;
    activeStep = next;
    renderStep();
    const stepTop = currentStep.getBoundingClientRect().top;
    const dialog = cookingMode.getBoundingClientRect();
    if (stepTop < dialog.top || stepTop >= dialog.bottom) {
      currentStep.scrollIntoView({ block: 'start' });
    }
  };

  prevButton?.addEventListener('click', () => changeStep(-1));
  nextButton?.addEventListener('click', () => {
    if (activeStep === steps.length) {
      if (!completed.has(activeStep)) trackCookingEvent('cooking_step_completed', activeStep);
      completed.clear();
      activeStep = 1;
      renderStep();
      cookingMode.close();
    } else {
      changeStep(1);
    }
  });
  document.addEventListener('keydown', (event) => {
    if (!cookingMode?.open) return;
    if (event.key === 'ArrowLeft') {
      changeStep(-1);
    }
    if (event.key === 'ArrowRight') {
      changeStep(1);
    }
  });

  const servingsOutput = page.querySelector('[data-servings-output]');
  const decreaseServings = page.querySelector('[data-servings-decrease]');
  const increaseServings = page.querySelector('[data-servings-increase]');
  const quantities = [...page.querySelectorAll('[data-ingredient-quantity]')];
  const baseServings = Number.parseInt(ingredientList?.dataset.recipeServings || '', 10);

  if (ingredientList && servingsOutput && Number.isFinite(baseServings) && baseServings > 0 && quantities.length) {
    const standardQuantity = new Intl.NumberFormat(analyticsLocale, { maximumFractionDigits: 3 });
    const smallQuantity = new Intl.NumberFormat(analyticsLocale, { maximumSignificantDigits: 6 });
    let servings = baseServings;
    const updateServings = () => {
      servingsOutput.textContent = String(servings);
      const yieldLabel = page.querySelector('[itemprop="recipeYield"]');
      if (yieldLabel) yieldLabel.textContent = String(servings);
      quantities.forEach((quantity) => {
        const base = Number.parseFloat(quantity.dataset.ingredientQuantity || '');
        if (Number.isFinite(base)) {
          const scaled = (base * servings) / baseServings;
          quantity.textContent = (scaled < 1 ? smallQuantity : standardQuantity).format(scaled);
        }
      });
      decreaseServings.disabled = servings <= 1;
    };
    decreaseServings?.addEventListener('click', () => {
      if (servings > 1) {
        servings -= 1;
        updateServings();
      }
    });
    increaseServings?.addEventListener('click', () => {
      servings += 1;
      updateServings();
    });
    updateServings();
  } else {
    decreaseServings?.setAttribute('disabled', 'disabled');
    increaseServings?.setAttribute('disabled', 'disabled');
  }
})();
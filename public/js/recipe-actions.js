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

  const renderStep = () => {
    if (!steps.length || !currentStep) return;
    activeStep = Math.min(Math.max(activeStep, 1), steps.length);
    const source = steps[activeStep - 1];
    currentStep.replaceChildren(source.cloneNode(true));
    currentStep.setAttribute('aria-pressed', 'false');
    currentStep.classList.remove('is-complete');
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
    if (nextButton) nextButton.textContent = activeStep === steps.length ? '✓' : nextButton.dataset.nextLabel || '';
    persistStep(activeStep);
  };

  const openCookingMode = () => {
    if (!cookingMode) return;
    cookingMode.hidden = false;
    document.body.classList.add('is-cooking', 'cooking-mode');
    trackCookingEvent('cooking_mode_started');
    renderStep();
    cookingMode.querySelector('[data-cooking-mode-close]')?.focus();
  };

  const closeCookingMode = () => {
    if (!cookingMode) return;
    cookingMode.hidden = true;
    document.body.classList.remove('is-cooking', 'cooking-mode');
    page.querySelector('[data-cooking-mode-open]')?.focus();
  };

  page.querySelector('[data-cooking-mode-open]')?.addEventListener('click', openCookingMode);
  page.querySelector('[data-cooking-mode-close]')?.addEventListener('click', closeCookingMode);
  const toggleCurrentStep = () => {
    if (!currentStep) return;
    const pressed = currentStep.getAttribute('aria-pressed') === 'true';
    currentStep.setAttribute('aria-pressed', String(!pressed));
    currentStep.classList.toggle('is-complete', !pressed);
    if (!pressed) trackCookingEvent('cooking_step_completed', activeStep);
  };
  currentStep?.addEventListener('click', toggleCurrentStep);
  currentStep?.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      toggleCurrentStep();
    }
  });

  prevButton?.addEventListener('click', () => {
    activeStep -= 1;
    renderStep();
  });
  nextButton?.addEventListener('click', () => {
    if (activeStep < steps.length) {
      activeStep += 1;
      renderStep();
    }
  });
  document.addEventListener('keydown', (event) => {
    if (!cookingMode || cookingMode.hidden) return;
    if (event.key === 'Escape') closeCookingMode();
    if (event.key === 'ArrowLeft') {
      activeStep -= 1;
      renderStep();
    }
    if (event.key === 'ArrowRight') {
      activeStep += 1;
      renderStep();
    }
  });

  const ingredientList = page.querySelector('[data-recipe-servings]');
  const servingsOutput = page.querySelector('[data-servings-output]');
  const decreaseServings = page.querySelector('[data-servings-decrease]');
  const increaseServings = page.querySelector('[data-servings-increase]');
  const quantities = [...page.querySelectorAll('[data-ingredient-quantity]')];
  const baseServings = Number.parseInt(ingredientList?.dataset.recipeServings || '', 10);

  if (ingredientList && servingsOutput && Number.isFinite(baseServings) && baseServings > 0 && quantities.length) {
    let servings = baseServings;
    const updateServings = () => {
      servingsOutput.textContent = String(servings);
      quantities.forEach((quantity) => {
        const base = Number.parseFloat(quantity.dataset.ingredientQuantity || '');
        if (Number.isFinite(base)) {
          const scaled = (base * servings) / baseServings;
          quantity.textContent = Number.isInteger(scaled) ? String(scaled) : scaled.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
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
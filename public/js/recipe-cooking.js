(() => {
  const article = document.querySelector('[data-cooking-mode]');
  if (!article) return;

  const toggle = article.querySelector('[data-cooking-toggle]');
  const progress = article.querySelector('[data-cooking-progress]');
  const steps = Array.from(article.querySelectorAll('[data-cooking-step]'));
  if (!toggle || !progress || steps.length === 0) return;

  const enterLabel = article.dataset.cookingEnterLabel || toggle.textContent.trim();
  const exitLabel = article.dataset.cookingExitLabel || enterLabel;
  const progressTemplate = article.dataset.cookingProgressLabel || '%completed%/%total%';
  const stepLabel = article.dataset.cookingStepLabel || '';
  const markLabel = article.dataset.cookingMarkLabel || '';
  const unmarkLabel = article.dataset.cookingUnmarkLabel || '';

  const updateProgress = () => {
    const completed = steps.filter((step) => step.getAttribute('aria-pressed') === 'true').length;
    progress.textContent = progressTemplate
      .replace('%completed%', String(completed))
      .replace('%total%', String(steps.length));
  };

  const updateStep = (step, completed) => {
    step.setAttribute('aria-pressed', completed ? 'true' : 'false');
    const number = step.dataset.cookingStepNumber || '';
    const stepPrefix = stepLabel ? `${stepLabel} ${number}` : number;
    step.setAttribute(
      'aria-label',
      `${stepPrefix}. ${completed ? unmarkLabel : markLabel}.`,
    );
    updateProgress();
  };

  const analyticsLocale = article.dataset.analyticsLocale || document.documentElement.lang || 'es';
  const analyticsRecipeId = article.dataset.analyticsRecipeId;

  const setCookingMode = (enabled) => {
    document.body.classList.toggle('cooking-mode', enabled);
    toggle.setAttribute('aria-pressed', enabled ? 'true' : 'false');
    toggle.textContent = enabled ? exitLabel : enterLabel;
    progress.hidden = !enabled;
    updateProgress();

    if (enabled) {
      window.FarturaAnalytics?.track('cooking_mode_started', {
        recipe_id: analyticsRecipeId,
        locale: analyticsLocale,
      });
      window.scrollTo({ top: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
      toggle.focus();
    }
  };

  steps.forEach((step) => {
    const initialCompleted = step.getAttribute('aria-pressed') === 'true';
    updateStep(step, initialCompleted);

    step.addEventListener('click', () => {
      const completed = step.getAttribute('aria-pressed') !== 'true';
      updateStep(step, completed);
      if (completed) {
        window.FarturaAnalytics?.track('cooking_step_completed', {
          recipe_id: analyticsRecipeId,
          locale: analyticsLocale,
          step_number: Number(step.dataset.cookingStepNumber || 0),
        });
      }
    });

    step.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' && event.key !== ' ') return;
      event.preventDefault();
      updateStep(step, step.getAttribute('aria-pressed') !== 'true');
    });
  });

  toggle.addEventListener('click', () => {
    const enabled = toggle.getAttribute('aria-pressed') !== 'true';
    setCookingMode(enabled);
    if (!enabled) {
      window.FarturaAnalytics?.track('cooking_mode_exited', {
        recipe_id: analyticsRecipeId,
        locale: analyticsLocale,
      });
    }
  });

  progress.hidden = true;
  updateProgress();
})();

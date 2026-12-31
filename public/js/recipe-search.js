(() => {
  const MIN_QUERY_LENGTH = 2;
  const MAX_RESULTS = 6;

  const setExpanded = (input, expanded) => {
    input.setAttribute('aria-expanded', expanded ? 'true' : 'false');
  };

  const setBusy = (input, listbox, busy) => {
    input.setAttribute('aria-busy', busy ? 'true' : 'false');
    listbox.setAttribute('aria-busy', busy ? 'true' : 'false');
  };

  const setStatus = (status, message, loading = false) => {
    if (!status) return;
    status.classList.toggle('visually-hidden', loading);
    status.textContent = message || '';
    status.hidden = !message;
  };

  const closeSuggestions = (input, listbox, status) => {
    listbox.hidden = true;
    listbox.replaceChildren();
    input.removeAttribute('aria-activedescendant');
    setExpanded(input, false);
    setBusy(input, listbox, false);
    setStatus(status, '');
  };

  const createSuggestion = (result, index, input, template) => {
    const link = document.createElement('a');
    link.className = 'search-suggestion';
    link.id = 'search-option-' + input.id + '-' + index;
    link.href = template.replace('__SLUG__', encodeURIComponent(result.slug));
    const resultsUrl = new URL(input.form.action);
    resultsUrl.searchParams.set('q', input.value.trim());
    const recipeUrl = new URL(link.href);
    const interfaceLocale = input.closest('form')?.dataset.analyticsLocale || document.documentElement.lang || 'es';
    if (['es', 'gl'].includes(result.locale) && result.locale !== interfaceLocale) {
      recipeUrl.searchParams.set('content_locale', result.locale);
    }
    recipeUrl.searchParams.set('from', resultsUrl.pathname + resultsUrl.search);
    link.href = recipeUrl.href;
    link.setAttribute('role', 'option');
    link.setAttribute('aria-label', result.title);
    link.setAttribute('aria-selected', 'false');
    link.dataset.searchOptionIndex = String(index);
    link.dataset.analyticsEvent = 'autocomplete_selected';
    link.dataset.analyticsRecipeId = typeof result.recipe_id === 'string' ? result.recipe_id : '';
    link.dataset.analyticsSurface = 'search';
    link.dataset.analyticsLocale = interfaceLocale;
    link.dataset.analyticsRank = String(index + 1);
    const query = input.value.trim();
    const start = result.title.toLowerCase().indexOf(query.toLowerCase());
    if (start < 0) {
      link.textContent = result.title;
    } else {
      const match = document.createElement('mark');
      match.textContent = result.title.slice(start, start + query.length);
      link.append(result.title.slice(0, start), match, result.title.slice(start + query.length));
    }
    return link;
  };

  const setupSearch = (form) => {
    const input = form.querySelector('input[type="search"]');
    const listbox = form.querySelector('[role="listbox"]');
    const status = form.querySelector('[data-search-status]');
    const template = form.dataset.recipeUrlTemplate;
    const autocompleteUrl = form.dataset.autocompleteUrl;

    if (!input || !listbox || !status || !template || !autocompleteUrl) return;

    let activeIndex = -1;
    let controller = null;
    let debounceTimer = null;

    const dismiss = () => {
      window.clearTimeout(debounceTimer);
      debounceTimer = null;
      if (controller) controller.abort();
      controller = null;
      activeIndex = -1;
      closeSuggestions(input, listbox, status);
    };

    const renderResults = (results) => {
      listbox.replaceChildren();
      activeIndex = -1;
      input.removeAttribute('aria-activedescendant');

      const visible = Array.isArray(results)
        ? results.filter((result) => typeof result?.title === 'string' && typeof result.slug === 'string').slice(0, MAX_RESULTS)
        : [];
      if (visible.length === 0) {
        setStatus(status, form.dataset.emptyLabel || 'Sin resultados');
        listbox.hidden = true;
        setExpanded(input, false);
        setBusy(input, listbox, false);
        return;
      }

      const query = input.value.trim().toLowerCase();
      const startsWithQuery = (result) => result.title.toLowerCase().startsWith(query);
      visible.sort((a, b) => Number(startsWithQuery(b)) - Number(startsWithQuery(a)));
      visible.forEach((result, index) => {
        listbox.appendChild(createSuggestion(result, index, input, template));
      });

      listbox.hidden = false;
      setStatus(status, '');
      setExpanded(input, true);
      setBusy(input, listbox, false);
    };

    const load = async () => {
      debounceTimer = null;
      const query = input.value.trim();
      if (query.length < MIN_QUERY_LENGTH) return;

      const request = new AbortController();
      controller = request;
      setBusy(input, listbox, true);
      setStatus(status, form.dataset.loadingLabel || 'Cargando…', true);
      listbox.hidden = true;
      setExpanded(input, false);

      const url = new URL(autocompleteUrl, window.location.href);
      url.searchParams.set('q', query);

      try {
        const response = await fetch(url, {
          headers: { Accept: 'application/json' },
          signal: request.signal,
        });
        if (!response.ok) throw new Error('HTTP ' + response.status);
        const payload = await response.json();
        if (controller === request) renderResults(payload.results || []);
      } catch (error) {
        if (controller !== request || (error && error.name === 'AbortError')) return;

        listbox.replaceChildren();
        listbox.hidden = true;
        setStatus(status, form.dataset.errorLabel || 'No se pudieron cargar las sugerencias.');
        setExpanded(input, false);
        setBusy(input, listbox, false);
      } finally {
        if (controller === request) controller = null;
      }
    };

    const optionNodes = () => Array.from(listbox.querySelectorAll('[role="option"]'));

    const setActive = (index) => {
      const options = optionNodes();
      if (options.length === 0) {
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
        return;
      }

      activeIndex = (index + options.length) % options.length;
      options.forEach((option, optionIndex) => {
        const active = optionIndex === activeIndex;
        option.classList.toggle('is-active', active);
        option.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      input.setAttribute('aria-activedescendant', options[activeIndex].id);
      options[activeIndex].scrollIntoView({ block: 'nearest' });
    };

    input.addEventListener('input', () => {
      dismiss();
      if (input.value.trim().length >= MIN_QUERY_LENGTH) debounceTimer = window.setTimeout(load, 180);
    });

    input.addEventListener('keydown', (event) => {
      const options = optionNodes();
      if (event.key === 'ArrowDown' && options.length > 0) {
        event.preventDefault();
        setActive(activeIndex + 1);
      } else if (event.key === 'ArrowUp' && options.length > 0) {
        event.preventDefault();
        setActive(activeIndex <= 0 ? options.length - 1 : activeIndex - 1);
      } else if (event.key === 'Enter' && activeIndex >= 0 && options[activeIndex]) {
        event.preventDefault();
        options[activeIndex].click();
      } else if (event.key === 'Escape') {
        event.preventDefault();
        dismiss();
      }
    });

    form.addEventListener('submit', dismiss);
    form.addEventListener('focusout', (event) => {
      if (event.relatedTarget && !form.contains(event.relatedTarget)) dismiss();
    });
    document.addEventListener('click', (event) => {
      if (!form.contains(event.target)) dismiss();
    });
  };

  document.querySelectorAll('.js-recipe-search').forEach(setupSearch);
  const body = document.body;
  const networkStatus = document.createElement('div');
  networkStatus.className = 'network-status';
  networkStatus.setAttribute('role', 'status');
  networkStatus.setAttribute('aria-live', 'assertive');
  networkStatus.hidden = true;
  networkStatus.dataset.networkStatus = 'true';
  document.body.prepend(networkStatus);

  let onlineTimer = null;
  const networkLabel = (key, fallback) => body?.dataset?.[key] || fallback;

  const updateNetworkStatus = () => {
    window.clearTimeout(onlineTimer);

    if (navigator.onLine) {
      if (!networkStatus.hidden) {
        networkStatus.textContent = networkLabel('networkOnlineLabel', 'Conexión restaurada.');
        onlineTimer = window.setTimeout(() => {
          networkStatus.hidden = true;
        }, 3000);
      }
      return;
    }

    networkStatus.hidden = false;
    networkStatus.textContent = networkLabel(
      'networkOfflineLabel',
      'Sin conexión. Comprueba tu red antes de volver a enviar el formulario.',
    );
  };

  window.addEventListener('online', updateNetworkStatus);
  window.addEventListener('offline', updateNetworkStatus);
  updateNetworkStatus();
})();

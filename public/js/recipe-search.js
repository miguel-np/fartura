(() => {
  const MIN_QUERY_LENGTH = 2;
  const MAX_RESULTS = 6;

  const setExpanded = (input, expanded) => {
    input.setAttribute('aria-expanded', expanded ? 'true' : 'false');
  };

  const closeSuggestions = (input, listbox) => {
    listbox.hidden = true;
    listbox.replaceChildren();
    input.removeAttribute('aria-activedescendant');
    setExpanded(input, false);
  };

  const setupSearch = (form) => {
    const input = form.querySelector('input[type="search"]');
    const listbox = form.querySelector('[role="listbox"]');
    const template = form.dataset.recipeUrlTemplate;
    const autocompleteUrl = form.dataset.autocompleteUrl;
    if (!input || !listbox || !template || !autocompleteUrl) return;

    let activeIndex = -1;
    let controller = null;
    let debounceTimer = null;

    const renderResults = (results) => {
      listbox.replaceChildren();
      activeIndex = -1;
      input.removeAttribute('aria-activedescendant');

      const visible = Array.isArray(results) ? results.slice(0, MAX_RESULTS) : [];
      if (visible.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'search-suggestion search-suggestion--empty';
        empty.setAttribute('role', 'status');
        empty.textContent = form.dataset.emptyLabel || 'Sin resultados';
        listbox.appendChild(empty);
        listbox.hidden = false;
        setExpanded(input, true);
        return;
      }

      visible.forEach((result, index) => {
        if (!result || typeof result.slug !== 'string' || typeof result.title !== 'string') return;

        const link = document.createElement('a');
        link.className = 'search-suggestion';
        link.id = 'search-option-' + input.id + '-' + index;
        link.href = template.replace('__SLUG__', encodeURIComponent(result.slug));
        link.setAttribute('role', 'option');
        link.dataset.searchOptionIndex = String(index);
        link.textContent = result.title;
        listbox.appendChild(link);
      });

      listbox.hidden = false;
      setExpanded(input, true);
    };

    const load = async () => {
      const query = input.value.trim();
      if (controller) controller.abort();
      if (query.length < MIN_QUERY_LENGTH) {
        closeSuggestions(input, listbox);
        return;
      }

      controller = new AbortController();
      const url = new URL(autocompleteUrl, window.location.href);
      url.searchParams.set('q', query);

      try {
        const response = await fetch(url, {
          headers: { Accept: 'application/json' },
          signal: controller.signal,
        });
        if (!response.ok) throw new Error('HTTP ' + response.status);
        const payload = await response.json();
        renderResults(payload.results || []);
      } catch (error) {
        if (error && error.name === 'AbortError') return;

        listbox.replaceChildren();
        const status = document.createElement('div');
        status.className = 'search-suggestion search-suggestion--empty';
        status.setAttribute('role', 'alert');
        status.textContent = form.dataset.errorLabel || 'No se pudieron cargar las sugerencias.';
        listbox.appendChild(status);
        listbox.hidden = false;
        setExpanded(input, true);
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
        option.classList.toggle('is-active', optionIndex === activeIndex);
      });
      input.setAttribute('aria-activedescendant', options[activeIndex].id);
    };

    input.addEventListener('input', () => {
      window.clearTimeout(debounceTimer);
      debounceTimer = window.setTimeout(load, 180);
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
        closeSuggestions(input, listbox);
      }
    });

    form.addEventListener('submit', () => closeSuggestions(input, listbox));
    document.addEventListener('click', (event) => {
      if (!form.contains(event.target)) closeSuggestions(input, listbox);
    });
  };

  document.querySelectorAll('.js-recipe-search').forEach(setupSearch);
})();

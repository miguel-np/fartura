export function browsePublic(recipePath, query, request) {
  const search = '?q=' + encodeURIComponent(query);
  request('/es', 'home', 'text/html');
  request('/es/buscar' + search, 'search', 'text/html');
  request('/es/buscar/autocomplete' + search, 'autocomplete', 'application/json');
  request(recipePath, 'recipe', 'text/html');
  request('/es/acceder', 'login_form', 'text/html');
}

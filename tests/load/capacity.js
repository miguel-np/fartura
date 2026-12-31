import http from 'k6/http';
import { check, sleep } from 'k6';
import exec from 'k6/execution';
import { Counter, Rate } from 'k6/metrics';
import { browsePublic } from './public-journey.js';

const baseUrl = __ENV.BASE_URL || '';
const mode = __ENV.LOAD_MODE;
const extended = __ENV.LOAD_PROFILE === 'extended';
const password = __ENV.LOAD_TEST_PASSWORD;

if (!/^https:\/\/localhost:[0-9]+$/.test(baseUrl) || __ENV.LOAD_TARGET_ENV !== 'ci-disposable') {
  throw new Error('Capacity writes require the disposable CI HTTPS origin on loopback.');
}
if (!['prepare', 'measure', 'backlog'].includes(mode) || !['smoke', 'extended'].includes(__ENV.LOAD_PROFILE) || !password) {
  throw new Error('Use tests/load/run-ci.sh to configure the disposable fixtures.');
}

const recipeId = '00000000-0000-4000-8000-000000000128';
const recipePath = '/es/recetas/carga-ci-1';
const favoritePath = '/es/recetas/' + recipeId + '/favorito';
const reviewPath = '/es/recetas/' + recipeId + '/opiniones';
const coverPath = '/es/editor/recetas/' + recipeId + '/portada';
const imagePath = '/media/recipes/' + recipeId + '/cover/thumb.webp';
const image = open(__ENV.LOAD_IMAGE, 'b');
const results = new Rate('capacity_success');
const throttled = new Counter('capacity_http_429');
const publicVus = extended ? 6 : 2;
const readerVus = extended ? 8 : 2;
const duration = extended ? '300s' : '150s';

const publicFlows = {
  home: [1000, 2000],
  search: [1200, 2500],
  autocomplete: [500, 1000],
  recipe: [1000, 2000],
  login_form: [1000, 2000],
};
const budgets = {
  ...publicFlows,
  login: [1500, 3000],
  favorites: [1000, 2000],
  favorite_write: [1000, 2000],
  recipe_reviews: [1200, 2500],
  review_write: [1200, 2500],
  media_read: [500, 1000],
  media_upload: [1500, 3000],
  media_csrf: [1000, 2000],
};
const queries = {
  short: 'to',
  selective: 'tortilla',
  frequent: 'prueba',
  no_match: 'zzsincoincidencias',
};

function steadyScenario(name, vus) {
  return { executor: 'constant-vus', exec: name, vus, duration, gracefulStop: '10s' };
}

function flowThresholds() {
  const thresholds = {};
  for (const [flow, [p95, p99]] of Object.entries(budgets)) {
    // Login is a burst, and the media fixture has one authorized publisher.
    const minimum = flow === 'login' ? `count>=${readerVus + 1}`
      : flow in publicFlows ? `rate>=${extended ? 0.25 : 0.2}`
        : flow.startsWith('media_') ? 'rate>=0.02' : `rate>=${extended ? 0.12 : 0.025}`;
    thresholds[`http_reqs{flow:${flow}}`] = [minimum];
    thresholds[`http_req_duration{flow:${flow}}`] = [`p(95)<${p95}`, `p(99)<${p99}`];
    thresholds[`capacity_success{flow:${flow}}`] = ['rate>0.99'];
  }
  for (const flow of ['search', 'autocomplete']) {
    for (const query of Object.keys(queries)) {
      thresholds[`http_reqs{flow:${flow},query:${query}}`] = ['count>=1'];
      thresholds[`http_req_duration{flow:${flow},query:${query}}`] = [
        `p(95)<${budgets[flow][0]}`, `p(99)<${budgets[flow][1]}`,
      ];
    }
  }
  return thresholds;
}

export const options = {
  maxRedirects: 0,
  noCookiesReset: true,
  summaryTrendStats: ['min', 'med', 'p(95)', 'p(99)', 'max'],
  // Keep the summary and any failure log free of account and object identifiers.
  systemTags: ['method', 'status', 'scenario', 'expected_response', 'error_code'],
  scenarios: mode === 'measure' ? {
    public: steadyScenario('browse', publicVus),
    community: steadyScenario('community', readerVus),
    media: steadyScenario('media', 1),
  } : {
    fixture: { executor: 'per-vu-iterations', exec: mode, vus: 1, iterations: 1, maxDuration: '60s' },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
    capacity_http_429: ['count==0'],
    ...(mode === 'measure' ? flowThresholds() : {}),
  },
};

function observe(flow, response, verify) {
  const passed = check(response, { [flow]: verify });
  results.add(passed, { flow });
  throttled.add(Number(response.status === 429), { flow });
  if (!passed) {
    console.error(`${flow}: inesperada respuesta HTTP ${response.status}`);
  }
  return passed;
}

function get(path, flow, options = {}) {
  return http.get(baseUrl + path, { timeout: '8s', ...options, tags: { flow, ...options.tags } });
}

function post(path, flow, data, headers = {}) {
  return http.post(baseUrl + path, data, { headers, tags: { flow }, timeout: '8s' });
}

function input(response, selector) {
  return response.status === 200 ? response.html().find(selector).attr('value') : undefined;
}

function login(email) {
  const form = get('/es/acceder', 'auth_form');
  const token = input(form, 'input[name="_csrf_token"]');
  if (!observe('auth_form', form, () => Boolean(token))) exec.test.abort('El formulario de acceso no devolvió CSRF.');
  const response = post('/es/acceder', 'login', { _username: email, _password: password, _csrf_token: token });
  if (!observe('login', response, (r) => [302, 303].includes(r.status) && /\/es\/?$/.test(r.headers.Location || ''))) {
    exec.test.abort('Falló el acceso con la cuenta sintética.');
  }
}

function readCover() {
  const response = get(imagePath, 'media_read', { responseType: 'binary' });
  return observe('media_read', response, (r) => r.status === 200
    && r.headers['Content-Type'] === 'image/webp' && r.body.byteLength > 0);
}

function uploadImage() {
  const credential = get('/api/editor/media/csrf', 'media_csrf');
  let token;
  if (credential.status === 200 && (credential.headers['Content-Type'] || '').includes('application/json')) {
    try {
      token = credential.json('upload');
    } catch {
      // A malformed token response must not trigger an upload.
    }
  }
  if (!observe('media_csrf', credential, (r) => typeof token === 'string' && token.length > 0
    && (r.headers['Cache-Control'] || '').includes('no-store'))) {
    exec.test.abort('La API no devolvió un token CSRF de medios válido.');
  }
  const response = post('/api/editor/media', 'media_upload', { file: http.file(image, 'carga.jpg', 'image/jpeg') },
    { 'X-CSRF-TOKEN': token });
  return observe('media_upload', response, (r) => r.status === 202
    && r.json('status') === 'pending' && typeof r.json('id') === 'string');
}

export function setup() {
  if (!observe('readiness', get('/health/ready', 'readiness'), (response) => response.status === 200)) {
    exec.test.abort('La pila descartable no está lista.');
  }
}

function validPublicResponse(response, flow, contentType, query, term) {
  if (response.status !== 200 || !(response.headers['Content-Type'] || '').includes(contentType)) return false;
  const expectedEmpty = query === 'no_match';
  if (flow === 'search') {
    return response.body.includes('data-analytics-event-on-load="search_no_results"') === expectedEmpty;
  }
  if (flow === 'autocomplete') {
    const matches = response.json('results');
    return response.json('query') === term && Array.isArray(matches)
      && matches.length <= 6 && (matches.length === 0) === expectedEmpty;
  }
  return true;
}

function spreadStart() {
  // Distribute arrivals across the first public pacing interval on the shared runner.
  if (extended && exec.vu.iterationInScenario === 0) sleep((exec.vu.idInTest - 1) * 1.25);
}

export function browse() {
  spreadStart();
  const cases = Object.entries(queries);
  const [query, term] = cases[(exec.vu.idInInstance + exec.vu.iterationInScenario) % cases.length];
  browsePublic(recipePath, term, (path, flow, contentType) => {
    const tags = flow === 'search' || flow === 'autocomplete' ? { query } : {};
    observe(flow, get(path, flow, { tags }), (r) => validPublicResponse(r, flow, contentType, query, term));
  });
  // Keep the previous 150 s public smoke cadence; extended load respects the shared IP quota.
  sleep(extended ? 18 : 6);
}

function toggleFavorite() {
  const form = get(favoritePath, 'favorite_form');
  const token = input(form, 'input[name="_token"]');
  if (!observe('favorite_form', form, () => Boolean(token))) return;
  const before = form.body.includes('★');
  const response = post(favoritePath, 'favorite_write', { _token: token, _return: recipePath });
  observe('favorite_write', response, (r) => r.status === 303 && r.headers.Location === recipePath);
  observe('favorite_state', get(favoritePath, 'favorite_state'), (r) => r.status === 200
    && r.body.includes(before ? '☆' : '★'));
}

function publishOpinion() {
  const form = get(reviewPath, 'recipe_reviews');
  const token = input(form, `form[action="${reviewPath}"] input[name="_token"]`);
  if (!observe('recipe_reviews', form, () => Boolean(token))) return;
  const body = `Opinión sintética de carga ${__ENV.LOAD_CATALOG_SIZE}-${exec.vu.idInTest}-${exec.vu.iterationInScenario}.`;
  const response = post(reviewPath, 'review_write', { _token: token, _return: recipePath, body });
  observe('review_write', response, (r) => r.status === 303 && r.headers.Location === recipePath);
  observe('review_state', get(reviewPath, 'review_state'), (r) => r.status === 200 && r.body.includes(body));
}

export function community() {
  spreadStart();
  if (exec.vu.iterationInScenario === 0) {
    login(`load-reader-${exec.vu.idInTest}@example.test`);
  }
  toggleFavorite();
  observe('favorites', get('/es/favoritos', 'favorites'), (r) => r.status === 200);
  publishOpinion();
  // Two writes per VU share a bucket refilled at 20 requests/minute per IP.
  sleep(55);
}

export function media() {
  spreadStart();
  if (exec.vu.iterationInScenario === 0) login('load-author@example.test');
  uploadImage();
  readCover();
  sleep(30);
}

export function prepare() {
  login('load-author@example.test');
  const form = get(coverPath, 'prepare_cover_form');
  const token = input(form, 'form[enctype="multipart/form-data"] input[name="_token"]');
  if (!observe('prepare_cover_form', form, () => Boolean(token))) return;
  const staged = post(coverPath, 'prepare_cover_upload', {
    _token: token, cover_action: 'upload', expected_current: '', expected_pending: '',
    file: http.file(image, 'carga.jpg', 'image/jpeg'),
  });
  if (!observe('prepare_cover_upload', staged, (r) => r.status === 303)) return;
  for (let attempt = 0; attempt < 20; attempt++) {
    const status = get(coverPath + '/estado', 'prepare_cover_status');
    if (!observe('prepare_cover_status', status, (r) => r.status === 200)) return;
    if (status.json('status') === 'ready') {
      const applied = post(coverPath, 'prepare_cover_apply', {
        _token: token, cover_action: 'apply', expected_current: '', expected_pending: status.json('pendingId'),
      });
      observe('prepare_cover_apply', applied, (r) => r.status === 303);
      readCover();
      return;
    }
    sleep(1);
  }
  exec.test.abort('Messenger no generó la portada sintética en 20 segundos.');
}

export function backlog() {
  login('load-author@example.test');
  for (let attempt = 0; attempt < 3; attempt++) uploadImage();
}

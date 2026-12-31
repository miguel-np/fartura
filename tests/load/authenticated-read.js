import http from 'k6/http';
import { check, sleep } from 'k6';
import { parseHTML } from 'k6/html';

const baseUrl = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const originMatch = /^https?:\/\/(\[[0-9a-f:.]+\]|[^/:?#]+)(?::\d+)?\/?$/i.exec(baseUrl);
if (!originMatch) throw new Error('BASE_URL must be an HTTP(S) origin without a path, query, or fragment.');
const hostname = originMatch[1].replace(/^\[|\]$/g, '').toLowerCase();
const targetEnv = (__ENV.LOAD_TARGET_ENV || (['localhost', '127.0.0.1', '::1'].includes(hostname) ? 'local' : '')).toLowerCase();
const peakVUs = Number(__ENV.LOAD_VUS || 5);
const users = (__ENV.LOAD_TEST_USERS || '').split(',').map((value) => value.trim()).filter(Boolean);
const password = __ENV.LOAD_TEST_PASSWORD || '';
const recipePath = (__ENV.LOAD_TEST_RECIPE_PATH || '').trim();
const recipeId = (__ENV.LOAD_TEST_RECIPE_ID || '').trim();
const mediaPath = (__ENV.LOAD_TEST_MEDIA_PATH || '').trim();
const locale = recipePath.startsWith('/gl/') ? 'gl' : 'es';
const loginPath = locale === 'gl' ? '/gl/entrar' : '/es/acceder';
const favoritesPath = locale === 'gl' ? '/gl/favoritos' : '/es/favoritos';
const collectionsPath = locale === 'gl' ? '/gl/coleccions' : '/es/colecciones';
const reviewsPath = (locale === 'gl' ? '/gl/receitas/' : '/es/recetas/') + recipeId
  + (locale === 'gl' ? '/opinions' : '/opiniones');

if (!['local', 'development', 'staging', 'production'].includes(targetEnv)) {
  throw new Error('Set LOAD_TARGET_ENV to local, development, staging, or production.');
}
if (targetEnv === 'local' && !['localhost', '127.0.0.1', '::1'].includes(hostname)) {
  throw new Error('LOAD_TARGET_ENV=local is only allowed for localhost URLs.');
}
if (targetEnv === 'production' && __ENV.CONFIRM_PRODUCTION_LOAD !== 'YES') {
  throw new Error('Production load is disabled unless CONFIRM_PRODUCTION_LOAD=YES is supplied explicitly.');
}
if (!Number.isInteger(peakVUs) || peakVUs < 1 || peakVUs > 25) {
  throw new Error('LOAD_VUS must be an integer between 1 and 25 for this conservative authenticated baseline.');
}
if (users.length < peakVUs) {
  throw new Error('LOAD_TEST_USERS must provide at least one dedicated test account per configured VU.');
}
if (!password) throw new Error('Set LOAD_TEST_PASSWORD for the dedicated test accounts.');
if (!/^\/(?:es\/recetas|gl\/receitas)\/[^/?#]+$/.test(recipePath)) {
  throw new Error('LOAD_TEST_RECIPE_PATH must identify one published test recipe in /es/recetas/{slug} or /gl/receitas/{slug}.');
}
if (!/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i.test(recipeId)) {
  throw new Error('LOAD_TEST_RECIPE_ID must provide the UUID of the published test recipe.');
}
if (!mediaPath.startsWith('/media/') || mediaPath.startsWith('//') || mediaPath.includes('://')) {
  throw new Error('Set LOAD_TEST_MEDIA_PATH to a public test-image variant path beginning /media/.');
}

export const options = {
  // Each VU logs in once and reuses its own session on subsequent iterations.
  noCookiesReset: true,
  scenarios: {
    authenticated_read: {
      executor: 'ramping-vus',
      startVUs: 1,
      stages: [
        { duration: '30s', target: Math.max(1, Math.ceil(peakVUs / 2)) },
        { duration: '60s', target: peakVUs },
        { duration: '30s', target: 0 },
      ],
      gracefulRampDown: '15s',
    },
  },
  summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(90)', 'p(95)', 'p(99)'],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
    'http_req_duration{flow:login}': ['p(95)<1500', 'p(99)<3000'],
    'http_req_duration{flow:favorites}': ['p(95)<1000', 'p(99)<2000'],
    'http_req_duration{flow:collections}': ['p(95)<1000', 'p(99)<2000'],
    'http_req_duration{flow:recipe_reviews}': ['p(95)<1200', 'p(99)<2500'],
    'http_req_duration{flow:media_read}': ['p(95)<500', 'p(99)<1000'],
  },
};

export function setup() {
  const health = http.get(baseUrl + '/health/ready', { tags: { flow: 'readiness' }, timeout: '5s' });
  if (!check(health, { 'readiness: HTTP 200': (r) => r.status === 200 })) {
    throw new Error('Target is not ready; authenticated load test aborted.');
  }
  return { baseUrl };
}

export default function (data) {
  if (__ITER === 0) {
    const email = users[__VU - 1];
    const form = http.get(data.baseUrl + loginPath, { tags: { flow: 'login_form' }, redirects: 0 });
    const loginToken = parseHTML(form.body).find('input[name="_csrf_token"]').attr('value');
    if (!loginToken) {
      check(form, { 'login form returns a CSRF token': () => false });
      return;
    }
    const loginResponse = http.post(
      data.baseUrl + loginPath,
      { _username: email, _password: password, _csrf_token: loginToken },
      { tags: { flow: 'login' }, redirects: 0 },
    );
    check(loginResponse, {
      'login redirects after successful authentication': (r) =>
        [302, 303].includes(r.status)
        && !String(r.headers.Location || '').includes(loginPath),
    });
  }

  const favorites = http.get(data.baseUrl + favoritesPath, { tags: { flow: 'favorites' }, redirects: 0 });
  check(favorites, {
    'favorites responds as the authenticated screen': (r) =>
      r.status === 200 && (r.body || '').toLowerCase().includes('favoritos'),
  });

  const collections = http.get(data.baseUrl + collectionsPath, { tags: { flow: 'collections' }, redirects: 0 });
  check(collections, {
    'collections responds as the authenticated screen': (r) =>
      r.status === 200 && (r.body || '').toLowerCase().includes(locale === 'gl' ? 'coleccións' : 'colecciones'),
  });

  const reviews = http.get(data.baseUrl + reviewsPath, { tags: { flow: 'recipe_reviews' } });
  check(reviews, { 'recipe reviews page returns HTTP 200': (r) => r.status === 200 });

  const media = http.get(data.baseUrl + mediaPath, { tags: { flow: 'media_read' } });
  check(media, {
    'media variant returns an image': (r) =>
      r.status === 200 && String(r.headers['Content-Type'] || '').toLowerCase().startsWith('image/'),
  });

  sleep(1);
}

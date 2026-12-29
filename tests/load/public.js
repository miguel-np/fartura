import http from 'k6/http';
import { check, sleep } from 'k6';

const baseUrl = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const originMatch = /^https?:\/\/(\[[0-9a-f:.]+\]|[^/:?#]+)(?::\d+)?\/?$/i.exec(baseUrl);
if (!originMatch) throw new Error('BASE_URL must be an HTTP(S) origin without a path, query, or fragment.');
const hostname = originMatch[1].replace(/^\[|\]$/g, '').toLowerCase();
const targetEnv = (__ENV.LOAD_TARGET_ENV || (['localhost', '127.0.0.1', '::1'].includes(hostname) ? 'local' : '')).toLowerCase();
const peakVUs = Number(__ENV.LOAD_VUS || 10);
const thinkSeconds = Number(__ENV.LOAD_THINK_SECONDS || 1);
const holdSeconds = Number(__ENV.LOAD_HOLD_SECONDS || 60);
const recipePath = (__ENV.LOAD_TEST_RECIPE_PATH || '').trim();

if (!['local', 'development', 'staging', 'production'].includes(targetEnv)) {
  throw new Error('Set LOAD_TARGET_ENV to local, development, staging, or production.');
}
if (targetEnv === 'local' && !['localhost', '127.0.0.1', '::1'].includes(hostname)) {
  throw new Error('LOAD_TARGET_ENV=local is only allowed for localhost URLs.');
}
if (targetEnv === 'production' && __ENV.CONFIRM_PRODUCTION_LOAD !== 'YES') {
  throw new Error('Production load is disabled unless CONFIRM_PRODUCTION_LOAD=YES is supplied explicitly.');
}
if (!Number.isInteger(peakVUs) || peakVUs < 1 || peakVUs > 50) {
  throw new Error('LOAD_VUS must be an integer between 1 and 50 for this conservative baseline.');
}
if (!Number.isInteger(thinkSeconds) || thinkSeconds < 1 || thinkSeconds > 60) {
  throw new Error('LOAD_THINK_SECONDS must be an integer between 1 and 60.');
}
if (!Number.isInteger(holdSeconds) || holdSeconds < 60 || holdSeconds > 1800) {
  throw new Error('LOAD_HOLD_SECONDS must be an integer between 60 and 1800.');
}
if (!/^\/(?:es\/recetas|gl\/receitas)\/[^/?#%\\]+$/.test(recipePath)) {
  throw new Error('Set LOAD_TEST_RECIPE_PATH to a published test recipe in /es/recetas/{slug} or /gl/receitas/{slug}.');
}

export const options = {
  maxRedirects: 0,
  scenarios: {
    public_browse: {
      executor: 'ramping-vus',
      startVUs: 1,
      stages: [
        { duration: '30s', target: Math.max(1, Math.ceil(peakVUs / 2)) },
        { duration: '30s', target: peakVUs },
        { duration: `${holdSeconds}s`, target: peakVUs },
        { duration: '30s', target: 0 },
      ],
      gracefulRampDown: '15s',
    },
  },
  summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(90)', 'p(95)', 'p(99)'],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
    'http_req_duration{flow:home}': ['p(95)<1000', 'p(99)<2000'],
    'http_req_duration{flow:search}': ['p(95)<1200', 'p(99)<2500'],
    'http_req_duration{flow:autocomplete}': ['p(95)<500', 'p(99)<1000'],
    'http_req_duration{flow:recipe}': ['p(95)<1000', 'p(99)<2000'],
    'http_req_duration{flow:login_form}': ['p(95)<1000', 'p(99)<2000'],
  },
};

function assertHttp(response, flow, expectedContentType) {
  const passed = check(response, {
    [flow + ': HTTP 200']: (r) => r.status === 200,
    [flow + ': expected content type']: (r) => (r.headers['Content-Type'] || '').toLowerCase().includes(expectedContentType),
  });
  if (!passed) {
    console.error(JSON.stringify({ flow, status: response.status }));
  }
}

export function setup() {
  const health = http.get(baseUrl + '/health/ready', { tags: { flow: 'readiness' }, timeout: '5s' });
  if (!check(health, { 'readiness: HTTP 200': (r) => r.status === 200 })) {
    throw new Error('Target is not ready; load test aborted before generating traffic.');
  }

  return { baseUrl, recipePath };
}

export default function (data) {
  assertHttp(
    http.get(data.baseUrl + '/es', { tags: { flow: 'home' } }),
    'home',
    'text/html',
  );

  assertHttp(
    http.get(data.baseUrl + '/es/buscar?q=tortilla', { tags: { flow: 'search' } }),
    'search',
    'text/html',
  );

  assertHttp(
    http.get(data.baseUrl + '/es/buscar/autocomplete?q=tortilla', { tags: { flow: 'autocomplete' } }),
    'autocomplete',
    'application/json',
  );

  assertHttp(
    http.get(data.baseUrl + data.recipePath, { tags: { flow: 'recipe' } }),
    'recipe',
    'text/html',
  );

  assertHttp(
    http.get(data.baseUrl + '/es/acceder', { tags: { flow: 'login_form' } }),
    'login_form',
    'text/html',
  );

  sleep(thinkSeconds);
}

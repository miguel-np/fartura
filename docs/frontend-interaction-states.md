# Frontend interaction states

Fartura uses progressive enhancement for server-rendered mutations. JavaScript improves feedback but is not required to submit or understand a form.

## Mutation lifecycle

Every POST form receives the following client-side behavior from /js/form-feedback.js:

- Pending: submit controls are disabled, the form is marked aria-busy and a live "Enviando…" status is announced.
- Double submission: subsequent submit events are ignored while the first submission is pending.
- No JavaScript: native browser form submission remains the source of truth.
- Network state: an accessible banner reports offline/online transitions without blocking navigation.

Server responses remain authoritative. Validation, authorization, not-found, conflict, rate-limit and unexpected errors are represented by the HTTP response and the SSR error page. API clients use the stable JSON error envelope documented in docs/api-contracts.md.

## Empty states and retries

Empty collections keep explicit explanatory copy and a next action. Error pages avoid implementation details and provide a safe navigation path. Rate-limit responses instruct the user to wait before retrying.

## API error contract

API errors use stable status/code pairs:

- 400 bad_request / invalid_json
- 401 authentication_required
- 403 forbidden
- 404 not_found
- 409 conflict
- 422 validation_failed
- 429 rate_limited
- 500 internal_error

Validation failures include field-level messages when the request DTO exposes violations.

## Accessibility

Status messages use live regions. Pending controls remain visible but disabled, and existing server-rendered forms continue to work when JavaScript is unavailable.

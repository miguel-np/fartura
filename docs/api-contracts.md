# API HTTP contracts

## Versioning

The current public HTTP API contract is **v1** and is exposed under `/api/`. Existing `/api/...` routes remain the v1 surface for backwards compatibility.

Breaking changes require a new major API surface (for example `/api/v2/...`). Additive fields and endpoints may be introduced in v1 when existing clients remain valid.

## Request contract

JSON mutation endpoints must send:
- `Content-Type: application/json`
- `X-CSRF-TOKEN` for session-authenticated browser mutations
- a JSON object matching the endpoint request DTO

Request payloads are mapped with Symfony `MapRequestPayload` and validated with Symfony Validator before application services execute.

Malformed JSON is a `400`. Structurally valid JSON that violates DTO constraints is a `422`.

## Error contract

API errors use the following stable envelope. The `code` is language-independent; human-readable messages follow the negotiated language:

    {
      "error": {
        "code": "validation_failed",
        "message": "La validación de la solicitud ha fallado.",
        "fields": {
          "name": ["Mensaje de validación localizado."]
        }
      }
    }

`fields` is present for validation failures and maps DTO property paths to one or more localized messages. Send `Accept-Language: gl` to receive Galician when supported; otherwise Spanish is the default. Responses include `Content-Language` and `Vary: Accept-Language`. Clients must branch on stable `error.code`, not the translated `message`.

Standard status mapping:

| HTTP | Code | Meaning |
|---|---|---|
| 400 | `bad_request` / `invalid_json` | Malformed or otherwise invalid HTTP payload |
| 401 | `authentication_required` | Authentication is required |
| 403 | `forbidden` | Authenticated principal cannot perform the operation or CSRF is invalid |
| 404 | `not_found` | Resource does not exist |
| 405 | `method_not_allowed` | HTTP method is not supported for the resource |
| 409 | `conflict` | Request conflicts with current resource state |
| 410 | `resource_gone` | Resource or token is no longer available |
| 413 | `payload_too_large` | Request body exceeds the supported size |
| 415 | `unsupported_media_type` | Content type is not supported |
| 422 | `validation_failed` | DTO or request parameter validation failed |
| 429 | `rate_limited` | Rate limit exceeded |
| 500 | `internal_error` | Unexpected server-side failure |

Unexpected 5xx responses never expose exception classes, stack traces, SQL, filesystem paths, or other internal implementation details. Public messages for 4xx responses are selected centrally; controllers must not return raw exception messages. Requests under `/api/` that require authentication return the JSON envelope with `401` rather than redirecting to the HTML login form.

## Current mutation contracts

### Editorial

`POST /api/editor/recipes`

Request fields:
- `title`: required string, maximum 180 characters.
- `slug`: deprecated optional field accepted for API v1 compatibility; ignored by the server. Slugs are generated from the title in the server.
- `description`: optional string, maximum 5000 characters.
- `prepMinutes`, `cookMinutes`: optional non-negative integers.
- `servings`: optional positive integer.
- `difficulty`: optional string, maximum 30 characters.
- `ingredients`: optional array, maximum 100 items.
- `steps`: optional array, maximum 100 items.

`POST /api/editor/recipes/{id}/publish`

- `{id}` must be a UUID.
- The authenticated editor must own the recipe.
- A missing recipe is `404`.
- An ownership violation is `403`.
- A publication conflict is `409`.

`POST /api/editor/recipes/{id}/archive`

- Requires the authenticated editor to own the recipe and a valid `X-CSRF-TOKEN` using token id `editor_recipe_archive`.
- Archives all recipe versions and removes the recipe from public pages and sitemaps while preserving its history and community records.
- Repeating the operation is safe. The owner can restore visibility by publishing a valid archived version through the existing publish flow.
- There is no physical-delete endpoint in the MVP; permanent deletion requires an explicit retention and audit policy.

### Community

`POST /api/community/favorites/{recipeId}`

- `{recipeId}` must be a UUID.
- Requires an authenticated user and valid CSRF token.

`POST /api/community/collections`

- `name` is required and has a maximum length of 120 characters.

`POST /api/community/reviews/{recipeId}`

- `{recipeId}` must be a UUID.
- `rating` is required and must be an integer from 1 to 5.
- `body` is required, must contain non-whitespace text after trimming, and has a maximum length of 5000 characters.

`POST /api/community/reports`

- Requires an authenticated user and valid `X-CSRF-TOKEN`.
- `targetType` must be one of `recipe`, `review`, `user` or `media`.
- `targetId` must be a UUID.
- `reason` must be one of `spam`, `abuse`, `offensive`, `impersonation`, `illegal`, `advertising` or `other`.
- Repeating the same report by the same user for the same target returns `200` with `duplicate: true`; the first report returns `201`.

`POST /api/admin/reports/{reportId}`

- `{reportId}` must be a UUID.
- `status` must be `reviewing`, `resolved` or `rejected`.
- Requires `ROLE_ADMIN` and a valid `X-CSRF-TOKEN`.
- `resolved` applies the global hidden visibility policy; `rejected` keeps the target publicly visible.

`POST /api/admin/reviews/{reviewId}`

- `{reviewId}` must be a UUID.
- `status` must be `approved` or `rejected`.
- Requires `ROLE_ADMIN`.

## Compatibility rule

Controllers should not parse JSON payloads with `Request::toArray()` or cast arbitrary request values into domain values. New and modified API endpoints must introduce a request DTO, validate it at the HTTP boundary, and pass typed values into the application layer.

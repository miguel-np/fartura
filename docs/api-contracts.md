# API HTTP contracts

## Versioning

The current public HTTP API contract is **v1** and is exposed under `/api/`. Existing `/api/...` routes remain the v1 surface for backwards compatibility.

Breaking changes require a new major API surface (for example `/api/v2/...`). Additive fields and endpoints may be introduced in v1 when existing clients remain valid. The explicitly approved security correction for editorial media described below requires existing media clients to obtain and send CSRF tokens; the three v1 paths and their payloads remain unchanged.

## Request contract

For endpoints that accept a JSON body, send `Content-Type: application/json` and an object matching the endpoint contract. For the editorial and community mutations listed below, send the session's action-specific token in `X-CSRF-TOKEN`. Favorites and publication actions do not require a JSON body.

Endpoints using Symfony `MapRequestPayload` validate request DTOs before calling application services. Malformed JSON returns `400`. Structurally valid JSON that violates DTO constraints returns `422`.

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

When present, `fields` maps invalid DTO property paths to one or more localized messages. Send `Accept-Language: gl` to receive Galician when supported; otherwise Spanish is the default. Responses include `Content-Language` and `Vary: Accept-Language`. Clients must branch on stable `error.code`, not the translated `message`.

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

## Editorial and community mutations

### Editorial

All editorial and editorial-media routes require the single publisher permission `RECIPE_PUBLISHER`: the signed-in account must have the explicitly assigned `ROLE_EDITOR` and its immutable ID must match `FARTURA_PUBLISHER_USER_ID`. Admin alone does not grant editorial access; missing or invalid configuration disables editorial actions. The publisher manages only recipes they own. Unauthorized authenticated users receive `403`; unauthenticated API requests receive `401`. Foreign recipes are not editable via these endpoints.

`POST /api/editor/recipes`

Requires `RECIPE_PUBLISHER`. Returns `201` with `id`, `slug` and `status: "draft"`.

Request fields:
- `title`: required string, maximum 180 characters.
- `slug`: optional and deprecated for API v1 compatibility. The server ignores the supplied value and generates the URL slug from `title`.
- `description`: optional string, maximum 5000 characters.
- `prepMinutes`, `cookMinutes`: optional non-negative integers.
- `servings`: optional positive integer.
- `difficulty`: optional string, maximum 30 characters.
- `ingredients`: optional array of up to 100 items. Each item requires `reference` (non-blank string, up to 180 characters) and accepts `quantity` (string or number), `unit` (up to 40 characters), `preparation` (up to 180 characters) and `optional` (boolean).
- `steps`: optional array of up to 100 items. Each item requires `instruction` (non-blank string, up to 5000 characters) and accepts `durationSeconds` (non-negative integer) and `temperatureCelsius` (integer from −100 to 400).

`POST /api/editor/recipes/{id}/publish`

- Requires `RECIPE_PUBLISHER`, ownership of the recipe, and a public display name on the signed-in account.
- Publishes the latest recipe version in Spanish (`es`). Success is `200` with `id`, `status: "published"` and `locale`.
- An invalid UUID returns `422`, a missing or foreign recipe returns `404`, and a publication conflict returns `409`.

`PUT /api/editor/recipes/{id}/translations/{locale}`

- Requires `RECIPE_PUBLISHER` and ownership of the recipe. The locale is `es` or `gl`.
- Saves a draft translation of the latest version. Supply a non-blank `title`, an optional `description`, an `ingredients` list with a translated `reference` and optional `preparation` for each ingredient, and a `steps` list with an `instruction` for each step. Preserve the order and item counts of the source version.
- Returns `201` with `id`, `locale` and `status: "draft"`. If another revision changes the current source version during persistence, returns `409` without applying the translation to that obsolete version.

`POST /api/editor/recipes/{id}/translations/{locale}/publish`

- Requires `RECIPE_PUBLISHER`, ownership of the recipe and a public display name on the signed-in account.
- Publishes the requested translation on the latest version. Returns `200` with `id`, `locale` and `status: "published"`.

### Editorial media

The editorial media endpoints use the same publisher permission and session authentication as other editorial actions. The media API now requires session-bound CSRF tokens on all three mutations. Clients that previously sent only the session cookie must additionally obtain the relevant token before submitting a request. Missing, invalid, wrong-action or wrong-session tokens return the localized `403 forbidden` envelope before file processing or cover changes.

`GET /api/editor/media/csrf`

- Requires the signed-in designated publisher (and completion of any mandatory second-factor challenge).
- Returns `200` with `{"upload":"<opaque token>","cover":"<opaque token>"}`. The response is private and not cacheable; never persist or log the returned tokens, or place them in a URL.
- Obtain tokens in the same authenticated session and origin as the mutation. Do not send them to other origins. Fetch new tokens after logging in again or when the session is replaced.

`POST /api/editor/media`

- Send the `upload` token in `X-CSRF-TOKEN` and the image in the multipart field `file`.
- Returns `202` with the media ID, `status: "pending"` and original image metadata. The existing image validation, limits and asynchronous processing remain in force.

`PUT /api/editor/recipes/{recipeId}/cover`

- Send the `cover` token in `X-CSRF-TOKEN` and JSON `{"mediaAssetId":"<uuid>"}`.
- The publisher must own the recipe and a ready media asset. Returns `200` with `coverMediaId`. Foreign or missing resources return `404`; non-ready media or a conflicting change returns `409`.

`DELETE /api/editor/recipes/{recipeId}/cover`

- Send the `cover` token in `X-CSRF-TOKEN`. No body required. Removes the association for the publisher's own recipe; returns `200` with `{"coverMediaId":null}`.

The HTML cover editor continues to use its existing recipe-specific form token; these API tokens do not substitute for it.

### Community

All community actions require `ROLE_USER`. The moderation actions also require `ROLE_ADMIN`.

`POST /api/community/favorites/{recipeId}`

- `{recipeId}` must be a UUID.
- Returns `200` with the new boolean `favorite` state.

`POST /api/community/collections`

- `name` is required and has a maximum length of 120 characters. Returns `201` with the collection `id`.

`POST /api/community/reviews/{recipeId}`

- `{recipeId}` must be a UUID.
- `rating` is optional (integer 1–5 if supplied). For legacy combined submissions, a supplied rating updates the reader’s independent score in the same transaction. New clients should send only `body` here and use the rating endpoint.
- `body` is required, must contain non-whitespace text after trimming, and has a maximum length of 5000 characters. Returns `201` with `id` and `publication_status: "published"`, reflecting immediate publication at creation time (subsequent moderation may change visibility). The original v1 field `status: "pending"` is retained solely for backwards compatibility, is deprecated, and must not be used to infer publication. New clients should use `publication_status`.

`PUT /api/community/ratings/{recipeId}`

- Requires a verified signed-in user and valid `X-CSRF-TOKEN` for `community_rating`.
- `rating` is required, integer 1–5. Creates or replaces the single rating for the user and public recipe; returns `200` with `rating`. It does not create, change, or delete an opinion.
- A recipe with opinions disabled still accepts ratings. A direct or stale opinion creation request when disabled returns `409` with `error.code: "opinions_closed"` and does not change the score or text. The existing public-availability policy returns `404` for inaccessible recipes.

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
- `resolved` hides the target under the global moderation policy. After `rejected`, the target can be visible if no other resolved report requires it to remain hidden.

`POST /api/admin/reviews/{reviewId}`

- `{reviewId}` must be a UUID.
- `status` must be `approved` or `rejected`.
- Requires `ROLE_ADMIN`.

## Compatibility rule

Controllers should not parse JSON payloads with `Request::toArray()` or cast arbitrary request values into domain values. New and modified API endpoints must introduce a request DTO, validate it at the HTTP boundary, and pass typed values into the application layer.

-- Synthetic data for the disposable production-shaped stack in GitHub CI.
BEGIN;

CREATE TEMP TABLE load_catalog ON COMMIT DROP AS
SELECT gen_random_uuid() AS recipe_id,
       gen_random_uuid() AS version_id,
       'carga-ci-' || i AS slug,
       CASE WHEN i % 100 = 1 THEN 'Tortilla de prueba ' ELSE 'Receta de prueba ' END || i AS title,
       CURRENT_TIMESTAMP - i * INTERVAL '1 hour' AS published_at
FROM generate_series(1, 10000) i;

INSERT INTO app_user (id, email, password_hash, roles, is_active)
VALUES ('00000000-0000-4000-8000-000000000127', 'load-author@example.test', '!', '[]', true);

INSERT INTO recipe (id, slug, author_id)
SELECT recipe_id, slug, '00000000-0000-4000-8000-000000000127'
FROM load_catalog;

INSERT INTO recipe_version (id, recipe_id, version_number, status, title, prep_minutes, cook_minutes, servings)
SELECT version_id, recipe_id, 1, 'published', title, 10, 15, 2
FROM load_catalog;

INSERT INTO recipe_ingredient (id, version_id, ingredient_reference, quantity, unit, position, optional)
SELECT gen_random_uuid(), version_id, 'patata', 500, 'g', 1, false
FROM load_catalog;

INSERT INTO recipe_step (id, version_id, position, instruction)
SELECT gen_random_uuid(), version_id, 1, 'Cocer las patatas.'
FROM load_catalog;

INSERT INTO recipe_localization (id, recipe_id, version_id, locale, slug, title, ingredient_text, step_text, is_published, published_at)
SELECT gen_random_uuid(), recipe_id, version_id, 'es', slug, title,
       '[{"position":1,"reference":"patata","preparation":null}]',
       '[{"position":1,"instruction":"Cocer las patatas."}]',
       true, published_at
FROM load_catalog;

INSERT INTO recipe_localized_slug (id, recipe_id, locale, slug, is_current, is_public, created_at)
SELECT gen_random_uuid(), recipe_id, 'es', slug, true, true, published_at
FROM load_catalog;

INSERT INTO recipe_review (id, user_id, recipe_id, rating, status, created_at)
SELECT gen_random_uuid(), '00000000-0000-4000-8000-000000000127', recipe_id, 4, 'approved', published_at
FROM load_catalog;

COMMIT;

ANALYZE;

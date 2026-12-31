BEGIN;

INSERT INTO app_user (id, email, password_hash, roles, is_active, email_verified_at)
VALUES ('00000000-0000-4000-8000-000000000127', 'load-author@example.test', :'password_hash', '["ROLE_USER","ROLE_EDITOR"]', true, CURRENT_TIMESTAMP);

INSERT INTO app_user (id, email, password_hash, roles, is_active, email_verified_at)
SELECT gen_random_uuid(), 'load-reader-' || i || '@example.test', :'password_hash', '["ROLE_USER"]', true, CURRENT_TIMESTAMP
FROM generate_series(1, 15) i;

COMMIT;

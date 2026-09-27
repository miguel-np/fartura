# Calidad

## Quality gates

Cada PR de código debe pasar según corresponda:
1. composer validate
2. composer audit
3. PHP-CS-Fixer
4. PHPStan
5. lint Symfony/YAML/Twig/container
6. PHPUnit
7. Deptrac para cambios arquitectónicos
8. Migraciones y validación Doctrine cuando existen cambios de schema
9. Las pruebas de integridad deben cubrir las restricciones PostgreSQL que protegen invariantes bajo concurrencia.

## Testing

Unit para dominio.

Integration para persistencia, Messenger, Redis y adaptadores.

Functional para HTTP, autenticación, autorización y flujos críticos.

Las restricciones críticas de Recipe y comunidad se prueban contra PostgreSQL real en CI; no se sustituyen por SQLite cuando la propiedad depende del motor.

## Principios

Automatizar fallos repetibles, no esconder errores y no introducir deuda silenciosa.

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
8. Migraciones y validación Doctrine si existen cambios de schema

## Testing

Unit para dominio.

Integration para persistencia, Messenger y adaptadores.

Functional para HTTP, autenticación, autorización y flujos críticos.

## Principios

Automatizar fallos repetibles, no esconder errores y no introducir deuda silenciosa.

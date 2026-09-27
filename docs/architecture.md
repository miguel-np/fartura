# Arquitectura

## Decisión

Fartura se construye como un monolito modular Symfony. La separación inicial es de dominio y capas, no de despliegues.

## Módulos

Recipe, Ingredient, Taxonomy, User, Editorial, Media, Search, Review, Collection, ShoppingList, Seo, Audit y Shared.

## Capas

- Domain: invariantes y objetos de negocio.
- Application: casos de uso y orquestación.
- Infrastructure: persistencia y adaptadores.
- UI: HTTP, CLI y Messenger.

## Reglas

- Domain no depende de Infrastructure.
- Un módulo no accede a Infrastructure interna de otro.
- Shared es mínimo.
- DTOs separan contratos de persistencia.
- Integraciones externas detrás de puertos.
- Deptrac verifica las reglas.

# Arquitectura

## Decisión

Fartura se construye como un monolito modular Symfony. La separación inicial es de dominio y capas, no de despliegues.

El objetivo de producción es mantener separadas las responsabilidades y evitar que consultas de listado o restricciones de concurrencia dependan únicamente de la lógica HTTP.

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
- Shared es mínimo y contiene únicamente contratos verdaderamente transversales.
- DTOs separan contratos de persistencia.
- Integraciones externas detrás de puertos.
- Las invariantes que pueden romperse por concurrencia se refuerzan también en PostgreSQL.
- Las consultas de listado no deben reconstituir agregados completos sin necesidad.
- Las identidades entre agregados usan identificadores estables, no emails.
- Deptrac verifica las reglas.

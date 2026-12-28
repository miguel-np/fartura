# Arquitectura

## Decisión

Fartura se construye como un monolito modular Symfony. La separación inicial es de dominio y capas, no de despliegues.

El objetivo de producción es mantener separadas las responsabilidades y evitar que consultas de listado o restricciones de concurrencia dependan únicamente de la lógica HTTP.

## Frontend

Fartura usa renderizado del lado del servidor con Twig como modelo por defecto para páginas de contenido, SEO y navegación.

Las interacciones pequeñas y medianas se implementan mediante mejora progresiva y JavaScript aislado, sin convertir la aplicación completa en una SPA. Cuando una interacción reutilizable justifique un framework, se prioriza Symfony UX/Stimulus por su integración con Twig y el ciclo HTTP existente. No se introduce React como framework global.

El editor de recetas puede evolucionar a un componente Vue aislado si necesita edición compleja (reordenación, subida de medios, autosave o validación interactiva). Esa decisión debe mantenerse localizada y no convertir el resto de Fartura en una SPA.

Los contratos de UI no deben depender de HTML concreto: los flujos interactivos nuevos deben poder consumir los casos de uso mediante endpoints HTTP estables o formularios semánticos, manteniendo separada la lógica de dominio.

## Módulos

El [inventario de módulos](../README.md#arquitectura) sigue la configuración de [Deptrac](../deptrac.yaml). `Discovery` mantiene la política de ranking que consumen búsqueda, recetas y colecciones. `Analytics` registra eventos e informes de producto. `Privacy` implementa la exportación y el cierre de cuentas.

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

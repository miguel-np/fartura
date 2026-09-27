# Contribuir a Fartura

1. Crear o localizar una Issue.
2. Crear rama desde main.
3. Implementar con alcance acotado.
4. Ejecutar quality gates.
5. Abrir PR asociada a la Issue.
6. Fusionar solo con CI obligatorio verde.

La PR debe indicar problema, solución, impacto, migraciones, seguridad, tests y efectos sobre SEO/accesibilidad cuando proceda.

Usar Conventional Commits, por ejemplo:

`feat(recipe): add structured recipe aggregate`

## Main

Antes del primer release productivo, `main` debe tener protección obligatoria en GitHub:

- Pull request obligatoria para cambios.
- Required status check del job `quality`.
- Sin force-push ni borrado de la rama.
- La CI de `.github/workflows/ci.yml` es la fuente del check requerido.

La configuración de GitHub pendiente está trazada en #15.

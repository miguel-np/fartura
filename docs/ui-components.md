# Componentes UI Twig

La capa UI reutilizable de Fartura usa Twig puro mediante macros y partials. No introduce Twig Components ni un design system adicional.

## Contratos

### components/_macros.html.twig

- action_link(label, href, variant='primary', size='default', attrs={}): enlace con apariencia de acción.
- button(label, type='submit', variant='primary', size='default', attrs={}): botón de formulario.
- field(id, label, value='', type='text', name=null, required=false, help=null, error=null, autocomplete=null, attrs={}): campo de entrada accesible con soporte de ayuda y error.

Los argumentos attrs permiten extender atributos HTML sin duplicar el componente.

### Partials

- _navigation.html.twig: cabecera, navegación y búsqueda global.
- _flash_messages.html.twig: mensajes flash con semántica status/alert.
- _recipe_card.html.twig: tarjeta de receta; recibe title, url, description, meta y opcionalmente heading_level/footer.
- _empty_state.html.twig: estado vacío con mensaje y enlace opcional.
- _pagination.html.twig: paginación accesible; recibe route, current_page, total_pages y opcionalmente route_params.

## Criterios de uso

Los partials se usan para UI que tiene la misma semántica y estructura en varias áreas. Una plantilla puede conservar HTML local cuando su estructura es específica del flujo (por ejemplo, los fieldsets dinámicos de edición de recetas).

La capa evita dependencias de presentación innecesarias y mantiene los contratos de accesibilidad existentes: etiquetas asociadas, foco visible, aria-current, role=alert/status y navegación semántica.
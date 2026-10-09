# Internacionalización y traducciones

## Idiomas soportados

La interfaz utiliza Symfony Translation con español (`es`) como idioma predeterminado y gallego (`gl`) como segundo idioma habilitado. El idioma de la interfaz es independiente del idioma original de cada receta.

## Regla para nuevos textos

Todo texto visible para la persona usuaria debe proceder de una clave de traducción, salvo contenido editorial aportado por usuarios, nombres propios, valores técnicos o identificadores de protocolo. Esto incluye títulos, ayudas, botones, estados vacíos, mensajes flash, validaciones, textos accesibles (`aria-label`), estados de JavaScript, emails transaccionales y errores HTTP.

- Reutiliza el dominio `messages` para textos generales de producto y los dominios existentes `moderation`, `security` cuando correspondan.
- Añade cada clave en todos los idiomas habilitados dentro del mismo cambio.
- Conserva los mismos placeholders (por ejemplo `%name%` o `%url%`) entre idiomas.
- En Twig, usa `|trans` y escapa los valores según el contexto HTML o de atributo.
- En PHP, inyecta `TranslatorInterface`; no incrustes mensajes traducibles en controladores.
- En JavaScript, inyecta las etiquetas mediante atributos `data-*` traducidos desde Twig. No añadas fallbacks visibles en un idioma concreto.
- Los emails transaccionales usan la misma clave para asunto y cuerpo localizados, con placeholders para URLs.
- El contenido original de recetas no se traduce automáticamente ni se confunde con el idioma de la interfaz.

## Contrato de errores de API

Las respuestas conservan códigos de error estables para clientes (`error.code`). Los mensajes legibles se localizan por `Accept-Language` para los idiomas soportados; si falta o no coincide, se usa español. Las respuestas devuelven `Content-Language` y `Vary: Accept-Language`. No se deben exponer mensajes internos de excepciones.

Los mensajes generales se guardan en `api_error.*`. Los mensajes de campo se traducen con el dominio de Symfony Validator y el mismo idioma negociado. La forma del envelope, los códigos, los estados HTTP y los nombres de campos no deben depender del idioma.

## Prevención de regresiones

La suite `TranslationCatalogIntegrityTest` comprueba:

1. Igualdad de claves en los catálogos por dominio e idioma.
2. Igualdad de placeholders en los textos correspondientes.
3. Existencia en ambos idiomas de las claves literales usadas con `|trans` en Twig.
4. Ausencia de texto visible incrustado en las plantillas críticas de cuenta, privacidad, registro, recuperación y paginación.

Los contratos HTTP tienen pruebas funcionales para negociación de idioma. Al añadir una nueva plantilla, componente JS, ruta de error o idioma, amplía estas pruebas y actualiza esta guía y `docs/api-contracts.md` en la misma PR.

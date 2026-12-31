# Estados de interacción

## Envío de formularios

[`form-feedback.js`](../public/js/form-feedback.js) marca los formularios POST y los que declaran `data-form-feedback` como ocupados con `aria-busy` al enviarlos. Deshabilita los controles de envío, anuncia el estado mediante una región accesible e ignora envíos repetidos mientras espera. El evento `pageshow` restablece los formularios pendientes al volver a la página.

Los formularios conservan el envío nativo sin JavaScript. Valida en el servidor y usa las respuestas HTTP y las páginas de error para comunicar el resultado.

La interfaz muestra cambios de conectividad en una región de estado mediante [`recipe-search.js`](../public/js/recipe-search.js).

## Estados vacíos y errores

Explica por qué una vista está vacía y muestra una acción siguiente cuando exista. Las páginas de error ofrecen una ruta de salida segura y omiten detalles internos. Las respuestas por límite de peticiones indican el tiempo de espera mediante `Retry-After` cuando corresponde.

Los clientes de API deben usar `error.code` para manejar errores y mostrar los mensajes localizados que incluye la respuesta. Consulta los [contratos HTTP](api-contracts.md#error-contract).

## Acceso por teclado y contraste

El primer Tab muestra el enlace de salto encima de la cabecera. Mientras tiene el foco, el aviso de conexión deja libre esa zona. Enter lleva el foco al contenido principal. Las pruebas comprueban qué elemento recibe el puntero en tres puntos del enlace.

Los campos de acceso y registro usan un borde de control distinto de los separadores. Debe alcanzar un contraste mínimo de 3 a 1 frente al interior del campo, también al pasar el puntero.

En Chromium sobre Linux, `tests/E2E/visual-regression.spec.js` compara dos recortes del campo de correo vacío a 375 px de ancho. Incluyen el borde y el anillo de foco. Para actualizar las referencias tras un cambio intencional de diseño, ejecuta `npx playwright test visual-regression.spec.js -g 'mobile sign-in' --update-snapshots` con los datos E2E preparados y revisa ambos PNG antes de incorporarlos.

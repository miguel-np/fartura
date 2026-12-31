# Licencias de terceros

El aviso de derechos de la raíz se refiere al material propio de Fartura.
Los componentes de terceros conservan sus licencias originales. La revisión de
seguridad de dependencias no sustituye la revisión de sus condiciones de licencia.

## Inventario comprobado

La revisión de los manifiestos fijados en v1.5.0 (31-12-2026), sin instalar
versiones diferentes, ofrece estas declaraciones de licencia:

| Manifiesto | Licencias declaradas | Versiones inventariadas |
| --- | --- | ---: |
| `composer.lock` (producción y desarrollo) | MIT (120), BSD-3-Clause (26), Apache-2.0 (3), BSD-2-Clause (2) | 151 |
| `package-lock.json` (herramientas y pruebas) | MIT (77), Apache-2.0 (16), ISC (7), BSD-2-Clause (5), MIT-0 (3), BlueOak-1.0.0 (2), BSD-3-Clause (2), PSF-2.0 (1), CC0-1.0 (1) | 114 |

No se encontraron paquetes sin declaración de licencia en esos dos
manifiestos. Las declaraciones son compatibles en principio con un proyecto
propietario; no sustituyen la revisión de textos y obligaciones al redistribuir
un componente, ni constituyen una certificación jurídica. Conservar avisos y
textos exigidos, y revisar las obligaciones de atribución.

La habilidad Ponytail incorporada en `.opencode/skills/` tiene su propio
[aviso MIT](../.opencode/skills/PONYTAIL-LICENSE), que se conserva sin cambios.
El diseño utiliza fuentes del sistema, según `public/styles/design-system.css`.
Stimulus se declara en `importmap.php`; conservar su licencia independiente
cuando se distribuyan los activos resueltos.

## Imágenes, herramientas y distribución

Las imágenes y herramientas reproducibles de `Dockerfile`,
`docker/hardened/` y `tools/hardened/` incluyen componentes de terceros
sujetos a sus propios términos (sistema operativo, PHP, PostgreSQL, Redis,
Caddy, herramientas Go y Python, entre otros). Esta revisión de manifiestos
Composer/npm no acredita todas las obligaciones de redistribución de esos
binarios o imágenes.

Antes de distribuir imágenes, binarios o paquetes fuera del entorno de
desarrollo, identificar su inventario efectivo, preservar los archivos de
licencia y avisos en la forma exigida y comprobar las obligaciones aplicables,
incluidas las de código fuente cuando procedan. Para nuevos recursos gráficos,
contenido y aportaciones externas, comprobar procedencia y autorización.
No asumir que el permiso de una dependencia se extiende a todo el proyecto,
ni que el aviso propietario modifica la licencia de un tercero.

Cada actualización relevante debe revisar la declaración de licencia de los
componentes nuevos o modificados, junto con los controles de seguridad
existentes. Si una licencia es desconocida, incompatible o requiere obligaciones
adicionales, resolver la cuestión antes de distribuir ese componente.

Referencias: [licencias de repositorios en GitHub](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/licensing-a-repository) y [condiciones de GitHub](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service).

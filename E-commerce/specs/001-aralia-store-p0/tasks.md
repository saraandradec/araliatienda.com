---
description: "Tareas de implementación — Aralía Beauty Store P0"
---

# Tasks: Aralía Beauty Store — Tienda en línea (P0)

**Input**: Documentos de `specs/001-aralia-store-p0/` (plan iteración 3 aprobado por `logicraft-trace:architect`; la iteración 4 recoge la Fase 1 y la propuesta de constitución 1.2.0)
**Prerequisites**: plan.md, spec.md, research.md (v3), data-model.md (v3), contracts/, quickstart.md, threat-model.md (v1.3), compliance-mapping.md
**Tier TRACE**: T0 — cada fase pasa por los gates de `logidev` (arquitecto, code-reviewer, pruebas, security-reviewer, database-reviewer, verificación adversarial, sign-off humano).

**Tests**: OBLIGATORIOS. El spec (SC-010…SC-015), el contrato `contracts/wompi-integration.md` §6 y el tier T0 los exigen. Las pruebas de cada historia se escriben primero y deben fallar antes de implementar.

**Organización**: por historia de usuario (US1…US8 del spec). El pago y el catálogo son fundacionales porque todas las historias terminan en una compra.

## Format: `[ID] [P?] [Story] Description`

- **[P]**: paralelizable (archivos distintos, sin dependencias pendientes)
- **[Story]**: US1…US8
- Rutas relativas a `E-commerce/`. Abreviaturas: `core/` = `wp-content/plugins/aralia-core/`, `guard/` = `wp-content/mu-plugins/aralia-wompi-guard/`, `theme/` = `wp-content/themes/aralia/`

## Correspondencia con las fases de entrega del plan

| Fase del plan | Fases de este archivo |
|---------------|-----------------------|
| 1. Base | Fase 1 (Setup) + Fase 2 (Fundacional) — puerta: T073 |
| 2. Tienda | Fase 3 (US1) — puerta: T098 |
| 3. Secciones | Fases 4–8 (US2, US3, US4, US5, US6) — puerta: T128, al final de US6 |
| 4. Automatización | Fase 9 (US7) + Fase 10 (US8) — puerta: tarea de puerta al final de US7 |
| 5. Apertura | Fase 11 (Pulido y apertura) |

**Desviación anotada respecto del plan**: la CSP en modo aplicado y el plan de incidentes (fase 4 del plan) quedan en la Fase 11, porque el inventario de scripts exige dos semanas en Report-Only **también con los dominios de producción** (R-11), que solo existen al acercarse la apertura. En la fase 4 la CSP corre en Report-Only en staging y el monitor ya alerta.

---

## Phase 1: Setup (infraestructura compartida)

**Purpose**: repositorio, entorno, CI, hosting y cuentas.

- [x] T001 Ratificar la constitución del proyecto con `/speckit.constitution` (principios 1.2, reglas de marca 1.3 y reglas T0 de plan.md §Constitution Check) en `.specify/memory/constitution.md`
- [x] T002 Crear la estructura de directorios del plan (`wp-content/{themes/aralia,plugins/aralia-core,mu-plugins}`, `tests/{php/{unit,integration,contract},e2e,load,fixtures}`, `tools/script-monitor`, `ops/{compliance,runbooks,templates}`) y `.gitignore` (secretos, `vendor/`, `node_modules/`, `.wp-env/`, `wp-content/uploads/`) en `.gitignore`
- [x] T003 Declarar para pruebas y wp-env (dependencias de desarrollo, **no se despliegan**) WordPress 7.1.x (7.1.4 al 2026-11-03; 6.9 y 7.0 sin soporte de seguridad), WooCommerce 11.2.x, Wompi Portal de Pagos 3.2.1 y Wordfence en `composer.json`; dejar la lista cerrada de versiones probadas en `ops/inventory.md` y `ops/third-party.lock` (el registro de lo instalado en Hostinger es parte de T012/T168)
- [x] T004 [P] Configurar `@wordpress/scripts`, `@wordpress/env`, Playwright, `@axe-core/playwright` y `@lhci/cli` en `package.json`
- [x] T005 Configurar wp-env (PHP 8.3, plugins fijados, mapeo de `mu-plugins/`, inclusión de `aralia-secrets.php` de Sandbox) en `.wp-env.json`
- [x] T006 [P] Configurar PHPCS (WordPress-Extra + reglas de seguridad) y PHPStan nivel 6 con stubs de WP/WC en `phpcs.xml.dist` y `phpstan.neon`
- [x] T007 [P] Configurar gitleaks con los patrones de llaves de Wompi (`prv_`, `pub_prod_`, `prod_events_`, `prod_integrity_`, `test_*`) en `.gitleaks.toml`
- [x] T008 Crear el pipeline de CI (PHPCS, PHPStan, PHPUnit, prueba de contrato, Playwright + axe, Lighthouse CI, gitleaks) en `.github/workflows/ecommerce-ci.yml` (en la raíz del repo; acciones con SHA fijado, pasos condicionados por existencia, job `release` que arma el paquete)
- [x] T009 Crear el despliegue **local** `ops/deploy.sh` (package/staging/production; exige `main`, CI verde, checksum, staging previo y PR aprobado por `ops/payment-reviewers.txt`; comprobación de terceros contra `ops/third-party.lock` antes y después de copiar (inventario por archivos, versiones, `verify-checksums`); el código propio se compara con `git archive`) con `ops/deploy.conf.sample` y `tests/ops/deploy_test.sh` (enmienda 1.1.0: el plan Free de GitHub no protege environments; `deploy.yml` eliminado). Incluye `rollback`, génesis de revisión, lista de revisoras del último despliegue con `ALTA-REVISORA` solo en el primer despliegue, y comparación del paquete con `git archive`
- [x] T010 [P] Crear la plantilla de secretos con todas las constantes de research R-16 (Wompi ×8, Brevo, Turnstile, Meta CAPI, GA4 MP, cuenta de servicio GA4, `ARALIA_PII_KEY`, llave HMAC) en `ops/templates/aralia-secrets.sample.php`
- [x] T011 Crear el repo privado en GitHub con 2FA obligatorio y revisión humana obligatoria de TODO lo que llega a producción (R-15; con el plan Free la hace cumplir `ops/deploy.sh`) en `.github/CODEOWNERS` y `ops/payment-reviewers.txt` (régimen transitorio: provisional en CODEOWNERS `@saraandradec`; `ops/payment-reviewers.txt` vacío a propósito; con plan Free lo hace cumplir `ops/deploy.sh`; el 2FA de colaboradoras se verifica en T014)
- [ ] T012 Contratar Hostinger Business/Cloud: PHP 8.3, SSH con llave, `DISABLE_WP_CRON` + cron real cada minuto, staging **limpio**, `aralia-secrets.php` fuera de `public_html` con permisos 600; documentarlo en `ops/baseline-config.md` (sección Hosting) **Fijar `ARALIA_TRUSTED_PROXIES`**: verificar qué `REMOTE_ADDR` llega detrás del balanceador de Hostinger/CDN y declarar los proxies de confianza (si no, todas las clientas comparten una IP y los límites por IP son globales); confirmar que LiteSpeed no reescribe `REMOTE_ADDR` desde cabeceras con un conjunto demasiado amplio. `wp aralia baseline check` exige la constante definida (`trusted_proxies`).
- [x] T013 [P] Escribir el inventario de componentes (versión, justificación, criterios PO.1.3) en `ops/inventory.md`
- [ ] T014 [P] Activar 2FA y contraseñas de 12 o más caracteres en Hostinger, registrador, correo, Wompi, Brevo, Meta Business, Google y GitHub; confirmar que no existe el usuario `admin`; checklist en `ops/compliance/accounts-2fa.md`
- [ ] T015 [P] Escribir la matriz de responsabilidades Wompi / Hostinger / Aralía y solicitar el AOC de Wompi en `ops/compliance/responsibility-matrix.md` y `ops/compliance/wompi-aoc.md`
- [ ] T016 [P] Verificar con Brevo el envío de SMS a Colombia (remitente, costo, plantillas) y registrar la decisión (Brevo o WhatsApp Business API) en `specs/001-aralia-store-p0/research.md` R-13 y `ops/inventory.md`
- [x] T017 [P] Escribir el procedimiento de cuentas temporales de soporte (alta, 2FA, baja, revisión semestral) en `ops/runbooks/access.md`
- [ ] T018 [P] Configurar SPF, DKIM y DMARC (`p=quarantine`) del dominio de envío y verificarlo en Brevo (R-13, TM S-4); evidencia en `ops/baseline-config.md` (sección Correo)
- [ ] T019 Preparar el entorno de pruebas de pago: staging de Hostinger con la URL de eventos de **Wompi Sandbox** apuntando a staging (los E2E con eventos reales corren ahí); en CI, eventos firmados por *replay* (`wp aralia wompi replay`) y avance de reloj de Action Scheduler para los casos que el Sandbox no produce a voluntad (T-PSE-ABANDON, T-HOLD-PENDING). Documentado en `quickstart.md` y `ops/baseline-config.md`

---

## Phase 2: Foundational (prerrequisitos bloqueantes)

**Purpose**: núcleo del plugin, seguridad base, modelo de catálogo, tema base y **todo el camino de pago**. Ninguna historia empieza antes de la puerta T073.

### Núcleo y datos

- [x] T020 Crear el bootstrap de `aralia-core` (autoloader propio PSR-4 `Aralia\\` sin Composer en producción, registro de servicios, comando WP-CLI `wp aralia`) en `wp-content/plugins/aralia-core/aralia-core.php` y `src/Plugin.php`, y agregar `aralia-core` y el tema `aralia` a `.wp-env.json`
- [x] T162 [P] Implementar `wp aralia wompi replay <fixture.json>` (reproduce eventos firmados con el secreto de prueba) en `wp-content/plugins/aralia-core/src/Cli/WompiReplayCommand.php` (y `src/Wompi/ReplayBuilder.php`); lo usan T019 y el CI
- [x] T163 [P] Implementar el avance de reloj de Action Scheduler para pruebas (`wp action-scheduler run --hooks=aralia_order_expiry` con fecha simulada; T-PSE-ABANDON, T-HOLD-PENDING) en `tests/php/integration/ClockTest.php`, `tests/php/Support/ActionSchedulerClock.php` y `tests/e2e/support/clock.ts`; el reloj de la tienda es `wp-content/plugins/aralia-core/src/Support/Clock.php` (solo local/test). **Regla**: Action Scheduler programa con la hora real (`time()`) y la lógica de la tienda compara con `Clock::now()`; el reloj de pruebas adelanta ambos. Los E2E deben llamar a `resetClock()` en `afterEach`
- [ ] T164 (PARCIAL 2026-11-17: categorías, atributos pa_tono/pa_color y 4 productos de ejemplo hechos; faltan `aralia_seccion`, `aralia_paso`, marca, fotos y cross-sells, que llegan con T038/T039/T041) Implementar la bandera `--sample-catalog` de `wp aralia setup` (taxonomías, atributos y catálogo de ejemplo para local y CI) en `wp-content/plugins/aralia-core/src/Cli/SetupCommand.php`
- [x] T165 Fijar la imagen base de Docker de wp-env en el CI (la `wordpress:php8.3` de Debian trixie falla en `apt install git` por falta del grupo `_ssh`; ver `ops/inventory.md`) antes de T020, en `.wp-env.json`/`.github/workflows/ecommerce-ci.yml`
- [ ] T166 Condiciones de la primera salida a producción (decisiones de Sara): staging en una cuenta/usuario de Hostinger distinta de producción y GitHub Pro/Team con protección de `main`; `ops/deploy.sh` se niega a desplegar a producción sin ellas (salvo `ALLOW_SHARED_STAGING` / `ALLOW_UNPROTECTED_MAIN` en `deploy.conf`, aceptación escrita). Verificar antes de T160 en `ops/go-live-checklist.md` y `ops/compliance/accounts-2fa.md`
- [ ] T167 Añadir al CI un paso de avisos de vulnerabilidades de WordPress para WooCommerce, Wompi, Wordfence y LiteSpeed (Wordfence Intelligence, Patchstack o WPScan), porque `composer audit` no cubre wpackagist, en `.github/workflows/ecommerce-ci.yml` y `ops/inventory.md`
- [ ] T168 Política de actualizaciones de terceros en Hostinger: desactivar la actualización automática del plugin de Wompi (solo tras la prueba de contrato), copia previa con UpdraftPlus y prueba en staging antes de actualizar WooCommerce/Wordfence/LiteSpeed, y registro de la versión probada en `ops/inventory.md`; documentar en `ops/runbooks/patching.md` (junto con T149) y comprobarlo en `wp aralia baseline check`; tras actualizar un tercero en producción, desplegar de inmediato el commit con el `third-party.lock` nuevo (mueve el ancla del rollback); staging debe replicar la caché y los inyectables de producción (si no, la huella `tp=` nunca coincidirá); `ops/deploy.sh` ya compara el servidor con `ops/third-party.lock` antes de copiar (falla si Wompi tiene `auto_update` activo); desactivar también las actualizaciones automáticas en hPanel, que se saltan la opción de wp-admin
- [ ] T169 **Cierre de la Fase 1 (requisito humano)** — HECHO el 2026-11-17 salvo el SHA-256 del lanzador instalado (falta instalarlo): aprobar la constitución 1.2.0 y registrar en `.trace/ledger.jsonl`: ratificación 1.0.0, enmienda 1.1.0, 1.2.0, aceptación de RR-8 a RR-15, una entrada por cada vuelta de gates de la Fase 1 y el SHA-256 del lanzador de confianza instalado (`ops/runbooks/deploy.md`)
- [ ] T170 (Incluye también: si `aralia-core` está inactivo o no se carga, el mu-plugin quita Wompi de las pasarelas disponibles: hoy desactivarlo desde wp-admin apaga cabeceras, CSP, Turnstile, auditoría y límites sin aviso) Fase 2: `aralia-wompi-guard` comprueba en ejecución la versión de Wompi contra una lista blanca y, si no coincide, apaga el medio de pago (falla cerrada); `wp aralia baseline check` exige `ARALIA_ENV=production` en producción y compara plugins/mu-plugins/versiones con `ops/third-party.lock` (depende de T032); el guard se carga desde `mu-plugins/aralia-wompi-guard.php` (WordPress no carga mu-plugins en subcarpetas): el fallo cerrado va en **tiempo de ejecución** en un mu-plugin propio (p. ej. `aralia-failsafe.php`, que no se puede desactivar desde wp-admin; `aralia-core` sí se puede) (si no está definida `ARALIA_WOMPI_GUARD_LOADED`, quitar Wompi de `woocommerce_available_payment_gateways` y cortar el endpoint de eventos del plugin oficial), con prueba de abuso; `baseline check` además lo verifica al desplegar
- [ ] T172 Cerrar RR-15 al existir el servidor real (T012): añadir a `ops/third-party.lock` un sha256 por archivo para mu-plugins ajenos y drop-ins y por árbol para los temas (calculado en el servidor con `sha256sum`/`find`, sin PHP) y que `ops/deploy.sh` lo compare antes y después de copiar; decidir qué se hace con UpdraftPlus (`any`): huella fija o riesgo aceptado explícito
- [ ] T171 Endurecimiento de `build/` y de wp-admin: `.htaccess` versionado en aralia-core que deniegue ejecutar `.php`/`.phtml`/`.phar` dentro de `build/`; los bloques dinámicos usan `render_callback` en `src/` (no `render.php` en `build/`); `revoked-shas.txt` local que `rollback` consulte; build reproducible verificado en el equipo de Sara (junto con T167)
- [x] T021 Crear las migraciones versionadas de las 6 tablas `aralia_*` con sus índices únicos (data-model §4) en `wp-content/plugins/aralia-core/migrations/`
- [x] T022 [P] Escribir la prueba de migraciones e índices únicos en `tests/php/integration/MigrationsTest.php`
- [x] T023 Configurar WooCommerce con el comando `wp aralia setup`: COP, `woocommerce_price_num_decimals = 0`, stock gestionado, `woocommerce_hold_stock_minutes = 30`, HPOS con sincronización, checkout de bloques, compra como invitada, registro solo con rol cliente. En `wp-content/plugins/aralia-core/src/Cli/SetupCommand.php`

### Seguridad base

- [x] T024 [P] Crear el mu-plugin de endurecimiento: `DISALLOW_FILE_EDIT` en producción (no `DISALLOW_FILE_MODS`: las actualizaciones se hacen desde wp-admin), sin XML-RPC, sin `/wp/v2/users` para visitantes (queda visible para quien puede listar usuarios, p. ej. shop_manager) ni archivos de autor, depuración apagada y `uploads/` sin PHP. En `wp-content/mu-plugins/aralia-hardening.php`
- [x] T025 [P] Implementar las cabeceras de seguridad: HSTS, `nosniff`, `Referrer-Policy`, `Permissions-Policy` y `frame-ancestors 'self'`. En `core/src/Security/Headers.php`
- [x] T026 Implementar el limitador con incremento atómico (`INSERT … ON DUPLICATE KEY UPDATE`) en `wp-content/plugins/aralia-core/src/Security/RateLimiter.php`, con su prueba en `tests/php/integration/RateLimiterTest.php` (necesita la base de datos real, por eso no es unitaria)
- [x] T027 [P] Implementar el registro de actividad (inicios de sesión, fallos, roles, usuarios, plugins, ajustes, precios, estados, reembolsos, transiciones bloqueadas) en `core/src/Security/AuditLog.php`
- [ ] T028 (PARCIAL 2026-11-17: BrevoClient hecho y probado; falta la base de WC_Email y las plantillas de marca, que dependen del tema, T047) [P] Implementar el cliente de Brevo y la base de `WC_Email` con plantillas de marca en `core/src/Notifications/BrevoClient.php` y `theme/woocommerce/emails/`
- [ ] T029 (PARCIAL 2026-11-17: matriz, entrega y `admin_role_change` cableado; el resto de eventos los levanta cada tarea de su flujo, ver ops/alerts.md; depende de T028 parcial y de T016) Implementar la matriz de alertas de R-22 (correo y SMS, con su severidad) en `core/src/Security/Alerts.php` y documentarla en `ops/alerts.md`. Las alertas del monitor se separan en críticas (nuevo src, `widget.js`, cabeceras) y avisos (inline), según L-03 Depende de T028 (canal SMS de Brevo).
- [x] T030 [P] Implementar el cifrado de datos personales (libsodium `secretbox` con `ARALIA_PII_KEY` y `subject_hash` HMAC) en `wp-content/plugins/aralia-core/src/Privacy/Crypto.php`, con su prueba en `tests/php/unit/CryptoTest.php`
- [x] T031 [P] Implementar el registro de consentimientos (propósito, versión del texto, canal, revocación, reclamo en trámite) en `core/src/Privacy/Consents.php`
- [ ] T032 (PARCIAL 2026-11-17: `wp aralia baseline check` hecho y probado; falta la configuración manual de Wordfence en staging/producción, ver ops/baseline-config.md) Configurar Wordfence (WAF, 2FA de la administradora, escáner de malware y vulnerabilidades, alertas), documentarlo en `ops/baseline-config.md` y crear la verificación automática de la línea base con wp-cli en staging **y en producción** (`wp aralia baseline check`; registrarlo con `WP_CLI::add_command( 'aralia baseline', ... )` en `aralia-core` o en un mu-plugin `aralia-*`: `ops/deploy.sh` busca esa llamada literal en el paquete y, si la trae, la exige también en staging; si cambias la forma de registrarlo, cambia `package_has_baseline`): sin `admin`, sin edición de archivos, sin XML-RPC, cabeceras, HSTS, uploads sin PHP) en `wp-content/plugins/aralia-core/src/Cli/BaselineCommand.php` y `src/Security/Baseline.php`
- [x] T033 (2026-11-17: cuatro políticas: checkout/order-pay/thankyou/pública; nonce solo a una lista blanca de handles; hashes solo de scripts impresos por la API de WordPress; arranca en report-only, pasa a enforce en T150; riesgo residual RR-16) Implementar la CSP por tipo de página (páginas de pago con nonce y `strict-dynamic`; páginas públicas con hashes calculados en el render mediante output buffer; modo Report-Only configurable) en `core/src/Security/Csp.php`
- [ ] T034 (PARCIAL 2026-11-17: CacheInvalidator —etiquetas en las respuestas, purga por etiqueta una vez por petición y transients versionados— y ops/cache-policy.md hechos y probados; falta configurar LiteSpeed en Hostinger, T012, y probar en staging que una purga invalida la página cacheada) [P] Implementar `CacheInvalidator` (transients y purga por etiqueta en LiteSpeed y la CDN) y escribir la política de caché de R-21 en `core/src/Cache/CacheInvalidator.php` y `ops/cache-policy.md`. Criterio: LiteSpeed excluye checkout, order-pay, Gracias, carrito, cuenta, `/wc/store/*`, `?wc-api=*` y `aralia/v1` de sesión, y desactiva la optimización JS (combinar, diferir, retrasar) en las páginas de pago y para `widget.js`
- [x] T035 [P] Implementar Turnstile del lado del servidor (token en `extensions.aralia` del checkout de la Store API, validado en `woocommerce_store_api_checkout_update_order_from_request`) en `core/src/Security/Turnstile.php`
- [ ] T036 (PARCIAL 2026-11-17: la lógica y sus pruebas están hechas; NO está cableada a ningún flujo: el cableado queda en T056, T060/T061, T086 y T089, y guardar `_ara_*_hash` al crear el pedido; usa `Support\ClientIp` como única fuente de IP, con `ARALIA_TRUSTED_PROXIES`) Implementar los límites anti-abuso: pedidos pendientes por celular, correo e IP (señal blanda), unidades por línea, rechazos por origen (desafío con MÁS de 5 rechazos por hora, bloqueo con MÁS de 10 (coincide con R-12 y D-2)) e intentos de código de descuento (≤ 10 por hora por sesión + IP, con Turnstile). En `core/src/Security/AbuseLimits.php`
- [x] T037 [P] Escribir la prueba de redondeo de cupones porcentuales (7 %, 13 %, 33 %) a peso entero con `price_num_decimals = 0` y su efecto en `amount_in_cents` en `tests/php/integration/CouponRoundingTest.php` (necesita WooCommerce, por eso no es unitaria)

### Catálogo

- [X] T038 Registrar las 7 categorías, `aralia_seccion` (8), `aralia_paso` (7, con `requires_tone`) y los atributos globales `pa_tono` (swatch, subtono, orden), `pa_color`, `pa_look` y `pa_tipo_bolsa` en `core/src/Catalog/Taxonomies.php`
- [X] T039 Registrar los metadatos de producto (`_ara_tone_dependent`, `_ara_cost` privado y fuera de REST, `_ara_swatch_id`, `_ara_invima`, `_ara_how_to`, `_ara_ingredients`, `_ara_kind`, `_ara_components`, `_ara_price_history`) en `core/src/Catalog/ProductMeta.php`
- [X] T040 [P] Escribir la prueba de que `_ara_cost` no aparece en la Store API, `wc/v3`, los feeds ni el HTML en `tests/php/integration/CostExposureTest.php`
- [X] T041 Implementar la regla de publicación (solo en la transición a `publish`; nunca despublica por agotamiento) y la pantalla "Catálogo incompleto" en `core/src/Catalog/PublishRule.php` y `core/src/Admin/IncompleteCatalog.php`, con su prueba en `tests/php/unit/PublishRuleTest.php`
- [X] T042 Crear el alta rápida de producto con todos los atributos de 8.1 en una sola pantalla (FR-065, FR-067) y la edición de las familias de tono con su swatch, subtono y orden (FR-068) en `core/src/Admin/QuickProduct.php` y `core/src/Admin/ToneFamilies.php`
- [X] T043 Implementar el validador del CSV (columnas, listas controladas, inyección de fórmulas, diferencias de precio mayores al 20%) y `wp aralia catalog validate` en `core/src/Catalog/Validator.php`
- [X] T044 Implementar el importador con la API CRUD: variaciones por tono, marca, swatches, cross-sells por SKU, fotos por nombre y borrador si la fila está incompleta. En `core/src/Catalog/Importer.php`
- [X] T045 Implementar la pantalla "Importar inventario" (CSV + ZIP con validación de MIME real, sin rutas relativas ni absolutas, máx. 200 archivos y 100 MB, extracción fuera de `uploads/`, vista previa y confirmación; L-06) en `core/src/Admin/ImportScreen.php`
- [X] T046 [P] Escribir las pruebas del validador, del importador y del ZIP (incluye un ZIP con zip slip) con fixtures en `tests/php/integration/ImportTest.php` y `tests/fixtures/inventory/`

> **Deuda declarada del bloque E (Fase 2)** — no bloquea el cierre de T038–T046, se asigna así:
> - **Historial de precios (FR-061)**: el importador y el alta rápida lo registran con el precio realmente aplicado; los cambios desde el editor nativo o `wc/v3` los engancha **T081** (tachado). Hasta entonces, el tachado solo es válido para lo importado.
> - **Subcategoría** (lista controlada del contrato): hoy crea términos libres. Pendiente de la pantalla de subcategorías (T042 ampliada o T060).
> - **Variaciones que desaparecen del CSV**: la importación es aditiva. Una reimportación parcial NO oculta tonos (se unen con los existentes); las variaciones ausentes del CSV siguen existiendo y vendiéndose, y retirarlas es una acción manual (o una opción de «sincronización completa» en una fase posterior).
> - **Regla de publicación, sin prueba E2E del editor clásico** y de la publicación programada (cubiertas por lectura de código y por CRUD/`wp_update_post`/`wc/v3`); la reversión por SQL no dispara la transición `publish → draft` (ningún oyente de «publicado» existe hoy; revisar al añadir feeds, T-feeds).
> - **Candado de importación** huérfano si el proceso muere: se libera en el `finally` ante cualquier excepción; solo si el proceso muere (timeout fatal) queda la opción huérfana, inocua, y basta volver a subir los archivos (la importación es idempotente por SKU). La purga de carpetas temporales es a las 2 h. Verificar en Hostinger (T012) que `get_temp_dir()` no cae en `wp-content` (en ese caso todo ZIP se rechaza, fallo cerrado).
> - **Fotos duplicadas al reintentar** una confirmación que falló después de subir las imágenes (la biblioteca de medios no se deduplica): limpieza manual; se resolverá si hay cola (T-importación asíncrona).
> - **`wc/v4` experimental**: debe seguir apagada (hay una prueba); sus respuestas no pasan por el filtro de lectura del costo.
> - **Alta rápida**: si falla la segunda imagen, la primera queda en la biblioteca sin producto; el tope de 40 megapíxeles puede bajarse si Hostinger limita la memoria de GD.
> - **Importación síncrona** (2000 filas, 200 fotos): candado atómico por trabajo y `set_time_limit(600)`, pero sin cola; migrar a Action Scheduler si el volumen real lo pide.
> - **Metadatos de término de marca `_ara_ff_*`** (Full face): los registra la tarea de Full face (T117 y siguientes).
> - **Regla de publicación**: un producto variable creado por `wc/v3` con `status=publish` y variaciones en llamadas posteriores vuelve a borrador (las variaciones aún no existen); el flujo correcto es borrador → variaciones → publicar.

### Tema base

- [X] T047 Crear el tema de bloques: `theme.json` con los tokens claro y oscuro (champagne oscurecido para texto sobre crema), Cormorant Garamond y Jost auto-alojadas, plantillas base, encabezado, pie y cajón móvil con Categorías y Secciones (FR-001); GSAP auto-alojado solo en páginas públicas que lo usan, con `prefers-reduced-motion` y nunca en checkout, order-pay ni Gracias (R-04). En `theme/`
- [X] T048 Crear la hoja de empaque base imprimible (piezas, tonos, cantidades, agrupación por `_ara_group_id`, datos de envío) en `core/src/Orders/PackingSlip.php`; US4 y US5 la extienden
- [ ] T049 (PARCIAL 2026-11-18: checkout de bloques nativo verificado y envío de tarifa plana provisional creado por `wp aralia setup` (`Setup/ProvisionalShipping`, zona «Colombia (provisional)», 10.000 COP de prueba, marcado con la opción `aralia_provisional_shipping`) y probado; FALTA conectar la página Gracias nativa a `order-status`, que depende de T062; hasta entonces Gracias muestra solo el estado nativo de WooCommerce) Configurar el checkout provisional de la puerta de la fase 1: checkout de bloques nativo con un envío de tarifa plana temporal y la página Gracias nativa conectada a `order-status`. Se reemplaza en US1 (T089–T091)

> **Dependencias de T049**: T049 → **T062** (`order-status`) para conectar Gracias; **T069 queda bloqueada** hasta entonces; la conexión definitiva y su script (que debe ir en la lista blanca de nonce de `Csp.php`: Gracias no admite terceros) es **T091**, para no construirla dos veces.
>
> **Deuda declarada del bloque F (Fase 2)**:
> - **Cajón móvil**: además de Categorías y Secciones muestra Regalos y Cómo llega (FR-001 dice «dos bloques»; a confirmar con Sara). Con colores de marca (ciruela y crema).
> - **Tema**: los enlaces del menú son absolutos y no funcionan si el sitio vive en un subdirectorio; enlaces de menú a `/product-category/<slug>/`, `/secciones/<slug>/`, `/regalos/`, `/como-llega/` son provisionales (las páginas y la base de enlaces permanentes los fijan T0xx de US2 y US3). Sin patrones (`patterns/`) ni plantillas de producto propias todavía: usa las nativas de WooCommerce.
> - **Activos del tema**: `ops/third-party.lock` aún no lista las fuentes ni GSAP (están en `theme/assets/ASSETS.md` con SHA-256); incorporarlos en T150/T170.
> - **Hoja de empaque**: base sin sets ni neceser reales (los agrupa por `_ara_group_id` cuando exista); US4 y US5 la extienden.
> - **Envío provisional**: 10.000 COP es un valor de prueba, no la tarifa comercial; lo reemplaza T089 a T091.

### Camino de pago (guard + pedidos)

- [X] T050 Implementar la inyección de llaves desde constantes y el vaciado de esos campos en la BD (`option_` y `pre_update_option_woocommerce_wompi_settings`, H6) en `guard/Keys.php`
- [X] T051 [P] Forzar `sslverify => true` para `*.wompi.co` con `http_request_args` (H2) en `guard/Tls.php`
- [X] T052 [P] Neutralizar el plugin: `remove_action('woocommerce_process_shop_order_meta')`, quitar `wc-voided` de `wc_order_statuses`, sin reembolso ni anulación en las acciones del pedido (H7, H13). En `guard/Neutralize.php`
- [X] T053 Registrar `ara-nostock`, `ara-packed`, `ara-shipped` y `ara-reversed`, más los filtros de estados pagados y de informes (R-05), en `core/src/Orders/Statuses.php`
- [X] T054 Implementar la máquina de estados de data-model §3 (las transiciones bloqueadas se registran en la auditoría y generan alerta) en `core/src/Orders/StateMachine.php`
- [X] T055 [P] Escribir una prueba por cada transición permitida y por cada transición bloqueada en `tests/php/unit/StateMachineTest.php`
- [X] T056 Implementar el descuento de stock al crear el pedido: `wc_reduce_stock_levels` + `wc_release_stock_for_order` en `woocommerce_checkout_order_processed` **y** en `woocommerce_store_api_checkout_order_processed` (L-01), y programar `aralia_order_expiry`. En `core/src/Orders/StockOnCreate.php` **Cablear (T036)**: al crear el pedido guardar `AbuseLimits::order_meta()` (`_ara_ip_key`, `_ara_phone_hash`, `_ara_email_hash`) con la IP de `Support\ClientIp::get()`. **Cablear alerta**: `Alerts::raise( 'nostock', 'pedido <id>' )` por cada pedido que pase a `ara-nostock` (también T053).
- [X] T057 [P] Implementar el descuento parcial línea por línea con `_reduced_stock`, `_ara_missing` y `_order_stock_reduced` en `core/src/Orders/PartialStock.php`
- [X] T058 Implementar el vencimiento propio en `core/src/Orders/Expiry.php`: **Cablear alerta**: `Alerts::raise( 'expiry_late' )` si `aralia_order_expiry` lleva más de 5 minutos atrasada.
  - Consulta a Wompi antes de cancelar.
  - PENDING: +15 min, con tope de 2 h.
  - Extensión única a +5 min al abrir el widget, hasta los 35 min.
  - Cancelación nativa desactivada para `wompi`.
  - **Reglas de prueba (gate vuelta 3)**: el vencimiento es idempotente o usa un candado por pedido (en los tests `DISABLE_WP_CRON` es false y el ejecutor normal de Action Scheduler puede tomar las mismas acciones que el reloj simulado adelanta: no debe ejecutarse dos veces); programa con `time()` real y compara con `Clock::now()`.

> **Bloque G (T053–T058) — notas y deuda declarada**
> - La máquina de estados además de "desde→hacia" exige un **actor** (`payment` = solo el guard tras verificar; `staff` = `manage_woocommerce` o un comando `wp aralia …`; `system` = vencimiento/cierre automático; nacer como borrador o `pending` lo puede hacer cualquiera, porque la Store API lo hace en la petición de una clienta anónima). Nadie más marca un pedido como pagado: tampoco un pedido NUEVO (`POST wc/v3/orders` con `status=processing`), ni `payment_complete()` sin el actor (no deja fechas ni dispara `woocommerce_payment_complete`). El guard (T060) debe llamar a `StateMachine::run_as( 'payment', … )` y a `PartialStock::settle_late()`.
> - La guarda lee el estado guardado con SQL directo (sin caché de la petición) y falla cerrada si no lo puede leer. **Requisito de T060/T063**: el guard de pagos, la conciliación y `settle_late` deben tomar el MISMO candado por pedido que `Expiry` y recargar el pedido sin caché antes de decidir (con HPOS `get_stock_reduced` usa la caché de objetos).
> - El vencimiento consulta a Wompi por el filtro `aralia_wompi_lookup` (lo conecta T059/T060): `'APPROVED'` aplaza y alerta `deferred_unresolved` a los 15 min de vencida la reserva (hasta que T063 lo aplique); `'PENDING'` +15 min con tope de 2 h; `null` = API caída (reintenta cada 5 min). Sin ningún intento con transacción se cancela a los 30 min sin preguntar. La consulta de T059 debe revisar TODOS los intentos (APPROVED de cualquiera gana).
> - Ganchos para T070 (correos): `aralia_order_expired` (Reserva vencida) y `aralia_order_nostock`. Alertas por el canal `aralia_alert` (`nostock` al entrar en `ara-nostock` por cualquier ruta, `blocked_transition`, `expiry_late`, `deferred_unresolved`); `blocked_transition` y `expiry_late` salen una vez por hora (agregadas) para no saturar Brevo.
> - La vigilancia (cada 5 min) repara la acción de vencimiento perdida y alerta por pedidos vencidos o con más de 2 h en `pending`. Depende de Action Scheduler: en Hostinger con poco tráfico hay que ejecutar el cron real (`wp action-scheduler run`), pendiente en T150/T170.
> - La clienta no cancela desde "Mi cuenta" (se quitó el enlace): el stock vuelve por el vencimiento o por "Volver a mi carrito" (T065, que debe usar `run_as( 'system' )`). Un pedido pendiente enviado a la papelera se cancela antes (devuelve stock); la restauración desde la papelera solo vuelve al estado previo. `failed` y `on-hold` no están en la tabla: se bloquean y alertan; **T059 debe comprobar que `process_payment` del plugin de Wompi no los use**.
> - El checkout clásico reutiliza pedidos pendientes (`woocommerce_resume_order`): se devuelve el stock y se vuelve a descontar. Falta una prueba E2E con checkout real por ambas rutas (T069/T074 en staging).
> - Deuda: reglas de data-model §3 aún sin implementar y con su tarea destino: alerta adicional si el pago tardío llega con el pedido de más de 24 h (T060); devolver stock en `ara-nostock→refunded` (pantalla "Resolver pedido", Fase 3); cierre automático a +10 días (T094/Fase 3); `AbuseLimits` debe contar los pedidos con `_ara_abuse_unknown = yes` (sin llaves de privacidad no hay huellas; `baseline` ya lo marca) — T062; descuento parcial con SQL condicional y avisos de stock bajo (`woocommerce_reduce_order_stock`) — T094; escrituras directas con `$wpdb` o `wp_update_post` sobre pedidos con almacenamiento por posts evaden la guarda: exigir HPOS (T150).
> - `wc_get_orders` ignora `meta_query` en el almacenamiento por posts: la vigilancia filtra en PHP sobre ≤ 200 pedidos pendientes. `AbuseLimits::count_pending_orders` (T036) ya lo resuelve con una segunda pasada.
> - Deuda (vuelta 2): pedidos de **total 0** (cupón del 100 %, regalo) llaman a `payment_complete()` sin el actor del guard y no avanzan: el vencimiento los cancela a los 30 min. Hasta decidir el caso, el checkout debe impedir totales 0 (T086/T089). Los bloqueos de pedidos nuevos se auditan con id 0. `blocked_transition` agrega una por hora: la auditoría guarda cada una; revisar un conteo en la alerta (T150). `Expiry`/`PartialStock` dependen de la guarda para no cancelar pedidos pagados; carrera lectura-escritura residual cubierta por la conciliación (`cancelled→processing`).
> - Papelera (vuelta 3): desde `trash` solo se vuelve a `pending`/`cancelled` o al estado pagado anotado en la opción propia `aralia_pre_trash_<id>` (no falsificable por REST); en almacenamiento por posts el filtro `wp_untrash_post_status` aplica la misma regla y las escrituras REST descartan `_wp_trash_meta_*`. **Deuda**: las pruebas de integración corren con almacenamiento por posts; falta repetir la papelera con HPOS con y sin sincronización (T150, junto a la comprobación obligatoria de HPOS) — con sincronización `woocommerce_before_trash_order` se dispara una vez y luego `wp_trash_post` dispara `on_trash` otra vez con el pedido ya en `trash`: `on_trash` lo tolera (retorna). Con HPOS el estado se restaura DESPUÉS de `woocommerce_untrash_order`: la anotación se limpia al salir de `trash` (cambio de estado), no en ese gancho. Con posts, un pendiente enviado a la papelera por WordPress anota `wc-pending` como previo aunque `on_trash` ya lo canceló: el filtro lo restaura como `cancelled`.
> - Un pedido pagado enviado a la papelera ANTES de desplegar la regla (o sin la opción `aralia_pre_trash_<id>`) solo se puede restaurar a `pending`/`cancelled` (falla cerrada; no aplica al entorno actual). Con HPOS, `woocommerce_untrash_order` se dispara antes de restaurar el estado: la anotación se limpia al salir de `trash`, no en ese gancho. Un pago confirmado que llegue con el pedido ya en la papelera se bloquea con alerta y Sara lo reconcilia a mano (T063).
> - Papelera, casos legados (comprobar al desplegar que no hay pedidos en la papelera SIN la opción `aralia_pre_trash_<id>`): con HPOS un pagado sin anotación se queda en `trash` con alerta (falla cerrada); **con almacenamiento por posts vuelve como `cancelled` y devolvería el stock de un pedido cobrado** (la guarda no lo ve). Producción exigirá HPOS (T150). Con HPOS+sincronización, un `wp_trash_post` directo sobre la copia en posts puede dejar el pedido en la papelera sin poder restaurarse por la guarda (falla cerrada con alerta). T150 debe incluir las pruebas con HPOS (pendiente, cancelado, pagado, meta falsificado; con y sin sincronización) y comprobar que la opción desaparece tras una restauración correcta.
> - Las pruebas de integración dejan filas huérfanas en `wp_woocommerce_order_items` si una corrida falla a medias; si aparecen pedidos con líneas de más, vaciar esas tablas del entorno de pruebas.
- [ ] T059 **PARCIAL** (cliente hecho; falta T-API-AUTH en Sandbox, que necesita llaves de Sandbox de Sara) Implementar el cliente de la API de Wompi (`GET /v1/transactions/{id}`, timeout de 8 s, TLS verificado) en `guard/WompiClient.php`. Ejecutar **T-API-AUTH** en Sandbox y registrar la llave elegida en `specs/001-aralia-store-p0/research.md` R-02
- [X] T060 Implementar el manejador de eventos en `woocommerce_api_wc_wompi` con prioridad 1 (`exit` al final; contracts/wompi §3). En `guard/EventHandler.php`: **Cablear (T036)**: al registrar un pago rechazado llamar a `AbuseLimits::record_decline()` con la IP guardada en el pedido; levantar `Alerts::raise( 'checksum_invalid' | 'payment_declines' | 'deferred_unresolved' )` (ver `ops/alerts.md`).
  - Registro saneado con lista blanca de campos.
  - Checksum con `hash_equals`.
  - Referencia `^\d+-\d{1,3}$`.
  - Idempotencia por estado verificado.
  - Verificación doble con la API.
  - Máquina de estados.
  - Guardar el `transaction_id` en `_ara_attempts` aunque el evento quede `deferred` (R-02 §2b).
  - **`idem_key`** según contracts/wompi-integration.md §3 paso 4. Cualquier comprobación de frescura del `timestamp` del evento usa la hora REAL (`time()`), nunca `Clock::now()`: `EventSigner` firma con la hora real y los replays no deben parecer viejos al adelantar el reloj simulado.

> **Bloque H (T050–T052, T059–T060, T066–T067) — notas y deuda declarada**
> - Estructura: cargador `wp-content/mu-plugins/aralia-wompi-guard.php` + clases `Aralia\Guard\*` en `aralia-wompi-guard/` (`Keys`, `Tls`, `Neutralize`, `WompiClient`, `Lookup`, `PaymentEvents`, `EventHandler`); autoload PSR-4 también en `composer.json`.
> - **Falla cerrado hasta T061**: `Keys::checkout_ready()` exige las llaves del modo vigente Y la clase `Aralia\Guard\OrderPay` (aún no existe), así que la pasarela NO se ofrece en el checkout; y el widget del plugin (referencia `<pedido>` sin intento, sin firma por intento) se quita dentro de `woocommerce_receipt_wompi` con prioridad 0 y muestra «pago no disponible». Sin esto un pago se cobraría y el pedido, sin `_ara_attempts`, se cancelaría a los 30 min. T061 debe crear `OrderPay` (y `_ara_attempts`) para que el medio de pago aparezca.
> - **T-API-AUTH pendiente** (necesita llaves de Sandbox): `GET /v1/transactions/{id}` va sin `Authorization` por defecto; la constante `ARALIA_WOMPI_QUERY_AUTH` (`none`|`public`|`private`) fija la llave que decida la prueba y debe quedar registrada en research R-02.
> - Neutralizado además (vuelta 1 del gate): `woocommerce_thankyou_order_key` (el plugin devolvía la clave real del pedido sin verificarla: I-2), `thankyou_order_received_text` y `admin_order_data_after_order_details` (usa `get_post_meta`, no funciona con HPOS). Los campos de llaves ya no se pintan en el formulario de ajustes ni salen por REST; las llaves ya guardadas se vacían al entrar a wp-admin y `baseline` falla si quedan (`wompi_keys_in_db`). El plugin con `logging=yes` volcaría respuestas de la API: se fuerza `no`.
> - Modo test/producción: manda la constante `ARALIA_WOMPI_MODE` (ya en la plantilla de secretos); sin ella solo `local`/`test` obedecen `testmode`; cualquier otro entorno es producción.
> - El manejador no escribe en la base de datos antes del checksum: lo no autenticado se registra con tope por hora (por IP y global, sin cuerpo) y se purga a los 30 días (`Maintenance`); si el registro falla responde 503 (no 200); `idem_key` se libera si el cambio de estado falla; un `signature.properties` sin `transaction.id`, `transaction.status` y `transaction.amount_in_cents`, o un `timestamp` no entero, se rechazan con 400; la moneda del pedido debe ser COP. Los eventos con referencia de otro canal de Wompi no alertan.
> - Vuelta 2 del gate: las llaves también se quitan de `GET /wc/v3/payment_gateways[/wompi]` (`woocommerce_rest_prepare_payment_gateway`; probado contra el controlador REST real con una pasarela de prueba de mismo id y campos). Si `ARALIA_WOMPI_MODE` está definida, el `testmode` que ve el plugin la sigue (mismas llaves en el plugin y en el guard). Un evento por delante de la API (APPROVED con la API aún en PENDING) responde 503 para que Wompi reintente y anota la transacción; un evento atrasado responde 200 `stale_event` también anotándola. Un fatal tras ocupar `idem_key` la libera al cierre (`register_shutdown_function`). `NOT_FOUND` de un intento de menos de 10 min cuenta como "no se sabe" en `Lookup`.
> - **Criterios de aceptación para T063**: reconciliar los `stale_event` cuyo evento posterior no llegó, los `deferred` y los pedidos con `transaction_id` anotado sin estado aplicado. **Pendiente**: `Expiry::process` aún lee el pedido con `wc_get_order` (caché) como en el bloque G; la guarda de estados lee la base de datos sin caché, así que no hay riesgo de cancelar un pedido pagado. Los endpoints `wc-admin/options` y Site Health no devuelven `woocommerce_wompi_settings` (no está en la lista blanca de opciones de WooCommerce Admin): verificar en staging (T-KEYS).
> - Vuelta 3 del gate: `idem_key` solo cuenta como duplicado cuando la fila está TERMINADA (`action_taken` no vacío); una clave ocupada por un procesamiento que murió sin shutdown (SIGKILL, OOM) se recupera pasados 2 minutos; un duplicado no deja fila nueva; un fatal atrapable libera la clave (`EventHandler::release_if_unfinished`); un `NOT_FOUND` de la API para un intento de < 10 min responde 503 `api_lag` sin alerta (la transacción se anota). `inject` también corre cuando la fila de ajustes no existe (`default_option_*`). **Deuda**: la ruta experimental `wc/v4` de pasarelas (apagada, `rest-api-v4 = false`) no pasa por `strip_rest_keys`; `AdminCatalogScreensTest` ya falla si se enciende; `baseline` debe fallar en producción si `ARALIA_WOMPI_MODE` no está definida (T150); T063 debe cubrir también `payment_events` con `action_taken` vacío y `stale_event`/`api_lag`.
> - Vuelta 4 del gate: `STALE_CLAIM` = 15 min (antes 2): la clave de un procesamiento vivo y lento no se roba mientras su candado (120 s) vence; el atajo de idempotencia va ANTES del registro y solo cuenta filas terminadas (un duplicado no deja fila; los reenvíos cuyo resultado nunca ocupa `idem_key` reutilizan una fila por transacción y estado); la hora de un intento no se reescribe (`api_lag` se mide desde su creación; `OrderPay`, T061, debe escribirla en `at`); el cierre por fatal libera también el candado del pedido; la decisión del modo es una función pura probada con tabla. **Deuda**: el cableado de `register_shutdown_function` no se prueba (requiere un proceso aislado; se cubre en staging con un kill de PHP, T150/T063); data-model §4 aún describe `payment_events` como registro de todo: un duplicado terminado no deja fila y los reenvíos diferidos reutilizan una fila (se pierde la hora de la primera recepción; el rastro es la alerta). La reutilización es atómica y solo toca filas terminadas sin alerta (`deferred`, `stale_event`, `api_lag`, `lock_busy`, `idem_busy`, `unknown_reference`).
> - **Para confirmar con Sara / otras tareas**: la política de reintentos de Wompi (cuántos y cuándo, relevante para el 503 por candado ocupado y para los `deferred`) no está verificada: registrar en research R-02 en Sandbox; el estado `refunded` por VOIDED no devuelve stock (la pieza no salió de la tienda en `processing`/`ara-packed`): confirmar la regla; `woocommerce_admin_order_should_render_refunds=false` oculta TAMBIÉN el registro manual de reembolsos de WooCommerce (el registro propio `_ara_refund_log` llega con T-REV, Fase 3) y NO impide un reembolso por AJAX/REST de un administrador (WooCommerce no lo permite vetar): queda como deuda, mitigada porque el guard no llama a `/void` ni a reembolsos de Wompi (prueba de contrato); `Lookup` consulta a la API un intento tras otro (8 s cada uno) mientras tiene el candado el vencimiento; `is_available()` del plugin consulta `/merchants` en cada petición (si Wompi cae, el medio de pago desaparece).
> - Las llaves salen de constantes (`ARALIA_WOMPI_{PUB,PRV,EVENTS,INTEGRITY}_{TEST,PROD}`); la BD se ignora al leer y se vacía al guardar; sin las llaves del modo vigente (`testmode`) la pasarela deja de ofrecerse. Falta una comprobación de `baseline` de que `testmode=yes` no esté activo en producción (T150).
> - Orden del paso 6: candado del pedido (el mismo de `Expiry`) → `idem_key` → cambio de estado; si el candado está ocupado responde 503 (Wompi reintenta; `idem_key` sin ocupar). Estados: APPROVED sobre `pending` → `payment_complete` (actor `payment`); sobre `cancelled` → `PartialStock::settle_late` (alerta `late_payment` si el pedido tiene > 24 h); sobre un pedido ya pagado con otra transacción → alerta `duplicate_charge` y gancho `aralia_double_charge` (T064: runbook y registro); DECLINED/ERROR → intento anotado, `AbuseLimits::record_decline` con la IP del pedido, gancho `aralia_payment_declined` (T070: correo de reintento); VOIDED sobre `processing`/`ara-packed` → `refunded` + `_ara_refund_log`; sobre enviado/completado → bloqueado con alerta. Alertas nuevas en la matriz: `payment_mismatch`, `duplicate_charge`, `payment_voided`, `late_payment` (ops/alerts.md).
> - No se valida la antigüedad de `timestamp` (la repetición la frena la idempotencia: `idem_key` y la máquina de estados). El registro guarda `source = webhook`; `reconcile`, `expiry`, `widget_callback` y `return` los usarán T062/T063.
> - `T067`: los eventos firmados se construyen por prueba con `tests/php/Support/WompiFixtures.php` (la referencia y el monto dependen del pedido creado); `tests/fixtures/wompi/approved.json` queda como muestra.
> - `T066`: `tests/php/contract/WompiPluginSurfaceTest.php` fija versión 3.2.1, ganchos exactos del plugin, id de pasarela, opción de ajustes, `wc-voided`, que el plugin solo cambia estados en su manejador de webhook y que en código propio solo cambian estados de pedido el guard y `Orders/*`.
- [X] T061 Implementar el order-pay propio en `guard/OrderPay.php` y `guard/assets/order-pay.js`: **Nota de T035 (reemplazada en el bloque I)**: Turnstile se exige en `POST /wc/store/v1/checkout` (también `POST /checkout/{id}`, que pasa por el mismo hook); el order-pay propio NO lleva Turnstile (no tiene formulario de pago ni POST; la pantalla nativa «pagar el pedido» se redirige a él).
  - Quitar la acción `woocommerce_receipt_wompi` del plugin.
  - Persistir `<id>-<n>` antes de renderizar y firmar en el servidor.
  - No abrir el widget si hay un intento PENDING.
  - Tope de 30 aperturas y de 5 rechazos.
  - Tiempo restante visible.
  - Plan alterno a los 8 s si el widget no carga.
  - Callback del widget a `payment-attempt`.

> **Bloque I (T061, T062) — notas y deuda declarada**
> - **Diseño**: la página de order-pay (GET, gancho `woocommerce_receipt_wompi`) solo pinta un contenedor SIN efectos (un escáner de enlaces que NO ejecuta JavaScript no gasta aperturas ni la extensión de la reserva; uno que sí lo ejecuta gasta una apertura). El intento se crea con `POST /aralia/v1/order-pay/open` (clave del pedido; 30/min por IP y 10/min por pedido solo con clave válida) que hace `assets/order-pay.js` al cargar la página, justo antes de abrir el widget. Ese POST decide bajo el candado del pedido (las consultas a la API van antes; dentro solo los ids nuevos o que pasaron de pista a verificados) (`Aralia\Orders\OrderLock`, compartido con vencimiento, guard y pistas) y sobre el pedido recargado de la base de datos (`OrderStore::fresh`): revisa que siga `pending` y con reserva vigente (si no, `expired`/`paid`/`other`), los topes (30 aperturas por hora, 5 rechazos por hora —por `declined_at`, o por la hora del intento si falta—, y 10 rechazos por hora por origen con `AbuseLimits::declines_blocked`, threat-model D-2), que no haya un pago anterior PENDING/APPROVED de ESTE intento (referencia, monto y COP; una transacción ajena o una pista que la API no conoce (o es de otro pedido) no bloquea; una que la API reconoce como de este intento y PENDING/APPROVED sí; sin poder verificar, o un id VERIFICADO que la API aún no refleja en un intento de < 10 min, bloquea: falla cerrado), reutiliza el intento sin transacción de < 60 s, crea `<pedido>-<n>` con n = mayor existente + 1, extiende la reserva (+5 min, tope 35) y firma en el servidor (`referencia+centavos+COP+integridad`). Estados devueltos: open | expired | paid | blocked | processing | unavailable | other. Un pedido de Wompi que ya no está `pending` entra por order-pay y se redirige a «Gracias» (`native_redirect_target`); `?pay_for_order=true` y su acción POST se redirigen a la página propia. `Keys::checkout_ready()` exige el order-pay ENGANCHADO (`has_action`). Sin JavaScript inline: el POST devuelve la configuración; `Referrer-Policy: no-referrer` en order-pay.
> - **Decisión sobre Turnstile en order-pay (reemplaza la nota de T035)**: no hay formulario ni POST de pago propio y la CSP solo admite a Wompi; no lleva Turnstile. El correo «Pago rechazado» (T070) debe enlazar a `OrderPay::receipt_url()`.
> - `POST /aralia/v1/payment-attempt` (202): límite grueso por IP, luego clave, luego 10/min por pedido+IP; la referencia debe ser un intento del pedido. **La pista se verifica contra la API** (filtro `aralia_verify_payment_hint` → `Lookup::verify_hint`): `valid` (misma referencia, monto y COP) y `unknown` (la API no la conoce o no responde) se guardan como PISTA (nunca como `transaction_id`: ese lo fija solo el evento firmado o T063) en `hint_transaction_ids` (hasta 3; con 3 llenas se descarta la nueva, nunca se expulsa una anterior; `hint_at` se fija con la primera); `invalid` (existe pero es de otro pedido o monto) → 202 uniforme sin guardar (no es un oráculo de existencia). Un pedido que ya no está `pending` → 202 sin consultar a la API. Además del límite por pedido+IP, hay un tope de 30/min por pedido (la IPv6 se limita por /64). `Lookup`/`OrderPay` usan el id verificado y, si no hay, la pista: una pista que la API no conoce o que es de otro pedido se IGNORA (no concluye «rechazado» ni bloquea), así quien solo tiene la clave no puede cancelar el pedido ni dejarlo sin red de doble cobro. Escribe bajo candado y desde la base de datos. Encola `aralia_reconcile_order` (manejador vacío hasta T063) y emite `aralia_payment_attempt_hint`.
> - `POST /aralia/v1/order-status`: 20/min por IP; exige la clave Y la sesión de WooCommerce con la que se creó el pedido. La sesión se lee de la cookie firmada de WooCommerce (formato `id|vencimiento|vence-pronto|hash`, o `||` el antiguo, como su propio lector) SIN cargar su manejador (`wc_load_cart()` en REST, sin nonce, destruiría la sesión y el carrito de una usuaria registrada). `_ara_session_hash` lo escribe `StockOnCreate` (no sobrescribe). Sin huella o sin cookie válida: 403. Nunca modifica. Las rutas `aralia/v1/*` no envían cabeceras CORS.
> - **Vuelta 6 (tras la vuelta 5, autorizada fuera del tope; gates APROBADOS)**: al cancelar por el tope de 2 h un pedido cuyo último estado fue «en proceso» por pistas, `Expiry` levanta la alerta `pending_unconfirmed_at_cap` (el pago real sin evento no se pierde en silencio); `payment-attempt` responde 202 sin consultar a la API si el pedido ya tiene 3 pistas; una pista NUNCA se promueve a `transaction_id` (ni siquiera si la API la reconoce: `GET /transactions/{id}` es global; solo el evento firmado de Wompi o T063 fijan el id verificado); una pista APROBADA sin verificar cuenta como «en proceso» en `Lookup` (tope de 2 h), no como APPROVED; tope de 3 pistas por PEDIDO; `payment_in_progress` poda bajo el candado las pistas que la API descartó (NOT_FOUND y viejas, o de otro pedido) y al llegar a los topes (5 y 8) solo bloquea/«no se sabe» si entre los ids sin revisar hay uno verificado o una pista reciente; `candidates` en dos pasadas (un verificado no queda escondido por una pista repetida); `payment-attempt` usa `stored_status()`. **Deuda**: la `hint_at` es una por intento, no por pista, y la poda + resiembra puede renovar el plazo de 10 min (retención de stock acotada por el tope de 2 h; requiere la clave del pedido; arreglo posible: marca `first_hint_at` por pedido); una pista real puede perderse si la lista del pedido está llena (T063 solo puede recuperarla buscando por referencia, que necesita T-API-AUTH).
> - **Vuelta 4 (hallazgos corregidos; el cierre por tope fue REEMPLAZADO en la vuelta 6)**: las pistas ya no se expulsan (con 3 llenas se descarta la nueva) y `hint_at` no se renueva; `payment_in_progress` y `Lookup` revisan primero los ids verificados y luego las pistas (`Attempts::candidates`), y al llegar al tope (5 y 8) `payment_in_progress` BLOQUEA (falla cerrado) y `Lookup` da «no se sabe»; un intento con pista no se reutiliza; `payment-attempt` responde 202 uniforme (id inválido o pedido no `pending`), con tope extra de 30/min por pedido e IPv6 por /64; `unavailable` ofrece reintentar. **Deuda declarada**: (1) `OrderStatus::status_for` devuelve `paid` para `refunded` y `ara-reversed` y `pending` para `trash`/`failed`: decidir con T049/T091; (2) la rama APPROVED de `Expiry` aplaza sin tope de 2 h (alerta a los 45 min): lo resuelve T063; (3) `GET /transactions/{id}` es global: ver criterio de T063; (4) confirmar en producción `ARALIA_TRUSTED_PROXIES` (si no, la IP es la del proxy y los topes por IP serían globales) y pasar la CSP a `enforce` antes de publicar; (5) un inicio de sesión tras crear el pedido cambia el cliente de WooCommerce y `order-status` da 403 (falla cerrado).
> - **Decisiones**: el tope por origen (`AbuseLimits::declines_blocked`) falla cerrado si el limitador no responde (en el checkout pasa a desafío visible); `Expiry::process` y las pistas: una pista sin verificar cuenta como «puede haber un pago» (con la API caída se aplaza) y se ignora si la API funciona y es falsa o ajena (`Lookup` devuelve `NONE` y el vencimiento cancela a tiempo); `Expiry::run` se reprograma a +1 min si no toma el candado y el webhook espera hasta 5 s por él. Las consultas a la API de order-pay van ANTES del candado (dentro solo los ids nuevos). Hasta 3 pistas sin verificar por PEDIDO (`hint_transaction_ids`, `Attempts`): una falsa no desplaza a una real; el tiempo de una pista se mide desde que LLEGÓ (`hint_at`); `Lookup` consulta como mucho 8 ids por pasada y corta con la API caída; `Expiry` no se reprograma más allá de creación + 2 h + 5 min por candado ocupado. Un mensaje de «pago en proceso» puede mostrarse con la API caída aunque el pedido esté vencido o en pausa (la comprobación previa va antes). **Deuda / criterios para otras tareas**: T049/T091 («Gracias»): la página que llama a `order-status` y su mensaje alternativo si el regreso abre otro navegador; T049/T069: verificar con navegador real la sesión de invitadas y de usuarias con sesión iniciada; T070: correo con `receipt_url()`; T065: `order-again`; T063: la conciliación debe verificar también las pistas `hint_transaction_id` (y consultar la API por ellas y, solo si el pago es de NUESTRO comercio, fijar el `transaction_id` verificado desde la propia conciliación), los intentos `OPENED` sin id (la clienta pagó y la pista y el evento no llegaron) —consulta por referencia (`GET /v1/transactions?reference=`, requiere T-API-AUTH)—; T150: `baseline` comprobará `ARALIA_TRUSTED_PROXIES` (ya existe la comprobación `trusted_proxies`) y que order-pay no se cachea; el pedido de total 0 (bloque G) ahora es alcanzable en producción (T086/T089); pruebas automáticas de `order-pay.js` (Jest/jsdom o Playwright con `WidgetCheckout` simulado: sin `#aralia-wompi-pay`, widget que no carga en 8 s, configuración del widget desde la respuesta, APPROVED/PENDING/DECLINED, `fetch` ausente) y E2E con el widget real de Sandbox (T069).

- [X] T062 [P] Implementar `POST /aralia/v1/payment-attempt` y `POST /aralia/v1/order-status` (contracts/rest-api §8 y §8b) en `core/src/Rest/PaymentAttempt.php` y `core/src/Rest/OrderStatus.php` (notas y deuda en «Bloque I»)
- [X] T063 Implementar la conciliación cada 5 min (**también debe cubrir las pistas sin verificar (`hint_transaction_ids`, incluidas las descartadas por estar llenas) y los intentos `OPENED` sin id, buscando por referencia**; **no debe conceder un pedido solo porque la API devuelva APPROVED para una transacción sin evento firmado ni comprobar que es de NUESTRO comercio** (`GET /transactions/{id}` es público y global: una transacción de otro comercio con la misma referencia, monto y COP pasaría `belongs`; hasta T063 solo puede aplazar el vencimiento); **no ocupa ni consulta `idem_key`**: decide por el estado del pedido a través de la máquina de estados, que es idempotente porque `pending` pasa a `processing` una sola vez; así repara el caso de un proceso que cayó tras ocupar la clave y antes de cambiar el pedido; criterio: pedidos `pending` y `cancelled` de 24 h o menos con un `transaction_id` cuyo estado verificado por la API no se refleja en el pedido; los aprobados de más de 24 h, con alerta) en `guard/Reconciler.php` **Cablear alerta**: `Alerts::raise( 'deferred_unresolved' )` para un evento diferido sin resolver más de 15 min (el umbral lo evalúa la conciliación).
> **Bloque J (T063) — notas y deuda declarada**
> - `guard/Reconciler.php`: barrido cada 5 min (Action Scheduler recurrente, grupo `aralia`) y conciliación inmediata por pedido en `aralia_reconcile_order` (la encola `payment-attempt` solo si la pista es NUEVA; enfriamiento de 60 s por pedido; se quitó el manejador vacío de `Plugin.php`). Aplica por `EventHandler::apply_verified` (misma máquina de estados que el evento; `pending→processing` una sola vez; cancelado ≤ 24 h → `settle_late`; segunda aprobación de otro intento → `duplicate_charge`), bajo `OrderLock` y con el pedido recargado, **sin `idem_key`**. Un PENDING solo se anota si el pedido sigue `pending`/`cancelled` (nunca rebaja el intento de un pedido ya pagado). Nota y alerta del pedido solo cuando el resultado cambia.
> - **Dos niveles de confianza**: un intento con `transaction_id` (lo fijó un evento firmado o la conciliación: es de NUESTRO comercio) se consulta por id; las pistas y los `OPENED` sin id solo cuentan si los devuelve `GET /v1/transactions?reference=` con la llave PRIVADA (acotada al comercio). Sin llave privada/401/HTTP/formato/API caída esos intentos no conceden nada (alerta `payment_mismatch` 1/h; la red, tras 3 fallos seguidos). Cubre también el intento con APPROVED anotado y pedido sin aplicar (proceso caído a medias) y `PENDING`. Máx. 10 intentos por pedido (primero los que tienen id o pistas).
> - **Costo y robustez**: el barrido atiende primero a los pedidos menos revisados (`_ara_recon_at`) con backoff por antigüedad (5 min la primera hora, 30 min hasta 24 h, 1 h después), presupuesto de 25 s comprobado también por consulta, corta solo por un fallo global de la API (red, 429/5xx, credenciales) o por tiempo agotado (circuit breaker), y un pedido que lanza una excepción se registra, se marca como revisado y se alerta (1/h por pedido, máx. 5/h) sin detener a los demás; la alerta de eventos `deferred` (APPROVED/PENDING, > 15 min) corre siempre. Aprobado de más de 24 h: no se aplica; alerta `late_payment` una vez por pedido y deja de consultarse.
> - **Vuelta 2**: el corte del barrido (circuit breaker) es solo para fallos globales (red, 429/5xx, credenciales de consulta) o tiempo agotado; un error propio de un pedido o la falta de llave privada (esta última desactiva solo la búsqueda por referencia durante el barrido) no frenan a los demás pedidos, que siguen por el nivel de id; `budget` no alerta ni cuenta como fallo; con el candado ocupado el pedido NO se marca como revisado; se anotan también DECLINED/ERROR/VOIDED de los ids firmados; `late_blocked` alerta; los pedidos con aprobado > 24 h ya alertado no ocupan cupo; `deferred_unresolved` por PENDING solo si la transacción no está anotada; `payment-attempt` no consulta a la API por una pista repetida. Se revisan como mucho 1000 pedidos candidatos (7 días; solo COP). Resultados de `reconcile`: `api_down` (corta el barrido), `budget` (sin alerta ni marca), `api_unavailable` (error propio del pedido o sin llave: se marca y se sigue), `locked` (no se marca), `nothing` o las acciones aplicadas.
> - **Deuda / por verificar**: (1) **T-API-AUTH**: el comportamiento exacto de `?reference=` con la llave privada (forma, filtro por comercio, parámetros obligatorios, paginación, varias transacciones por referencia) NO está verificado contra Sandbox: se confirma con llaves reales antes de producción (research R-02 actualizado); (2) la conciliación anota DECLINED/ERROR/VOIDED de los ids firmados mientras el pedido siga `pending`/`cancelled` (una vez: el evento posterior de la misma transacción y estado es `duplicate_ignored`, sin segundo rechazo ni alerta); un VOIDED de un pedido ya pagado queda para el evento; (3) `Expiry` sigue aplazando sin tope un `pending` con APPROVED verificado (alerta a los 45 min); el pedido de más de 24 h con pago aprobado se alerta pero no se aplica solo; (4) sin paginación (máx. 20 por referencia); (5) T-RECONCILE se prueba con API simulada, no en E2E (T069); (6) **T064** debe deduplicar el doble cobro por `tx_id` (la conciliación y el webhook de la misma transacción pueden emitirlo ambos); (7) si Wompi permite varias transacciones por referencia, un APPROVED posterior a un DECLINED/PENDING firmado solo se vería por `?reference=` (a confirmar en T-API-AUTH); (8) si el gancho `aralia_payment_declined` falla de forma persistente, el intento ya quedó anotado como rechazado y la conciliación no lo vuelve a revisar (solo el reintento del evento de Wompi repite la alerta y el gancho; hay alerta `payment_mismatch`); (9) `due_orders` carga hasta 1000 pedidos por barrido (`wc_get_order`): si el volumen crece, prefiltrar por `_ara_recon_at` en la consulta; (10) el reloj del barrido depende de Action Scheduler: en Hostinger conviene un cron real por CLI (T150).
- [X] T064 [P] Implementar la detección de doble cobro y escribir su runbook en `core/src/Orders/DoubleCharge.php` y `ops/runbooks/duplicate-charge.md`
- [X] T065 [P] Implementar `POST /aralia/v1/order-again` (pedidos `cancelled`, o `pending` tras un rechazo sin intento PENDING) en `core/src/Rest/OrderAgain.php`
> **Bloque K (T064, T065) — notas y deuda declarada**
> - **T064** `Orders/DoubleCharge.php`: el guard llama a `DoubleCharge::record( pedido, tx )` CON el candado del pedido ya tomado (el candado no es reentrante: antes se pedía otro y nunca se registraba): una entrada por transacción en `_ara_double_charges` (tope 50, id truncado a 64), nota y la alerta crítica `duplicate_charge` UNA vez por transacción (resuelve la deuda de deduplicar por `tx_id`; la conciliación y el evento de la misma transacción no repiten). Cuando Sara anula en Wompi la transacción de más, el VOIDED firmado ya NO reembolsa el pedido pagado: la marca resuelta (`voided_extra`, `resolve_in`) y no toca el estado; el VOIDED de un intento que nunca cobró es `voided_other_attempt`. `DoubleCharge::handle`/`resolve` toman el candado (WP-CLI). Runbook `ops/runbooks/duplicate-charge.md`. **Vuelta 2**: `Alerts::matrix()` no tenía `late_after_reorder` ni `pending_unconfirmed_at_cap` (lanzaban una excepción en pleno cambio de estado de un pago): añadidas, el oyente de `aralia_alert` en `Plugin.php` ya no deja escapar excepciones (alerta de respaldo `payment_mismatch`) y una prueba exige que todo literal `'aralia_alert', '<evento>'` del código exista en la matriz; `DoubleCharge` marca `alerted_at` DESPUÉS de alertar (solo protege si el proceso cae entre la alerta y el guardado: el oyente de alertas no deja escapar excepciones y la entrega síncrona fallida solo queda en el registro de auditoría con entregada=false); anular la transacción que pagó el pedido mientras hay cobros de más abiertos NO reembolsa si ALGUNO sigue aprobado en Wompi (cada candidato se verifica contra la API; `voided_original_swapped`: pasa a ser su pago; si la API no responde, `apply_failed` y Wompi reintenta; si ninguno sigue aprobado, reembolso normal); solo con la transacción del pedido conocida; `payment_may_arrive` para cualquier intento de menos de 2 h (también `pending`). **Vuelta 4**: el swap limita su verificación a 60 s (el candado dura 120 s; lo que falte, en el reintento) y comprueba que la referencia de la API sea de este pedido; `_ara_cancel_reason` se escribe antes de la transición (los manejadores síncronos de `woocommerce_order_status_cancelled`, T070, ya la ven) y se borra si no se canceló. **Deuda**: la idempotencia de `late_after_reorder` con `settle_late` bloqueado no tiene prueba propia. **Deuda**: una segunda transacción con la misma referencia aún sin evento (widget reintentado tras un rechazo) solo se descarta antes de cancelar con la consulta por referencia (T-API-AUTH); un pedido pagado sin `transaction_id` (marcado a mano) se reembolsa con el VOIDED de cualquier intento (sin intercambio de pago); **T073 debe exigir como ítem de la puerta la consulta por referencia antes de cancelar en `order-again` (T-API-AUTH)**; pantalla de administración y lista de pedidos con doble cobro abierto (Fase 3; hoy `has_open` solo lo usan las pruebas).
> - **T065** `Rest/OrderAgain.php` (contrato §8c): lista de inclusión para `pending` (todos los intentos cerrados; falla cerrado); `cancelled` no se reabre con un pago que puede llegar; `payment_may_arrive` + `_ara_order_again_at` → alerta `late_after_reorder` si el pago llega tarde; clienta registrada sin nonce → `401` antes de cancelar; `_ara_cancel_reason = order_again` para T070 (el correo «Reserva vencida» no debe salir en ese caso); `adjusted` cuando se reduce la cantidad; nombre sin HTML; el carrito se REEMPLAZA (documentado). **Deuda**: (1) tonos y agrupación de sets (hoy producto, variación y cantidad; sin atributos del ítem para variaciones con «cualquier» atributo); (2) **E2E (T069)**: cookies del carrito de WooCommerce en REST (`woocommerce_items_in_cart`/`cart_hash`, reglas de caché) y el flujo del nonce para clientas registradas; (3) dos pedidos pagados que no sean del mismo pedido (la clienta reabre y paga otro mientras el primero llega tarde) solo se detectan con la alerta `late_after_reorder`; (4) sin botón que llame al endpoint hasta T091/T070.
> - **Gates del bloque K (4 APROBADOS, sin críticos ni altos) — corregido:** alerta de doble cobro solo se marca entregada si el oyente real no falló (`aralia_alert_failed`); tope de 50 descarta primero resueltas; `tx_id` saneado (`DoubleCharge::clean`); presupuesto de consultas a Wompi dentro del candado bajado de 60 a 30 s.
> - **Deuda saldada (2026-11-21):** M1 (las consultas a la API del bloque VOIDED se hacen ANTES del candado: `EventHandler::prefetch_open_extras`, solo si la transacción anulada es la que pagó y hay cobros de más abiertos; se repiten con el candado si tienen > 10 s, faltan o llegan por `apply_verified`, con presupuesto de 30 s; la conciliación NO alcanza esa rama: solo deja pasar VOIDED en `pending`/`cancelled`), M3 (`Expiry::lock` lanza `LogicException` si el proceso ya lo tiene; `Expiry::held_here`) y M5 (data-model §3: metas, filas de la máquina de estados y tabla de ganchos).
> - **Gates T0 de M1/M3/M5 (4 APROBADOS, sin críticos ni altos) — corregido:** prefetch solo cuando aplica; reconsulta con candado si la respuesta tiene > 10 s (el instante se toma ANTES de la llamada: lo encontró una prueba); `$prefetched` se vacía al inicio de `process()` y de `apply_verified`; `error_log` con la clase de la excepción en `apply_failed`; docs (§3 paso 6 del contrato, data-model, ganchos con candado, metas `decline_*` y `_ara_widget_extended`).
> - **Deuda abierta tras M1/M3/M5:** (a) `checksum_ok` no valida la frescura del `timestamp` (riesgo aceptado y documentado en el contrato; decisión de Sara si se quiere una ventana de ≥ 48 h); (b) ~~`Expiry::run` y la `LogicException`~~ CORREGIDO: se trata como «ocupado» y se reprograma (con prueba); (c) con `max_execution_time` de 30 s (Hostinger) un webhook de swap en el peor caso (prefetch + espera + consulta dentro) podría cortarse: `release_if_unfinished` limpia, pero revisar en T150.
> - **M2 y M4 resueltos (2026-11-21, decisión de Sara = recomendación):** M2: `note_transaction` ya no pierde la transacción anterior de una referencia (`prior_transaction_ids`) ni pisa el intento que PAGÓ el pedido (las de más van a `extra_transaction_ids`). M4: un APPROVED tardío en un pedido con `_ara_order_again_at` se RETIENE (`Orders/LateHold`, resultado `late_held`; el pedido sigue `cancelled`, sin stock ni correo) y Sara decide con `wp aralia late-hold list|release|dismiss` (runbook `duplicate-charge` paso 6). **Gates T0 de M2/M4 (architect NO APROBADO por A1–A3; database, security y code-reviewer APROBADOS) — corregido:** (A1) `dismiss` deja la transacción en `_ara_late_dismissed` y ni el evento ni la conciliación la vuelven a retener ni alertan; (A2) `release` vuelve a consultar a Wompi (APPROVED, monto, COP, prefijo de referencia) ANTES del candado y se niega si no (`not_approved`/`unverified`), y un VOIDED de una retenida la saca sola (`late_hold_voided`); (A3) `_ara_late_hold` es una LISTA: la segunda aprobada también queda retenida y como cobro de más (`duplicate_charge`), y `release` registra las demás como cobros de más; `release` ya no deja `transaction_id` si queda bloqueado; `dismiss` exige `cancelled` y motivo (con `mb_substr`); `list` sin filtro de estado y con aviso al truncar; estado público `payment_review` en lugar de `expired`; contrato, runbook y data-model al día.
> - **Segunda pasada de gates M2/M4 (4 APROBADOS, sin críticos ni altos) — corregido:** el pagador de `release` y las entradas de `dismiss`/`void_in` resuelven su cobro de más (`DoubleCharge::resolve_in`); `release` descarta las no aprobadas y registra las no verificadas como cobro de más en vez de borrar la lista a ciegas; `hold()` reintenta `record` en `known` (la alerta perdida sale) y no trunca; no se repiten `late_after_reorder`/`late_payment` para una transacción conocida (`knows`); `dismiss` deja el reembolso `pendiente` hasta el VOIDED (`late_refund_confirmed`); `release` consulta con llamada directa a `Guard\Lookup` (se quitó el filtro suplantable) y verifica `id`, moneda del pedido y referencia exacta `<pedido>-<n>`; motivo mínimo de 5 caracteres; `list` ordena las más antiguas primero; `hold` inválido → `apply_failed`.
> - **Deuda de M2/M4:** T091 (página Gracias) debe manejar `payment_review` y tratar cualquier estado desconocido como `pending`; tras `dismiss`/`void_in` la clienta vuelve a ver «expired» aunque se le devolvió el pago (UX); sin prueba del comando WP-CLI (`WP_CLI` no existe bajo PHPUnit: la lógica vive en `LateHold`, probada); sin pantalla en el panel (solo WP-CLI); la clienta no recibe correo mientras su pago está retenido y NO hay recordatorio si Sara pierde la alerta (la lista `late-hold list` es la vista durable; valorar un recordatorio en T150); `prior_transaction_ids` es solo trazabilidad: la conciliación y el vencimiento no lo consultan (un PENDING anterior de la misma referencia puede quedar fuera de la vigilancia: ampliar la deuda (7) del bloque J); `dismiss` registra el reembolso por declaración de Sara, sin poder comprobarlo en Wompi.
> - **Deuda abierta (antes de T073):** (M6) T073 debe exigir la consulta por referencia antes de cancelar en order-again (T-API-AUTH); B4 contrato H12 y B5 plan.md (`Rest/` no `Cart/`); `empty_cart()` de order-again sin confirmación (nonce/Origin) y `rebuild_cart` ante excepción.
- [X] T066 [P] Escribir la prueba de contrato de la superficie del plugin (hooks, opción, estado `wc-voided`, id del gateway, y grep de `payment_complete`/`update_status`/`set_status` fuera de los puntos de H13) en `tests/php/contract/WompiPluginSurfaceTest.php`
- [X] T067 [P] Crear los fixtures de eventos firmados con el secreto de prueba (aprobado, rechazado, anulado, pendiente, monto alterado, moneda alterada, referencia ajena, checksum alterado) en `tests/fixtures/wompi/`
- [ ] T068 **CASI COMPLETO** (hecho en `tests/php/integration/Wompi/EventHandlerTest.php`: T-EVT-FORGED, -AMOUNT, -CURRENCY, -REF, -DUP, -REGRESSION, -API-DOWN, -LATE-NOSTOCK, -LATE-STOCK, T-PAY-DOUBLE, T-SSL, T-KEYS (parte), T-NO-BYPASS (parte); en `Wompi/StockScenariosTest.php`: T-STOCK-DOUBLECOUNT (clásico y bloques), T-STOCK-FLAGS (crear→vencer→tardío parcial por línea→reembolso con restock), T-STOCK-RACE secuencial con la reserva nativa, T-HOLD-TIMING con el pedido modificado a los 20 min; ya cubiertos con otro nombre: T-HOLD-PENDING en `OrderStateStockTest::test_expiry_extends_when_wompi_says_pending_up_to_the_two_hour_cap` y T-RECONCILE en `ReconcilerTest::test_an_approved_payment_of_our_merchant_without_an_event_is_applied_once_without_idem_key`; FALTAN: T-STOCK-RACE con concurrencia real (dos procesos; va al E2E de staging T069), T-KEYS completo (HTML/JS/BD exportada) y T-NO-BYPASS completo) Escribir las pruebas de integración de contracts/wompi §6 en `tests/php/integration/Wompi/`: T-EVT-FORGED, -AMOUNT, -CURRENCY, -REF, -DUP, -REGRESSION, -API-DOWN, -LATE-NOSTOCK, -LATE-STOCK, T-RECONCILE, T-SSL, T-PAY-DOUBLE, T-STOCK-DOUBLECOUNT (con checkout de bloques), T-STOCK-FLAGS, T-HOLD-TIMING, T-HOLD-PENDING, T-KEYS y **T-STOCK-RACE** (dos checkouts simultáneos por la última unidad, con concurrencia real)
- [ ] T069 Escribir las pruebas E2E en Wompi Sandbox en `tests/e2e/payments/`. Corren en staging (T019) sobre el checkout provisional (T049); se repiten completas en T098 y antes de T160:
  - T-PAY-OK y T-PAY-DECLINED con tarjeta, PSE, Botón Bancolombia y Nequi.
  - T-PAY-RETRY, T-PAY-MAXATTEMPTS, T-PAY-ORIGIN-LIMIT.
  - T-WIDGET-DOWN, T-CART-BACK, T-CART-BACK-PENDING.
  - T-HOLD-WIDGET-OPEN, T-PSE-ABANDON y T-NO-BYPASS (retorno con `?id=` y guardado como "Anulado" desde el panel).
- [X] T070 Implementar los correos del pago: Pedido recibido; Pago aprobado (con SMS si hubo opt-in, con enlace de baja en cada SMS; FR-063); Pago rechazado con reintento; Reserva vencida con "Volver a mi carrito". En `core/src/Notifications/Emails/`
> **T070 — notas y deuda declarada**
> - `Notifications/PaymentMail.php` (ganchos: creación clásica y Store API prio. 20, `woocommerce_order_status_processing`, `aralia_payment_declined`, `aralia_order_expired`): los ganchos SOLO encolan (`aralia_send_order_mail` en Action Scheduler; sin `OrderLock` ni HTTP síncrono, deuda M3). El envío vuelve a comprobar el estado del pedido, es idempotente con una RESERVA atómica por pedido y tipo antes de enviar (fila `aralia_mail_<pedido>_<hash>` en `wp_options`, `INSERT IGNORE`; `declined` por referencia; una reserva sin terminar se retoma a los 10 min), reintenta SOLO fallos transitorios hasta 3 veces (+10 y +15 min); un fallo permanente (sin llave de Brevo, correo vacío/inválido, plantilla sin enlace) no se reintenta; al agotar o fallar de forma permanente avisa con la alerta `mail_failed` (Aviso, una por hora). El SMS fallido se reintenta sin repetir el correo; sin consentimiento no es un fallo. Una excepción al encolar o entregar se captura. Entrega «al menos una vez». «Reserva vencida» no sale si `_ara_cancel_reason = order_again`.
> - `Notifications/Emails/Templates.php`: funciones puras, una sola acción, sin «!» ni «sets»/«colombiano» (probado). **Los textos son de trabajo: Sara debe revisarlos** (FR-064/FR-084). Se envían por Brevo (no `WC_Email`; las plantillas de WooCommerce siguen siendo T132 en adelante).
> - SMS de «Pago aprobado» solo con consentimiento `sms` vigente del celular del pedido; cada SMS lleva `SmsUnsubscribe::url()` (`GET|POST /aralia/v1/sms-unsubscribe?o=&t=`, firma HMAC por pedido, límite por IP). **Deuda**: el consentimiento `sms` aún no se captura en el checkout (llega con el checkout de bloques, T091+); hasta entonces no sale ningún SMS. El texto «Baja de SMS» muestra la URL de la REST: un acortador/página de marca es opcional.
> - **Deuda**: el enlace «Volver a mi carrito» apunta a `/volver-a-mi-carrito/?pedido=&key=` (filtro `aralia_order_again_url`); esa página y el botón que llama a `order-again` llegan con T091. Los correos «Pagado sin stock» (`aralia_order_nostock`), Empacado, Despachado y Pieza disponible son T132.
> - **Gates T0 de T070 (4 APROBADOS, sin críticos ni altos) — corregido:** reserva atómica (no hay doble envío ni de SMS), `mail_failed` propia en vez de `payment_mismatch`, fallo permanente vs transitorio, try/catch al encolar y entregar, reintento del SMS, `is_wompi` exacto, baja de SMS sin caché en TODA respuesta (+ `litespeed_control_set_nocache`), página de marca en GET y celular inválido → 200.
> - **Deuda abierta de T070 (antes de T073/T091):** (a) la página «Volver a mi carrito» (T091) debe enviar `Referrer-Policy: no-referrer`, no cachearse y consumir la `key` de la URL; (b) token de baja ligado solo al pedido (si se edita el celular, el enlace revoca el nuevo) y firmado con `wp_salt('auth')` (rotar sales lo invalida): valorar clave propia; (c) la baja no deja traza en `AuditLog` (FR-075); (d) las filas `aralia_mail_*` de `wp_options` no se purgan al borrar el pedido: añadir limpieza; (e) «Pedido recibido» depende de que Action Scheduler corra con puntualidad (cron real, T150/T170); (f) el SMS con «Aralía» va en UCS-2 (70 caracteres por segmento): vigilar el costo; (g) sin correo para `ara-nostock` (T132 «Pagado sin stock» debe ser ítem de la puerta) ni para VOIDED→`refunded`; (h) los textos «sigue reservado un poco más» y «Volver a mi carrito» dependen de reglas aún no garantizadas: revisar con Sara; (i) data-model §3 debe recoger los ganchos `aralia_payment_declined`, `aralia_order_expired`, `aralia_send_order_mail` y la reserva `aralia_mail_*` (junto con M5); (j) pruebas: falta una corrida real de Action Scheduler y la prueba de contrato entre la URL de pago del correo y `OrderPay::receipt_url()`.
> - Pruebas: `tests/php/integration/PaymentMailTest.php` (15).
- [ ] T071 Documentar con capturas, por cada medio de pago, que los campos de pago viven en un iframe de `checkout.wompi.co`, y anexar la confirmación escrita de Wompi sobre SAQ A, en `ops/compliance/saq-a-widget-evidence.md`. **Si no se confirma, detener el proyecto y activar R-01b**
- [ ] T072 Escribir las pruebas negativas de seguridad: IDOR de pedido de invitada: otra `order_key` → 403 en `order-status`, `payment-attempt` y `order-again`; otra sesión → 403 solo en `order-status` (el reintento desde el correo y "Volver a mi carrito" en otro dispositivo funcionan con la clave); límite de frecuencia en los tres; CSRF sin nonce en `aralia/v1` y Store API; CSP por tipo de página (pago con nonce, públicas con hashes, sin terceros en checkout salvo Turnstile, solo Wompi en order-pay, ninguno en Gracias). En `tests/e2e/security-negative.spec.ts`
- [ ] T073 **PUERTA DE LA FASE 1 DEL PLAN**: todo en verde: T066, T068, T069, T071 y T072, T-API-AUTH registrada y un catálogo de prueba importado sin incompletas publicadas. Registro en el ledger TRACE

**Checkpoint**: el pago es seguro y el catálogo carga. Las historias pueden empezar.

---

## Phase 3: User Story 1 — Comprar una pieza suelta desde el celular (Priority: P1) 🎯 MVP
> **Desviación autorizada (2026-11-21)**: Sara decidió empezar US1 ANTES de cerrar la puerta T073 (faltan T069, T071 y T072, que dependen de Wompi, staging y SAQ A). No se despliega ni se abre nada de US1 hasta que T073 esté firmada; los gates T0 de cada bloque siguen aplicando.
> **Bloque L de US1 (T077, T080 parcial, T081, T090 parcial)**: lógica pura con pruebas unitarias (`PriceHistoryTest`, `RecommendedOrderTest`, `CityRateTest`: 18) e integración (`PriceHistoryHooksTest`, `CityRateMethodTest`). `PriceHistory` registra el precio regular al guardar (formato `{price, since}` del importador) y `strike_for( producto )` da el tachado.
> - **Gates T0 del bloque L (architect NO APROBADO por A1/A2; code-reviewer, security y database APROBADOS) — corregido:** (A1) el precio de oferta nativo se ELIMINA al guardar (`sale_price` y fechas): ya no hay tachado de WooCommerce en ninguna superficie (bloques, Store API, REST); se quitó el filtro `is_on_sale` (y su caso AJAX); (A2) la zona metropolitana exige país CO y departamento `CO-ANT` (Barbosa, Caldas y La Estrella de otros departamentos pagan la nacional) y un destino sin país o departamento no obtiene tarifa metropolitana; el historial siempre parte de lo guardado en la base de datos (no se falsifica por CSV ni por código); `ProductMeta::record_price` delega en `PriceHistory::record` (un solo escritor: tope 20, orden, `Clock`, redondeo `round`); el sanitizador aplica el tope; las tarifas en caché de WooCommerce se invalidan al cambiar `aralia_rates`; el envío tiene `tax_status = none`; nombres DANE con coma o paréntesis y tildes descompuestas (NFD) coinciden; entrada de ciudad acotada a 100 caracteres; tarifa finita y ≤ 1.000.000.
> - **Regla del tachado (decisión pendiente de Sara, aplicada la conservadora):** solo se tacha el precio INMEDIATAMENTE ANTERIOR si es más alto que el actual y duró ≥ 14 días. Antes se «rescataba» el precio alto más reciente que hubiera durado 14 días aunque hubiese uno intermedio más bajo (publicidad engañosa). Si Sara prefiere otra regla (p. ej. con ventana de vigencia), se cambia en `PriceHistory::strike_price`.
> - **Deuda del bloque L:** T083 debe pintar el precio con `get_price()` y el tachado SOLO con `strike_for` (nunca `regular_price`/`sale_price` de la Store API); T084: `RecommendedOrder::sort` ordena en memoria, hay que ordenar el conjunto completo o traducirlo a la consulta (si no, se rompe el orden entre páginas), definir «tiene el tono» en un producto variable y variar la caché de página por `?tono=`; T089/T090: retirar el `flat_rate` provisional de la zona de Colombia (si se queda anula el bloqueo), emparejar los municipios por código DANE (departamento + municipio), mostrar a la clienta POR QUÉ no hay envío (`city` o `rate`) y un `register_setting` con saneo para `aralia_rates`; el precio de oferta de productos viejos se limpia al primer guardado.

**Goal**: entrar → elegir → pagar con una mano en 360 px, sin escribir a nadie.
**Independent Test**: con una pieza publicada con stock, una persona de prueba completa la compra en 360 px con cada medio en Sandbox y el pedido aparece pagado.

### Tests (primero)

- [ ] T074 [P] [US1] Escribir el E2E de la compra de una pieza suelta en 360×740 (Labios sin tono → carrito lateral → checkout → widget → Gracias → correo) en `tests/e2e/us1-single-item.spec.ts`
- [ ] T075 [P] [US1] Escribir el E2E del buscador ("corectol" → "corrector") y de "Avísame cuando vuelva" en `tests/e2e/us1-search-and-alerts.spec.ts`
- [ ] T076 [P] [US1] Escribir la prueba de tono: Piel y lápices de Cejas no se agregan sin tono; Labios, Ojos y Pestañas nunca lo piden (SC-003). En `tests/e2e/us1-tone-rules.spec.ts`
- [X] T077 [P] [US1] Escribir las pruebas unitarias de envío por ciudad, precio tachado (14 días) y orden recomendado en `tests/php/unit/{CityRateTest,PriceHistoryTest,RecommendedOrderTest}.php`
- [ ] T078 [P] [US1] Escribir la prueba de payload de analítica: sin PII en claro hacia GA4 ni Meta, `em`/`ph` con hash, `page_location` sin `key=`, ningún tag en checkout, order-pay ni Gracias, y `purchase` una sola vez (SC-012). En `tests/php/integration/AnalyticsPayloadTest.php`

### Implementation

- [ ] T079 [US1] Implementar el selector de tono, `localStorage` (`aralia_tone`) y el rechazo en el servidor de una pieza variable sin variación en `core/src/Tone/` y `core/blocks/tone-selector/`
- [ ] T080 **PARCIAL** (hecho `Catalog/RecommendedOrder` puro: `sort` estable por afinidad de tono y look → disponible → ventas, y `tone_param` que solo acepta familias conocidas; falta cablearlo a la consulta del listado con `?tono=` y el look guardado: T084) [US1] Implementar el orden recomendado (afinidad de tono y look → disponible → `total_sales`; variante `?tono=`) en `core/src/Catalog/RecommendedOrder.php`
- [X] T081 [P] [US1] Implementar el precio tachado con historial de 14 días o más (RN-05) en `core/src/Catalog/PriceHistory.php`
- [ ] T082 [P] [US1] Implementar `GET /aralia/v1/availability` (cacheable 60 s, purga por etiqueta) y la hidratación en el navegador en `core/src/Rest/Availability.php` y `theme/assets/js/availability.js`
- [ ] T083 [US1] Crear el bloque de tarjeta de producto: swatch antes del nombre, etiquetas Nuevo (21 días), Últimas unidades (3 o menos, real) y Agotado, botón "Agregar", y selector de tono solo en Piel y lápices de cejas. En `core/blocks/product-card/`
- [ ] T084 [US1] Crear la plantilla de listado: encabezado con foto, propuesta y conteo; Product Collection + Product Filters (marca, color, look, tono, precio, disponibilidad) con URL compartible; orden. En `theme/templates/archive-product.html` y `theme/templates/taxonomy-product_cat.html`
- [ ] T085 [US1] Crear la ficha en `theme/templates/single-product.html` y `core/blocks/`:
  - Galería, tono con swatch y disponibilidad real.
  - Descripción, cómo se usa, ingredientes e INVIMA si existe.
  - "Combina con", "Cómo llega", compartir y botón fijo en móvil con el precio.
  - Barra de progreso hacia el envío gratis, solo si hay monto configurado (FR-044).
- [ ] T086 [US1] Implementar las reglas del carrito: precio siempre del catálogo, tope de 3 unidades iguales y sesión de invitada de 30 días (`wc_session_expiration`). En `core/src/Cart/CartRules.php` **Cablear (T036)**: `AbuseLimits::evaluate_checkout()` (tope de unidades por línea) y `coupon_attempt()` en el intento de código.
- [ ] T087 [P] [US1] Implementar las alternativas "del mismo tipo" (misma subcategoría y un color en común, con stock, ordenadas por ventas) en `core/src/Catalog/Alternatives.php`
- [ ] T088 [US1] Crear el carrito lateral con la Store API en `core/blocks/side-cart/`:
  - Líneas con tono y cantidad; quitar.
  - "Complétala" con 2 piezas, aviso de pieza agotada con alternativa y barra de envío gratis solo si hay monto configurado.
  - Código plegado; "Pagar" con el total y sellos de pago.
- [ ] T089 [US1] Implementar los campos del checkout con la Additional Checkout Fields API (ciudad con autocompletado DANE, indicaciones en texto plano con prueba de carga XSS, términos obligatorios con declaración de mayoría de edad, novedades sin marcar) y el widget de Turnstile del lado del navegador que envía el token en `extensions.aralia`. Reemplaza el checkout provisional T049. En `core/src/Checkout/Fields.php`, `core/assets/checkout-turnstile.js` y `core/assets/dane-municipios.json` **Cablear (T036)**: `AbuseLimits::evaluate_checkout()` antes de crear el pedido; decisión `challenge` => exigir el desafío visible de Turnstile; `block` => rechazar. **Turnstile**: el widget debe fijar `data-action="checkout"`, enviar el token en `extensions.aralia.turnstile_token`, y **renovarse tras cada respuesta de error del POST** (el token es de un solo uso y el reintento es otro POST); el `hostname` de Cloudflare debe coincidir con el de `home_url()` (apex frente a `www`); E2E que lo compruebe.
- [ ] T090 **PARCIAL** (hecho `Shipping/CityRate` puro y el método de WooCommerce `CityRateMethod` registrado: sin ciudad en la lista o con la tarifa sin definir NO ofrece envío y bloquea el pago; faltan: añadir el método a la zona de Colombia y retirar el envío provisional de T049, el catálogo DANE de municipios (filtro `aralia_national_cities`, T089) y fijar `aralia_rates`, que es decisión de Sara) [US1] Implementar el método de envío `aralia_city_rate` (10 municipios metropolitanos y tarifa nacional; una ciudad fuera de la lista bloquea el pago) en `core/src/Shipping/CityRate.php`
- [ ] T091 [US1] Crear la página Gracias sin terceros, con consulta a `order-status`, tiempos y qué sigue, en `theme/templates/order-confirmation.html` y `core/src/Checkout/ThankYou.php`
- [ ] T092 [US1] Ofrecer crear una cuenta opcional después de comprar y recuperar el carrito persistente al iniciar sesión (FR-045; la página de cuenta completa es P1) en `core/src/Checkout/PostPurchaseAccount.php`
- [ ] T093 [US1] Implementar el índice de búsqueda tolerante a errores y `GET /aralia/v1/search/suggest` en `core/src/Search/` y `core/src/Rest/SearchSuggest.php`
- [ ] T094 [US1] Implementar "Avísame cuando vuelva" en `core/src/Rest/StockAlert.php` y `core/src/Notifications/StockAlerts.php`:
  - Turnstile, consentimiento y doble confirmación por correo.
  - Código antes de cualquier SMS y límite de 3 SMS por número al día.
- [ ] T095 [US1] Implementar la home en `theme/patterns/home-*.php` y `core/src/Admin/HomeSettings.php`:
  - Hero editable y barra superior apagable.
  - 7 categorías, 6 más vendidos (ventas reales), 6 nuevos y "Cómo llega".
  - Galería curada de fotos de pedidos, sin guías ni etiquetas (G-20).
  - Formulario de lista anticipada y pie con medios de pago, políticas y redes.
- [ ] T096 [US1] Implementar la lista de acceso anticipado (`POST /aralia/v1/early-access` con `turnstile_token`, doble confirmación, sincronización con Brevo y evento de servidor `join_early_access`) en `core/src/Rest/EarlyAccess.php`
- [ ] T097 [US1] Implementar la analítica en `core/src/Analytics/`:
  - Banner de consentimiento.
  - `gtag` y Pixel solo en páginas públicas y sin advanced matching.
  - Eventos de navegador: `view_item_list`, `view_item`, `select_tone`, `add_to_cart`, `view_cart`.
  - Eventos de servidor con `event_id`: `begin_checkout`, `add_payment_info`, `purchase`.
  - `client_id`, `fbp` y `fbc` solo con consentimiento.
- [ ] T098 [US1] **PUERTA DE LA FASE 2 DEL PLAN** en `tests/load/smoke.js`, `lighthouserc.json` y `ops/compliance/phase-gates.md`:
  - Lighthouse en home, listado y ficha, incluido el efecto de `?tono=` (B-10).
  - axe-core, k6 de humo 3× y **T-CSP-CACHE**.
  - Repetición completa de T069 y T072 sobre el checkout definitivo.
  - **Prueba con una persona** que compra una pieza sin ayuda en 360 px con una mano (SC-009).

**Checkpoint**: US1 funciona sola. Es el MVP.

---

## Phase 4: User Story 2 — Look completo de una sección con "Agregar todo" (Priority: P2)

**Goal**: un set completo al carrito en 2 toques, con tono una sola vez, y quitar o cambiar piezas.
**Independent Test**: con una sección y un set publicados, se lleva el set desde la home en 2 toques, se cambia una pieza, se quita otra y se paga.

### Tests (primero)

- [ ] T099 [P] [US2] Escribir las pruebas de integración de "Agregar todo" (`tone_required`, `invalid_swap`, `soldout` con alternativa y precio recalculado en el servidor) en `tests/php/integration/AddGroupSetTest.php`
- [ ] T100 [P] [US2] Escribir la prueba unitaria del precio de los sets (suma + ajuste; ángulo de valor solo si Y < X; aviso de sets afectados) en `tests/php/unit/SetPricingTest.php`
- [ ] T101 [P] [US2] Escribir el E2E: 2 toques desde la home, tono una vez, quitar sin romper el grupo, cambiar el gloss y "Disponible con cambio". En `tests/e2e/us2-sets.spec.ts`

### Implementation

- [ ] T102 [US2] Crear el CPT `aralia_set` con su metabox (para quién, pasos, alternativas, ajuste, imagen) en `core/src/Sets/SetPostType.php`
- [ ] T103 [US2] Implementar el precio y el estado de los sets (`available`, `available_with_change`, `soldout`) y el aviso de sets afectados al cambiar el precio de un producto en `core/src/Sets/Pricing.php`
- [ ] T104 [US2] Implementar los sets fijos de Cejas y Labios (producto simple con `_ara_components`, validación de marca no repetida RN-02 y aviso de valor) en `core/src/Sets/FixedSets.php`
- [ ] T105 [US2] Implementar "Agregar todo" como extensión de la Store API (`cart/extensions`, `namespace: aralia`, fuente `set`) en `core/src/Cart/AddGroup.php`
- [ ] T106 [US2] Mostrar la agrupación visual por `_ara_group_id` en el carrito lateral y en el pedido (la hoja de empaque base T048 ya agrupa) en `core/blocks/side-cart/` y `core/src/Orders/ItemDisplay.php`
- [ ] T107 [US2] Crear el bloque de set y la página de sección (Cambiar piezas solo en sets sueltos; selector de tono en la misma página) en `core/blocks/set-card/` y `theme/templates/taxonomy-aralia_seccion.html`
- [ ] T108 [US2] Agregar a la home y la ficha las tarjetas de Principiantes y Makeup no makeup, los sets de Cejas y Labios con la foto del empaque, y "Aparece en estos sets" con un toque. En `theme/patterns/` y `theme/templates/single-product.html`
- [ ] T109 [P] [US2] Implementar el aviso de set agotado como un aviso por cada pieza agotada (G-11) y el evento de servidor `add_set` en `core/src/Notifications/StockAlerts.php` y `core/src/Analytics/ServerEvents.php`

**Checkpoint**: US1 y US2 funcionan cada una por su lado.

---

## Phase 5: User Story 3 — Full face por marca (Priority: P3)

**Goal**: al entrar a Full face, ver el look de cada marca ya armado y llevarlo entero.
**Independent Test**: con 2 marcas elegibles hay una tarjeta por marca; al agotar piezas, la marca desaparece; con menos de 2, la sección se oculta del menú y de la home.

### Tests (primero)

- [ ] T110 [P] [US3] Escribir las pruebas unitarias de `FullFace\Builder` en `tests/php/unit/FullFaceBuilderTest.php`:
  - Mínimo de 4 pasos y de 2 marcas; pieza más vendida; pins.
  - Pasos faltantes sin completar con otra marca.
  - Tono agotado e invalidación de la caché.
- [ ] T111 [P] [US3] Escribir el E2E de RF-F1 a RF-F9: URL estable, tono una vez, Cambiar piezas de la misma marca y paso, y ocultamiento automático. En `tests/e2e/us3-fullface.spec.ts`

### Implementation

- [ ] T112 [US3] Implementar `FullFace\Builder` con caché e invalidación por `CacheInvalidator` en `core/src/FullFace/Builder.php`
- [ ] T113 [US3] Crear la pantalla de administración de Full face (visible, orden, destacadas máx. 3, pins por paso) en `core/src/Admin/FullFaceScreen.php`
- [ ] T114 [US3] Crear las rutas `/full-face` y `/full-face/<marca>` y sus plantillas, y ocultar la sección del menú y la home con menos de 2 marcas, en `core/src/FullFace/Routes.php` y `theme/templates/`
- [ ] T115 [P] [US3] Implementar `GET /aralia/v1/fullface` y `GET /aralia/v1/fullface/{brand}` en `core/src/Rest/FullFace.php`
- [ ] T116 [US3] Añadir la fuente `fullface` a "Agregar todo" (tono una vez; `omit_steps`/`swaps` de la misma marca y paso; `skipped: tone_soldout` con alternativas) en `core/src/Cart/AddGroup.php`
- [ ] T117 [US3] Crear el bloque Full face de la home con las 3 marcas destacadas en `theme/patterns/home-fullface.php`

**Checkpoint**: US1 a US3 funcionan cada una por su lado.

---

## Phase 6: User Story 4 — Comprar para regalar (Priority: P4)

**Goal**: pedido de regalo con mensaje, destinataria y empaque sin precios.
**Independent Test**: una compra con "Es un regalo" muestra en la hoja de empaque el mensaje exacto, la destinataria y "sin precios".

- [ ] T118 [P] [US4] Escribir las pruebas de los campos de regalo (90 caracteres, declaración obligatoria, carga XSS mostrada escapada) en `tests/php/integration/GiftFieldsTest.php` y `tests/e2e/us4-gift.spec.ts`
- [ ] T119 [US4] Implementar los campos de regalo (destinataria, celular, mensaje de 90 caracteres en texto plano, fecha, declaración de autorización y uso solo para la entrega) en `core/src/Checkout/GiftFields.php`
- [ ] T120 [US4] Extender la hoja de empaque base (T048) con los datos de regalo y la marca "empaque sin precios" en `core/src/Orders/PackingSlip.php`
- [ ] T121 [P] [US4] Crear la página del menú Regalos ("Llega empacada, lista para regalar.") y el evento de servidor `gift_mode_on` en `theme/templates/page-regalos.html` y `core/src/Analytics/ServerEvents.php`

---

## Phase 7: User Story 5 — Neceser Aralía personalizado (Priority: P5)

**Goal**: neceser con nombre en vinilo y piezas elegidas, listo para la Cricut.
**Independent Test**: el pedido de un neceser muestra en el panel el texto exacto y el color, y el aviso de no cambio apareció antes de pagar.

- [ ] T122 [P] [US5] Escribir las pruebas del vinilo (14 caracteres, lista blanca, emojis y HTML rechazados), del máximo de 6 piezas y de `no_return_ack` en `tests/php/unit/NeceserValidationTest.php` y `tests/e2e/us5-neceser.spec.ts`
- [ ] T123 [US5] Crear el producto neceser (`_ara_kind = neceser`) y el bloque constructor (tamaño, texto, color, piezas, "Agregar todo" desde un look sugerido, total) en `core/src/Neceser/` y `core/blocks/neceser-builder/`
- [ ] T124 [US5] Añadir la fuente `neceser` a "Agregar todo" y el aviso de no cambio antes de pagar (FR-042) en `core/src/Cart/AddGroup.php` y `core/src/Checkout/NoReturnNotice.php`
- [ ] T125 [US5] Mostrar el texto exacto, el color y el tipo del neceser en el pedido y en la hoja de empaque en `core/src/Orders/PackingSlip.php`

---

## Phase 8: User Story 6 — Surprised bag (Priority: P6)

**Goal**: bolsa sorpresa por tipo, sin contenido visible.
**Independent Test**: una compra por cada tipo llega al panel con el tipo y descuenta el stock de la variación.

- [ ] T126 [P] [US6] Escribir la prueba de que el contenido no se expone en HTML, Store API ni REST y de que el stock se descuenta por variación en `tests/php/integration/SurprisedBagTest.php`
- [ ] T127 [US6] Configurar la Surprised bag como producto variable por `pa_tipo_bolsa` y crear la plantilla de su sección en `core/src/Catalog/SurprisedBag.php` y `theme/templates/`

- [ ] T128 [US6] **PUERTA DE LA FASE 3 DEL PLAN** (con US2, US3, US4, US5 y US6 terminadas): cada sección con al menos un set vendible de punta a punta, T111 (RF-F1…F9) en verde y **SC-001**: 5 de 5 personas de prueba compran un look completo desde un enlace de Instagram en el celular, sin ayuda; registro en `ops/compliance/phase-gates.md`
---

## Phase 9: User Story 7 — Operar la tienda (Priority: P7)

**Goal**: pedidos que recorren sus estados, mensajes automáticos y panel útil.
**Independent Test**: un pedido de prueba pasa por recibido → pagado → empacado → despachado y la clienta recibe los 4 mensajes sin intervención, salvo empacar y despachar.

### Tests (primero)

- [ ] T129 [P] [US7] Escribir el E2E del recorrido completo de estados y mensajes en `tests/e2e/us7-operations.spec.ts`
- [ ] T130 [P] [US7] Escribir las pruebas de reembolsos y reversiones (total, parcial, reversión, restock) y de la resolución de `ara-nostock` en `tests/php/integration/RefundLogTest.php`

### Implementation

- [ ] T131 [US7] Implementar las acciones del panel: empacado con foto (MIME real), despachado con transportadora y guía, entregado manual y automático a los 10 días. En `core/src/Rest/Admin/OrderActions.php`
- [ ] T132 [US7] Implementar los correos Empacado (con foto), Despachado (+SMS con enlace de baja), Pagado sin stock (con contacto) y Pieza disponible (una sola vez; con enlace de baja si va por SMS) en `core/src/Notifications/Emails/`
- [ ] T133 [US7] Implementar "Resolver pedido" para `ara-nostock` (reemplazo de igual o menor precio con reembolso parcial registrado, o reembolso total) y su runbook en `core/src/Rest/Admin/ResolveNoStock.php` y `ops/runbooks/nostock.md`
- [ ] T134 [US7] Implementar el registro de reembolsos y reversiones (sin llamar a Wompi) y su runbook en `core/src/Rest/Admin/RefundLog.php` y `ops/runbooks/refunds-reversals.md`. El runbook incluye qué hacer ante un VOIDED bloqueado sobre `ara-shipped`, `completed` o `ara-nostock` (L-07)
- [ ] T135 [US7] Crear la lista de pedidos por estado con filtros en `core/src/Admin/OrdersScreen.php`
- [ ] T136 [US7] Crear el escritorio de KPIs en `core/src/Admin/Dashboard.php`:
  - Sets más vendidos: sets fijos por producto; sets de piezas sueltas y Full face por `_ara_set_id` (y marca) en pedidos pagados (research R-14).
  - Rechazos por medio, carritos abandonados y reservas vencidas.
  - Tasa de `ara-nostock` (RR-6, RR-7) y stock bajo.
  - Visitas y conversión de la GA4 Data API, con una cuenta de solo lectura.
- [ ] T137 [P] [US7] Implementar la conciliación semanal del reporte de Wompi contra los pedidos (`wp aralia wompi reconcile-report`) en `core/src/Cli/ReconcileReport.php`
- [ ] T138 [US7] Implementar el monitor de scripts (src, inline normalizado, contenido de `widget.js`, cabeceras) y el pedido centinela mensual aislado, con su runbook, en `tools/script-monitor/` y `ops/runbooks/sentinel.md`
- [ ] T139 [P] [US7] Implementar las purgas de R-23 y `wp aralia anonymize` para staging en `core/src/Privacy/Purge.php` y `core/src/Cli/AnonymizeCommand.php`: **Extiende `Support/Maintenance.php`** (ya purga rate_limits, registro de actividad y avisos de stock): añadir ahí las purgas de consentimientos (5 años), lista anticipada, datos de regalo y `customer_ip_address`/`client_id`/`fbp` a 90 días.
  - Avisos de stock: 90 días después de enviados.
  - IP y `client_id`: 90 días.
  - Regalo: 90 días después de la entrega.
  - Exportaciones: 24 h.
- [ ] T140 [P] [US7] Implementar los derechos de la titular (consultar, corregir, suprimir; plazos de 10 y 15 días hábiles; marca de reclamo en trámite) y su runbook en `core/src/Privacy/DataSubject.php` y `ops/runbooks/data-subject-requests.md`
- [ ] T141 [US7] Configurar UpdraftPlus Premium (BD diaria cifrada, archivos semanales, almacenamiento externo con 2FA), escribir `ops/runbooks/restore.md` (incluye recuperar los secretos desde el gestor de contraseñas) y **probar una restauración en staging** (RTO ≤ 8 h)
- [ ] T142 [P] [US7] Implementar la exportación semanal cifrada del registro de actividad fuera del sitio en `core/src/Security/AuditExport.php`
- [ ] T143 [US7] **PUERTA DE LA FASE 4 DEL PLAN**: T129 en verde; SC-012 (una compra de prueba aparece una sola vez en GA4 y en Meta, verificado en sus consolas); restauración de T141 dentro del RTO; **simulacro de alerta**: cambiar un script en staging y comprobar que el monitor (T138) alerta a Sara. Registro en `ops/compliance/phase-gates.md`

**Checkpoint**: puerta de la fase 4 del plan (US7 de punta a punta, SC-012 sin duplicados, restauración probada).

---

## Phase 10: User Story 8 — Confianza antes de pagar (Priority: P8)

**Goal**: páginas legales y de confianza completas y visibles.
**Independent Test**: todas las páginas están publicadas y enlazadas desde el pie y el checkout, y los datos del vendedor son visibles.

- [ ] T144 [P] [US8] Escribir la prueba de que todo formulario con correo o celular registra el consentimiento y de que el checkout no avanza sin aceptar los términos, en `tests/e2e/us8-consent.spec.ts`
- [ ] T145 [US8] Crear las páginas de términos, privacidad (contenido mínimo de FR-074), cambios y garantías (retracto y excepción por higiene), envíos, quiénes somos, Cómo llega y Ayuda, más el contacto solo para pedidos pagados, en `theme/templates/` y `theme/patterns/legal-*.php`. Los textos son del abogado
- [ ] T146 [US8] Mostrar los datos del vendedor y los sellos de pago seguro en el pie y en el embudo en `theme/parts/footer.html`
- [ ] T147 [P] [US8] Escribir la política "no recibimos datos de tarjeta por WhatsApp, redes, correo ni teléfono" y las respuestas modelo para atención (FR-083a) en `ops/runbooks/customer-replies.md`

---

## Phase 11: Polish & apertura (transversal)

**Purpose**: controles operativos T0, verificación final y sign-off.

- [ ] T148 Escribir el plan de respuesta a incidentes (escenarios, contactos, aislar y restaurar, aviso a la SIC y a las titulares, nota de causa raíz) y hacer un simulacro de mesa en `ops/runbooks/incident-response.md`
- [ ] T149 [P] Escribir los runbooks de parcheo (SLA de 7 días; emergencia: ocultar el medio de pago) y de rotación de llaves (incluye `ARALIA_PII_KEY` con re-cifrado) en `ops/runbooks/patching.md` y `ops/runbooks/rotate-keys.md`
- [ ] T150 Completar el inventario de scripts con la CSP en Report-Only durante 2 semanas, con cada medio en Sandbox **y en producción**, y pasar la CSP a modo aplicado, en `ops/script-inventory.md` **Incluye**: pasar la CSP a `enforce` (la línea base lo exige desde el go-live: constante `ARALIA_GO_LIVE`, que se define en T160; antes, producción corre en report-only y `csp_enforce` se omite para no impedir despliegues); sustituir en `Csp::nonce_handle_patterns()` los prefijos genéricos por los handles exactos del inventario de las páginas de pago (RR-16); ruta de `connect.facebook.net/signals/config/<id>` del Pixel; confirmar que LiteSpeed no minifica ni retrasa los inline de páginas públicas (T-CSP-CACHE: los hashes de la cabecera deben ser un subconjunto de los inline del cuerpo, y cada inline ejecutable del cuerpo sin hash se reporta); módulos de script (`@wordpress/interactivity`) y `form-action` del checkout por bloques. **Paso obligatorio en staging**: `curl -sI` al checkout, a order-pay y a Gracias debe mostrar `Cache-Control: no-store`/`no-cache` (la prueba automática solo cubre la señal a LiteSpeed y `DONOTCACHEPAGE`: `nocache_headers()` no se puede observar en CLI); guardar la salida como evidencia. Los `src` relativos sin `/` inicial no reciben nonce (WordPress emite URLs absolutas; revisar si staging usa `http` o un CDN en otro host antes de pasar a `enforce`).
- [ ] T151 Obtener y archivar el escaneo ASV aprobado del dominio en `ops/compliance/asv/`
- [ ] T152 Ejecutar OWASP ZAP baseline contra staging (sin hallazgos altos), k6 a 10× (`tests/load/peak.js`), Lighthouse y axe finales; resultados en `ops/compliance/pre-launch-tests.md`
- [ ] T153 Obtener la revisión humana independiente de todo el código que llega a producción, con foco en el camino de pago (guard, `Orders/`, `Checkout/`, `Cart/`, `Rest/`), con evidencia en el ledger TRACE
- [ ] T154 [P] Escribir la prueba de contenido de las reglas de marca (sin "colombian", sin "kit", sin "!!", sin el número de marcas) y hacer la revisión manual de textos en `tests/php/integration/BrandRulesTest.php`
- [ ] T155 Cerrar los pendientes legales con el abogado: política de datos, contratos de transmisión, RNBD, Ley 2300 y efecto del "Entregado" automático sobre el retracto (B-09). Si el abogado lo pide, ajustar `aralia_auto_complete_days`
- [ ] T156 Desactivar la sincronización de compatibilidad de HPOS tras los E2E de los cuatro medios con HPOS como único almacenamiento (R-03)
- [ ] T157 Cargar las llaves de producción y la URL de eventos de producción, hacer una compra real pequeña y un retiro a la cuenta bancaria (RF-51), retirar las llaves de Sandbox y borrar pedidos, usuarios y datos de prueba (6.5.6); repetir T069 con los medios reales **Depende de T150**: definir `ARALIA_GO_LIVE = true` ANTES de la primera compra real, para que la línea base exija la CSP en `enforce` (producción no debe cobrar con la CSP en report-only).
- [ ] T158 [P] Publicar `/.well-known/security.txt` en `theme/` o en la regla de reescritura de `core/src/Security/SecurityTxt.php`
- [ ] T159 Completar el cuestionario SAQ A v4.0.1 y la atestación de cumplimiento del comercio (criterios de elegibilidad E1–E7 y requisitos aplicables, con referencia a la evidencia de `ops/compliance/`) en `ops/compliance/saq-a.md`
- [ ] T160 Completar `ops/go-live-checklist.md` (incluye las condiciones de T166; 13.1 del documento fuente + 6.5.6 + AOC + ASV + evidencia y cuestionario SAQ A) y conseguir la **firma de Sara** (sign-off T0) **Definir `ARALIA_GO_LIVE = true`** en `aralia-secrets.php` de producción: desde ese momento `wp aralia baseline check` exige la CSP en `enforce` (`csp_enforce`).
- [ ] T161 Cambiar la bio de redes de "Pronto, compra en línea" a "Compra en línea" el día de la apertura (documento fuente 1.3, frase de marca; spec FR-084)

---

## Dependencies & Execution Order

### Dependencias entre fases

- **Setup (F1)**: sin dependencias.
- **Fundacional (F2)**: depende de F1 y **bloquea todas las historias** hasta la puerta T073.
- **US1 (F3)**: depende de T073. Es el MVP.
- **US2 (F4)**: depende de T073. Usa el carrito lateral de US1 (T088) para mostrar los grupos; si se hace en paralelo, T106 espera a T088.
- **US3 (F5)**: depende de US2 (T105, "Agregar todo").
- **US4 (F6)**: depende de T073 y del checkout de US1 (T089).
- **US5 (F7)**: depende de US2 (T105); extiende la hoja de empaque base (T048).
- **US6 (F8)**: depende de T073 y del carrito y checkout de US1 (T088, T089).
- **US7 (F9)**: depende de T073 y de la hoja de empaque base (T048).
- **US8 (F10)**: depende de T073 y del checkout de US1 (T089); los textos dependen del abogado (T155).
- **Puerta de la fase 3 del plan** (última tarea de F8): depende de US2, US3, US4, US5 y US6.
- **Pulido (F11)**: depende de todas las historias que entren en la apertura.

### Dentro de cada historia

Pruebas (que fallen) → modelos o servicios → endpoints → bloques y plantillas → integración. Todo commit pasa por un PR aprobado por la revisora; lo hace cumplir `ops/deploy.sh` (CODEOWNERS no bloquea con el plan Free; T011).

### Oportunidades de paralelismo

- F1: T004, T006, T007, T010 y T013–T017 en paralelo.
- F2: tareas [P] (pueden ir en paralelo una vez cumplidas las dependencias de su bloque): T022, T024, T025, T027, T028, T030, T031, T034, T035, T037, T040, T046, T051, T052, T055, T057, T062, T064, T065, T066, T067. T029 espera a T028; en el camino de pago, las [P] esperan a T050 y T054.
- Después de T073: US1, US2 y US7 pueden avanzar en paralelo (US2 espera a T088 solo para T106); US6 y US8 empiezan cuando están T088 y T089; US3 y US5 siguen a US2.
- En F2, T028 (Brevo) va antes de T029 (alertas por SMS).

### Ejemplo de paralelo: User Story 1

```bash
# Pruebas primero, en paralelo:
T074 tests/e2e/us1-single-item.spec.ts
T075 tests/e2e/us1-search-and-alerts.spec.ts
T076 tests/e2e/us1-tone-rules.spec.ts
T077 tests/php/unit/{CityRateTest,PriceHistoryTest,RecommendedOrderTest}.php
# Luego servicios independientes en paralelo:
T081 core/src/Catalog/PriceHistory.php
T082 core/src/Rest/Availability.php
T087 core/src/Catalog/Alternatives.php
```

---

## Implementation Strategy

### MVP primero

1. Fase 1 (Setup) y Fase 2 (Fundacional) hasta la **puerta T073**: pago seguro y verificado.
2. Fase 3 (US1): compra de una pieza suelta.
3. **Parar y validar** con una persona de prueba en 360 px (SC-009).

### Entrega incremental

US1 → US2 → US3 (diferenciador) → US4 + US6 → US5 → US7 → US8 → apertura (F11). Cada incremento pasa por los gates T0 de `logidev` antes de seguir.

### Bloqueos externos (no detienen el desarrollo, sí la apertura)

Cuenta Wompi aprobada y AOC (T015), confirmación de Wompi sobre SAQ A (T071), abogado (T145, T155), fotos y swatches reales e inventario completo, operador y tarifas de envío (`aralia_rates`), figura legal, IVA y datos del vendedor (T146).

---

## Notes

- Total: **168 tareas**: Setup 19, Fundacional 61, US1 25, US2 11, US3 8, US4 4, US5 4, US6 3, US7 15, US8 4, Pulido 14.
- Las bajas de la revisión de la iteración 3 quedaron así: L-01 en T056 y T068; L-02 en T065 y T069; L-03 en T029; L-06 en T045; L-07 en T134. L-04, L-05 y L-08 ya se corrigieron en los artefactos.
- Commit al cerrar cada tarea o grupo lógico; ninguna tarea del camino de pago se mezcla en el mismo commit con cambios de otra área.

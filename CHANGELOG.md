# Changelog

All notable changes to Woo2Odoo are documented here.

Format follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).
Versioning follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Release notes are also published as [GitHub Releases](https://github.com/slemos/woo2odoo/releases).

---

## [Unreleased]

---

## [1.7.0] - 2026-12-11

### Added
- **Reservas de stock en el servicio compartido (carros y pedidos).** Ajuste "Cart and order holds" (`stock_reservations`, pestaña Export) con tres modos: **off** (por defecto, no envía nada), **shadow** (solo lectura: consulta qué podría reservar cada carro y registra en los logs de WC, fuente `woo2odoo-reservations`, lo que el servicio no alcanzaría a cubrir; nunca escribe) y **on**.
  - **Nunca frena ni rechaza al cliente.** Todas las llamadas al servicio se hacen después de entregar la página (`Woo2Odoo_Deferred`: hook `shutdown` + `fastcgi_finish_request()` bajo PHP-FPM; sin FPM corren al final de la petición). Si fallan se ignoran, sin reintentos. No hay chequeo en el checkout: el pedido siempre se crea y, si el servicio indica que no alcanzaba, queda una nota en el pedido y un log para resolverlo a mano.
  - En **on**: cada cambio del carro reserva sus unidades (se reenvía solo si el contenido cambió o pasó un tercio del tiempo de reserva); al crearse el pedido, la reserva del carro pasa a ser la del pedido (clave de idempotencia por pedido); los pedidos cancelados, fallidos, reembolsados o a la papelera liberan sus unidades. Sin sesión ni usuario no se reserva nada. Tiempo de reserva configurable en minutos (el servicio aplica su mínimo y máximo).
  - Nueva acción `woo2odoo_order_synced( $order_id, $sale_order_id )` cuando un pedido queda sincronizado en Odoo; el servicio la usa para dejar de contar la reserva del pedido cuando la lectura horaria de Odoo ya lo incluye. Una tienda con pedidos apagados nunca la emite.
  - **No activar "on" en una tienda cuyos pedidos no llegan a Odoo por este plugin** (hoy el B2B): sus reservas de pedido no se absorberían y su stock quedaría descontado dos veces.
  - Nueva frecuencia **"Every 5 minutes"** para el job de stock, solo con la fuente "Servicio de stock" (con Odoo directo se usa cada hora). El job solo deja registro cuando actualizó algo.
  - Tests: `tests/pure/StockReservationsTest.php`.
- **Modo "solo stock" y fuente de stock desde el servicio compartido (para el B2B).** Pensado para un sitio que debe recibir el stock actualizado pero no crear clientes ni pedidos en Odoo. Todo valor por defecto reproduce el comportamiento anterior.
  - Interruptor **"Enviar pedidos y clientes a Odoo"** (`sync_orders`, pestaña Export; constante `WOO2ODOO_ORDERS_DISABLED`). En "Desactivado" no se envían pedidos, reembolsos, cancelaciones ni clientes, pero el stock sigue. El interruptor general `export_order` sigue apagándolo todo. Antes el general también detenía el stock y no había forma de apagar solo los pedidos; ahora `Woo2Odoo_Config::sync_enabled()` rige los pedidos y `stock_enabled()` el stock.
  - **Fuente de stock** (`stock_source`): "Odoo directamente" (por defecto, igual que antes) o "Servicio de stock". Con el servicio, el job programado baja de una sola llamada firmada (HMAC-SHA256) el stock que este sitio debe mostrar, ya descontadas las reservas del otro sitio, y no construye cliente de Odoo. Ajustes: host, puerto, id del sitio, secreto (mejor como constante `WOO2ODOO_STOCK_SECRET` en wp-config.php) y timeout.
  - A prueba de fallos: si el servicio no responde, contesta error, manda una lista vacía o su lectura de Odoo tiene más de 3 horas, el job se detiene sin tocar ningún producto. Solo guarda los productos cuyo stock cambió.
  - WP-CLI: `wp woo2odoo stock-service test` (comprueba dirección, firma e id del sitio) y `wp woo2odoo stock-service sync` (corre el job una vez).
  - Tests: `tests/pure/StockServiceTest.php` (25 casos, incluida la firma contra vectores generados por el servicio).
- **Aviso cuando el total de Woo difiere del total de Odoo.** Pedido de Ailen y Sigrid (tolerancia de $2 fijada por Sigrid). Un minuto después de guardar un pedido ya sincronizado (la sincronización misma y cualquier edición posterior en el admin), un evento de wp-cron lee el pedido de venta en Odoo y compara `amount_total` con el total de Woo. Si difieren en más de $2 deja una nota en el pedido ("el total de Woo X es distinto del total de Odoo Y") y marca el pedido con `_woo2odoo_total_diff`; si después coinciden, limpia la marca y lo anota. Solo avisa: no corrige, no bloquea y no cambia el estado de sync (sigue `synced`).
  - Pestaña "Estado Odoo": nuevo filtro **"Con diferencia de total"** y una insignia roja "diferencia de total" junto al estado, con los dos montos al pasar el cursor.
  - Auditoría por consola, solo lectura: `wp woo2odoo check-totals [<pedido>] [--since=YYYY-MM-DD] [--apply] [--format=csv]`. Con `--apply` escribe las mismas notas y marcas.
  - No llama a Odoo dentro de la petición que guarda el pedido, no repite notas mientras la diferencia no cambie y, si Odoo no responde, se salta el pedido sin error. Filtro `woo2odoo_total_tolerance` para cambiar la tolerancia.
  - Tests: `tests/pure/TotalCheckTest.php` (16 casos sin WordPress). Probado además en staging con un Odoo simulado.
- **Pestaña "Test / Debug" con lista de correos de prueba que no se sincronizan con Odoo.** Los pedidos y reembolsos cuyo correo (de facturación o el de la cuenta del cliente) coincide con la lista no crean cotización, factura, pago ni nota de crédito en Odoo, para poder probar compras reales en producción sin ensuciar la contabilidad. Todo es configurable desde el admin y se guarda en una opción de WordPress (`Woo2Odoo-plugin-testing`):
  - Interruptor general (apagado por defecto), lista de correos exactos o con comodines `*` / `?` (por ejemplo `qa+*@example.com`), un interruptor aparte para pedidos y para reembolsos, y nota en el pedido opcional.
  - Seguridad: solo afecta a pedidos que **nunca** se exportaron a Odoo (un pedido ya sincronizado sigue su flujo normal); se rechazan al guardar los patrones demasiado amplios (`*@gmail.com`, comodines en el dominio).
  - No es silencioso: el pedido queda con estado `skipped` ("omitido (prueba)"), con filtro propio en la pestaña "Estado Odoo", mensaje en el metabox del pedido, aviso en la pestaña mientras el modo esté activo, y se informa como omitido (no como fallo) en WP-CLI.
  - Dos capas. Los hooks automáticos (`on-hold`/`processing`, job en segundo plano, reembolsos, cancelaciones) deciden **antes de crear el cliente de Odoo**, por lo que un pedido de prueba se omite incluso con Odoo caído o mal configurado (el constructor de `Woo2Odoo_Client` ya conecta con Odoo y lanza excepción si falla). La guarda de `order_sync()` / `refund_sync()` es la capa de respaldo y cubre WP-CLI, las acciones de admin y el botón de re-sincronizar; en esas rutas manuales el cliente se crea primero y luego se omite. Si la propia capa de omisión fallara, el pedido se sincroniza con normalidad (falla abierto).
  - Filtro `woo2odoo_skip_test_order` para extender la decisión.
  - Tests: `phpunit-pure.xml` (30 tests sin WordPress) y `tests/wpunit-test-orders-skip.php` (integración).
- **Preparación multi-tienda (B2B).** Todo nuevo ajuste tiene como valor por defecto el comportamiento de 1.6.1; un test de regresión compara los payloads contra una copia congelada de 1.6.1 (`tests/fixtures/`).
  - Interruptor general `export_order` (ahora un select Activado/Desactivado; sin valor o `'true'` = activado) y constante `WOO2ODOO_SYNC_DISABLED`. Desactivado: ningún hook, CLI ni acción de admin sincroniza pedidos, reembolsos, cancelaciones ni stock. Filtro `woo2odoo_sync_enabled`.
  - Prefijo de referencia `origin_prefix` / filtro `woo2odoo_origin_prefix`: `origin`, `client_order_ref` y referencias de pago usan prefijo + ID; las búsquedas por `origin` (sync, backfill) son exactas, así que una tienda con prefijo nunca vincula un SO de otra.
  - Fuente de datos fiscales `fiscal_source` (`legacy` por defecto, `order_first`) en un único helper `get_fiscal_data()`; filtro `woo2odoo_customer_data`.
  - Resolución de partner: filtro `woo2odoo_partner_id` (ID explícito, antes de buscar/crear) y búsqueda opcional por RUT (`partner_match_rut`, apagada por defecto).
  - Recargos (fees) como líneas de un producto de servicio configurable (`fee_product`, ID o SKU); sin configurar se ignoran como antes.
  - Envío: solo se divide por 1,19 si WC no informa IVA de envío aparte; producto de envío configurable (`shipping_product_id`, por defecto 1229).
  - Vendedor y equipo (`salesperson_user_id`, `sales_team_id`) y filtro `woo2odoo_sale_order_vals`.
  - Modo sombra (`shadow_mode` / `WOO2ODOO_SHADOW_MODE`): las escrituras a Odoo se registran (log `woo2odoo-shadow`) y devuelven IDs falsos; las lecturas siguen yendo a Odoo; el pedido WC no se modifica. Comando `wp woo2odoo shadow <id> [--diff]`.

### Fixed
- **Bloqueo por pedido**: el webhook de la pasarela y la página de retorno ya no pueden sincronizar el mismo pedido en paralelo (`Woo2Odoo_Sync_Lock`, `INSERT IGNORE` en `wp_options`, TTL 180 s).
- **`add_order_line_items()` actualizaba la línea equivocada**: pasaba el ID del `sale.order` como ID de línea. Solo ocurría con un mismo SKU repetido en el pedido; ahora cada repetición crea su propia línea.

## [1.6.1] - 2026-09-16

### Fixed
- **La cancelación del `sale.order` no ocurría** (detectado probando 1.6.0 en producción). `sale.order::action_cancel` no cancela cuando el pedido tiene una factura asociada: devuelve un `ir.actions.act_window` que abre el asistente "Cancel Quotation". Ese dict es truthy, así que el código lo leía como éxito mientras el SO seguía en `sent`. Ahora se crea y ejecuta el asistente `sale.order.cancel` que Odoo mismo abriría.
- **Detección de éxito invertida en la boleta**: `account.move::button_cancel` devuelve un valor falsy incluso cuando cancela, por lo que se reportaba un fallo inexistente. El éxito de las tres operaciones (SO, boleta y pago) ahora se verifica releyendo el `state` del registro, nunca por el valor de retorno.

## [1.6.0] - 2026-09-16

### Added
- **Cancelación propagada a Odoo**: nuevo hook `woocommerce_order_status_cancelled` → `Woo2Odoo_Order_Manager::cancel_sync()`. Cancela el `sale.order` vinculado en Odoo. Los hijos se tratan de forma conservadora: una boleta (`account.move`) en `draft` se cancela también, pero una boleta ya contabilizada (`posted`) NUNCA se cancela automáticamente ni genera una nota de crédito — solo se registra y se deja una nota en el pedido WC pidiendo revisión manual. Mismo criterio para el pago: solo uno en `draft` se cancela automáticamente. Idempotente (`_woo2odoo_cancel_synced`) y degrada con gracia si Odoo no responde.
- Los `stock.picking` pendientes no se tocan explícitamente: `action_cancel` sobre el `sale.order` ya los cancela en cascada (verificado contra Odoo de producción en 4 de 4 pedidos cancelados con picking pendiente). Un picking ya `done` queda como está, que es lo correcto — revertir mercadería despachada requiere una devolución.

### Fixed
- Con `l10n_cl`, `account.payment` usa `canceled` para el estado cancelado, por lo que la comparación contra `cancelled` nunca coincidía. Se aceptan las tres grafías.

## [1.5.2] - 2026-07-09

### Fixed
- **Shipping cost sent net of IVA to Odoo**: `price_unit` in `add_shipping_line()` was the IVA-inclusive total from WooCommerce; Odoo then applied 19% again, doubling the tax. The value is now divided by 1.19 before being sent so Odoo can calculate IVA on its own.

## [1.5.1] - 2026-07-06

### Fixed
- **HPOS compatibility en `create_invoice_for_so()`**: reemplazado `get_post_meta()` por `wc_get_order()->get_meta()` para leer `_billing_invoice_type`. Con HPOS activo y sync-on-read deshabilitado (WC 10.7+), `get_post_meta()` puede retornar un valor stale; la lectura vía WC CRUD va directo a `wc_orders_meta`.

### Changed
- Eliminada función `create_invoice()` (código muerto — nunca fue invocada desde ningún caller activo; su funcionalidad equivalente existe en `create_invoice_for_so()`).

## [1.5.0] - 2026-07-06

### Added
- **Sincronización de pago BACS a Odoo**: cuando un pedido BACS pasa a `processing`, se crea el pago en Odoo (confirmando el SO si aún está en borrador) y se vincula la factura emitida. No se genera pago mientras el pedido está en `on-hold`.
- **Errores de sync superficiados como notas de pedido WC**: en lugar de fallar silenciosamente, los errores de sincronización quedan registrados como notas internas del pedido con el mensaje específico de Odoo.
- **Nota cuando la factura se sincroniza pero el método de pago es desconocido**: visibilidad extra para métodos de pago no mapeados.
- **Suite PHPUnit portable (wp-env)**: tests de integración corren localmente via `wp-env` sin necesidad de credenciales de producción. CI GitHub Actions integrado.

### Fixed
- El pago BACS no se creaba si el SO estaba en borrador al momento del `processing` — ahora se confirma el SO primero.
- `get_customer_data()`: el detalle del error de cliente se asignaba después del guard de email, ocultando el error real.
- `process_order_action()`: se eliminó la nota de error genérica que duplicaba mensajes.

## [1.4.0] - 2026-07-05

### Added
- **Tab "Estado Odoo"** en la configuración del plugin: tabla de pedidos con su meta de sincronización — Pedido, Monto, Sale Order, Boleta, Pago y Estado — con enlaces directos a Odoo (SO/boleta). Barra de filtros con contadores (con error / pendientes / sin intentar / sincronizados / todos) y paginación. Lee solo meta almacenada (no consulta Odoo al renderizar). Excluye reembolsos del listado.
- **Sincronización por fila** (botón "Sincronizar", AJAX síncrono, actualiza la fila sin recargar) para reintentos puntuales.
- **Selección + sincronización en segundo plano**: checkboxes por fila + "seleccionar todos", y botón **"Sincronizar seleccionados"** que **encola cada pedido en Action Scheduler** (`as_enqueue_async_action`, grupo `woo2odoo`) y responde al instante. La cola procesa los pedidos en background (loopback async o cron del host), sin bloquear el navegador ni límites de timeout. Los pedidos encolados pasan a estado `pending` de inmediato; el resultado real (`synced`/`failed` con el error de Odoo) queda reflejado al terminar cada job. Handler de la acción: `woo2odoo_sync_single` → `auto_sync_order()`. Clase nueva `Woo2Odoo_Sync_Status_Tab`.
- **Aviso global en el admin** cuando hay pedidos con error de sincronización: muestra el conteo y un enlace directo al tab "Estado Odoo" (filtrado a los con error). Descartable por 12 h por usuario (transient). Solo para usuarios con `manage_woocommerce`; no aparece en la propia página del plugin.
- **Comando `wp woo2odoo backfill`**: vincula pedidos antiguos con su Sale Order + Boleta ya existentes en Odoo (búsqueda por `origin`, la referencia autoritativa) y los marca `synced`, **sin crear nada y sin generar pago** — para pedidos conciliados manualmente. Prefiere la boleta apuntada por la meta legacy `_odoo_invoice_id` si pertenece al SO. Flags `--before`, `--wc-status`, `--limit`, `--dry-run`, y `--missing-invoice` (procesa los que ya tienen Sale Order pero les falta la boleta — p.ej. pedidos que una versión previa sincronizó a medias, incluso corrigiendo un `_odoo_sale_order_id` desfasado, ya que se re-vincula por `origin`). Método `Woo2Odoo_Order_Manager::backfill_from_odoo()`.

## [1.3.3] - 2026-07-05

### Fixed
- **`format_rut()` corrupted RUTs ending in K.** The formatter stripped every non-digit, so a valid `K` check digit (~9% of Chilean RUTs, e.g. `14501736-K`) was removed and the RUT became a different, wrong number (`1450173-6`). It now preserves the `K` check digit and only strips separators from the body.
- **Opaque sync failures on customer creation.** When Odoo rejected the partner (e.g. an invalid RUT), `order_sync()` reported the generic `Customer data unavailable`, indistinguishable from an auth failure. The real Odoo error is now captured (`Woo2Odoo_Client::get_last_error()`) and surfaced in `_woo2odoo_sync_error` and the order note (e.g. "RUT [14501736-7] does not seem to be valid").

## [1.3.2] - 2026-07-05

### Fixed
- **Stale Redis cache served phantom Sale Orders** (critical). `Woo2Odoo_Client::search_read()` cached every result in Redis for an hour. The `order_sync()` guard used that cached wrapper to check whether a SO already existed, so a since-deleted QA test SO was still returned from cache — the sync linked a phantom SO (`_odoo_sale_order_id` pointing to a non-existent record) instead of creating a real one, and the `state != cancel` filter was silently bypassed because the query never reached Odoo.
- **DivisionByZeroError on corrupt line items.** An order line with `quantity = 0` (external data corruption, e.g. a 3PL REST `PUT` that zeroed quantities) caused `add_order_line_items()` to fatal on `total / quantity`, aborting mid-sync and leaving an orphan empty SO in Odoo.

### Changed
- **`search_read()` caching is now opt-in.** Default is no cache; callers pass `'cache' => true` only for immutable/slow-changing lookups (SKU→id maps via `get_odoo_skus`, `res.country`/`res.country.state`). All mutable-state reads (sale.order, account.move/payment, res.partner, stock `free_qty`) are always fresh. Removed the now-unnecessary cache-flush workaround in `Woo2Odoo_Stock_Manager`.
- **`order_sync()` pre-flight validation.** Orders with any line `quantity <= 0` now fail cleanly (status `failed` + order note) before any Odoo record is created, instead of fataling.
- `order_sync()` / `refund_sync()` now catch `\Throwable` (not just `\Exception`) so PHP `Error`s mid-sync set status `failed` instead of leaving partial Odoo records.

## [1.3.1] - 2026-07-04

### Changed
- Sync guard: when an active SO is found in Odoo for the same WC order, the plugin now **links** the existing Odoo records to WC order meta (`_odoo_sale_order_id`, `_woo2odoo_invoice_id`, `_woo2odoo_payment_id`) and marks the order as `synced`, instead of blocking with a `failed` status. The `invoice_ids` field was added to the SO `search_read` to support invoice linking.

### Fixed
- MercadoPago payments: `_paid_date` (written by WC core, not the MP plugin) was missing on some orders, causing `get_payment_info_from_wc_order()` to return `false` silently and skip `account.payment` creation in Odoo. The sync now falls back to `$order->get_date_paid()` when `_paid_date` is empty.

---

## [1.3.0] - 2026-07-03

### Added
- **Sync guard**: `order_sync()` now searches for existing non-cancelled SOs (`state != cancel`) in Odoo before creating a new one. If an active SO is found, the sync is blocked and an order note is added explaining the reason. Cancelled SOs are ignored — a new SO is created normally.
- **Live admin metabox**: "Sincronización Odoo" now fetches real-time status from Odoo on render (cached 5 min via transient). Shows the SO name (`S02487`), direct `↗` links to the SO and Invoice in Odoo, coloured state badges (SO: sale/sent/cancel — Invoice: posted/draft/cancel — Payment: paid/in_payment/not_paid), and the WC sync status with date. `?woo2odoo_refresh=1` invalidates the cache. Falls back gracefully when Odoo is unavailable.
- **WP-CLI command** `wp woo2odoo sync`: batch re-sync from the command line. Flags: `--status` (pending/failed/never/all), `--wc-status`, `--limit`, `--dry-run`. Single-order mode (`wp woo2odoo sync <id>`) shows full detail including the resulting Odoo SO ID on success.
- `set_sync_status()` private helper in `Woo2Odoo_Order_Manager`: consistently writes `_woo2odoo_sync_status`, `_woo2odoo_sync_date`, and `_woo2odoo_sync_error` to WC order meta at each stage of the sync flow (pending → synced/failed).

### Changed
- Metabox "⟳ Refrescar desde Odoo" link is now shown even when the order has no sync meta yet (previously hidden on early-exit path).

---

## [1.2.0] - 2026-06-29

### Fixed
- **Guest orders** (critical): orders placed without a WP account never synced to Odoo. `get_customer_data()` passed `false` to `create_or_update_customer()` when no WP user existed — partner was created empty or the sync aborted silently. New `create_customer_from_order()` builds the Odoo partner from the order's billing address and `_billing_rut` meta. ([PR #4](https://github.com/slemos/woo2odoo/pull/4))
- `stdClass` array access: fixed `Cannot use object of type stdClass as array` when `order_sync()` found an existing SO — `search_read` with `single: true` returns a `stdClass`, not an array. ([PR #4](https://github.com/slemos/woo2odoo/pull/4))

---

## [1.1.0] - 2026-06-18

### Added
- **Payment reconciliation**: `create_outstanding_payment()` automatically creates an `account.payment` in Odoo (state `in_process`, configurable Bank journal via `payment_journal_id`) when an order is paid via Transbank WebpayPlus or MercadoPago Basic. The invoice stays in DRAFT for manual confirmation by the accountant. ([PR #1](https://github.com/slemos/woo2odoo/pull/1))
- **Stock sync** (Odoo → WC): `Woo2Odoo_Stock_Manager` imports product stock from Odoo `free_qty` on a configurable schedule (hourly / twicedaily / daily). ([PR #3](https://github.com/slemos/woo2odoo/pull/3))
- **Order action button**: "Sincronizar con Odoo" in the WC order actions dropdown triggers a manual re-sync from the order edit screen. ([PR #3](https://github.com/slemos/woo2odoo/pull/3))
- **Admin metabox** (initial): read-only panel in the WC order edit screen showing Odoo SO, invoice, and payment IDs. HPOS and classic storage compatible. ([PR #3](https://github.com/slemos/woo2odoo/pull/3))
- New admin settings: `payment_journal_id` (Bank journal ID in Odoo for incoming payments) and `invoice_terms_url` (T&C URL embedded in invoice narration). ([PR #1](https://github.com/slemos/woo2odoo/pull/1))

### Fixed
- Invoice document type: defaults to (39) Boleta Electrónica; switches to (33) Factura Electrónica only when `_billing_invoice_type=1` on the WC order. ([PR #1](https://github.com/slemos/woo2odoo/pull/1))
- Delivery address: `get_or_create_address()` now updates an existing Odoo partner address instead of skipping with stale data. ([PR #1](https://github.com/slemos/woo2odoo/pull/1))
- `payment_reference` is set to `WC#NNNNN` before `action_post` so Odoo does not overwrite it with the invoice document name. ([PR #1](https://github.com/slemos/woo2odoo/pull/1))
- Settings persistence: corrected option key to `Woo2Odoo-plugin` to align `register_setting` with `get_option` — settings were saving to a different key than they were read from. ([PR #3](https://github.com/slemos/woo2odoo/pull/3))
- Redis `alloptions` bloat: `fix_options_autoload` prevents plugin options from polluting the shared `alloptions` blob. ([PR #3](https://github.com/slemos/woo2odoo/pull/3))

---

## [1.0.0] - 2026-06-10

### Added
- Initial release.
- WC order → Odoo `sale.order` sync triggered on `woocommerce_order_status_processing`.
- Partner management: find-or-create `res.partner` (contact, invoice address, delivery address) from WC order billing/shipping data.
- Invoice creation: `create_invoice_for_so()` creates a draft `account.move` (Boleta/Factura Electrónica) in Odoo, linked to the SO lines.
- Shipping line sync: maps WC shipping total to a configurable Odoo product.
- Refund sync: `refund_sync()` creates a credit note (`out_refund`) in Odoo when a WC refund is registered.
- Admin settings UI: Connection tab (URL, DB, user, API key) and Export tab (journal, document type, payment journal, terms URL).
- PHP 8.3 compatible via JSON-RPC 2.0 (`winternet-studio/odoo-jsonrpc-client` / Guzzle), replacing the XML-RPC dependency that was removed in PHP 8.
- Chile l10n: `l10n_latam_document_type_id` mapping, RUT formatting, `res.country.state` region codes.

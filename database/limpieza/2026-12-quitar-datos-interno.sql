-- =====================================================================================
-- Limpieza de la base del MARKET (Agente Market): quita las cuentas y datos del interno.
--
-- Hasta la separación (2026-12) una sola base guardaba las dos apps. El interno ya tiene su
-- propia base; este script borra de la del Market lo que es del interno: cuentas de roles 1-3,
-- sus empresas, clientes, propiedades y órdenes, y las funciones que solo usa el interno
-- (chats, calendario, comprobantes, logos y pies de reporte).
--
-- Decisiones (2026-12-04):
--   * Root (rol 0) y roles 4-9 se quedan.
--   * Las cuentas internas que trabajaron en órdenes del Market también se borran, con sus
--     reportes y asignaciones; esas órdenes se quedan sin técnico.
--   * El cliente genérico id 1 ("Cliente de Prueba") nunca se borra: lo usan propiedades del Market.
--
-- Funciona por reglas (no por una lista fija de ids), así que sirve con los datos del día.
-- NO borra archivos de Cloudinary ni del disco: solo filas de la base.
--
-- Cuándo: el día del cambio, DESPUÉS de subir `separar-market` y de pasar al interno su copia final.
-- Uso: 1) respaldo completo antes;
--      2) abajo, cambiar @CONFIRMO_BASE_DEL_MARKET a 'si' (si se deja en 'no', no borra nada);
--      3) correr TODO el archivo de una vez en la base del Market (en Workbench: el rayo);
--      4) revisar los conteos del final. Nunca correrlo en la base del interno.
-- =====================================================================================

SET @CONFIRMO_BASE_DEL_MARKET = 'no';
SET @es_market = (@CONFIRMO_BASE_DEL_MARKET = 'si');
SET @CLIENTE_GENERICO = 1;

-- Workbench bloquea DELETE sin llave (modo seguro); en esta sesión se permite
SET SQL_SAFE_UPDATES = 0;

DROP TABLE IF EXISTS _limpia_tenants_market, _limpia_usuarios, _limpia_tenants, _limpia_clientes, _limpia_props,
  _limpia_ordenes, _limpia_areas, _limpia_componentes, _limpia_servicios, _limpia_cotizaciones_red,
  _limpia_equipos, _limpia_correos;

-- ---------- Qué es del interno ----------
CREATE TABLE _limpia_usuarios (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM users WHERE @es_market AND role_id IN (1, 2, 3);

CREATE TABLE _limpia_correos (email VARCHAR(255) COLLATE utf8mb4_unicode_ci PRIMARY KEY)  -- misma intercalación que users.email
  SELECT DISTINCT u.email FROM users u JOIN _limpia_usuarios l ON l.id = u.id WHERE u.email IS NOT NULL;

-- Cuentas y empresas que SÍ son del Market (todo lo demás se va)
CREATE TABLE _limpia_tenants_market (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT DISTINCT t.id FROM tenants t
  WHERE t.owner_user_id IN (SELECT id FROM users WHERE role_id IN (4, 5, 6, 7, 8, 9))
     OR EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = t.id AND u.role_id IN (4, 5, 6, 7, 8, 9));

-- Empresas que no son del Market: las del interno y las que quedaron sin usuarios (pruebas viejas)
CREATE TABLE _limpia_tenants (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT t.id FROM tenants t
  WHERE @es_market AND t.id NOT IN (SELECT id FROM _limpia_tenants_market)
    AND NOT EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = t.id AND u.role_id = 0);

-- Propiedades: se queda solo la que es de una empresa del Market o de un cliente con cuenta del Market
CREATE TABLE _limpia_props (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT p.id FROM properties p
  LEFT JOIN clients c ON c.id = p.client_id
  WHERE @es_market
    AND NOT (p.tenant_id IS NOT NULL AND p.tenant_id IN (SELECT id FROM _limpia_tenants_market))
    AND NOT (c.user_id IS NOT NULL AND c.user_id IN (SELECT id FROM users WHERE role_id IN (4, 5, 6, 7, 8, 9)));

-- Clientes: se van los que no son de una cuenta o empresa del Market y ninguna propiedad que se queda usa
CREATE TABLE _limpia_clientes (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT c.id FROM clients c
  WHERE @es_market AND c.id <> @CLIENTE_GENERICO
    AND NOT (c.user_id IS NOT NULL AND c.user_id IN (SELECT id FROM users WHERE role_id IN (4, 5, 6, 7, 8, 9)))
    AND NOT (c.tenant_id IS NOT NULL AND c.tenant_id IN (SELECT id FROM _limpia_tenants_market))
    AND NOT EXISTS (SELECT 1 FROM properties p WHERE p.client_id = c.id AND p.id NOT IN (SELECT id FROM _limpia_props));

-- Órdenes: todas las de esas propiedades (la base las borraría en cascada de todos modos)
CREATE TABLE _limpia_ordenes (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM work_orders WHERE property_id IN (SELECT id FROM _limpia_props);

CREATE TABLE _limpia_areas (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM property_areas WHERE property_id IN (SELECT id FROM _limpia_props);
CREATE TABLE _limpia_componentes (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM property_components WHERE property_area_id IN (SELECT id FROM _limpia_areas);
CREATE TABLE _limpia_servicios (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM services
  WHERE property_id IN (SELECT id FROM _limpia_props) OR tenant_id IN (SELECT id FROM _limpia_tenants);
CREATE TABLE _limpia_cotizaciones_red (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM network_quotes
  WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR technician_id IN (SELECT id FROM _limpia_usuarios);
CREATE TABLE _limpia_equipos (id BIGINT UNSIGNED PRIMARY KEY)
  SELECT id FROM maintenance_equipment WHERE property_id IN (SELECT id FROM _limpia_props);

-- Lo que se va a borrar (revisar antes de que siga)
SELECT 'usuarios' AS que, COUNT(*) AS cuantos FROM _limpia_usuarios
UNION ALL SELECT 'empresas', COUNT(*) FROM _limpia_tenants
UNION ALL SELECT 'clientes', COUNT(*) FROM _limpia_clientes
UNION ALL SELECT 'propiedades', COUNT(*) FROM _limpia_props
UNION ALL SELECT 'ordenes', COUNT(*) FROM _limpia_ordenes
UNION ALL SELECT '  de ellas publicadas en el Mercado (debe ser 0)', COUNT(*) FROM work_orders WHERE id IN (SELECT id FROM _limpia_ordenes) AND publish_network = 1;

-- ---------- Borrado (todo o nada) ----------
START TRANSACTION;

-- Funciones que solo usa el interno: se vacían completas
DELETE FROM chat_messages WHERE @es_market;
DELETE FROM chat_participants WHERE @es_market;
DELETE FROM chats WHERE @es_market;
DELETE FROM chat_stickers WHERE @es_market;
DELETE FROM calendar_event_participants WHERE @es_market;
DELETE FROM calendar_events WHERE @es_market;
DELETE FROM expense_receipt_files WHERE @es_market;
DELETE FROM expense_receipts WHERE @es_market;
DELETE FROM report_logos WHERE @es_market;
DELETE FROM report_footers WHERE @es_market;

-- Trabajo del Market hecho por cuentas internas: sus cotizaciones, reportes y asignaciones se van
DELETE FROM segundas_cotizaciones WHERE network_quote_id IN (SELECT id FROM _limpia_cotizaciones_red) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM network_quote_ajustes WHERE network_quote_id IN (SELECT id FROM _limpia_cotizaciones_red) OR work_order_id IN (SELECT id FROM _limpia_ordenes);
DELETE FROM network_quotes WHERE id IN (SELECT id FROM _limpia_cotizaciones_red);
DELETE FROM tecnicos_no_llegaron WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR technician_id IN (SELECT id FROM _limpia_usuarios) OR client_user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM ubicaciones_en_ruta WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR technician_id IN (SELECT id FROM _limpia_usuarios);

-- Calificaciones y cancelaciones
DELETE FROM client_cancellations WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR client_user_id IN (SELECT id FROM _limpia_usuarios) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM technician_cancellations WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR client_user_id IN (SELECT id FROM _limpia_usuarios) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM client_reviews WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR client_id IN (SELECT id FROM _limpia_usuarios) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM technician_reviews WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR client_id IN (SELECT id FROM _limpia_usuarios) OR technician_id IN (SELECT id FROM _limpia_usuarios);

-- Órdenes del interno y lo que cuelga de ellas; en las del Market solo se quita al técnico interno
DELETE FROM work_reports WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR service_id IN (SELECT id FROM _limpia_servicios) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM final_work_reports WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR service_id IN (SELECT id FROM _limpia_servicios);
DELETE FROM quotes WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR service_id IN (SELECT id FROM _limpia_servicios) OR tenant_id IN (SELECT id FROM _limpia_tenants);
DELETE FROM work_order_components WHERE work_order_id IN (SELECT id FROM _limpia_ordenes);
DELETE FROM work_order_technician WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM user_locations WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM access_qr_logs WHERE work_order_id IN (SELECT id FROM _limpia_ordenes) OR property_id IN (SELECT id FROM _limpia_props) OR user_id IN (SELECT id FROM _limpia_usuarios);
UPDATE maintenance_visits SET work_order_id = NULL WHERE work_order_id IN (SELECT id FROM _limpia_ordenes);
UPDATE maintenance_equipment SET work_order_id = NULL WHERE work_order_id IN (SELECT id FROM _limpia_ordenes);
DELETE FROM work_orders WHERE id IN (SELECT id FROM _limpia_ordenes);
UPDATE work_orders SET tecnico_id = NULL WHERE tecnico_id IN (SELECT id FROM _limpia_usuarios);
UPDATE work_orders SET tecnico_dirigido_id = NULL WHERE tecnico_dirigido_id IN (SELECT id FROM _limpia_usuarios);
UPDATE work_orders SET cancelled_technician_id = NULL WHERE cancelled_technician_id IN (SELECT id FROM _limpia_usuarios);
UPDATE work_orders SET client_confirmed_by = NULL WHERE client_confirmed_by IN (SELECT id FROM _limpia_usuarios);
UPDATE work_orders SET carrito_finalizado_por = NULL WHERE carrito_finalizado_por IN (SELECT id FROM _limpia_usuarios);
UPDATE technician_profiles SET revisado_por = NULL WHERE revisado_por IN (SELECT id FROM _limpia_usuarios);
UPDATE specialty_suggestions SET reviewed_by = NULL WHERE reviewed_by IN (SELECT id FROM _limpia_usuarios);
UPDATE network_quote_ajustes SET respondido_por = NULL WHERE respondido_por IN (SELECT id FROM _limpia_usuarios);
UPDATE segundas_cotizaciones SET respondido_por = NULL WHERE respondido_por IN (SELECT id FROM _limpia_usuarios);
UPDATE segundas_cotizaciones SET reporte_confirmado_por = NULL WHERE reporte_confirmado_por IN (SELECT id FROM _limpia_usuarios);

-- Servicios y propiedades
DELETE FROM service_technician WHERE service_id IN (SELECT id FROM _limpia_servicios) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM services WHERE id IN (SELECT id FROM _limpia_servicios);
DELETE FROM maintenance_visits WHERE maintenance_equipment_id IN (SELECT id FROM _limpia_equipos);
DELETE FROM maintenance_equipment WHERE id IN (SELECT id FROM _limpia_equipos);
DELETE FROM component_galleries WHERE property_component_id IN (SELECT id FROM _limpia_componentes);
DELETE FROM property_components WHERE id IN (SELECT id FROM _limpia_componentes);
DELETE FROM property_maintenance_categories WHERE property_area_id IN (SELECT id FROM _limpia_areas);
DELETE FROM property_areas WHERE id IN (SELECT id FROM _limpia_areas);
DELETE FROM property_shares WHERE property_id IN (SELECT id FROM _limpia_props) OR client_id IN (SELECT id FROM _limpia_clientes);
DELETE FROM user_place_visits WHERE property_id IN (SELECT id FROM _limpia_props) OR user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM properties WHERE id IN (SELECT id FROM _limpia_props);
DELETE FROM property_folders WHERE tenant_id IN (SELECT id FROM _limpia_tenants) OR created_by IN (SELECT id FROM _limpia_usuarios);
DELETE FROM clients WHERE id IN (SELECT id FROM _limpia_clientes);

-- Datos de las cuentas internas
DELETE FROM technician_profiles WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM technician_specialties WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM technician_experiences WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM technician_courses WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM technician_locations WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM specialty_suggestions WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM solicitudes_cuadrilla WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM avisos_trabajos_red WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM client_technician_relations WHERE client_user_id IN (SELECT id FROM _limpia_usuarios) OR technician_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM asistente_mensajes WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM notifications WHERE notifiable_type = 'App\\Models\\User' AND notifiable_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM personal_access_tokens WHERE tokenable_type = 'App\\Models\\User' AND tokenable_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM sessions WHERE user_id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM password_reset_tokens WHERE email IN (SELECT email FROM _limpia_correos);
DELETE FROM location_access_logs WHERE viewer_id IN (SELECT id FROM _limpia_usuarios) OR viewed_user_id IN (SELECT id FROM _limpia_usuarios);

DELETE FROM users WHERE id IN (SELECT id FROM _limpia_usuarios);
DELETE FROM tenants WHERE id IN (SELECT id FROM _limpia_tenants);

COMMIT;

DROP TABLE _limpia_tenants_market, _limpia_usuarios, _limpia_tenants, _limpia_clientes, _limpia_props, _limpia_ordenes,
  _limpia_areas, _limpia_componentes, _limpia_servicios, _limpia_cotizaciones_red, _limpia_equipos, _limpia_correos;

-- ---------- Comprobación: todo debe salir en 0 ----------
SELECT 'cuentas rol 1-3' AS revisar, COUNT(*) AS debe_ser_0 FROM users WHERE role_id IN (1, 2, 3)
UNION ALL SELECT 'chats', COUNT(*) FROM chats
UNION ALL SELECT 'eventos de calendario', COUNT(*) FROM calendar_events
UNION ALL SELECT 'comprobantes', COUNT(*) FROM expense_receipts
UNION ALL SELECT 'empresas sin cuenta del Market', COUNT(*) FROM tenants t
  WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = t.id) AND t.owner_user_id NOT IN (SELECT id FROM users)
UNION ALL SELECT 'propiedades sin cliente', COUNT(*) FROM properties p LEFT JOIN clients c ON c.id = p.client_id WHERE p.client_id IS NOT NULL AND c.id IS NULL
UNION ALL SELECT 'ordenes sin propiedad', COUNT(*) FROM work_orders o LEFT JOIN properties p ON p.id = o.property_id WHERE o.property_id IS NOT NULL AND p.id IS NULL;

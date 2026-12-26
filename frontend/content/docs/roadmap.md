# Hoja de ruta: de pasarela en modo desarrollo a empresa de 10 mil millones

Qué le falta a Sinapsa para que cualquier empresa del mundo conecte WhatsApp Business, Instagram y Messenger a su software en 5 minutos, pague por ello y no se vaya nunca. Escrito el 2026-12-24 sobre lo que hay en producción hoy.

## Dónde estamos

- Funciona en producción con una sola app de Meta en modo desarrollo: solo conectan cuentas con rol en la app. Ningún cliente real puede entrar todavía.
- Backend con 220 tests. Frontend sin tests. Sin CI: los tests se corren a mano antes de desplegar.
- Un solo VPS. Las imágenes se compilan en el PC de Jos y se suben con `docker save`. Un deploy tarda más de 10 minutos y, si se corta, la API queda en 500.
- Sin copias de seguridad automáticas de Postgres. Archivos en disco local (`FILESYSTEM_DISK=local`), nunca se borran. R2 configurado pero sin usar.
- Sin cobro: los campos de plan se quitaron de `workspaces`. Sin invitaciones ni roles de equipo. Sin OpenAPI, sin SDKs de servidor, sin Sentry.
- Lo que sí es sólido: adaptadores por canal, outbox, idempotencia, webhooks con reintentos y replay, claves con scopes, ventana de conexión con SDK, panel, tres guías, playground.

## Principios

1. La API es el producto. Cada cambio empieza por el contrato (`v1` no se rompe nunca).
2. Un canal entero antes que tres a medias. Lo que no está probado en producción no está hecho.
3. Nada de HTTP a Meta ni a clientes dentro de una petición: todo por cola.
4. Documentar en el mismo commit: guía, architecture.md y base de conocimiento.
5. Cada permiso de Meta que se pide se usa y se muestra en un video.
6. Medir antes de escalar. Microservicios nunca antes de 50 mil mensajes al día por cliente.

## Métricas que mandan

| Métrica | Hoy | Meta a 12 meses |
|---|---|---|
| Clientes que pagan | 0 | 100 |
| Cuentas conectadas por clientes reales | 0 | 2.000 |
| Mensajes al día | decenas | 1.000.000 |
| Tiempo del registro al primer mensaje | sin medir | menos de 10 minutos |
| Mensajes entregados (`delivered`) | sin medir | más del 97 % |
| Webhooks entregados al primer intento | sin medir | más del 99,5 % |
| Disponibilidad de la API | sin medir | 99,9 % |
| Latencia del aviso de Meta a webhook del cliente | sin medir | p95 bajo 3 segundos |

## Plan: Sinapsa a 10 mil millones

### Fase 0: Salir del modo desarrollo
Objetivo: que Meta apruebe la app y cualquier empresa pueda conectar sus cuentas sin tener rol en la app.
Listo cuando: los tres bloques de permisos (Instagram, WhatsApp Business, Messenger) están aprobados, la app está publicada y una cuenta ajena conecta de principio a fin.
Estado: en curso
Responsable: Jos (videos y Meta), Claude (código y textos)
Fechas: 2026-12-20 → 2027-01-31

- [x] Sección Instagram en el panel para grabar los videos (comentarios, métricas, publicar)
- [x] Guion de los 5 videos de Instagram y tabla de permisos (/docs/app-review-instagram)
- [x] Video 1: instagram_business_basic
- [x] Video 2: instagram_business_manage_messages
- [ ] Videos 3 a 5: comentarios, métricas y publicar
- [ ] Verificación de empresa en el Business Manager (bloquea toda revisión)
- [ ] Enviar los permisos de Instagram a revisión (sacar del borrador los de WhatsApp y Messenger)
- [ ] Videos y envío de WhatsApp Business (`whatsapp_business_messaging`, `whatsapp_business_management`, `business_management`)
- [ ] Videos y envío de Messenger (`pages_messaging`, `pages_show_list`, `pages_manage_metadata`)
- [ ] Registrarse como Tech Provider de Meta (requisito del Embedded Signup público)
- [ ] Publicar la app; apagar `INSTAGRAM_COMMENTS_ENABLED`, `INSTAGRAM_INSIGHTS_ENABLED` e `INSTAGRAM_PUBLISH_ENABLED` para lo que no aprueben
- [ ] Cerrar los pendientes de producción
    - [ ] WhatsApp Business: renovar el token del Embedded Signup antes de los 60 días (hoy solo se renueva el de Instagram)
    - [ ] WhatsApp Business: probar plantillas, botones y archivos en producción
    - [ ] Messenger: probar con una página real; nombre del contacto, postbacks, `message_echoes`, `message_deliveries` y `message_reads`
    - [ ] Instagram: publicar en producción con @elephant reconectada; desconectar por API; menciones en pie de foto y comentario tras la revisión
    - [ ] Decisiones abiertas: mensaje del bot de CamJ, renombrar el workspace "Jos" a "Web X", 500 con token vacío sin `Accept`, comentario borrado en Instagram
    > Archivos: `backend/app/Jobs/RefreshMetaTokensJob.php`, `backend/app/Channels/Messenger/`

### Fase 1: Que no se caiga ni pierda un mensaje
Objetivo: operar como un servicio del que dependen negocios, con despliegues sin cortes, copias de seguridad y alarmas.
Listo cuando: un deploy no interrumpe la API, se restauró una copia de seguridad en un simulacro, hay alarma antes de que un cliente avise y la API aguanta 100 mensajes por segundo en una prueba de carga.
Estado: pendiente
Fechas: 2027-01-15 → 2027-02-28

- [ ] CI en GitHub Actions: tests de backend, `tsc`, `eslint` y build del frontend en cada push; nada se despliega si falla
- [ ] Tests de frontend para conectar, bandeja, claves y la sección Instagram (hoy hay cero)
- [ ] Entorno de staging con su propia app de Meta en modo desarrollo
- [ ] Deploy sin cortes: imágenes compiladas en CI y publicadas en un registro, el VPS hace `pull`, comprueba salud y recién entonces cambia de contenedor
    > Hoy: `deploy/deploy.sh` compila en local, manda las imágenes por ssh y recrea los contenedores
- [ ] Copias de seguridad de Postgres cada hora a R2, retención 30 días, y un simulacro de restauración al mes
- [ ] Archivos a R2 (`FILESYSTEM_DISK=r2`): fotos, audios y documentos entrantes, y las subidas para publicar; borrado a los 90 días salvo que el cliente pague retención
- [ ] Sentry en backend y frontend; logs JSON con `workspace_id`, `channel_id` y `external_id` siempre
- [ ] Métricas y alarmas: profundidad de colas, webhooks fallidos, errores de Meta por canal, tokens por vencer, p95 del aviso de Meta al webhook del cliente
- [ ] Revisión de salud de cada canal cada hora (`GET /me`); si Meta revocó el token, aviso al cliente por webhook y correo
- [ ] Cola de mensajes muertos con reintento manual para avisos de Meta que fallaron al procesarse
- [ ] Límites de uso por clave y por workspace (hoy no hay) con cabeceras `X-RateLimit-*`
- [ ] Página de estado pública (status.sinapsahq.com) alimentada por las mismas métricas
- [ ] Prueba de carga con k6: 100 mensajes por segundo entrantes y salientes durante 10 minutos, sin pérdidas
- [ ] Comprobar que las particiones mensuales de `messages` y `webhook_deliveries` se crean solas con antelación
- [ ] Rotación de la clave de cifrado de los tokens de Meta sin corte

### Fase 2: Que un desarrollador lo integre solo en 5 minutos
Objetivo: la documentación y las herramientas venden sin que nadie haga una demo.
Listo cuando: un desarrollador externo, sin ayuda, se registra, conecta una cuenta de prueba y recibe su primer mensaje por webhook en menos de 10 minutos, y lo medimos.
Estado: pendiente
Fechas: 2027-02-01 → 2027-03-31

- [ ] Especificación OpenAPI 3.1 de toda la API pública, validada en CI contra las rutas reales
- [ ] Sitio público de documentación (docs.sinapsahq.com) sin inicio de sesión: las tres guías, referencia generada del OpenAPI, catálogo de eventos de webhook y catálogo de errores
- [ ] Modo de prueba completo: con una clave `sk_test_` las cuentas son simuladas, los mensajes rebotan y los webhooks llegan igual (ampliar `SimulateMetaWebhook`)
- [ ] SDKs de servidor generados del OpenAPI: TypeScript primero, luego PHP y Python; publicados en npm, Packagist y PyPI
- [ ] SDK de conexión (`sdk.js`) versionado en un CDN con semver y changelog
- [ ] Fragmentos de verificación de firma de webhooks en Node, PHP y Python, probados en CI
- [ ] Política de versiones escrita: `v1` congelada, avisos de retiro con 6 meses, changelog público
- [ ] Colección de Postman o Bruno descargable desde el panel
- [ ] Medir el tiempo del registro al primer mensaje (evento `activated`) y verlo en el panel de administración
- [ ] Playground como repositorio público de ejemplo (Node, sin dependencias), con un botón de "desplegar en Vercel"
- [ ] Guía en inglés de cada canal; el español se mantiene

### Fase 3: Los tres canales completos
Objetivo: todo lo que Meta deja hacer con mensajes se puede hacer desde Sinapsa, con la misma forma en los tres canales.
Listo cuando: cada función de esta lista está probada en producción con una cuenta real y tiene su test, su guía y su evento de webhook.
Estado: pendiente
Fechas: 2027-03-01 → 2027-05-31

- [ ] WhatsApp Business: mensajes interactivos (botones y listas), plantillas con cabecera, botones y variables, Flows, catálogo y mensajes de producto, reacciones, acuses de lectura, calidad y límites del número visibles en el panel, varios números por WABA
- [ ] WhatsApp Business: coexistencia con la app de WhatsApp Business (el cliente sigue usando su teléfono)
- [ ] Messenger: postbacks, respuestas de la página desde Facebook (`message_echoes`), entregas y lecturas, menú persistente, rompehielos, mensajes desde anuncios
- [ ] Instagram: respuestas a historias, menciones en pie de foto y comentario, comentarios en anuncios, mensajes desde anuncios, compartir publicaciones por DM
- [ ] Modelo unificado: contacto con perfil (nombre, foto, idioma) en los tres canales; estado de la ventana de 24 horas expuesto en la API; línea de tiempo de estados de cada mensaje
- [ ] Retención configurable por workspace (mensajes y archivos) y exportación de conversaciones
- [ ] Trae tu propia app de Meta: clientes grandes conectan con su `app_id` y sus permisos ya aprobados
- [ ] Bandeja del panel a la altura: asignación, notas internas, búsqueda, etiquetas, respuestas guardadas. Sigue siendo opcional: Sinapsa es la pasarela, no el CRM

### Fase 4: Cobrar y vender
Objetivo: registro, pago y uso sin tocar a nadie; los primeros 100 clientes pagando.
Listo cuando: 100 workspaces con suscripción activa, cobro automático en Stripe, y un cliente puede invitar a su equipo, ver sus facturas y su consumo sin escribirnos.
Estado: pendiente
Fechas: 2027-04-01 → 2027-08-31

- [ ] Planes y medición de uso: cuentas conectadas y mensajes al mes desde `messages` y `api_request_logs`; límites aplicados en la API con error claro
    > Propuesta: Starter gratis (1 cuenta, 500 mensajes), Growth 49 € (3 cuentas, 10 mil), Scale 199 € (ilimitado, SLA), Enterprise a medida. Sin cobrar por asiento: los integradores lo odian
- [ ] Stripe: cliente y suscripción por workspace, webhooks de Stripe, facturas descargables, suspensión a los 7 días de impago
- [ ] Equipo: invitaciones por correo, roles (dueño, administrador, desarrollador, agente), registro de actividad visible (`activitylog` ya guarda)
- [ ] Verificación de correo, recuperación de contraseña, doble factor
- [ ] Legal para vender a empresas: DPA, residencia de datos (UE y LatAm), borrado a petición (hoy existe el endpoint de Meta), preparación SOC 2
- [ ] Página de precios y landing con casos: agencias, CRMs, e-commerce, clínicas, inmobiliarias
- [ ] wasin como primer cliente de pago: migrar su Instagram y WhatsApp a Sinapsa y quitarle su propio código de Meta
- [ ] 10 clientes beta con 50 % de descuento dos meses, canal de Slack con cada uno, y una llamada al mes
- [ ] Programa de socios para agencias: subcuentas, marca blanca de la ventana de conexión con su dominio, reparto de ingresos
- [ ] Contenido en español para buscadores: una guía por semana resolviendo problemas reales de la API de Meta (ya hay base de conocimiento interna)

### Fase 5: Escalar a un millón de mensajes al día
Objetivo: infraestructura que crece sin tocar el código, en más de una región.
Listo cuando: 1 millón de mensajes al día con p95 bajo 3 segundos, un fallo de una máquina no se nota, y un cliente de la UE tiene sus datos en la UE.
Estado: pendiente
Fechas: cuando un cliente pase de 50 mil mensajes al día o haya 50 clientes pagando

- [ ] Postgres gestionado con réplica de lectura para métricas, registros y la bandeja
- [ ] Redis gestionado; la API en varias máquinas detrás de un balanceador; workers separados por cola (`inbound`, `outbound`, `webhooks-out`, `media-download`)
- [ ] Reverb en varios nodos o cambio a un servicio compatible con Pusher
- [ ] Archivar `messages` de más de 6 meses a R2 y consultarlos bajo demanda
- [ ] Regiones: UE y LatAm (o EE. UU.) con el workspace fijado a una región
- [ ] Gestor de secretos y KMS para la clave de cifrado de tokens; rotación automática
- [ ] Banderas de funciones por workspace para lanzar de a poco
- [ ] Prueba de carga en CI cada semana; presupuesto de latencia por endpoint
- [ ] Cuadernos de operación: caída de Meta, cola atascada, token masivamente revocado, restauración completa
- [ ] Soporte con horario claro (9 a 18 CET) y SLA por plan; guardia rotativa cuando haya 2 personas

### Fase 6: Plataforma e inteligencia artificial
Objetivo: que Sinapsa sea el lugar donde cualquier software o agente de IA habla con los clientes de un negocio.
Listo cuando: hay integraciones de terceros construidas sobre Sinapsa que no hicimos nosotros, y la mitad de los mensajes salientes los generan agentes.
Estado: pendiente
Fechas: 2027-07-01 → 2028-06-30

- [ ] Servidor MCP oficial de Sinapsa: un agente de IA lee conversaciones, responde, publica y mira métricas con una clave `sk_` y sus scopes
- [ ] Agentes de Sinapsa: conectar un modelo (Claude u otro) a un canal con instrucciones, horarios, traspaso a humano y límites de gasto
- [ ] Traducción automática, resumen de conversaciones y clasificación de intención como eventos de webhook
- [ ] Integraciones: nodos de n8n, app de Zapier y Make, HubSpot, Shopify, Kommo
- [ ] Más canales: Telegram y TikTok primero; correo y SMS solo si tres clientes los piden
- [ ] Mercado de plantillas de WhatsApp preaprobadas por sector
- [ ] Bandeja incrustable (widget) con marca blanca para que un SaaS la ponga en su panel
- [ ] Métricas cruzadas entre canales como producto (lo que wasin tiene de Instagram, para los tres canales)
- [ ] Enterprise: SSO con SAML, SLA del 99,95 %, región dedicada, auditoría exportable
- [ ] Ingresos de Meta: evaluar ser Business Solution Provider de WhatsApp para facturar las conversaciones con margen

## Qué no hacer

- No construir un CRM. La bandeja del panel existe para probar y para clientes chicos; el valor está en la API.
- No agregar un cuarto canal hasta que los tres estén completos y aprobados.
- No hacer SDKs a mano: se generan del OpenAPI.
- No cobrar por asiento.
- No dividir en microservicios ni cambiar de base de datos antes de la Fase 5.
- No pedir a Meta ningún permiso que no se use en un video.

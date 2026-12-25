# Sinapsa — guía para agentes

> Codename `one-rrss`. Pasarela omnicanal Meta (WhatsApp Cloud + IG DM + FB Messenger) con API y webhooks unificados, multi-empresa.

- **Brief original:** [plan.md](plan.md) — no editar.
- **Arquitectura completa:** [architecture.md](architecture.md) — 24 secciones, fuente de verdad del diseño.
- **Convenciones frontend:** [frontend/AGENTS.md](frontend/AGENTS.md).

## Stack

| Capa | Tech |
|---|---|
| Backend | Laravel 13.6 + PHP 8.3 + Sanctum + Horizon + Reverb + Spatie (permission/activitylog/data/medialibrary) + Pest |
| DB | PostgreSQL 16 (sin PostGIS, particionado mensual en `messages` y `webhook_deliveries`) |
| Cache/Queue | Redis 7 |
| Frontend | Next.js 16.2 + React 19 + TS 5.9 + Tailwind 4 + Hugeicons + Euclid Circular B |
| Realtime | Laravel Reverb |
| Object storage | Cloudflare R2 (prod) / disk local (dev) |

## Puertos Docker (host → container)

| Servicio | Host | Container |
|---|---|---|
| Postgres | 45432 | 5432 |
| Redis | 46379 | 6379 |
| Mailpit UI | 48025 | 8025 |
| Mailpit SMTP | 41025 | 1025 |
| Reverb (WS) | 48080 | 8080 |
| Nginx (API) | 48000 | 80 |
| Frontend dev | 3002 | 3000 |

> Puertos `4xxxx` (todos <65535, límite TCP). `rsv` ocupa `5xxxx`.

## Comandos frecuentes

```bash
# Levantar todo
docker compose up -d

# Backend
docker exec one-rrss-php php artisan migrate
docker exec one-rrss-php php artisan tinker
docker exec one-rrss-php php artisan horizon
docker exec one-rrss-php php artisan reverb:start --host=0.0.0.0 --port=8080

# Frontend (desde el host, más rápido que dentro del container)
cd frontend && pnpm dev   # corre en :3002

# Logs
docker compose logs -f php
docker compose logs -f nginx
```

## Multi-tenancy (idéntico a real-state-valencia)

- **Single-DB con `workspace_id`** en cada tabla tenant.
- Trait [App\Models\Concerns\BelongsToWorkspace](backend/app/Models/Concerns/BelongsToWorkspace.php) auto-rellena `workspace_id` al crear y registra el scope.
- Scope global [App\Models\Scopes\WorkspaceScope](backend/app/Models/Scopes/WorkspaceScope.php) filtra por `auth()->user()->workspace_id`. Super-admin (sin workspace_id) ve todo.
- Webhooks de Meta y jobs en cola NO tienen auth() — deben resolver el workspace explícitamente vía el `external_id` del canal (phone_number_id, ig_user_id, page_id).

## Convenciones backend

- **API tokens del SaaS** son distintos a Sanctum: modelo propio `ApiToken` con scopes (`messages:write`, etc), formato `sk_live_xxx`, hash SHA256 en DB. Sanctum se usa SOLO para auth de usuarios humanos del dashboard.
- **Adapter pattern por canal**: `App\Channels\ChannelAdapter` (interface) + `WhatsAppCloudAdapter`, `InstagramAdapter`, `MessengerAdapter`. La app fuera de los adapters NUNCA mira el payload Meta.
- **DTOs con Spatie Data** para `NormalizedMessage`, payloads normalizados, etc.
- **Idempotencia obligatoria** en POSTs: `Idempotency-Key` header + store en Redis 24h.
- **Outbox pattern** para llamadas a Meta y webhooks salientes. Nunca HTTP en plena petición.
- **Encryption at-rest** de access_tokens Meta con `Crypt::encryptString`.

## Convenciones frontend

Ver [frontend/AGENTS.md](frontend/AGENTS.md). Resumen: Hugeicons obligatorio, Euclid obligatorio, panel oscuro con el estilo Backroom de ui.hanami (`.theme-panel`, cards `rounded-[18px] bg-card` con anillo fino, marco `bg-frame`), botones de ui.hanami con primario claro, solo tokens.

## Iconos Hugeicons que NO existen (lección aprendida en rsv)

- `HandshakeIcon`, `CoinsHandIcon`, `Home01Icon`, `Building01Icon`, `ExternalLinkXxIcon` (todas variantes).
- Verificar siempre antes de usar:
  ```bash
  grep -q "\bIconName\b" frontend/node_modules/@hugeicons/core-free-icons/dist/types/index.d.ts && echo OK || echo NO
  ```
- Alternativas válidas: `Agreement02Icon` (handshake), `Coins01Icon`, `PropertyNewIcon`, `Building03Icon`, `Download01Icon` o `LinkSquare02Icon` (external link).

## Patrón RHF + Zod con `z.coerce`

RHF v7+ es estricto con tipos input/output. Siempre 3 type params:

```ts
type FormInput = z.input<typeof schema>;
type FormData = z.output<typeof schema>;
useForm<FormInput, unknown, FormData>({ resolver: zodResolver(schema) });
```

## Estado actual del proyecto (2026-12-14)

En producción: app.sinapsahq.com (panel), api.sinapsahq.com, playground.sinapsahq.com (cliente de ejemplo "Web X"). Deploy: `deploy/deploy.sh` (ver memoria del proyecto).

**Hecho y probado en producción con @elephant.28204302:**
- Auth del panel, workspaces, claves de API con scopes, webhooks salientes con reintentos y replay, registros de llamadas.
- Ventana de conexión (`/connect` + SDK) para Instagram (inicio de sesión de Instagram y de Facebook), WhatsApp, Messenger y Google Calendar.
- Instagram: DMs (recibir y responder texto, imagen y video), comentarios (responder, por privado, ocultar, borrar), publicaciones, métricas, reacciones a mensajes, me gusta de publicaciones (sondeo cada 10 min) y menciones en historias, audio y respuestas rápidas (botones) en DMs de Instagram y Messenger, publicar por API (imagen, carrusel, reel, historia; falta probar en producción).
- WhatsApp Business: conexión por Embedded Signup y recibir mensajes probados en producción con un número chileno. "Escribiendo…" por API (`POST /v1/messages/{id}/typing`) en WhatsApp, Instagram y Messenger; el playground lo pide al escribir la respuesta. Fotos, audios y documentos entrantes de WhatsApp se bajan y se guardan en `storage/app/public/media`. Plantillas por API pública (`/v1/channels/{id}/templates`, scopes `templates:read|write`).
- Sección **Instagram** en el panel (`/instagram`): publicaciones con sus comentarios (responder, ocultar, borrar), métricas y publicar con subida de archivos (`POST /api/v1/uploads`). Ahí se graban los videos de App Review (`frontend/content/docs/app-review-instagram.md`, en /docs/app-review-instagram).
- Panel rediseñado con el estilo de ui.hanami (plantilla Backroom): menú, barra con migas, hoja, cards, pestañas; Button, Input y Dialog sobre ui.hanami (ver frontend/AGENTS.md).
- Guías para integradores: `frontend/content/docs/integracion-instagram.md`, `integracion-whatsapp-business.md` e `integracion-messenger.md` (se ven en /docs del panel).
- Messenger: conexión de páginas con la ventana `/connect` (`MessengerLoginService`), documentos salen como `file`. Falta probar en producción.

**Pendiente:**
- Menciones en pie de foto y en comentario: Meta no las avisa con la app en modo desarrollo (probado 2026-12-14). Volver a probar después de la revisión de Meta; sin scraping.
- WhatsApp Business: confirmar si el token de Embedded Signup vence (hoy se guarda a 60 días y nadie lo renueva); probar plantillas, botones y archivos en producción; los archivos guardados no se borran nunca.
- Messenger: probar con una página real (config de Meta "Sinapsa Messenger" creada y puesta en producción el 2026-12-20; en modo desarrollo solo funciona con gente con rol en la app); el nombre del contacto llega vacío (pedir el perfil); los postbacks no se procesan; no se suscriben `message_echoes` (respuestas de la página desde Facebook) ni `message_deliveries`/`message_reads` (wasin sí los usa).
- Instagram: probar publicar contenido en producción (@elephant tiene que reconectar para dar el permiso), desconectar por API.
- Revisión de Meta (App Review). Antes de publicar la app, apagar `INSTAGRAM_COMMENTS_ENABLED` e `INSTAGRAM_INSIGHTS_ENABLED` si no se aprueban esos permisos.
- Decisiones abiertas: borrar el mensaje del bot de CamJ guardado como entrante, renombrar el workspace "Jos" a "Web X", error 500 con token vacío sin `Accept: application/json`, marcar comentario como borrado cuando Instagram dice que no existe.

Para el diseño completo y las fases ver [architecture.md](architecture.md) sección 20.

**Hoja de ruta viva** (fases, estado y métricas objetivo): `frontend/content/docs/roadmap.md`, en /docs/roadmap del panel. Se actualiza al cerrar cada tarea.

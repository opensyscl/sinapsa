# Integrar Instagram en tu app con Sinapsa

Con esta guía tu app deja que sus usuarios conecten su cuenta de Instagram y, desde tu backend, recibe sus mensajes directos y los responde. Meta, los permisos y los tokens los maneja Sinapsa: tú solo hablas con la API de Sinapsa.

**Resumen del flujo**

1. Tu backend crea una **sesión de conexión** con tu clave `sk_live_…`.
2. Tu frontend abre la ventana de Sinapsa con el SDK. El usuario entra con Instagram (o con Facebook) y acepta los permisos.
3. Sinapsa te devuelve el `channel_id` de la cuenta conectada.
4. Cuando alguien le escribe a esa cuenta, Sinapsa llama a tu **webhook** con el evento `message.received`.
5. Respondes con `POST /api/v1/messages`.

| Dato | Valor |
|---|---|
| API | `https://api.sinapsahq.com` |
| Ventana de conexión y SDK | `https://app.sinapsahq.com/sdk.js` |
| Autenticación | `Authorization: Bearer sk_live_…` |
| Formato | JSON en peticiones y respuestas |

## 1. Antes de empezar

En el panel de Sinapsa, **API y webhooks**:

1. **Crea una clave de API** con estos permisos (scopes):
   - `channels:write`: crear sesiones de conexión.
   - `channels:read`: listar las cuentas conectadas.
   - `messages:write` y `messages:read`: enviar y leer mensajes.
2. **Crea un webhook** con la URL de tu backend que recibirá los eventos (por ejemplo `https://tuapp.com/webhooks/sinapsa`) y los eventos `message.*`. Guarda el **secreto** que te muestra: lo usas para verificar la firma.

> La clave `sk_live_…` va solo en tu backend. Nunca la pongas en el navegador ni en una app móvil.

**Qué necesita tu usuario:** una cuenta de Instagram **profesional** (empresa o creador). Con "Continuar con Instagram" no necesita página de Facebook. Con "Continuar con Facebook" la cuenta tiene que estar vinculada a una página.

### Permisos que acepta tu usuario

Hay dos tramos. Tu usuario le da permisos a **Sinapsa** en la ventana de Instagram o Facebook. Tú le pides cosas a Sinapsa con los **scopes** de tu clave (arriba). Tu app nunca recibe el token de Instagram.

**Con "Continuar con Instagram"**

| Permiso de Meta | Qué deja hacer | Estado |
|---|---|---|
| `instagram_business_basic` | Ver el usuario, el nombre, la foto y el tipo de cuenta. | En uso |
| `instagram_business_manage_messages` | Leer y responder los mensajes directos. | En uso |
| `instagram_business_manage_comments` | Leer, responder, ocultar y borrar comentarios, y saber cuando etiquetan a la cuenta. | En uso cuando Sinapsa tiene los comentarios activos (ver secciones 7 y 10) |
| `instagram_business_manage_insights` | Leer métricas: alcance, vistas, interacciones y seguidores. | En uso cuando Sinapsa tiene las métricas activas (ver sección 8) |
| `instagram_business_content_publish` | Publicar imágenes, carruseles, reels e historias. | En uso cuando Sinapsa tiene la publicación activa (ver sección 11) |

**Con "Continuar con Facebook"**

| Permiso de Meta | Qué deja hacer |
|---|---|
| `instagram_basic` | Ver el perfil de Instagram. |
| `instagram_manage_messages` | Leer y responder los mensajes directos. |
| `instagram_manage_comments` | Leer, responder, ocultar y borrar comentarios. |
| `instagram_manage_insights` | Leer métricas de la cuenta y de cada publicación. |
| `instagram_content_publish` | Publicar imágenes, carruseles, reels e historias. |
| `pages_show_list` | Ver la lista de páginas de quien conecta. |
| `pages_manage_metadata` | Suscribir los avisos de mensajes a la página. |
| `pages_read_engagement` | Meta lo exige junto con los anteriores. |
| `business_management` | Llegar a cuentas dentro de un portafolio comercial. |

Sinapsa **nunca** ve la contraseña, y solo publica lo que tu app le pide por API (sección 11). La descripción oficial de cada permiso está en la [referencia de permisos de Meta](https://developers.facebook.com/docs/permissions).

## 2. Crear la sesión de conexión (backend)

```bash
curl -X POST https://api.sinapsahq.com/api/v1/connect-sessions \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 5f0c1a2e-conectar-user-42" \
  -d '{
    "allowed_channel_types": ["instagram"],
    "end_user_id": "user_42",
    "display_label": "Conecta tu Instagram a TuApp",
    "return_url": "https://tuapp.com/ajustes/instagram",
    "client_metadata": { "plan": "pro" }
  }'
```

| Campo | Para qué |
|---|---|
| `allowed_channel_types` | Qué puede conectar el usuario. Para Instagram: `["instagram"]`. |
| `end_user_id` | El id del usuario **en tu sistema**. Queda guardado en la cuenta conectada y te sirve para filtrar después. |
| `display_label` | Título de la ventana de conexión. Si no lo mandas dice "Conecta tu Instagram". El nombre y la inicial de tu app salen del nombre de tu workspace. |
| `return_url` | A dónde volver si el navegador bloqueó la ventana emergente y la conexión se hizo en la misma pestaña. |
| `client_metadata` | Cualquier JSON tuyo; vuelve tal cual en la cuenta conectada. |

Respuesta `201`:

```json
{
  "session_token": "eyJhbGciOi...",
  "hosted_url": "https://app.sinapsahq.com/connect?token=eyJhbGciOi...",
  "expires_at": "2026-12-12T15:30:00+00:00",
  "session": { "id": 18, "status": "pending", "allowed_channel_types": ["instagram"], "end_user_id": "user_42" }
}
```

La sesión dura 60 minutos y sirve para **una** conexión: crea una nueva cada vez que el usuario pulse "Conectar".

## 3. Abrir la ventana de conexión (frontend)

Carga el SDK y llama a `Sinapsa.connect` con el `session_token` que te dio tu backend:

```html
<script src="https://app.sinapsahq.com/sdk.js"></script>
<button id="conectar">Conectar Instagram</button>

<script>
  document.getElementById("conectar").addEventListener("click", async () => {
    // Tu endpoint, que llama a POST /api/v1/connect-sessions
    const { session_token } = await fetch("/api/instagram/connect-session", { method: "POST" })
      .then((r) => r.json());

    Sinapsa.connect({
      sessionToken: session_token,
      onSuccess: (data) => {
        // data.channel_id → guárdalo junto a tu usuario
        console.log("Conectada", data.channel_id, data.label);
      },
      onCancel: () => console.log("El usuario cerró la ventana"),
      onError: (err) => console.error(err.message),
    });
  });
</script>
```

En la ventana, el usuario elige:

- **Continuar con Instagram**: entra con su usuario de Instagram. No necesita página de Facebook.
- **Continuar con Facebook**: elige la página de Facebook vinculada a su Instagram.

**Qué ve tu usuario.** Una ventana oscura con la inicial de tu app (sale del nombre de tu workspace) unida al logo de Instagram, y qué va a poder hacer tu app con su cuenta. Mientras termina en Instagram la ventana muestra que está esperando y se actualiza sola.

**Cuándo se llama cada función**

| Función | Cuándo |
|---|---|
| `onSuccess` | La cuenta quedó conectada. La ventana muestra "conectada" un momento y se cierra sola. |
| `onCancel` | El usuario cerró la ventana o tocó "Ahora no" o "Cancelar". |
| `onError` | Algo falló antes de poder mostrarlo en la ventana. |

Si el usuario cancela dentro de Instagram o la conexión falla (por ejemplo, porque la cuenta es personal), la ventana **no se cierra**: le explica qué pasó y le deja intentar de nuevo. Si al final se rinde, recibes `onCancel`.

`onSuccess` recibe:

```json
{ "type": "instagram", "channel_id": 31, "label": "Instagram @tienda" }
```

**Sin ventana emergente.** Si prefieres redirigir en la misma pestaña, manda al usuario a `hosted_url`. Al terminar vuelve a tu `return_url` con estos parámetros:

```
https://tuapp.com/ajustes/instagram?sinapsa_status=connected&sinapsa_channel_id=31
```

`sinapsa_status` puede ser `connected`, `cancelled` o `error`.

## 4. Consultar las cuentas conectadas

Por si no guardaste el `channel_id`, o para mostrar el estado en tu app:

```bash
curl "https://api.sinapsahq.com/api/v1/channels?end_user_id=user_42" \
  -H "Authorization: Bearer sk_live_xxx"
```

```json
{
  "data": [
    {
      "id": 31,
      "type": "instagram",
      "display_name": "Instagram @tienda",
      "external_id": "17841400000000001",
      "status": "connected",
      "is_connected": true,
      "end_user_id": "user_42",
      "client_metadata": { "plan": "pro" },
      "token_expires_at": "2027-02-10T12:00:00+00:00",
      "config": { "connected_via": "instagram_login", "username": "tienda", "account_type": "BUSINESS" },
      "created_at": "2026-12-12T15:21:43+00:00"
    }
  ]
}
```

- `GET /api/v1/channels/{id}` devuelve una cuenta, con `stats` (conversaciones, mensajes recibidos y enviados).
- `status`: `connected`, `error` (hay que reconectar) o `disconnected`.
- `config.connected_via`: `instagram_login` (entró con Instagram) o `facebook_login_for_business` (entró con Facebook).
- Los tokens de Instagram duran 60 días y **Sinapsa los renueva sola**. Si una renovación falla, la cuenta pasa a `error` y el usuario tiene que volver a conectar.

## 5. Recibir mensajes (webhook)

Cada mensaje directo nuevo llega a tu URL como `POST` con este cuerpo:

```json
{
  "id": "evt_01JF3Q8V7Y2K6N0B5C4D3E2F1G",
  "type": "message.received",
  "workspace_id": 4,
  "occurred_at": "2026-12-12T15:22:10+00:00",
  "data": {
    "channel": { "id": 31, "type": "instagram", "display_name": "Instagram @tienda" },
    "contact": { "id": 905, "name": "Ana Pérez", "phone": null, "email": null, "avatar_url": null },
    "conversation": { "id": 412, "external_thread_id": "1784...", "status": "open" },
    "message": {
      "id": 7781,
      "direction": "inbound",
      "type": "text",
      "body": "Hola, ¿tienen envíos a Valparaíso?",
      "media_url": null,
      "created_at": "2026-12-12T15:22:09+00:00"
    }
  }
}
```

Guarda `data.contact.id`: es a quién le respondes. `name` y `avatar_url` los pide Sinapsa a Instagram al primer mensaje (si no hay nombre, va el usuario de Instagram); pueden llegar en `null` si Instagram no los entrega. `avatar_url` vence: descárgala si la vas a guardar.

**Solo mensajes entrantes.** `message.received` es únicamente lo que escribe el contacto. Los mensajes que manda la propia cuenta, desde tu app, desde Instagram o desde otra herramienta conectada a esa cuenta (por ejemplo un bot), no te llegan como `message.received`. Los que mandas por Sinapsa te llegan como `message.sent`.

**Eventos**

| Evento | Cuándo |
|---|---|
| `message.received` | Llega un mensaje directo nuevo. |
| `message.sent` | Instagram aceptó un mensaje tuyo. |
| `message.failed` | No se pudo enviar; el motivo viene en `message.error_code` y `message.error_message`. |
| `message.reaction` | Alguien reaccionó a un mensaje o quitó su reacción (ver abajo). |
| `message.delivered` / `message.read` | Solo WhatsApp. Instagram no avisa entregas, y los "visto" todavía no los reenviamos. |

**Reacciones**

Cuando el contacto reacciona a un mensaje (tuyo o suyo), te llega `message.reaction` con el mismo cuerpo que `message.received` más `data.reaction`:

```json
{
  "type": "message.reaction",
  "data": {
    "channel": { "id": 31, "type": "instagram", "display_name": "Instagram @tienda" },
    "contact": { "id": 905, "name": "Ana Pérez" },
    "conversation": { "id": 412, "external_thread_id": "1784...", "status": "open" },
    "message": {
      "id": 7782,
      "direction": "outbound",
      "body": "¡Hola Ana! Sí, enviamos a todo Chile.",
      "reactions": [{ "by": "contact", "emoji": "❤️", "reaction": "love", "reacted_at": "2026-12-13T22:10:04+00:00" }]
    },
    "reaction": { "action": "react", "by": "contact", "emoji": "❤️", "reaction": "love" }
  }
}
```

| Campo | Qué es |
|---|---|
| `reaction.action` | `react` (reaccionó o cambió de reacción) o `unreact` (la quitó). |
| `reaction.by` | `contact` si fue el cliente; `account` si fue la propia cuenta desde la app de Instagram. |
| `reaction.emoji` / `reaction.reaction` | El emoji y su nombre según Meta (`love`, `like`, `laugh`, `wow`, `sad`, `angry`, `other`…). En `unreact` viene la que se quitó. |
| `message.reactions` | Cómo quedó el mensaje: como máximo una reacción del contacto y una de la cuenta. |

También ves `reactions` en `GET /api/v1/messages`. Casos:

| Caso | Qué pasa |
|---|---|
| Reacciona | `message.reaction` con `action: "react"`. |
| Cambia de emoji | `message.reaction` con `action: "react"` y el emoji nuevo; reemplaza al anterior. |
| Quita la reacción | `message.reaction` con `action: "unreact"` y el emoji que tenía. |
| Meta repite el aviso o quita una reacción que no estaba | No te llega nada. |
| Reacciona a un mensaje anterior a conectar la cuenta | No te llega nada: Sinapsa no tiene ese mensaje. |

**Tipos que puedes recibir** (`data.message.type`)

| `type` | Qué es |
|---|---|
| `text` | Texto. Viene en `body`. |
| `image` | Foto. También llegan como `image` las respuestas y menciones en historias (las menciones además traen `mention.received`, sección 10), las publicaciones compartidas y los reels; el enlace viene en `media_url`. |
| `video`, `audio` | Video o nota de voz, en `media_url`. |
| `document` | Archivo, en `media_url`. |
| `unknown` | Algo que no reconocemos. Muéstralo como "mensaje no soportado". |

Si el contacto toca un botón de respuesta rápida (sección 6), llega como `text` con el título del botón en `body` y tu `payload` en `data.message.quick_reply_payload`. En los demás mensajes `quick_reply_payload` es `null`.

Las reacciones (corazones) y los mensajes que el contacto borra todavía no se reenvían.

Los enlaces de `media_url` son de Instagram y vencen en unos días: si necesitas el archivo, descárgalo al recibirlo.

**Encabezados**

| Encabezado | Contenido |
|---|---|
| `X-Sinapsa-Signature` | `t=<timestamp>,v1=<firma>` |
| `X-Sinapsa-Event` | El tipo de evento, por ejemplo `message.received`. |
| `X-Sinapsa-Event-Id` | El mismo `id` del cuerpo. Úsalo para no procesar dos veces el mismo evento. |

**Verificar la firma.** `v1` es un HMAC-SHA256, en hexadecimal, de `"{t}.{cuerpo crudo}"` con el secreto del webhook. Rechaza firmas con más de 5 minutos.

```js
import crypto from "node:crypto";
import express from "express";

const app = express();

app.post("/webhooks/sinapsa", express.raw({ type: "application/json" }), (req, res) => {
  const header = req.get("X-Sinapsa-Signature") ?? "";
  const { t, v1 } = Object.fromEntries(header.split(",").map((p) => p.split("=")));
  const expected = crypto
    .createHmac("sha256", process.env.SINAPSA_WEBHOOK_SECRET)
    .update(`${t}.${req.body}`)
    .digest("hex");

  const fresh = Math.abs(Date.now() / 1000 - Number(t)) < 300;
  const valid = v1?.length === expected.length && crypto.timingSafeEqual(Buffer.from(v1), Buffer.from(expected));
  if (!fresh || !valid) return res.sendStatus(400);

  const event = JSON.parse(req.body);
  if (event.type === "message.received") {
    // encola tu lógica y responde rápido
  }
  res.sendStatus(200);
});
```

```php
$raw = file_get_contents('php://input');
parse_str(str_replace(',', '&', $_SERVER['HTTP_X_SINAPSA_SIGNATURE'] ?? ''), $sig);
$expected = hash_hmac('sha256', "{$sig['t']}.{$raw}", getenv('SINAPSA_WEBHOOK_SECRET'));

if (abs(time() - (int) $sig['t']) > 300 || ! hash_equals($expected, $sig['v1'] ?? '')) {
    http_response_code(400);
    exit;
}
$event = json_decode($raw, true);
```

Responde `2xx` en menos de 10 segundos. Si no, Sinapsa reintenta. En el panel, en **API y webhooks**, ves cada entrega y puedes reenviarla.

## 6. Responder

```bash
curl -X POST https://api.sinapsahq.com/api/v1/messages \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 0c7e-respuesta-7781" \
  -d '{
    "channel_id": 31,
    "to": { "contact_id": 905 },
    "type": "text",
    "text": { "body": "¡Hola Ana! Sí, enviamos a todo Chile." }
  }'
```

Respuesta `202`: el mensaje queda en cola y el resultado te llega por webhook (`message.sent` o `message.failed`).

```json
{ "id": 7782, "object": "message", "status": "queued", "channel_id": 31, "contact_id": 905, "type": "text", "body": "¡Hola Ana! Sí, enviamos a todo Chile." }
```

**Tipos que acepta Instagram**

| `type` | Cuerpo |
|---|---|
| `text` | `"text": { "body": "..." }` (hasta 1000 caracteres en Instagram) |
| `image` | `"image": { "link": "https://.../foto.jpg" }` |
| `video` | `"video": { "link": "https://.../video.mp4" }` |
| `audio` | `"audio": { "link": "https://.../nota.m4a" }` (aac, m4a, wav o mp4, hasta 25 MB) |

El enlace tiene que ser https y público: Instagram lo descarga. Sin `link` la API responde `422` con `missing_media_link`.

**Respuestas rápidas (botones)**

Un mensaje `text` puede llevar hasta 13 botones. El contacto ve los títulos debajo del mensaje y, al tocar uno, te llega como mensaje con su `payload` en `quick_reply_payload` (sección 5).

```json
{
  "channel_id": 31,
  "to": { "contact_id": 905 },
  "type": "text",
  "text": { "body": "¿Qué talla buscas?" },
  "quick_replies": [
    { "title": "S", "payload": "TALLA_S" },
    { "title": "M", "payload": "TALLA_M" }
  ]
}
```

| Regla | Si no se cumple |
|---|---|
| Entre 1 y 13 botones, cada uno con `title` (hasta 20 caracteres) y `payload` (hasta 1000) | `422` con el campo que falla. |
| Solo en `type: "text"` y en canales de Instagram o Messenger | `422` con `quick_replies_not_supported`. |

Los botones desaparecen cuando el contacto toca uno o escribe otra cosa.

**Reglas de Instagram**

- Solo puedes responder a alguien que te escribió en las **últimas 24 horas**. Fuera de esa ventana la API responde `422` con `outside_24h_window`. Instagram no tiene plantillas como WhatsApp.
- No puedes escribirle primero a alguien: la conversación siempre la empieza el cliente.

**Escribiendo…**

Mientras preparas la respuesta, el contacto puede ver que estás escribiendo. Se pide sobre el último mensaje que te mandó:

```bash
curl -X POST https://api.sinapsahq.com/api/v1/messages/7781/typing \
  -H "Authorization: Bearer sk_live_xxx"
```

Respuesta `202` con `{ "object": "typing", "message_id": 7781, "status": "queued" }`. El aviso dura unos 20 segundos o hasta que llega tu respuesta; si tardas más, vuelve a pedirlo. En WhatsApp Business además deja ese mensaje como leído (los dos ticks azules).

| Caso | Respuesta |
|---|---|
| El mensaje es tuyo (saliente) | `422` con `typing_requires_inbound_message`. |
| Pasaron más de 24 horas desde ese mensaje | `422` con `outside_24h_window`. |
| La cuenta está en `error` o desconectada | `422` con `channel_not_connected`. |
| El mensaje es de otra cuenta tuya | `404`. |
| Meta lo rechaza | Nada: el aviso no se reintenta y tu respuesta sale igual. |

Para leer el historial: `GET /api/v1/messages?conversation_id=412` (también filtra por `contact_id`, `direction` y `status`; se pagina con `meta.next_cursor`).

## 7. Comentarios

Con los comentarios activos, Sinapsa te avisa cada comentario nuevo en las publicaciones y reels de la cuenta, y puedes responderlo en público, responderlo por mensaje directo, ocultarlo o borrarlo.

**Requisitos**

- Tu clave necesita `comments:read` para leer y `comments:write` para actuar.
- Tu webhook tiene que escuchar `comment.*` (o los eventos sueltos).
- La cuenta tiene que haber aceptado el permiso de comentarios al conectar. Las cuentas conectadas antes de que Sinapsa activara los comentarios tienen que **reconectar**. En `GET /api/v1/channels/{id}` lo ves en `channel.config.comments_enabled`. Si es `false`, las acciones responden `403` con `comments_not_enabled`.
- Sinapsa solo pide ese permiso cuando Meta lo aprobó para la app. Mientras no esté aprobado, no te llegan comentarios y las acciones responden `comments_not_enabled`.

**Comentario nuevo**

```json
{
  "id": "evt_01JF3R2M4X8C9V0B1N2M3Q4W5E",
  "type": "comment.received",
  "workspace_id": 4,
  "occurred_at": "2026-12-13T18:02:11+00:00",
  "data": {
    "action": "received",
    "channel": { "id": 31, "type": "instagram", "display_name": "Instagram @tienda" },
    "comment": {
      "id": 120,
      "object": "comment",
      "channel_id": 31,
      "direction": "inbound",
      "status": "received",
      "external_id": "17900000000000001",
      "parent_id": null,
      "parent_external_id": null,
      "media": { "id": "17800000000000009", "type": "FEED" },
      "author": { "id": "1510000000", "username": "ana" },
      "text": "¿Precio?",
      "hidden": false,
      "deleted": false,
      "private_reply": null,
      "error_code": null,
      "error_message": null,
      "commented_at": "2026-12-13T18:02:10+00:00",
      "created_at": "2026-12-13T18:02:11+00:00"
    },
    "parent": null
  }
}
```

Si es una respuesta dentro de un hilo, `parent_external_id` trae el comentario de arriba y `parent` viene con ese comentario si Sinapsa lo tiene. Los comentarios que escribe la propia cuenta no te llegan como `comment.received`.

**Eventos**

| Evento | Cuándo |
|---|---|
| `comment.received` | Alguien comentó una publicación o un reel de la cuenta. |
| `comment.sent` | Se publicó tu respuesta pública (`action: "reply"`) o se mandó tu respuesta privada (`action: "private_reply"`). |
| `comment.hidden` / `comment.unhidden` | El comentario quedó oculto o volvió a verse. |
| `comment.deleted` | El comentario se borró. |
| `comment.failed` | Instagram rechazó la acción; `data.action` dice cuál y el motivo viene en `comment.error_code` y `comment.error_message`. |

**Acciones**

Todas responden `202` con el comentario y el resultado llega por webhook.

| Método | Ruta | Cuerpo | Qué hace |
|---|---|---|---|
| `GET` | `/api/v1/comments` | | Lista. Filtra por `channel_id`, `media_id`, `status` y `direction`; se pagina con `meta.next_cursor` y `limit` (hasta 200). |
| `GET` | `/api/v1/comments/{id}` | | Un comentario. |
| `GET` | `/api/v1/channels/{id}/media` | | Publicaciones y reels de la cuenta (scope `channels:read`): `id`, `type`, `product_type`, `caption`, `media_url`, `thumbnail_url`, `permalink`, `comments_count`, `like_count` y `published_at`. Se pagina con `cursor` (de `meta.next_cursor`) y `limit` (hasta 50). Cruza `id` con `comment.media.id`. |
| `POST` | `/api/v1/comments/{id}/reply` | `{ "text": "..." }` | Responde en público (hasta 2200 caracteres). Crea un comentario `outbound` en `queued`. |
| `POST` | `/api/v1/comments/{id}/private-reply` | `{ "text": "..." }` | Le manda un mensaje directo a quien comentó (hasta 1000 caracteres). |
| `POST` | `/api/v1/comments/{id}/hide` | `{ "hidden": true }` | Oculta (`true`) o vuelve a mostrar (`false`) un comentario de otra persona. |
| `DELETE` | `/api/v1/comments/{id}` | | Borra el comentario. |

```bash
curl -X POST https://api.sinapsahq.com/api/v1/comments/120/reply \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: respuesta-120" \
  -d '{ "text": "¡Hola Ana! Te escribimos por privado." }'
```

**Reglas de Instagram**

- Las respuestas tienen un solo nivel: si respondes a una respuesta, la tuya queda bajo el comentario de arriba.
- La respuesta privada se puede mandar **una vez** por comentario y dentro de **7 días**. Si quien comentó contesta, sigue como conversación normal y te llega como `message.received`.
- Solo puedes ocultar comentarios de otras personas. Borrar sirve para los de otras personas en tus publicaciones y para tus respuestas.

**Todos los casos**

| Caso | Qué pasa |
|---|---|
| Alguien comenta | `comment.received`. Si Meta repite el aviso, no te llega dos veces. |
| La cuenta comenta en su propia publicación | No te llega nada. |
| Respondes en público | `202` y luego `comment.sent` (o `comment.failed`). |
| Respondes a una respuesta | Se publica bajo el comentario de arriba. |
| Respondes por privado | `202` y luego `comment.sent` con `action: "private_reply"` (o `comment.failed`). |
| Respondes por privado otra vez | `409` con `private_reply_already_sent`. Si la anterior falló, sí puedes reintentar. |
| Respondes por privado pasados 7 días | `422` con `private_reply_window_expired`. |
| Ocultas o respondes por privado un comentario tuyo | `422` con `comment_not_inbound`. |
| Actúas sobre un comentario borrado | `422` con `comment_deleted`. |
| Texto vacío o muy largo | `422` con `missing_text` o `text_too_long`. |
| La cuenta no aceptó el permiso de comentarios | `403` con `comments_not_enabled`. Pídele que reconecte. |
| La cuenta está en `error` o desconectada | `422` con `channel_not_connected`; si pasa con la acción ya en cola, `comment.failed` con ese código. |
| Instagram rechaza la acción (sin permiso, comentario que ya no existe…) | `comment.failed` con el código de Instagram, sin reintentos. |
| Instagram no responde o pone un límite de uso | Sinapsa reintenta 4 veces en unos 13 minutos; si sigue fallando, `comment.failed` con `send_failed`. |
| El comentario es de otra cuenta de Sinapsa | `403` con `not_found`. |
| Pides las publicaciones y Instagram falla (token vencido, permiso quitado) | `502` con `instagram_error`; si la cuenta está en `error`, `422` con `channel_not_connected`. |
| `comments_count` de una publicación no coincide con lo que tienes | Normal: Instagram cuenta todos; Sinapsa solo tiene los que llegaron desde que se conectó la cuenta. |

## 8. Métricas

Con las métricas activas puedes leer cómo le va a la cuenta y a cada publicación: alcance, vistas, interacciones y seguidores.

**Requisitos**

- Tu clave necesita el scope `insights:read`.
- La cuenta tiene que haber aceptado el permiso de métricas al conectar. Lo ves en `channel.config.insights_enabled`; si es `false`, pídele que **reconecte**.
- Igual que con los comentarios, Sinapsa solo pide ese permiso cuando Meta lo aprobó para la app.

**De la cuenta**

```bash
curl "https://api.sinapsahq.com/api/v1/channels/31/insights?since=2026-12-01&until=2026-12-13" \
  -H "Authorization: Bearer sk_live_xxx"
```

`since` y `until` son fechas (UTC). Si no las mandas, son los últimos 7 días. Máximo 30 días por consulta y hasta 2 años atrás.

```json
{
  "object": "insights",
  "channel_id": 31,
  "since": "2026-12-01",
  "until": "2026-12-13",
  "profile": { "followers_count": 1500, "follows_count": 80, "media_count": 42 },
  "metrics": {
    "reach": 5320,
    "views": 12840,
    "accounts_engaged": 410,
    "total_interactions": 932,
    "likes": 780,
    "comments": 64,
    "shares": 41,
    "saves": 35,
    "replies": 12,
    "follows_and_unfollows": 58,
    "profile_links_taps": 22,
    "website_clicks": 9,
    "profile_views": 310
  },
  "followers": [
    { "date": "2026-12-12", "value": 5 },
    { "date": "2026-12-13", "value": 3 }
  ],
  "unavailable": []
}
```

| Campo | Qué es |
|---|---|
| `profile` | Seguidores, seguidos y publicaciones de hoy. |
| `metrics.reach` | Cuentas distintas que vieron algo de la cuenta en el período. |
| `metrics.views` | Veces que se vio el contenido. |
| `metrics.accounts_engaged` | Cuentas que interactuaron (me gusta, comentarios, guardados, compartidos, respuestas). |
| `metrics.total_interactions` | Suma de todas las interacciones. |
| `metrics.likes`, `comments`, `shares`, `saves`, `replies` | Cada interacción por separado. |
| `metrics.follows_and_unfollows` | Cuentas que siguieron o dejaron de seguir. |
| `metrics.profile_links_taps`, `website_clicks`, `profile_views` | Toques en los enlaces del perfil, clics al sitio web y visitas al perfil. |
| `followers` | Seguidores nuevos por día. `null` si Instagram no lo da (ver abajo). |
| `unavailable` | Métricas que Instagram no devolvió para esta cuenta o este período. |

**De una publicación**

```bash
curl https://api.sinapsahq.com/api/v1/channels/31/media/17800000000000009/insights \
  -H "Authorization: Bearer sk_live_xxx"
```

```json
{
  "object": "media_insights",
  "channel_id": 31,
  "media": { "id": "17800000000000009", "type": "VIDEO", "product_type": "REELS" },
  "metrics": { "reach": 2100, "views": 4800, "likes": 310, "comments": 18, "shares": 25, "saved": 12, "total_interactions": 365, "ig_reels_avg_watch_time": 6400 },
  "unavailable": ["ig_reels_video_view_total_time"]
}
```

El id es el de `GET /api/v1/channels/{id}/media` o `comment.media.id`. Las métricas dependen del tipo:

| `product_type` | Métricas |
|---|---|
| `FEED` (foto, video o carrusel) | `reach`, `views`, `likes`, `comments`, `shares`, `saved`, `total_interactions`, `profile_visits`, `follows` |
| `REELS` | `reach`, `views`, `likes`, `comments`, `shares`, `saved`, `total_interactions`, `ig_reels_avg_watch_time` y `ig_reels_video_view_total_time` (en milisegundos) |
| `STORY` | `reach`, `views`, `replies`, `shares`, `total_interactions`, `follows`, `profile_visits`, `navigation` |

**Todos los casos**

| Caso | Qué pasa |
|---|---|
| Todo bien | `200` con las métricas. Sinapsa guarda la respuesta 5 minutos: dos consultas seguidas dan lo mismo. |
| Instagram no tiene una métrica para esa cuenta, período o publicación | Viene en `unavailable` y no en `metrics`. El resto llega igual. |
| La cuenta tiene menos de 100 seguidores | `followers` viene `null` y `follower_count` en `unavailable`: Instagram no da ese dato. |
| Fechas mal escritas, `since` después de `until`, `until` en el futuro, más de 30 días o más de 2 años atrás | `422` con `invalid_range`. |
| La cuenta no aceptó el permiso de métricas o lo quitó en Instagram | `403` con `insights_not_enabled`. Pídele que reconecte. |
| La cuenta está en `error` o desconectada | `422` con `channel_not_connected`. |
| No es una cuenta de Instagram | `422` con `channel_type_not_supported`. |
| La publicación no es de esa cuenta o ya no existe | `404` con `media_not_found`. |
| Instagram falla o el token venció | `502` con `instagram_error`. Reintenta más tarde; si sigue, pide reconectar. |
| La cuenta es de otro workspace | `404`. |
| Falta el scope | `403` con `missing_scope`. |

Las métricas no llegan por webhook: se consultan cuando las necesitas. Instagram tarda hasta 48 horas en consolidar algunas cifras, así que los últimos días pueden cambiar un poco.

## 9. Reacciones

Hay dos tipos de reacción y llegan distinto:

| Qué | Evento | Cuándo llega | Dice quién fue |
|---|---|---|---|
| Reacción a un mensaje directo | `message.reaction` (ver sección 5) | Al instante | Sí: el contacto o la cuenta |
| Me gusta o comentarios en una publicación | `media.reactions_updated` | Hasta 10 minutos después | No: solo el total |

**Por qué las publicaciones van distinto.** Instagram no avisa cuando alguien da me gusta a una publicación y su API solo entrega el total (`like_count`), sin decir quién fue. Por eso Sinapsa revisa cada 10 minutos las últimas 25 publicaciones de cada cuenta conectada y, si cambió el número de me gusta o de comentarios, te avisa. Si quieres el texto de cada comentario y quién lo escribió, usa `comment.received` (sección 7).

Para recibirlo, suscribe tu webhook a `media.reactions_updated` o a `media.*`.

```json
{
  "id": "evt_01JF...",
  "type": "media.reactions_updated",
  "workspace_id": 1,
  "occurred_at": "2026-12-13T21:40:02+00:00",
  "data": {
    "channel": { "id": 12, "type": "instagram", "display_name": "Instagram @tienda" },
    "media": {
      "id": "18050000000000001",
      "product_type": "FEED",
      "caption": "Nueva colección",
      "permalink": "https://www.instagram.com/p/ABC123/",
      "thumbnail_url": "https://scontent.cdninstagram.com/...",
      "published_at": "2026-12-10T10:00:00+00:00"
    },
    "likes": { "count": 13, "previous": 10, "delta": 3 },
    "comments": { "count": 1, "previous": 2, "delta": -1 },
    "checked_at": "2026-12-13T21:40:00+00:00"
  }
}
```

| Campo | Qué es |
|---|---|
| `likes.count` / `comments.count` | El total ahora. `null` si el dueño ocultó los me gusta. |
| `previous` | El total en la revisión anterior. |
| `delta` | La diferencia. Puede ser negativa (quitaron un me gusta o borraron un comentario). `null` si falta alguno de los dos números. |

**Historial por API**

`GET /api/v1/reactions` (scope `reactions:read`) devuelve las dos clases juntas, de la más nueva a la más vieja.

| Parámetro | Qué hace |
|---|---|
| `kind` | `message` o `media`. Sin él, vienen las dos. |
| `channel_id` | Solo esa cuenta. |
| `limit` | De 1 a 200 (50 por defecto). |
| `cursor` | El `meta.next_cursor` de la página anterior. |

```json
{
  "data": [
    {
      "id": 41, "object": "reaction", "kind": "media", "channel_id": 12,
      "occurred_at": "2026-12-13T21:40:00+00:00",
      "media": { "id": "18050000000000001", "product_type": "FEED", "caption": "Nueva colección", "permalink": "https://www.instagram.com/p/ABC123/", "thumbnail_url": "https://..." },
      "likes": { "count": 13, "delta": 3 },
      "comments": { "count": 1, "delta": -1 }
    },
    {
      "id": 40, "object": "reaction", "kind": "message", "channel_id": 12,
      "occurred_at": "2026-12-13T21:31:10+00:00",
      "action": "react", "by": "contact", "emoji": "❤️", "reaction": "love",
      "message": { "id": 88, "conversation_id": 9, "direction": "outbound", "type": "text", "text": "Sí, enviamos a todo Chile" },
      "contact": { "id": 5, "name": "Ana", "avatar_url": null }
    }
  ],
  "meta": { "next_cursor": null, "prev_cursor": null }
}
```

**Todos los casos de publicaciones**

| Caso | Qué pasa |
|---|---|
| Cambian los me gusta o los comentarios | `media.reactions_updated` y una fila nueva en `GET /api/v1/reactions`. |
| Varios me gusta entre dos revisiones | Un solo aviso con la suma en `delta`. |
| Uno da me gusta y otro lo quita entre dos revisiones | No te llega nada: el total no cambió. |
| Sin cambios | No te llega nada. |
| Publicación nueva o cuenta recién conectada | La primera revisión solo guarda la base; desde la segunda avisa los cambios. |
| El dueño ocultó los me gusta | `likes.count` viene `null` y no se avisa por me gusta; los comentarios siguen avisando. |
| Publicación borrada o más vieja que las últimas 25 | Deja de revisarse, sin aviso. |
| Instagram falla o el token venció | Esa revisión se salta y no cambia el estado de la cuenta. La siguiente compara contra la última base buena. |
| La cuenta está en `error` o desconectada | No se revisa. |
| Falta el scope | `403` con `missing_scope`. |

## 10. Menciones

Te llega `mention.received` cuando alguien etiqueta a la cuenta (@cuenta) en algo que no es suyo:

| `kind` | Dónde la etiquetaron | Qué trae |
|---|---|---|
| `caption` | En el texto de una publicación de otra persona | `media_id` y, si Instagram lo deja leer, `text`, `author`, `permalink` y `media_url`. |
| `comment` | En un comentario, en una publicación de otra persona | `media_id`, `comment_id` y, si Instagram lo deja leer, `text` y `author`. |
| `story` | En una historia | `message_id`, `contact_id` y `media_url` (el enlace de la historia, vence en 24 horas). `author` y `text` vienen en `null`: quién fue lo sabes por `contact_id`. |

Si la etiquetan en una publicación de la propia cuenta, no es una mención: llega como comentario (`comment.received`, sección 7).

Usa el mismo permiso que los comentarios: si la cuenta tiene `comments_enabled`, ya escucha menciones. Suscribe tu webhook a `mention.received` o a `mention.*`.

```json
{
  "id": "evt_01JF...",
  "type": "mention.received",
  "workspace_id": 1,
  "occurred_at": "2026-12-14T10:02:11+00:00",
  "data": {
    "channel": { "id": 12, "type": "instagram", "display_name": "Instagram @tienda" },
    "mention": {
      "id": 7, "object": "mention", "channel_id": 12, "kind": "comment",
      "media_id": "18050000000000001", "comment_id": "17900000000000001",
      "message_id": null, "contact_id": null,
      "author": { "username": "ana" },
      "text": "Miren esto @tienda",
      "permalink": "https://www.instagram.com/p/ABC123/",
      "media_url": "https://scontent.cdninstagram.com/...",
      "mentioned_at": "2026-12-14T10:02:10+00:00"
    }
  }
}
```

**Historial por API**

`GET /api/v1/mentions` (scope `mentions:read`), de la más nueva a la más vieja. Filtros: `kind` (`caption`, `comment` o `story`), `channel_id`, `limit` (1 a 200) y `cursor` (`meta.next_cursor`).

**Todos los casos**

| Caso | Qué pasa |
|---|---|
| La etiquetan en una publicación o comentario ajeno | `mention.received` al instante. |
| Instagram no deja leer el texto o el autor | Llega igual, con esos campos en `null`. Los ids siempre vienen. |
| La etiquetan en una historia | `message.received` (el mensaje del chat) y además `mention.received` con `kind: "story"`. |
| Meta repite el aviso | No te llega dos veces. |
| La etiquetan en una publicación propia | No es mención: llega `comment.received`. |
| La cuenta que etiqueta es privada | Instagram no avisa. |
| Etiqueta en una historia de alguien que aún no tiene nombre en tus contactos | Llega igual, con `author: null`; usa `contact_id`. |
| La cuenta no aceptó el permiso de comentarios | No llegan menciones de publicaciones ni comentarios; las de historias sí, porque llegan como mensaje. |
| Falta el scope | `403` con `missing_scope`. |

## 11. Publicar

Publica en la cuenta conectada una imagen, un carrusel, un reel o una historia. Instagram descarga los archivos desde la URL que mandes: tiene que ser `https` y pública, sin inicio de sesión ni enlaces que vencen en menos de una hora.

Necesitas el scope `publications:write` y que la cuenta haya aceptado el permiso de publicar (`config.publish_enabled: true` en `GET /api/v1/channels/{id}`). Si no lo tiene, recibes `403 publish_not_enabled`: pide al usuario que vuelva a conectar.

```bash
curl -X POST https://api.sinapsahq.com/api/v1/channels/12/publications \
  -H "Authorization: Bearer sk_live_…" \
  -H "Idempotency-Key: post-42" \
  -H "Content-Type: application/json" \
  -d '{
    "type": "carousel",
    "caption": "Nueva colección",
    "media": [
      { "type": "image", "url": "https://cdn.tuapp.com/a.jpg" },
      { "type": "video", "url": "https://cdn.tuapp.com/b.mp4" }
    ],
    "client_reference": "post-42"
  }'
```

| `type` | `media` | Notas |
|---|---|---|
| `image` | 1 imagen | JPEG. |
| `carousel` | 2 a 10 imágenes o videos | Un solo `caption` para todo el carrusel. |
| `reel` | 1 video | `share_to_feed` (por defecto `true`): si también sale en el perfil. |
| `story` | 1 imagen o video | Sin `caption`: Instagram no lo permite en historias. |

`caption` admite hasta 2200 caracteres. `client_reference` es tuyo (hasta 255): vuelve igual en la respuesta y en los eventos.

Responde `202` con la publicación en `status: "queued"`. Sinapsa la publica en cola: crea el contenido en Instagram, espera a que procese el video (de segundos a unos minutos) y publica. El resultado llega por webhook:

```json
{
  "id": "evt_01JF...",
  "type": "media.published",
  "workspace_id": 1,
  "occurred_at": "2026-12-14T15:02:11+00:00",
  "data": {
    "channel": { "id": 12, "type": "instagram", "display_name": "Instagram @tienda" },
    "publication": {
      "id": 31, "object": "publication", "channel_id": 12, "type": "carousel",
      "caption": "Nueva colección",
      "media": [{ "type": "image", "url": "https://cdn.tuapp.com/a.jpg" }, { "type": "video", "url": "https://cdn.tuapp.com/b.mp4" }],
      "share_to_feed": null,
      "client_reference": "post-42",
      "status": "published",
      "media_id": "18050000000000001",
      "permalink": "https://www.instagram.com/p/ABC123/",
      "error": null,
      "created_at": "2026-12-14T15:01:40+00:00",
      "published_at": "2026-12-14T15:02:11+00:00"
    }
  }
}
```

Si falla llega `media.publish_failed`, con la misma forma, `status: "failed"` y `error: { code, message }`. El `media_id` sirve para comentarios (sección 7), métricas (sección 8) y `GET /channels/{id}/media`.

**Consultar**

`GET /api/v1/publications` (scope `publications:read`), de la más nueva a la más vieja. Filtros: `channel_id`, `status` (`queued`, `processing`, `published` o `failed`), `type`, `limit` (1 a 200) y `cursor`. Una sola: `GET /api/v1/publications/{id}`.

**Todos los casos**

| Caso | Qué pasa |
|---|---|
| Sale bien | `202`, y luego `media.published` con `media_id` y `permalink`. |
| Video largo | Queda en `processing`; Sinapsa revisa cada 15 segundos hasta 20 minutos. Si no termina, `media.publish_failed` con `media_processing_timeout`. |
| Instagram no puede procesar el archivo (formato, tamaño, proporción) | `media.publish_failed` con `media_processing_failed` o `media_invalid` y el motivo de Instagram. |
| La URL no se puede descargar | `media.publish_failed` con `media_invalid`. |
| Llegó a 100 publicaciones en 24 horas (tope de Instagram) | `media.publish_failed` con `publish_limit_reached`. Prueba más tarde. |
| Quitó el permiso en Instagram | `media.publish_failed` con `publish_not_enabled`. Pide reconectar. |
| Token vencido o cambió la contraseña | `media.publish_failed` con `190`. Pide reconectar. |
| La cuenta está desconectada | `422 channel_not_connected` al pedirla, o `media.publish_failed` con ese código si se desconectó en el camino. |
| Instagram no responde o pide esperar | Sinapsa reintenta 4 veces (10 s, 30 s, 2 min y 10 min); si sigue fallando, `media.publish_failed` con el último código. |
| Se corta a la mitad | Sinapsa retoma donde quedó y nunca publica dos veces lo mismo. |
| Repites el `POST` con la misma `Idempotency-Key` | Recibes la respuesta original y no se crea otra publicación. Sin la llave, sí se crea otra. |
| Cuerpo inválido | `422` con `invalid_type`, `missing_media`, `invalid_media_type`, `invalid_media_url`, `invalid_media` (cantidad o tipo que no corresponde), `caption_not_allowed`, `caption_too_long` o `invalid_client_reference`. |
| Falta el scope | `403` con `missing_scope`. |

## 12. Errores

Todos los errores tienen la misma forma:

```json
{ "error": { "type": "invalid_request_error", "code": "outside_24h_window", "message": "Outside 24h customer service window — send a template instead.", "param": "type" } }
```

| HTTP | `code` | Qué hacer |
|---|---|---|
| 401 | `unauthenticated` | Revisa la clave `sk_live_…`. |
| 403 | `missing_scope` | A la clave le falta un permiso; crea otra con el scope indicado. |
| 403 | `channel_type_not_allowed` | La sesión no incluía `instagram` en `allowed_channel_types`. |
| 422 | `channel_not_found` / `contact_not_found` | El id no existe o es de otra cuenta tuya. |
| 422 | `outside_24h_window` | Espera a que el cliente vuelva a escribir. |

**Idempotencia.** Manda siempre `Idempotency-Key` en los `POST`. Si repites la misma llave en 24 horas, recibes la respuesta original y no se envía dos veces.

## 13. Todos los casos

**Al conectar**

| Caso | Qué pasa | Qué hace tu app |
|---|---|---|
| Conecta bien | `onSuccess` con `channel_id`. | Guarda el `channel_id` con tu usuario. |
| Cierra la ventana o toca "Ahora no" | `onCancel`. | Nada; puede volver a tocar Conectar. |
| Cancela dentro de Instagram | La ventana vuelve a las opciones; no te llega nada todavía. | Esperar. Si al final cierra, `onCancel`. |
| Su cuenta es personal o falla Meta | La ventana explica el problema y ofrece "Probar de nuevo". | Esperar `onSuccess` u `onCancel`. |
| El navegador bloquea la ventana emergente | La conexión sigue en la misma pestaña y vuelve a tu `return_url` con `sinapsa_status`. | Leer `sinapsa_status` y `sinapsa_channel_id` de la URL. |
| La sesión venció (60 minutos) o ya se usó | La ventana dice "Este enlace ya no sirve". | Crear una sesión nueva en cada clic. |
| Conecta otra vez la **misma** cuenta | Se reutiliza el **mismo** `channel_id`, vuelve a `connected` con token nuevo. | Nada especial. |
| Conecta una cuenta **distinta** | Se crea otro canal con otro `channel_id`. | Si solo permites una por usuario, filtra por `end_user_id`. |

**Después de conectar**

| Caso | Qué pasa | Qué hace tu app |
|---|---|---|
| Pasan 60 días | Sinapsa renueva el token sola. | Nada. |
| Falla la renovación, cambió la contraseña o quitó el permiso en Instagram | La cuenta pasa a `status: "error"` y los envíos fallan con `message.failed`. | Mostrar "Reconectar Instagram" y abrir una sesión nueva. |
| La desconectan desde el panel de Sinapsa | `status: "disconnected"`; ya no llegan ni salen mensajes. | Mostrarla como desconectada. Por API todavía no se puede desconectar. |

**Mensajes**

| Caso | Qué pasa |
|---|---|
| Te escriben | `message.received`. |
| Reaccionan a un mensaje | `message.reaction` (ver sección 5). |
| Cambian los me gusta o comentarios de una publicación | `media.reactions_updated`, hasta 10 minutos después (ver sección 9). |
| Etiquetan a la cuenta | `mention.received` (ver sección 10). |
| Publicas por API | `202` y luego `media.published` o `media.publish_failed` (ver sección 11). |
| Respondes dentro de 24 horas | `202` y luego `message.sent` (o `message.failed`). |
| Respondes pasadas 24 horas | `422` con `outside_24h_window`; no se envía. |
| Mandas un tipo que Instagram no acepta (documento, plantilla, ubicación…) | `message.failed` con `error_code: "unsupported_message_type"`. Usa `text`, `image`, `video` o `audio`. |
| Mandas imagen, video o audio sin `link` | `422` con `missing_media_link`. |
| Mandas botones en algo que no es texto, o en un canal que no es Instagram ni Messenger | `422` con `quick_replies_not_supported`. |
| Mandas más de 13 botones, o un título de más de 20 caracteres | `422` con el campo que falla. |
| Instagram no puede descargar el audio o el formato no sirve | `message.failed` con el código de Meta (por ejemplo `100`). |
| El contacto toca un botón | `message.received` de tipo `text` con `quick_reply_payload`. |
| La cuenta está en `error` o desconectada | `message.failed` con `error_code: "channel_not_connected"`. |
| Instagram rechaza el mensaje | `message.failed` con el código y el motivo de Instagram. |
| Instagram no responde | Sinapsa reintenta 4 veces en unos 13 minutos; si sigue fallando, `message.failed` con `error_code: "send_failed"`. |
| Pides escribiendo sobre un mensaje entrante de las últimas 24 horas | `202`; el contacto ve el aviso unos 20 segundos. |
| Respondes desde la app de Instagram o desde otro bot conectado | No te llega nada: solo recibes lo que escribe el contacto. |
| Repites un `POST` con la misma `Idempotency-Key` | Recibes la respuesta original y no se manda dos veces. |
| Tu webhook falla o tarda más de 10 segundos | Sinapsa reintenta; puedes reenviar a mano desde el panel. |

## 14. Lista para salir a producción

- [ ] Clave `sk_live_…` solo en el backend, con los scopes justos.
- [ ] Webhook con la firma verificada y deduplicación por `X-Sinapsa-Event-Id`.
- [ ] `channel_id` guardado junto a tu usuario (o `end_user_id` en cada sesión).
- [ ] Manejo de `status: "error"`: mostrar "Reconectar Instagram" y crear una sesión nueva.
- [ ] Respuestas dentro de la ventana de 24 horas.
- [ ] Si usas comentarios: scopes `comments:read` y `comments:write`, webhook con `comment.*` y manejo de `comments_not_enabled` (pedir reconectar).
- [ ] Si usas menciones: scope `mentions:read` y webhook con `mention.*`. Los campos de texto y autor pueden venir en `null`.
- [ ] Si usas reacciones de publicaciones: scope `reactions:read`, webhook con `media.*` y la idea clara de que llegan con hasta 10 minutos de atraso y sin decir quién fue.
- [ ] Si usas métricas: scope `insights:read`, manejo de `insights_not_enabled` (pedir reconectar) y de `unavailable`.
- [ ] Si publicas: scopes `publications:write` y `publications:read`, webhook con `media.*`, URLs `https` públicas, `Idempotency-Key` en cada `POST` y manejo de `publish_not_enabled` (pedir reconectar) y `publish_limit_reached`.

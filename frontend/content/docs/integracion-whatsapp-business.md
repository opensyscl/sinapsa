# Integrar WhatsApp Business en tu app con Sinapsa

Con esta guía tu app deja que sus usuarios conecten su número de WhatsApp Business y, desde tu backend, recibe sus mensajes y los responde. Meta, los permisos y los tokens los maneja Sinapsa: tú solo hablas con la API de Sinapsa.

**Resumen del flujo**

1. Tu backend crea una **sesión de conexión** con tu clave `sk_live_…`.
2. Tu frontend abre la ventana de Sinapsa con el SDK. El usuario entra con Facebook, elige o crea su cuenta de WhatsApp Business y verifica su número.
3. Sinapsa te devuelve el `channel_id` del número conectado.
4. Cuando alguien le escribe a ese número, Sinapsa llama a tu **webhook** con `message.received`.
5. Respondes con `POST /api/v1/messages`. Si pasaron más de 24 horas desde el último mensaje del cliente, solo puedes mandar una **plantilla**.

| Dato | Valor |
|---|---|
| API | `https://api.sinapsahq.com` |
| Ventana de conexión y SDK | `https://app.sinapsahq.com/sdk.js` |
| Autenticación | `Authorization: Bearer sk_live_…` |
| Formato | JSON en peticiones y respuestas |

## 1. Antes de empezar

En el panel de Sinapsa, **API y webhooks**:

1. **Crea una clave de API** con `channels:write`, `channels:read`, `messages:write` y `messages:read`.
2. **Crea un webhook** con la URL de tu backend y los eventos `message.*`. Guarda el **secreto**: lo usas para verificar la firma.

> La clave `sk_live_…` va solo en tu backend. Nunca la pongas en el navegador ni en una app móvil.

**Qué necesita tu usuario**

- Una cuenta de Facebook con acceso a un **portafolio comercial** de Meta (si no tiene, la ventana le deja crear uno).
- Un **número de teléfono** que pueda recibir un SMS o una llamada para el código de verificación. Si ese número ya está en la app de WhatsApp o WhatsApp Business del teléfono, primero tiene que borrar esa cuenta en el teléfono o elegir otro número.
- Un **nombre visible** para el número (lo revisa Meta; mientras tanto los mensajes funcionan).

**Permisos que acepta tu usuario.** En la ventana de Meta le da a Sinapsa `whatsapp_business_management` (ver y administrar su cuenta de WhatsApp Business y sus plantillas), `whatsapp_business_messaging` (enviar y recibir mensajes) y `business_management` (llegar a la cuenta dentro de su portafolio). Tu app nunca recibe el token de Meta.

## 2. Crear la sesión de conexión (backend)

```bash
curl -X POST https://api.sinapsahq.com/api/v1/connect-sessions \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 5f0c1a2e-conectar-wa-user-42" \
  -d '{
    "allowed_channel_types": ["whatsapp"],
    "end_user_id": "user_42",
    "display_label": "Conecta tu WhatsApp Business a TuApp",
    "return_url": "https://tuapp.com/ajustes/whatsapp"
  }'
```

Los campos son los mismos que en Instagram: `end_user_id` es el id del usuario en tu sistema, `client_metadata` vuelve tal cual en la cuenta conectada. La sesión dura **60 minutos** (el alta de WhatsApp Business es larga) y sirve para una sola conexión.

## 3. Abrir la ventana de conexión (frontend)

```html
<script src="https://app.sinapsahq.com/sdk.js"></script>
<button id="conectar">Conectar WhatsApp Business</button>

<script>
  document.getElementById("conectar").addEventListener("click", async () => {
    const { session_token } = await fetch("/api/whatsapp/connect-session", { method: "POST" }).then((r) => r.json());

    Sinapsa.connect({
      sessionToken: session_token,
      onSuccess: (data) => console.log("Conectado", data.channel_id, data.label),
      onCancel: () => console.log("El usuario cerró la ventana"),
      onError: (err) => console.error(err.message),
    });
  });
</script>
```

En la ventana de Meta el usuario:

1. Entra con Facebook.
2. Elige su portafolio comercial y su cuenta de WhatsApp Business (o crea una).
3. Escribe el número y el código que le llega por SMS o llamada.

Al terminar, `onSuccess` recibe:

```json
{ "type": "whatsapp", "channel_id": 2, "label": "Web X · +56 9 7924 0770" }
```

El nombre sale del nombre verificado y del número que Meta tiene para esa cuenta.

## 4. Consultar los números conectados

```bash
curl "https://api.sinapsahq.com/api/v1/channels?end_user_id=user_42" \
  -H "Authorization: Bearer sk_live_xxx"
```

Cada número viene con `type: "whatsapp"`, `external_id` (el `phone_number_id` de Meta), `meta_business_id` (la cuenta de WhatsApp Business) y `status`: `connected`, `error` (hay que reconectar) o `disconnected`. `config.connected_via` es `embedded_signup`.

## 5. Recibir mensajes (webhook)

```json
{
  "id": "evt_01JF3Q8V7Y2K6N0B5C4D3E2F1G",
  "type": "message.received",
  "workspace_id": 4,
  "occurred_at": "2026-12-19T15:22:10+00:00",
  "data": {
    "channel": { "id": 2, "type": "whatsapp", "display_name": "Web X · +56 9 7924 0770" },
    "contact": { "id": 905, "name": "Ana Pérez", "phone": "+56911111111", "email": null, "avatar_url": null },
    "conversation": { "id": 412, "external_thread_id": "56911111111", "status": "open" },
    "message": {
      "id": 7781,
      "direction": "inbound",
      "type": "image",
      "body": "¿Tienen este modelo?",
      "media_url": "https://api.sinapsahq.com/storage/media/4/Qm7x...jpg",
      "media_mime": "image/jpeg",
      "media_filename": null,
      "created_at": "2026-12-19T15:22:09+00:00"
    }
  }
}
```

Guarda `data.contact.id` (o el teléfono `data.contact.phone`): es a quién le respondes. La firma, los encabezados y los reintentos son iguales que en Instagram: mira la sección 5 de la [guía de Instagram](/docs/integracion-instagram).

**Tipos que puedes recibir** (`data.message.type`)

| `type` | Qué es |
|---|---|
| `text` | Texto, en `body`. |
| `image`, `video`, `audio`, `document`, `sticker` | El archivo en `media_url` (Sinapsa lo baja de Meta y lo guarda; el enlace no vence). El texto que lo acompaña va en `body`. En documentos, el nombre del archivo va en `media_filename`. Las notas de voz llegan como `audio` (`audio/ogg`). |
| `location` | Ubicación en `location`: `{ lat, lng, name, address }`. |
| `text` con `quick_reply_payload` | El contacto tocó un botón o una opción de lista tuya (sección 6), o un botón de una plantilla. El título va en `body` y el id que pusiste en `quick_reply_payload`. |
| `unknown` | Algo que no reconocemos (contactos compartidos, mensajes no soportados por Meta). Muéstralo como "mensaje no soportado". |

Si Meta no deja bajar el archivo, el mensaje llega igual, con `media_url: null`.

**Eventos**

| Evento | Cuándo |
|---|---|
| `message.received` | Llega un mensaje nuevo. |
| `message.sent` | Meta aceptó tu mensaje (un tick). |
| `message.delivered` | Llegó al teléfono (dos ticks). |
| `message.read` | Lo leyó (ticks azules). Si el contacto tiene apagadas las confirmaciones de lectura, no llega. |
| `message.failed` | No se pudo enviar. El motivo va en `error_code` y `error_message` (los códigos son los de Meta, por ejemplo `131026`: el número no tiene WhatsApp). |
| `message.reaction` | El contacto reaccionó a un mensaje o quitó su reacción. Mismo formato que en Instagram. |

Los estados solo avanzan (`sent` → `delivered` → `read`): si Meta los manda repetidos o desordenados, no te llegan dos veces.

## 6. Responder

```bash
curl -X POST https://api.sinapsahq.com/api/v1/messages \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 0c7e-respuesta-7781" \
  -d '{
    "channel_id": 2,
    "to": { "contact_id": 905 },
    "type": "text",
    "text": { "body": "¡Hola Ana! Sí, lo tenemos en negro y en azul." }
  }'
```

En vez de `contact_id` puedes mandar `"to": { "phone": "+56911111111" }`. Respuesta `202`: el mensaje queda en cola y el resultado llega por webhook.

**Tipos que acepta WhatsApp Business**

| `type` | Cuerpo |
|---|---|
| `text` | `"text": { "body": "..." }` (hasta 4096 caracteres) |
| `image` | `"image": { "link": "https://.../foto.jpg", "caption": "..." }` |
| `video` | `"video": { "link": "https://.../video.mp4", "caption": "..." }` |
| `audio` | `"audio": { "link": "https://.../nota.ogg" }` |
| `document` | `"document": { "link": "https://.../contrato.pdf", "filename": "contrato.pdf", "caption": "..." }` |
| `location` | `"location": { "lat": -33.45, "lng": -70.66, "name": "Oficina", "address": "Av. Providencia 123" }` |
| `interactive` | Botones o lista, con el formato de Meta (abajo). |
| `template` | Plantilla aprobada (abajo). |

Los archivos van siempre por `link` https público: WhatsApp los descarga. Sin `link` la API responde `422` con `missing_media_link`. Límites de Meta: imagen 5 MB (jpg o png), video 16 MB (mp4), audio 16 MB, documento 100 MB.

**Botones y listas** (`interactive`)

Hasta 3 botones de respuesta, o una lista de hasta 10 opciones. El cuerpo es el objeto `interactive` de Meta tal cual:

```json
{
  "channel_id": 2,
  "to": { "contact_id": 905 },
  "type": "interactive",
  "interactive": {
    "type": "button",
    "body": { "text": "¿Confirmas tu cita del martes a las 10:00?" },
    "action": {
      "buttons": [
        { "type": "reply", "reply": { "id": "CITA_SI", "title": "Sí, confirmo" } },
        { "type": "reply", "reply": { "id": "CITA_NO", "title": "Cambiar hora" } }
      ]
    }
  }
}
```

Cuando el contacto toca uno, te llega `message.received` de tipo `text` con `quick_reply_payload: "CITA_SI"`. En WhatsApp no se usa `quick_replies` (eso es de Instagram y Messenger): si lo mandas, `422` con `quick_replies_not_supported`.

**Plantillas** (para escribir fuera de las 24 horas)

```json
{
  "channel_id": 2,
  "to": { "phone": "+56911111111" },
  "type": "template",
  "template": {
    "name": "recordatorio_cita",
    "language": "es_CL",
    "components": [
      { "type": "body", "parameters": [{ "type": "text", "text": "martes 10:00" }] }
    ]
  }
}
```

La plantilla tiene que estar **aprobada por Meta** en la cuenta de WhatsApp Business de tu usuario. Se crean y se revisan en el panel de Sinapsa (**Plantillas**) o en el administrador de WhatsApp de Meta. Si el nombre o el idioma no coinciden, llega `message.failed` con el código de Meta (por ejemplo `132001`). Meta cobra las conversaciones que empiezan con plantilla.

**Escribiendo…**

Mientras preparas la respuesta, `POST /api/v1/messages/{id}/typing` con el id del último mensaje del contacto le muestra "escribiendo…" unos 20 segundos y deja ese mensaje como leído (ticks azules). Las respuestas y los errores están en la sección 6 de la [guía de Instagram](/docs/integracion-instagram).

**Reglas de WhatsApp**

- **Ventana de 24 horas.** Puedes mandar cualquier tipo hasta 24 horas después del último mensaje del contacto. Pasado eso, o si nunca te escribió, solo plantillas: lo demás responde `422` con `outside_24h_window`.
- Para leer el historial: `GET /api/v1/messages?conversation_id=412` (también filtra por `contact_id`, `direction` y `status`; se pagina con `meta.next_cursor`).

## 7. Errores

| HTTP | `code` | Qué hacer |
|---|---|---|
| 401 | `unauthenticated` | Revisa la clave `sk_live_…`. |
| 403 | `missing_scope` | A la clave le falta un permiso. |
| 422 | `channel_not_found` / `contact_not_found` | El id no existe o es de otra cuenta tuya. |
| 422 | `channel_not_connected` | El número está en `error` o desconectado: que tu usuario lo reconecte. |
| 422 | `outside_24h_window` | Manda una plantilla. |
| 422 | `missing_media_link` | Falta el `link` del archivo. |
| 422 | `invalid_request` | Falta un campo; `error.param` dice cuál. |

## 8. Todos los casos

**Al conectar**

| Caso | Qué pasa | Qué hace tu app |
|---|---|---|
| Conecta bien | `onSuccess` con `channel_id`. | Guarda el `channel_id` con tu usuario. |
| Cierra la ventana de Meta o cancela | `onCancel`. | Nada; puede volver a tocar Conectar. |
| Crea la cuenta pero no termina de agregar el número | La ventana dice que falta el número y deja probar de nuevo. | Esperar. |
| El número ya está en la app de WhatsApp | Meta no deja verificarlo. | Pedirle que borre la cuenta en el teléfono o que use otro número. |
| No le llega el SMS | En la ventana de Meta puede pedir el código por llamada. | Nada. |
| Tarda más de 60 minutos | "Este enlace ya no sirve". | Crear una sesión nueva. |
| Conecta otra vez el mismo número | Mismo `channel_id`, vuelve a `connected`. | Nada. |

**Mensajes**

| Caso | Qué pasa |
|---|---|
| Te escriben texto, foto, audio, video, documento, sticker o ubicación | `message.received` con el archivo ya guardado en `media_url`. |
| Meta no deja bajar el archivo | `message.received` con `media_url: null`. |
| Meta repite el mismo aviso | No te llega dos veces. |
| Respondes dentro de 24 horas | `202`, luego `message.sent`, `message.delivered` y `message.read`. |
| Respondes pasadas 24 horas o a un número que nunca te escribió | `422` con `outside_24h_window`. Usa una plantilla. |
| Mandas una plantilla que no existe o no está aprobada | `message.failed` con el código de Meta. |
| El número no tiene WhatsApp | `message.failed` con `131026`. |
| Meta rechaza el mensaje (4xx) | `message.failed` al primer intento, sin reintentos. |
| Meta no responde (5xx o red) | Sinapsa reintenta 4 veces en unos 13 minutos; si sigue fallando, `message.failed` con `send_failed`. |
| Respondes desde la app de WhatsApp Business del teléfono | Un número dado de alta en la API deja de usarse en la app; responde siempre por Sinapsa. |
| Repites un `POST` con la misma `Idempotency-Key` | Recibes la respuesta original y no se manda dos veces. |

## 9. Lista para salir a producción

- [ ] Tu webhook verifica la firma y responde en menos de 10 segundos.
- [ ] Guardas `channel_id` y `contact_id`, y usas `Idempotency-Key` en cada envío.
- [ ] Tu app muestra "Reconectar WhatsApp Business" cuando el número queda en `error`.
- [ ] Tienes plantillas aprobadas para escribir fuera de las 24 horas.
- [ ] Muestras los `message.failed` con su motivo.

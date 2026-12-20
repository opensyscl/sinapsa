# Integrar Messenger en tu app con Sinapsa

Con esta guía tu app deja que sus usuarios conecten las páginas de Facebook que administran y, desde tu backend, recibe los mensajes de Messenger de esas páginas y los responde. Meta, los permisos y los tokens los maneja Sinapsa: tú solo hablas con la API de Sinapsa.

**Resumen del flujo**

1. Tu backend crea una **sesión de conexión** con tu clave `sk_live_…`.
2. Tu frontend abre la ventana de Sinapsa con el SDK. El usuario entra con Facebook y elige sus páginas.
3. Sinapsa te devuelve el `channel_id` de la página conectada (una conexión por página).
4. Cuando alguien le escribe a la página por Messenger, Sinapsa llama a tu **webhook** con `message.received`.
5. Respondes con `POST /api/v1/messages`, dentro de las 24 horas siguientes al último mensaje del cliente.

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

**Qué necesita tu usuario:** una cuenta de Facebook que **administre** la página (con permiso para gestionar sus mensajes). No hace falta Instagram ni WhatsApp.

**Permisos que acepta tu usuario.** En la ventana de Meta le da a Sinapsa:

| Permiso de Meta | Qué deja hacer |
|---|---|
| `pages_show_list` | Ver la lista de páginas que administra. |
| `pages_messaging` | Leer y responder los mensajes de Messenger de la página. |
| `pages_manage_metadata` | Suscribir los avisos de mensajes a la página. |
| `business_management` | Llegar a páginas que están dentro de un portafolio comercial. |

Si no acepta `pages_messaging`, la conexión falla y la ventana le pide volver a intentarlo. Tu app nunca recibe el token de Meta.

## 2. Crear la sesión de conexión (backend)

```bash
curl -X POST https://api.sinapsahq.com/api/v1/connect-sessions \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 5f0c1a2e-conectar-fb-user-42" \
  -d '{
    "allowed_channel_types": ["messenger"],
    "end_user_id": "user_42",
    "display_label": "Conecta tu página de Facebook a TuApp",
    "return_url": "https://tuapp.com/ajustes/messenger"
  }'
```

Los campos son los mismos que en Instagram: `end_user_id` es el id del usuario en tu sistema y `client_metadata` vuelve tal cual en cada página conectada. La sesión dura 60 minutos y sirve para una sola conexión. Puedes ofrecer varios canales en la misma ventana, por ejemplo `["messenger", "instagram"]`.

## 3. Abrir la ventana de conexión (frontend)

```html
<script src="https://app.sinapsahq.com/sdk.js"></script>
<button id="conectar">Conectar Messenger</button>

<script>
  document.getElementById("conectar").addEventListener("click", async () => {
    const { session_token } = await fetch("/api/messenger/connect-session", { method: "POST" }).then((r) => r.json());

    Sinapsa.connect({
      sessionToken: session_token,
      onSuccess: (data) => console.log("Conectada", data.channel_id, data.label),
      onCancel: () => console.log("El usuario cerró la ventana"),
      onError: (err) => console.error(err.message),
    });
  });
</script>
```

En la ventana el usuario toca **Continuar con Messenger**, entra con Facebook y marca las páginas que quiere conectar. Al terminar, `onSuccess` recibe:

```json
{ "type": "messenger", "channel_id": 40, "label": "Messenger Tienda Ana" }
```

**Varias páginas.** Si marca más de una, Sinapsa conecta todas (un `channel_id` por página) y `onSuccess` trae la primera. Para verlas todas usa la sección 4 con su `end_user_id`. Da igual si elige "todas las páginas" o las marca una por una, y si administra muchas (más de 100): se conectan todas las que eligió.

## 4. Consultar las páginas conectadas

```bash
curl "https://api.sinapsahq.com/api/v1/channels?end_user_id=user_42" \
  -H "Authorization: Bearer sk_live_xxx"
```

Cada página viene con `type: "messenger"`, `external_id` (el id de la página en Facebook), `display_name` (`Messenger` y el nombre de la página) y `status`: `connected`, `error` (hay que reconectar) o `disconnected`. `config.page_name` trae el nombre de la página y `config.connected_via` es `facebook_login_for_business`.

El token de la página **no vence**. Deja de servir si el usuario quita el permiso a la app en Facebook, deja de administrar la página o Meta le pide volver a iniciar sesión: entonces los envíos fallan y tiene que reconectar.

## 5. Recibir mensajes (webhook)

```json
{
  "id": "evt_01JF3Q8V7Y2K6N0B5C4D3E2F1G",
  "type": "message.received",
  "workspace_id": 4,
  "occurred_at": "2026-12-20T15:22:10+00:00",
  "data": {
    "channel": { "id": 40, "type": "messenger", "display_name": "Messenger Tienda Ana" },
    "contact": { "id": 905, "name": null, "phone": null, "email": null, "avatar_url": null },
    "conversation": { "id": 412, "external_thread_id": "7712093384451234", "status": "open" },
    "message": {
      "id": 7781,
      "direction": "inbound",
      "type": "text",
      "body": "Hola, ¿tienen stock de la talla M?",
      "media_url": null,
      "created_at": "2026-12-20T15:22:09+00:00"
    }
  }
}
```

Guarda `data.contact.id`: es a quién le respondes. Messenger no da el teléfono. El nombre y la foto (`avatar_url`) los pide Sinapsa a Meta al primer mensaje; si Meta no los entrega llegan en `null`, así que muéstralo como "Cliente de Messenger". `avatar_url` es un enlace de Meta que vence: descárgalo si lo vas a guardar. La firma, los encabezados y los reintentos son iguales que en Instagram: mira la sección 5 de la [guía de Instagram](/docs/integracion-instagram).

**Tipos que puedes recibir** (`data.message.type`)

| `type` | Qué es |
|---|---|
| `text` | Texto, en `body`. |
| `image`, `video`, `audio` | El archivo en `media_url`. Los stickers y los "me gusta" llegan como `image`. |
| `document` | Archivo adjunto, en `media_url`. |
| `text` con `quick_reply_payload` | El contacto tocó un botón de respuesta rápida tuyo (sección 6). El título va en `body` y tu payload en `quick_reply_payload`. |
| `unknown` | Algo que no reconocemos. Muéstralo como "mensaje no soportado". |

Los enlaces de `media_url` son de Facebook y vencen en unos días: si necesitas el archivo, descárgalo al recibirlo.

**Eventos**

| Evento | Cuándo |
|---|---|
| `message.received` | Llega un mensaje nuevo. |
| `message.sent` | Messenger aceptó tu mensaje. |
| `message.failed` | No se pudo enviar. El motivo va en `error_code` y `error_message` (códigos de Meta). |
| `message.reaction` | El contacto reaccionó a un mensaje o quitó su reacción. Mismo formato que en Instagram. |

Messenger no avisa entregas ni lecturas por mensaje, así que no hay `message.delivered` ni `message.read`.

**Solo mensajes entrantes.** Lo que responde la propia página desde la bandeja de Facebook, Meta Business Suite u otra herramienta no te llega como `message.received`. Lo que mandas por Sinapsa te llega como `message.sent`.

**Botones de plantillas de Messenger (postbacks).** Si la página usa botones de menú persistente o de plantillas de Messenger hechos fuera de Sinapsa, esos toques todavía no te llegan. Los botones de respuesta rápida de la sección 6 sí.

## 6. Responder

```bash
curl -X POST https://api.sinapsahq.com/api/v1/messages \
  -H "Authorization: Bearer sk_live_xxx" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: 0c7e-respuesta-7781" \
  -d '{
    "channel_id": 40,
    "to": { "contact_id": 905 },
    "type": "text",
    "text": { "body": "¡Hola! Sí, nos quedan 3 en talla M." }
  }'
```

Respuesta `202`: el mensaje queda en cola y el resultado llega por webhook (`message.sent` o `message.failed`).

**Tipos que acepta Messenger**

| `type` | Cuerpo |
|---|---|
| `text` | `"text": { "body": "..." }` (hasta 2000 caracteres; más largo, Meta lo rechaza con `message.failed`) |
| `image` | `"image": { "link": "https://.../foto.jpg" }` |
| `video` | `"video": { "link": "https://.../video.mp4" }` |
| `audio` | `"audio": { "link": "https://.../nota.mp3" }` |
| `document` | `"document": { "link": "https://.../catalogo.pdf" }` |

Los archivos van por `link` https público (Messenger los descarga, hasta 25 MB). Sin `link` la API responde `422` con `missing_media_link`. Plantillas, ubicación y mensajes `interactive` no existen en Messenger: llegan como `message.failed` con `unsupported_message_type`.

**Respuestas rápidas (botones)**

Un mensaje `text` puede llevar hasta 13 botones, igual que en Instagram:

```json
{
  "channel_id": 40,
  "to": { "contact_id": 905 },
  "type": "text",
  "text": { "body": "¿Qué talla buscas?" },
  "quick_replies": [
    { "title": "S", "payload": "TALLA_S" },
    { "title": "M", "payload": "TALLA_M" }
  ]
}
```

Cada `title` tiene hasta 20 caracteres y cada `payload` hasta 1000. Si no se cumple, `422` con el campo que falla. Los botones desaparecen cuando el contacto toca uno o escribe otra cosa.

**Escribiendo…**

`POST /api/v1/messages/{id}/typing` con el id del último mensaje del contacto le muestra "escribiendo…" unos 20 segundos o hasta que llega tu respuesta. Las respuestas y los errores están en la sección 6 de la [guía de Instagram](/docs/integracion-instagram).

**Reglas de Messenger**

- Solo puedes responder hasta **24 horas** después del último mensaje del contacto. Pasado eso la API responde `422` con `outside_24h_window`. No hay plantillas como en WhatsApp Business.
- No puedes escribirle primero a alguien: la conversación siempre la empieza el cliente.
- Para leer el historial: `GET /api/v1/messages?conversation_id=412` (también filtra por `contact_id`, `direction` y `status`; se pagina con `meta.next_cursor`).

## 7. Errores

| HTTP | `code` | Qué hacer |
|---|---|---|
| 401 | `unauthenticated` | Revisa la clave `sk_live_…`. |
| 403 | `missing_scope` | A la clave le falta un permiso. |
| 403 | `channel_type_not_allowed` | La sesión no incluía `messenger` en `allowed_channel_types`. |
| 422 | `channel_not_found` / `contact_not_found` | El id no existe o es de otra cuenta tuya. |
| 422 | `channel_not_connected` | La página está en `error` o desconectada: que tu usuario la reconecte. |
| 422 | `outside_24h_window` | Espera a que el cliente vuelva a escribir. |
| 422 | `missing_media_link` | Falta el `link` del archivo. |
| 422 | `quick_replies_not_supported` | Los botones solo van con `type: "text"`. |

## 8. Todos los casos

**Al conectar**

| Caso | Qué pasa | Qué hace tu app |
|---|---|---|
| Conecta una página | `onSuccess` con su `channel_id`. | Guarda el `channel_id` con tu usuario. |
| Conecta varias páginas | Un canal por página; `onSuccess` trae la primera. | Lista sus canales con `end_user_id`. |
| Marca páginas sueltas en vez de "todas" | Se conectan las que marcó, aunque Meta no las devuelva en su lista. | Nada. |
| Cierra la ventana de Facebook o cancela | `onCancel`. | Nada; puede volver a tocar Conectar. |
| No marca ninguna página | La ventana dice que no eligió ninguna y deja probar de nuevo. | Esperar. |
| No acepta el permiso de mensajes | La ventana pide aceptar todos los permisos y deja probar de nuevo. | Esperar. |
| Meta no deja suscribir la página (por ejemplo, no la administra) | La ventana muestra el error de Meta y deja probar de nuevo. | Esperar. |
| La sesión venció (60 minutos) o ya se usó | "Este enlace ya no sirve". | Crear una sesión nueva en cada clic. |
| Conecta otra vez la misma página | Mismo `channel_id`, vuelve a `connected` con token nuevo. | Nada. |

**Mensajes**

| Caso | Qué pasa |
|---|---|
| Te escriben | `message.received`. |
| Reaccionan a un mensaje | `message.reaction`. |
| El contacto toca un botón | `message.received` de tipo `text` con `quick_reply_payload`. |
| Respondes dentro de 24 horas | `202` y luego `message.sent` (o `message.failed`). |
| Respondes pasadas 24 horas | `422` con `outside_24h_window`; no se envía. |
| Mandas un tipo que Messenger no acepta (plantilla, ubicación, interactive) | `message.failed` con `unsupported_message_type`. |
| Texto de más de 2000 caracteres | `message.failed` con el código de Meta. |
| El usuario quitó el permiso o ya no administra la página | `message.failed` con el código de Meta (por ejemplo `190`). Pídele que reconecte. |
| Meta rechaza el mensaje (4xx) | `message.failed` al primer intento, sin reintentos. |
| Meta no responde (5xx o red) | Sinapsa reintenta 4 veces en unos 13 minutos; si sigue fallando, `message.failed` con `send_failed`. |
| La página responde desde Facebook o Meta Business Suite | No te llega nada. |
| Repites un `POST` con la misma `Idempotency-Key` | Recibes la respuesta original y no se manda dos veces. |

## 9. Lista para salir a producción

- [ ] Tu webhook verifica la firma y responde en menos de 10 segundos.
- [ ] Guardas `channel_id` y `contact_id`, y usas `Idempotency-Key` en cada envío.
- [ ] Tu app muestra "Reconectar Messenger" cuando la página queda en `error` o los envíos fallan con `190`.
- [ ] Descargas los archivos de `media_url` si los necesitas después.
- [ ] Respondes dentro de las 24 horas.

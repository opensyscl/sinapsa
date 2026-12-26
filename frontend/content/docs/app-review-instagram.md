# Videos de App Review: Instagram

Un video por permiso. Se graban en el panel de Sinapsa (https://app.sinapsahq.com): Conexiones para conectar, Bandeja para los mensajes y la sección **Instagram** (Publicaciones con sus comentarios, Métricas y Publicar). Usar una cuenta de Instagram de prueba que no sea @elephant.

## Permisos de Instagram en la app de Meta (2026-12-20)

Llamadas = llamadas a la API de los últimos 30 días que Meta cuenta para ese permiso. Meta pide al menos una antes de enviarlo a revisión.

| Permiso | Para qué | Llamadas | En el borrador de revisión |
|---|---|---|---|
| `instagram_business_basic` | Perfil y publicaciones | 983 | Sí |
| `instagram_business_manage_messages` | Mensajes directos | 19 | Sí |
| `instagram_business_manage_comments` | Comentarios | 0 | No |
| `instagram_business_manage_insights` | Métricas | 0 | No |
| `instagram_business_content_publish` | Publicar | 0 | No |
| `instagram_basic` | Perfil (vía Facebook) | 6 | Sí |
| `instagram_manage_messages` | Mensajes (vía Facebook) | 30 | Sí |
| `instagram_manage_comments` | Comentarios (vía Facebook) | 4 | Sí |
| `instagram_manage_insights` | Métricas (vía Facebook) | 0 | No |
| `instagram_content_publish` | Publicar (vía Facebook) | 1 | No |
| `pages_show_list` | Listar páginas | 3 | Sí |
| `pages_read_engagement` | Leer la página unida | 28 | Sí |

Sinapsa no usa: `instagram_manage_contents`, `instagram_manage_engagement`, `instagram_manage_events`, `instagram_manage_upcoming_events`, `instagram_shopping_tag_products`, `instagram_branded_content_*`, `instagram_creator_marketplace_*`, Instagram Public Content Access.

El borrador también tiene permisos de WhatsApp Business y Messenger; Meta revisa un envío a la vez.

## Reglas para los cinco videos

- Pantalla completa a 1080p, sin cortes ni música. Entre 1 y 3 minutos.
- Interfaz del navegador y de Instagram en inglés, o subtítulos en inglés que digan qué pasa en cada paso.
- Todos empiezan igual: en la sección Instagram (o en Conexiones), botón "Conectar cuenta", que abre la ventana de conexión de Sinapsa; ahí "Instagram", la ventana de Instagram con la pantalla de permisos a la vista (que se lea el permiso del video) y "Permitir".
- Mostrar el resultado en los dos lados: en el panel y en la app de Instagram (celular espejado o instagram.com).
- Al final, la cuenta conectada. Para volver a grabar, "Desconectar" arriba a la derecha en la sección Instagram y conectar de nuevo.

## 1. instagram_business_basic

1. Inicio común (conectar y aceptar).
2. Instagram › Publicaciones muestra el nombre de la cuenta y sus publicaciones.
3. Abrir una publicación y mostrar que es la misma en Instagram.

Texto para Meta: "Sinapsa connects a business's Instagram account to their own software. We read the username, profile picture and media list to show the connected account and let the business pick posts to manage comments and insights."

## 2. instagram_business_manage_messages

1. Inicio común.
2. Desde otra cuenta, en el celular, mandar un DM a la cuenta conectada.
3. El mensaje aparece en la Bandeja.
4. Responder desde la Bandeja con texto (la Bandeja todavía no manda imágenes).
5. Mostrar en el celular que llegó la respuesta.

Texto para Meta: "Businesses read and reply to Instagram Direct messages from their customers inside their own CRM through Sinapsa. Messages are only sent as replies within the 24-hour window."

## 3. instagram_business_manage_comments

1. Inicio común.
2. Desde otra cuenta, comentar una publicación de la cuenta conectada.
3. En Instagram › Publicaciones, al elegir esa publicación, aparece el comentario.
4. Responderlo en público, después ocultar otro comentario y borrar un tercero.
5. Mostrar en Instagram la respuesta, el comentario oculto y el borrado.

Texto para Meta: "Businesses moderate and answer comments on their own posts from their software: reply publicly, hide or delete comments."

## 4. instagram_business_manage_insights

1. Inicio común.
2. Instagram › Métricas: alcance, vistas, interacciones y seguidores de la cuenta en un rango de fechas.
3. En Instagram › Publicaciones, elegir una publicación y mostrar sus métricas (alcance, vistas, me gusta, comentarios).
4. Comparar con las estadísticas de la misma publicación en la app de Instagram.

Texto para Meta: "Businesses see reach, views, interactions and follower metrics of their own account and posts inside their software, to measure how their content performs."

## 5. instagram_business_content_publish

1. Inicio común.
2. Instagram › Publicar: elegir una foto JPEG, escribir el texto y publicar. La lista de la derecha pasa de "En cola" a "Publicada".
3. Mostrar la publicación nueva en el perfil de Instagram.
4. Repetir con un reel o un carrusel.

Texto para Meta: "Businesses schedule and publish photos, carousels, reels and stories to their own Instagram account from their software."

## Permisos de la vía de Facebook

`instagram_basic`, `instagram_manage_messages`, `instagram_manage_comments`, `instagram_manage_insights` e `instagram_content_publish`, más `pages_show_list` y `pages_read_engagement`: los mismos videos, pero conectando con "Inicio de sesión con Facebook" y mostrando la pantalla de Facebook donde se elige la página unida a la cuenta de Instagram.

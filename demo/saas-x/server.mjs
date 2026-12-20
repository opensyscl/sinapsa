// "Web X": un cliente SaaS de mentira que integra Sinapsa como lo haría uno real.
// Es lo que se publica en playground.sinapsahq.com.
// - El backend (este archivo) guarda la sk_ y habla con la API de Sinapsa.
// - El frontend (index.html) solo recibe el session_token y usa el sdk.js de Sinapsa.
// - Cada visitante es un "usuario de Web X" (id aleatorio en su navegador) = end_user_id en Sinapsa.
//
//   SINAPSA_API_KEY=sk_test_xxx node demo/saas-x/server.mjs   → http://localhost:4010
//   Contra producción: SINAPSA_API_URL=https://api.sinapsahq.com SINAPSA_APP_URL=https://app.sinapsahq.com
import { createServer } from "node:http";
import { readFileSync, existsSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));

// .env opcional junto al server (no se commitea)
const envFile = join(here, ".env");
if (existsSync(envFile)) {
  for (const line of readFileSync(envFile, "utf8").split("\n")) {
    const m = line.match(/^\s*([A-Z_]+)\s*=\s*(.*)\s*$/);
    if (m && !process.env[m[1]]) process.env[m[1]] = m[2];
  }
}

const PORT = Number(process.env.PORT ?? 4010);
const API = process.env.SINAPSA_API_URL ?? "http://localhost:48000";
// De dónde se carga el sdk.js (el frontend de Sinapsa)
const APP = process.env.SINAPSA_APP_URL ?? "http://localhost:3002";
const KEY = process.env.SINAPSA_API_KEY;
if (!KEY) {
  console.error("Falta SINAPSA_API_KEY (sk_test_... o sk_live_...)");
  process.exit(1);
}

// Lo que Web X ofrece a sus usuarios y ya está listo en Sinapsa
const CONNECTABLE = ["google_calendar", "instagram", "whatsapp", "messenger"];

async function sinapsa(method, path, body) {
  const res = await fetch(`${API}/api/v1${path}`, {
    method,
    headers: {
      Authorization: `Bearer ${KEY}`,
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: body ? JSON.stringify(body) : undefined,
  });
  return { status: res.status, data: await res.json().catch(() => ({})) };
}

async function readJson(req) {
  let raw = "";
  for await (const chunk of req) raw += chunk;
  return raw ? JSON.parse(raw) : {};
}

function send(res, status, data) {
  res.writeHead(status, { "Content-Type": "application/json" });
  res.end(JSON.stringify(data));
}

// Cada respuesta lleva la llamada real a Sinapsa, para el panel "Qué pasó por debajo"
function sendCall(res, call, r) {
  send(res, r.status, { ...r.data, _sinapsa: { ...call, status: r.status } });
}

// Usuario de Web X: viene en la cabecera, generado en el navegador
const USER_RE = /^webx-[a-z0-9]{8,32}$/;
function userOf(req) {
  const id = req.headers["x-webx-user"];
  return typeof id === "string" && USER_RE.test(id) ? id : null;
}

// Solo se puede tocar una integración del propio usuario
async function ownIntegration(id, user) {
  const r = await sinapsa("GET", `/integrations/${id}`);
  return r.status === 200 && r.data.end_user_id === user;
}

// Lo mismo para las cuentas de Instagram
async function ownChannel(id, user) {
  const r = await sinapsa("GET", `/channels/${id}`);
  return r.status === 200 && r.data.channel?.end_user_id === user;
}

createServer(async (req, res) => {
  const url = new URL(req.url, `http://localhost:${PORT}`);
  try {
    if (req.method === "GET" && url.pathname === "/") {
      res.writeHead(200, { "Content-Type": "text/html; charset=utf-8" });
      return res.end(
        readFileSync(join(here, "index.html"), "utf8").replaceAll("http://localhost:3002", APP).replaceAll("__SINAPSA_API__", API),
      );
    }

    if (!url.pathname.startsWith("/api/")) return send(res, 404, { error: "not found" });

    const user = userOf(req);
    if (!user) return send(res, 401, { error: { message: "Falta el usuario de Web X" } });

    // 1) El usuario quiere conectar algo → pedimos una Connect Session con la sk_
    if (req.method === "POST" && url.pathname === "/api/connect-session") {
      const { types = [], name } = await readJson(req);
      const allowed = types.filter((t) => CONNECTABLE.includes(t));
      if (!allowed.length) return send(res, 422, { error: { message: "Nada que conectar" } });
      const body = {
        allowed_channel_types: allowed,
        end_user_id: user,
        client_metadata: { name: String(name ?? "").slice(0, 60) },
      };
      const r = await sinapsa("POST", "/connect-sessions", body);
      return sendCall(res, { method: "POST", path: "/api/v1/connect-sessions", body }, r);
    }

    // 2) Integraciones de ESTE usuario
    if (req.method === "GET" && url.pathname === "/api/integrations") {
      const path = `/integrations?end_user_id=${encodeURIComponent(user)}`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 3) Cuentas de Instagram de ESTE usuario
    if (req.method === "GET" && url.pathname === "/api/channels") {
      const path = `/channels?end_user_id=${encodeURIComponent(user)}`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 4) Mensajes de una cuenta: leer y responder
    const mc = url.pathname.match(/^\/api\/channels\/(\d+)\/messages$/);
    if (mc) {
      const id = mc[1];
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });

      if (req.method === "GET") {
        const path = `/messages?channel_id=${id}&limit=100`;
        const r = await sinapsa("GET", path);
        return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
      }
      if (req.method === "POST") {
        const { contact_id, text, kind, buttons } = await readJson(req);
        const to = { contact_id: Number(contact_id) };
        let body;
        const link = String(text ?? "").slice(0, 2000);
        if (kind === "audio") {
          body = { channel_id: Number(id), to, type: "audio", audio: { link } };
        } else if (kind === "image" || kind === "video") {
          body = { channel_id: Number(id), to, type: kind, [kind]: { link } };
        } else if (kind === "document") {
          body = { channel_id: Number(id), to, type: "document", document: { link, filename: link.split("/").pop().split("?")[0] || "archivo" } };
        } else {
          body = { channel_id: Number(id), to, type: "text", text: { body: String(text ?? "").slice(0, 1000) } };
          // Respuestas rápidas: hasta 13 botones de 20 caracteres; el payload lo arma Web X
          const list = Array.isArray(buttons) ? buttons.map((b) => String(b).trim().slice(0, 20)).filter(Boolean).slice(0, 13) : [];
          if (kind === "buttons" && list.length) body.quick_replies = list.map((title, i) => ({ title, payload: `WEBX_${i + 1}` }));
        }
        const r = await sinapsa("POST", "/messages", body);
        return sendCall(res, { method: "POST", path: "/api/v1/messages", body }, r);
      }
    }

    // 4b) "Escribiendo…": se avisa sobre el último mensaje entrante del contacto
    const mt = url.pathname.match(/^\/api\/channels\/(\d+)\/messages\/(\d+)\/typing$/);
    if (mt && req.method === "POST") {
      const [, id, mid] = mt;
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      const m = await sinapsa("GET", `/messages/${mid}`);
      if (m.status !== 200 || String(m.data.channel_id) !== id) return send(res, 404, { error: { message: "No es tuyo" } });
      const r = await sinapsa("POST", `/messages/${mid}/typing`, {});
      return sendCall(res, { method: "POST", path: `/api/v1/messages/${mid}/typing` }, r);
    }

    // 5) Publicaciones de una cuenta (se piden a Instagram por Sinapsa)
    const mm = url.pathname.match(/^\/api\/channels\/(\d+)\/media$/);
    if (mm && req.method === "GET") {
      const id = mm[1];
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      const cursor = url.searchParams.get("cursor");
      const path = `/channels/${id}/media?limit=24${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ""}`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 5a) Métricas de la cuenta y de una publicación
    const mi = url.pathname.match(/^\/api\/channels\/(\d+)\/(?:media\/(\d+)\/)?insights$/);
    if (mi && req.method === "GET") {
      const [, id, mediaId] = mi;
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      const qs = new URLSearchParams();
      for (const k of ["since", "until"]) if (/^\d{4}-\d{2}-\d{2}$/.test(url.searchParams.get(k) ?? "")) qs.set(k, url.searchParams.get(k));
      const path = mediaId ? `/channels/${id}/media/${mediaId}/insights` : `/channels/${id}/insights${qs.size ? `?${qs}` : ""}`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 5c) Reacciones de una cuenta: a mensajes (al instante) y a publicaciones (cada 10 min)
    const rc = url.pathname.match(/^\/api\/channels\/(\d+)\/reactions$/);
    if (rc && req.method === "GET") {
      const id = rc[1];
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      const kind = url.searchParams.get("kind");
      const path = `/reactions?channel_id=${id}&limit=100${kind === "message" || kind === "media" ? `&kind=${kind}` : ""}`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 5d) Menciones de una cuenta
    const mn = url.pathname.match(/^\/api\/channels\/(\d+)\/mentions$/);
    if (mn && req.method === "GET") {
      const id = mn[1];
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      const path = `/mentions?channel_id=${id}&limit=100`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 5e) Publicar en Instagram y ver lo publicado desde Web X
    const pb = url.pathname.match(/^\/api\/channels\/(\d+)\/publications$/);
    if (pb) {
      const id = pb[1];
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      if (req.method === "GET") {
        const path = `/publications?channel_id=${id}&limit=50`;
        const r = await sinapsa("GET", path);
        return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
      }
      if (req.method === "POST") {
        const { type, media, caption } = await readJson(req);
        const body = {
          type: String(type ?? ""),
          media: Array.isArray(media) ? media.slice(0, 10).map((m) => ({ type: String(m?.type ?? ""), url: String(m?.url ?? "") })) : [],
          ...(caption ? { caption: String(caption).slice(0, 2200) } : {}),
          client_reference: `webx-${user}`.slice(0, 255),
        };
        const r = await sinapsa("POST", `/channels/${id}/publications`, body);
        return sendCall(res, { method: "POST", path: `/api/v1/channels/${id}/publications`, body }, r);
      }
    }

    // 5b) Comentarios de una cuenta
    const cc = url.pathname.match(/^\/api\/channels\/(\d+)\/comments$/);
    if (cc && req.method === "GET") {
      const id = cc[1];
      if (!(await ownChannel(id, user))) return send(res, 404, { error: { message: "No es tuya" } });
      const path = `/comments?channel_id=${id}&limit=100`;
      const r = await sinapsa("GET", path);
      return sendCall(res, { method: "GET", path: `/api/v1${path}` }, r);
    }

    // 6) Acciones sobre un comentario: responder, responder por privado, ocultar, borrar
    const ca = url.pathname.match(/^\/api\/comments\/(\d+)(?:\/(reply|private-reply|hide))?$/);
    if (ca) {
      const [, id, action] = ca;
      const own = await sinapsa("GET", `/comments/${id}`);
      if (own.status !== 200 || !(await ownChannel(own.data.channel_id, user))) return send(res, 404, { error: { message: "No es tuyo" } });

      let call;
      if (!action && req.method === "DELETE") call = { method: "DELETE", path: `/comments/${id}` };
      else if (action === "hide" && req.method === "POST") {
        const { hidden } = await readJson(req);
        call = { method: "POST", path: `/comments/${id}/hide`, body: { hidden: !!hidden } };
      } else if (action && req.method === "POST") {
        const { text } = await readJson(req);
        call = { method: "POST", path: `/comments/${id}/${action}`, body: { text: String(text ?? "").slice(0, 2200) } };
      }
      if (call) {
        const r = await sinapsa(call.method, call.path, call.body);
        return sendCall(res, { ...call, path: `/api/v1${call.path}` }, r);
      }
    }

    const m = url.pathname.match(/^\/api\/integrations\/(\d+)(?:\/(availability|events)(?:\/([\w-]+))?)?$/);
    if (m) {
      const [, id, action, eventId] = m;
      if (!(await ownIntegration(id, user))) return send(res, 404, { error: { message: "No es tuya" } });

      let call;
      if (!action && req.method === "DELETE") call = { method: "DELETE", path: `/integrations/${id}` };
      else if (action === "availability" && req.method === "GET")
        call = { method: "GET", path: `/integrations/${id}/calendar/availability?${url.searchParams}` };
      else if (action === "events" && !eventId && req.method === "GET")
        call = { method: "GET", path: `/integrations/${id}/calendar/events?${url.searchParams}` };
      else if (action === "events" && !eventId && req.method === "POST")
        call = { method: "POST", path: `/integrations/${id}/calendar/events`, body: await readJson(req) };
      else if (action === "events" && eventId && req.method === "DELETE")
        call = { method: "DELETE", path: `/integrations/${id}/calendar/events/${eventId}` };

      if (call) {
        const r = await sinapsa(call.method, call.path, call.body);
        return sendCall(res, { ...call, path: `/api/v1${call.path}` }, r);
      }
    }

    send(res, 404, { error: "not found" });
  } catch (e) {
    send(res, 500, { error: { message: String(e) } });
  }
}).listen(PORT, () => console.log(`Web X en http://localhost:${PORT} → Sinapsa ${API}`));

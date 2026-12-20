"use client";

import { useEffect, useState, useRef, Suspense } from "react";
import { useSearchParams } from "next/navigation";
import { CONNECT_CHANNEL, notifyAndClose, type ConnectResult } from "./notify";
import { Actions, Btn, ConnectModal, Note, ProviderIcon, Spinner, type Provider } from "./ConnectModal";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:48000";

type SessionInfo = {
  app?: { name: string | null };
  session: {
    id: number;
    workspace_id: number;
    allowed_channel_types: string[];
    display_label: string | null;
    return_url: string | null;
    status: string;
    expires_at: string;
  };
  meta: {
    app_id: string;
    graph_version: string;
    wa_embedded_signup_config_id: string;
    ig_embedded_signup_config_id: string | null;
    messenger_config_id?: string | null;
  };
  google: {
    enabled: boolean;
  };
  instagram_login?: {
    enabled: boolean;
  };
};

// Tipos de Meta que se conectan con el popup de Facebook (FB.login con config_id)
type MetaKind = "whatsapp" | "instagram" | "messenger";

// Tiempo para que se vea el "conectado" antes de cerrar la ventana
const CLOSE_DELAY = 1400;

// "Instagram @tienda" → "@tienda"
const accountFromLabel = (label: unknown) => {
  if (typeof label !== "string" || !label) return "Tu cuenta";
  return label.match(/@\S+/)?.[0] ?? label;
};

const metaConfigId = (info: SessionInfo, kind: MetaKind) =>
  ({
    instagram: info.meta.ig_embedded_signup_config_id,
    whatsapp: info.meta.wa_embedded_signup_config_id,
    messenger: info.meta.messenger_config_id ?? null,
  })[kind];

declare global {
  interface Window {
    FB?: {
      init: (cfg: { appId: string; version: string; xfbml?: boolean }) => void;
      login: (
        cb: (response: {
          authResponse?: { code?: string; accessToken?: string };
          status?: string;
        }) => void,
        opts: { config_id: string; response_type?: string; override_default_response_type?: boolean; extras?: Record<string, unknown> },
      ) => void;
    };
    fbAsyncInit?: () => void;
  }
}

function ConnectInner() {
  const params = useSearchParams();
  const token = params.get("token");
  const [info, setInfo] = useState<SessionInfo | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [step, setStep] = useState<"idle" | "popping" | "exchanging" | "redirecting" | "done">("idle");
  const [provider, setProvider] = useState<Provider | null>(null);
  const [account, setAccount] = useState<string | null>(null);
  const fbReady = useRef(false);
  // Lo que la ventana de WhatsApp Business de Meta avisa por postMessage al terminar:
  // el número y la cuenta elegidos (FINISH), solo la cuenta (FINISH_ONLY_WABA), o en qué paso se canceló o falló.
  const waSession = useRef<{ event: string; phone_number_id?: string; waba_id?: string; error?: string } | null>(null);

  useEffect(() => {
    const onMessage = (e: MessageEvent) => {
      if (!/^https:\/\/([a-z0-9-]+\.)*facebook\.com$/.test(e.origin)) return;
      let msg: { type?: string; event?: string; data?: Record<string, string> };
      try {
        msg = typeof e.data === "string" ? JSON.parse(e.data) : e.data;
      } catch {
        return;
      }
      if (msg?.type !== "WA_EMBEDDED_SIGNUP") return;
      waSession.current = {
        event: msg.event ?? "",
        phone_number_id: msg.data?.phone_number_id,
        waba_id: msg.data?.waba_id,
        error: msg.data?.error_message,
      };
    };
    window.addEventListener("message", onMessage);
    return () => window.removeEventListener("message", onMessage);
  }, []);

  useEffect(() => {
    if (!token) {
      setError("Falta el token de sesión.");
      setLoading(false);
      return;
    }
    fetch(`${API_URL}/api/v1/connect-sessions/${token}/info`, {
      headers: { Accept: "application/json" },
    })
      .then(async (r) => {
        if (!r.ok) {
          const e = await r.json().catch(() => ({}));
          throw new Error(e?.error?.message ?? "Sesión inválida o expirada.");
        }
        return r.json() as Promise<SessionInfo>;
      })
      .then((d) => setInfo(d))
      .catch((e) => setError(e.message))
      .finally(() => setLoading(false));
  }, [token]);

  // Resultado del popup de Google (lo publica /connect/done)
  useEffect(() => {
    if (!info) return;
    const channel = new BroadcastChannel(CONNECT_CHANNEL);
    channel.onmessage = (e: MessageEvent<ConnectResult | { type: "sinapsa:ack" }>) => {
      if (e.data?.type === "sinapsa:ack") return;
      channel.postMessage({ type: "sinapsa:ack" });
      const result = e.data;
      if (result.type === "sinapsa:connected") {
        setAccount(accountFromLabel((result.data as { label?: string; email?: string })?.label ?? (result.data as { email?: string })?.email));
        setStep("done");
        setTimeout(() => notifyAndClose(result, info.session.return_url), CLOSE_DELAY);
        return;
      }
      setStep("idle");
      if (result.type === "sinapsa:error") {
        setError((result.data as { message?: string })?.message ?? "No se pudo conectar la cuenta.");
      }
    };
    return () => channel.close();
  }, [info]);

  // Carga el FB SDK perezosamente cuando tengamos info y el flujo esté armado
  useEffect(() => {
    if (!info?.meta?.app_id) return;
    if (fbReady.current) return;
    if (document.getElementById("fb-jssdk")) return;

    window.fbAsyncInit = () => {
      window.FB?.init({
        appId: info.meta.app_id,
        version: info.meta.graph_version,
        xfbml: false,
      });
      fbReady.current = true;
    };

    const script = document.createElement("script");
    script.id = "fb-jssdk";
    script.async = true;
    script.defer = true;
    script.crossOrigin = "anonymous";
    script.src = "https://connect.facebook.net/en_US/sdk.js";
    document.body.appendChild(script);
  }, [info]);

  const launchEmbeddedSignup = (kind: MetaKind) => {
    const configId = info && metaConfigId(info, kind);
    if (!info || !window.FB || !configId) {
      setError("No se pudo abrir la ventana de Meta. Recarga la página e inténtalo de nuevo.");
      return;
    }
    setProvider(({ instagram: "facebook", whatsapp: "whatsapp", messenger: "messenger" } as const)[kind]);
    setStep("popping");

    if (kind === "instagram" || kind === "messenger") {
      // Inicio de sesión con Facebook para empresas con token de usuario. Pedimos el token
      // (no un code): el code del JS SDK falla en el exchange por redirect_uri. El backend
      // lo valida con debug_token, lo alarga y saca de las páginas compartidas el Instagram
      // o, en Messenger, las páginas mismas.
      window.FB.login(
        (response) => {
          const accessToken = response?.authResponse?.accessToken;
          if (!accessToken) {
            setStep("idle");
            notifyAndClose({ type: "sinapsa:cancelled" }, info.session.return_url);
            return;
          }
          completeConnect({ channel_type: kind, access_token: accessToken });
        },
        { config_id: configId },
      );
      return;
    }

    waSession.current = null;
    window.FB.login(
      (response) => {
        const code = response?.authResponse?.code;
        if (!code) {
          setStep("idle");
          notifyAndClose({ type: "sinapsa:cancelled" }, info.session.return_url);
          return;
        }
        // El aviso de Meta con el número suele llegar antes que este callback, pero no
        // siempre: lo esperamos hasta 5 s.
        void (async () => {
          for (let i = 0; i < 25 && !waSession.current?.phone_number_id; i++) {
            await new Promise((r) => setTimeout(r, 200));
          }
          const wa = waSession.current;
          if (!wa?.phone_number_id || !wa.waba_id) {
            setStep("idle");
            setError(
              wa?.event === "FINISH_ONLY_WABA"
                ? "Falta agregar un número de teléfono a la cuenta de WhatsApp Business. Vuelve a intentarlo y elige o agrega un número."
                : wa?.error ?? "Meta no nos dijo qué número elegiste. Vuelve a intentarlo.",
            );
            return;
          }
          completeConnect({
            channel_type: "whatsapp",
            code,
            phone_number_id: wa.phone_number_id,
            waba_id: wa.waba_id,
          });
        })();
      },
      {
        config_id: configId,
        response_type: "code",
        override_default_response_type: true,
        extras: { sessionInfoVersion: 3 },
      },
    );
  };

  // Google: el consentimiento va en un popup propio. Google manda COOP y, si navegáramos
  // este mismo popup, al volver perderíamos window.opener (la app del cliente SaaS).
  // /connect/done nos devuelve el resultado por BroadcastChannel.
  const launchGoogle = async () => {
    if (!token || !info) return;
    setProvider("google");
    setStep("redirecting");
    // Abrir en el mismo click para que el navegador no bloquee el popup
    const popup = window.open("", "sinapsa-google", "width=520,height=680");
    try {
      const r = await fetch(
        `${API_URL}/api/v1/connect-sessions/${token}/google/authorize?type=google_calendar`,
        { headers: { Accept: "application/json" } },
      );
      const data = await r.json();
      if (!r.ok) {
        throw new Error(data?.error?.message ?? "No se pudo iniciar la conexión con Google.");
      }
      if (popup) {
        popup.location.href = data.url;
      } else {
        // Popup bloqueado: seguimos en esta ventana; /connect/done usará return_url
        window.location.assign(data.url);
      }
    } catch (e) {
      popup?.close();
      setStep("idle");
      setError(e instanceof Error ? e.message : "Error iniciando Google");
    }
  };

  // Instagram con su propio login (sin página de Facebook): mismo patrón que Google,
  // popup propio → /api/oauth/instagram/callback → /connect/done por BroadcastChannel.
  const launchInstagramLogin = async () => {
    if (!token || !info) return;
    setProvider("instagram");
    setStep("redirecting");
    const popup = window.open("", "sinapsa-instagram", "width=520,height=720");
    try {
      const r = await fetch(`${API_URL}/api/v1/connect-sessions/${token}/instagram/authorize`, {
        headers: { Accept: "application/json" },
      });
      const data = await r.json();
      if (!r.ok) {
        throw new Error(data?.error?.message ?? "No se pudo iniciar la conexión con Instagram.");
      }
      if (popup) {
        popup.location.href = data.url;
      } else {
        window.location.assign(data.url);
      }
    } catch (e) {
      popup?.close();
      setStep("idle");
      setError(e instanceof Error ? e.message : "Error iniciando Instagram");
    }
  };

  const completeConnect = async (body: {
    channel_type: MetaKind;
    code?: string;
    access_token?: string;
    phone_number_id?: string;
    waba_id?: string;
  }) => {
    if (!info || !token) return;
    setStep("exchanging");

    try {
      const r = await fetch(
        `${API_URL}/api/v1/connect-sessions/${token}/complete`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json", Accept: "application/json" },
          body: JSON.stringify(body),
        },
      );
      const data = await r.json();
      if (!r.ok) {
        throw new Error(data?.error?.message ?? "No se pudo completar la conexión.");
      }
      setAccount(accountFromLabel(data.channel.display_name));
      setStep("done");
      setTimeout(
        () =>
          notifyAndClose(
            // Mismo contrato que el flujo de Instagram/Google: type, channel_id y label
            {
              type: "sinapsa:connected",
              data: { ...data.channel, channel_id: data.channel.id, label: data.channel.display_name },
            },
            info.session.return_url,
          ),
        CLOSE_DELAY,
      );
    } catch (e) {
      setStep("idle");
      // Se queda abierta con el error para poder reintentar; Cancelar avisa a la app
      setError(e instanceof Error ? e.message : "No se pudo completar la conexión.");
    }
  };

  if (loading) return <Spinner />;

  const appName = info?.app?.name ?? null;
  const app = appName ?? "La app";

  // Enlace vencido, usado o sin token: no hay sesión con la que seguir
  if (!info) {
    return (
      <ConnectModal
        appName={appName}
        right={null}
        wire="broken"
        tone="muted"
        stateKey="invalid"
        title="Este enlace ya no sirve"
        text={error ?? "El enlace venció o ya se usó. Vuelve a la app y toca Conectar otra vez."}
      >
        <Actions>
          <Btn variant="primary" onClick={() => window.close()}>
            Cerrar ventana
          </Btn>
        </Actions>
      </ConnectModal>
    );
  }

  const returnUrl = info.session.return_url;
  const cancel = () => notifyAndClose({ type: "sinapsa:cancelled" }, returnUrl);

  const allowed = info.session.allowed_channel_types;
  const metaKinds = (["whatsapp", "instagram", "messenger"] as const).filter((k) => allowed.includes(k));
  const metaReady = (kind: MetaKind) => !!info.meta.app_id && !!metaConfigId(info, kind);
  const wantsGoogle = allowed.includes("google_calendar");
  const igLogin = metaKinds.includes("instagram") && !!info.instagram_login?.enabled;

  // Formas de conectar, en orden: la primera es el botón principal
  const options: { provider: Provider; label: string; onClick: () => void; ready: boolean }[] = [];
  if (igLogin) options.push({ provider: "instagram", label: "Continuar con Instagram", onClick: launchInstagramLogin, ready: true });
  for (const kind of metaKinds) {
    const onClick = () => launchEmbeddedSignup(kind);
    const ready = metaReady(kind);
    options.push(
      kind === "instagram"
        ? { provider: "facebook", label: igLogin ? "Continuar con Facebook" : "Continuar con Instagram", onClick, ready }
        : kind === "messenger"
          ? { provider: "messenger", label: "Continuar con Messenger", onClick, ready }
          : { provider: "whatsapp", label: "Continuar con WhatsApp Business", onClick, ready },
    );
  }
  if (wantsGoogle) options.push({ provider: "google", label: "Continuar con Google", onClick: launchGoogle, ready: info.google.enabled });

  const main: Provider = options[0]?.provider === "facebook" ? "instagram" : (options[0]?.provider ?? "instagram");
  const what: Record<Provider, { name: string; can: string }> = {
    instagram: { name: "Instagram", can: `${app} va a poder leer y responder tus mensajes directos. Nunca ve tu contraseña ni publica por ti.` },
    facebook: { name: "Instagram", can: `Elige la página que tiene tu Instagram unido. ${app} va a poder leer y responder sus mensajes.` },
    messenger: { name: "Messenger", can: `Elige tu página de Facebook. ${app} va a poder leer y responder sus mensajes de Messenger.` },
    whatsapp: { name: "WhatsApp Business", can: `${app} va a poder enviar y recibir mensajes con tu número de WhatsApp Business.` },
    google: { name: "Google Calendar", can: `${app} va a poder ver tu disponibilidad y gestionar eventos de tu calendario.` },
  };
  const active = provider ?? main;

  if (step === "done") {
    return (
      <ConnectModal
        appName={appName}
        right={{ account: account ?? "" }}
        wire="solid"
        tone="ok"
        stateKey="done"
        title={`${account ?? "Tu cuenta"} está conectada`}
        text={`Ya llega todo a ${app}. Puedes desconectarla cuando quieras.`}
      >
        <Actions>
          <Btn variant="primary" disabled>
            <Spinner />
            Volviendo a {app}
          </Btn>
        </Actions>
      </ConnectModal>
    );
  }

  if (error) {
    return (
      <ConnectModal
        appName={appName}
        right={{ provider: active }}
        wire="broken"
        tone="bad"
        stateKey={`error-${error}`}
        onClose={cancel}
        title="No pudimos conectar tu cuenta"
        text={error}
      >
        <Actions>
          <Btn variant="primary" onClick={() => setError(null)}>
            Probar de nuevo
          </Btn>
          <Btn variant="quiet" onClick={cancel}>
            Cancelar
          </Btn>
        </Actions>
      </ConnectModal>
    );
  }

  if (step !== "idle") {
    const name = active === "facebook" ? "Facebook" : what[active].name;
    return (
      <ConnectModal
        appName={appName}
        right={{ provider: active }}
        wire="fast"
        tone={active}
        stateKey="waiting"
        onClose={cancel}
        title={step === "exchanging" ? "Conectando tu cuenta" : `Sigue en ${name}`}
        text={
          step === "exchanging"
            ? "Un momento, estamos terminando."
            : "Entra con tu cuenta y acepta. Esta ventana se actualiza sola cuando termines."
        }
      >
        <Actions>
          <Btn variant="secondary" disabled>
            <Spinner />
            {step === "exchanging" ? "Conectando" : `Esperando a ${name}`}
          </Btn>
          <Btn variant="quiet" onClick={() => setStep("idle")}>
            Usar otra forma
          </Btn>
        </Actions>
      </ConnectModal>
    );
  }

  const notReady = options.filter((o) => !o.ready);

  return (
    <ConnectModal
      appName={appName}
      right={{ provider: main }}
      wire="idle"
      tone={main}
      stateKey="ask"
      onClose={cancel}
      title={info.session.display_label ?? `Conecta tu ${what[main].name}`}
      text={what[main].can}
    >
      <Actions>
        {options.map((o, i) => (
          <Btn key={o.provider} variant={i === 0 ? "primary" : "secondary"} disabled={!o.ready} onClick={o.onClick}>
            <ProviderIcon provider={o.provider} />
            {o.label}
          </Btn>
        ))}
        <Btn variant="quiet" onClick={cancel}>
          Ahora no
        </Btn>
      </Actions>
      {notReady.length > 0 && (
        <Note>
          Falta configurar {notReady.map((o) => o.label.replace("Continuar con ", "")).join(" y ")} en el servidor de
          Sinapsa, por eso ese botón está apagado.
        </Note>
      )}
    </ConnectModal>
  );
}

export default function ConnectPage() {
  return (
    <Suspense fallback={<Spinner />}>
      <ConnectInner />
    </Suspense>
  );
}

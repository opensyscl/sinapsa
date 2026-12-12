"use client";

import { useEffect, useState, useRef, Suspense } from "react";
import { useSearchParams } from "next/navigation";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  CheckmarkCircle01Icon,
  AlertCircleIcon,
  WhatsappIcon,
  InstagramIcon,
  GoogleIcon,
  Loading03Icon,
} from "@hugeicons/core-free-icons";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { Badge } from "@/components/ui/Badge";
import { CONNECT_CHANNEL, notifyAndClose, type ConnectResult } from "./notify";

const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:48000";

type SessionInfo = {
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
  };
  google: {
    enabled: boolean;
  };
  instagram_login?: {
    enabled: boolean;
  };
};

const META_TYPES = ["whatsapp", "instagram", "messenger"];

// Tipos de Meta que ya se conectan por botón (Messenger llega después)
type MetaKind = "whatsapp" | "instagram";
const META_LABEL: Record<MetaKind, string> = { whatsapp: "WhatsApp", instagram: "Instagram" };

const metaConfigId = (info: SessionInfo, kind: MetaKind) =>
  kind === "instagram" ? info.meta.ig_embedded_signup_config_id : info.meta.wa_embedded_signup_config_id;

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
  const fbReady = useRef(false);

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
      if (e.data.type === "sinapsa:connected") setStep("done");
      else setStep("idle");
      if (e.data.type === "sinapsa:error") {
        setError((e.data.data as { message?: string })?.message ?? "No se pudo conectar la cuenta.");
      }
      if (e.data.type !== "sinapsa:error") {
        notifyAndClose(e.data, info.session.return_url);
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
      setError("FB SDK no disponible.");
      return;
    }
    setStep("popping");

    if (kind === "instagram") {
      // Inicio de sesión con Facebook para empresas con token de usuario. Pedimos el token
      // (no un code): el code del JS SDK falla en el exchange por redirect_uri. El backend
      // lo valida con debug_token, lo alarga y saca el Instagram de las páginas compartidas.
      window.FB.login(
        (response) => {
          const accessToken = response?.authResponse?.accessToken;
          if (!accessToken) {
            setStep("idle");
            notifyAndClose({ type: "sinapsa:cancelled" }, info.session.return_url);
            return;
          }
          completeConnect({ channel_type: "instagram", access_token: accessToken });
        },
        { config_id: configId },
      );
      return;
    }

    window.FB.login(
      (response) => {
        if (!response?.authResponse?.code) {
          setStep("idle");
          notifyAndClose({ type: "sinapsa:cancelled" }, info.session.return_url);
          return;
        }

        // Meta también pasa phone_number_id y waba_id como sessionStorage
        // o mediante el param `extras.sessionInfoVersion: 3`. En implementaciones
        // reales se reciben via window.message del popup ES. Para la primera
        // versión asumimos que el FB SDK los inyecta en authResponse.
        const phoneNumberId = (response.authResponse as { phone_number_id?: string })?.phone_number_id ?? "";
        const wabaId = (response.authResponse as { waba_id?: string })?.waba_id ?? "";

        completeConnect({
          channel_type: "whatsapp",
          code: response.authResponse.code,
          phone_number_id: phoneNumberId,
          waba_id: wabaId,
        });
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
      setStep("done");
      notifyAndClose(
        // Mismo contrato que el flujo de Instagram/Google: type, channel_id y label
        {
          type: "sinapsa:connected",
          data: { ...data.channel, channel_id: data.channel.id, label: data.channel.display_name },
        },
        info.session.return_url,
      );
    } catch (e) {
      setStep("idle");
      const msg = e instanceof Error ? e.message : "Error completando";
      setError(msg);
      notifyAndClose({ type: "sinapsa:error", data: { message: msg } }, info.session.return_url);
    }
  };

  if (loading) {
    return (
      <Card className="w-full max-w-md p-8 text-center">
        <HugeiconsIcon icon={Loading03Icon} size={28} className="mx-auto animate-spin text-muted-foreground" />
        <p className="mt-4 text-sm text-muted-foreground">Validando sesión…</p>
      </Card>
    );
  }

  if (error || !info) {
    return (
      <Card className="w-full max-w-md p-8 text-center">
        <HugeiconsIcon icon={AlertCircleIcon} size={32} className="mx-auto text-destructive" />
        <h1 className="mt-4 text-lg font-semibold">Sesión no válida</h1>
        <p className="mt-2 text-sm text-muted-foreground">
          {error ?? "El enlace ha expirado o ya fue usado."}
        </p>
        <Button className="mt-6" variant="outline" onClick={() => window.close()}>
          Cerrar ventana
        </Button>
      </Card>
    );
  }

  if (step === "done") {
    return (
      <Card className="w-full max-w-md p-8 text-center">
        <HugeiconsIcon icon={CheckmarkCircle01Icon} size={32} className="mx-auto text-positive" />
        <h1 className="mt-4 text-lg font-semibold">Canal conectado</h1>
        <p className="mt-2 text-sm text-muted-foreground">
          Volviendo a la app…
        </p>
      </Card>
    );
  }

  const allowed = info.session.allowed_channel_types;
  const metaKinds = (["whatsapp", "instagram"] as const).filter((k) => allowed.includes(k));
  const metaReady = (kind: MetaKind) => !!info.meta.app_id && !!metaConfigId(info, kind);
  const wantsMeta = allowed.some((t) => META_TYPES.includes(t));
  const wantsGoogle = allowed.includes("google_calendar");
  const onlyGoogle = wantsGoogle && !wantsMeta;
  const onlyInstagram = metaKinds.length === 1 && metaKinds[0] === "instagram" && !wantsGoogle;
  const heroIcon = onlyGoogle ? GoogleIcon : onlyInstagram ? InstagramIcon : WhatsappIcon;
  const igLogin = metaKinds.includes("instagram") && !!info.instagram_login?.enabled;

  return (
    <Card className="w-full max-w-md p-8">
      <div className="flex flex-col items-center gap-3 text-center">
        <div
          className={
            onlyGoogle
              ? "flex h-14 w-14 items-center justify-center rounded-2xl bg-muted"
              : "flex h-14 w-14 items-center justify-center rounded-2xl bg-positive/10"
          }
        >
          <HugeiconsIcon
            icon={heroIcon}
            size={26}
            className={onlyGoogle ? "text-foreground" : "text-positive"}
          />
        </div>
        <h1 className="text-xl font-semibold tracking-tight">
          {info.session.display_label ??
            (onlyGoogle
              ? "Conecta tu Google Calendar"
              : onlyInstagram
                ? "Conecta tu Instagram"
                : "Conecta tu WhatsApp Business")}
        </h1>
        <p className="text-sm text-muted-foreground">
          {onlyGoogle
            ? "Pulsa continuar para autorizar el acceso vía Google. Solo pediremos permiso para ver tu disponibilidad y gestionar eventos."
            : "Pulsa continuar para autorizar el acceso vía Meta. La conexión queda vinculada a tu cuenta. No compartiremos credenciales."}
        </p>
        <div className="flex flex-wrap justify-center gap-1.5 pt-1">
          {info.session.allowed_channel_types.map((t) => (
            <Badge key={t} tone="outline">
              {t}
            </Badge>
          ))}
        </div>
      </div>

      {metaKinds.some((k) => !metaReady(k)) && (
        <div className="mt-6 rounded-2xl border border-warning/30 bg-warning/5 p-3 text-xs text-warning">
          <strong>Modo dev:</strong> el backend no tiene <code>META_APP_ID</code> o el{" "}
          <code>config_id</code> de {metaKinds.filter((k) => !metaReady(k)).map((k) => META_LABEL[k]).join(" y ")}{" "}
          configurado. El popup oficial de Meta no funcionará hasta que configures las
          variables de entorno en el servidor.
        </div>
      )}

      {wantsGoogle && !info.google.enabled && (
        <div className="mt-6 rounded-2xl border border-warning/30 bg-warning/5 p-3 text-xs text-warning">
          <strong>Modo dev:</strong> el backend no tiene <code>GOOGLE_CLIENT_ID</code> /{" "}
          <code>GOOGLE_CLIENT_SECRET</code> configurados.
        </div>
      )}

      <div className="mt-6 flex flex-col gap-2">
        {igLogin && (
          <Button
            onClick={launchInstagramLogin}
            disabled={step !== "idle"}
            variant="primary"
            className="w-full"
          >
            <HugeiconsIcon icon={InstagramIcon} size={16} />
            {step === "redirecting" ? "Abriendo Instagram…" : "Continuar con Instagram"}
          </Button>
        )}
        {metaKinds.map((kind, i) => (
          <Button
            key={kind}
            onClick={() => launchEmbeddedSignup(kind)}
            disabled={!metaReady(kind) || step !== "idle"}
            variant={i === 0 && !igLogin ? "primary" : "outline"}
            className="w-full"
          >
            {step === "popping" && "Esperando ventana de Meta…"}
            {step === "exchanging" && "Conectando…"}
            {step !== "popping" &&
              step !== "exchanging" &&
              (kind === "instagram" && igLogin
                ? "Continuar con Facebook"
                : metaKinds.length > 1
                  ? `Continuar con ${META_LABEL[kind]}`
                  : "Continuar con Meta")}
          </Button>
        ))}
        {wantsGoogle && (
          <Button
            onClick={launchGoogle}
            disabled={!info.google.enabled || step !== "idle"}
            variant={wantsMeta ? "outline" : "primary"}
            className="w-full"
          >
            <HugeiconsIcon icon={GoogleIcon} size={16} />
            {step === "redirecting" ? "Abriendo Google…" : "Continuar con Google"}
          </Button>
        )}
        <Button
          variant="ghost"
          className="w-full"
          onClick={() => notifyAndClose({ type: "sinapsa:cancelled" }, info.session.return_url)}
        >
          Cancelar
        </Button>
      </div>

      <p className="mt-6 text-center text-xs text-muted-foreground">
        Powered by Sinapsa
      </p>
    </Card>
  );
}

export default function ConnectPage() {
  return (
    <main className="flex min-h-screen items-center justify-center bg-muted/30 px-4 py-10">
      <Suspense fallback={null}>
        <ConnectInner />
      </Suspense>
    </main>
  );
}

"use client";

import { useEffect, useState, Suspense } from "react";
import { useSearchParams } from "next/navigation";
import { CONNECT_CHANNEL, notifyAndClose, type ConnectResult } from "../notify";
import { Actions, Btn, ConnectModal, Spinner, type Provider } from "../ConnectModal";

/**
 * Aterrizaje de los callbacks OAuth de Google e Instagram (`/api/oauth/{google|instagram}/callback`).
 * Le pasamos el resultado a /connect por BroadcastChannel y cerramos. Si nadie
 * responde (popup bloqueado), avisamos directo al opener o vamos a return_url.
 */
function DoneInner() {
  const params = useSearchParams();
  const status = params.get("status") ?? "error";
  const message = params.get("message");
  const [closing, setClosing] = useState(true);

  useEffect(() => {
    const result: ConnectResult =
      status === "connected"
        ? {
            type: "sinapsa:connected",
            data: {
              type: params.get("type"),
              integration_id: params.get("integration_id") ? Number(params.get("integration_id")) : undefined,
              channel_id: params.get("channel_id") ? Number(params.get("channel_id")) : undefined,
              email: params.get("email"),
              label: params.get("label"),
            },
          }
        : status === "cancelled"
          ? { type: "sinapsa:cancelled" }
          : { type: "sinapsa:error", data: { message } };

    // Popup de Google: /connect sigue abierto y es quien habla con la app del cliente.
    // No podemos fiarnos de window.opener ni window.name (Google manda COOP y los borra),
    // así que publicamos el resultado y esperamos el ack de /connect.
    const channel = new BroadcastChannel(CONNECT_CHANNEL);
    let acked = false;
    channel.onmessage = (e: MessageEvent<{ type?: string }>) => {
      if (e.data?.type === "sinapsa:ack") {
        acked = true;
        window.close();
      }
    };
    channel.postMessage(result);

    // Sin /connect escuchando (popup bloqueado, mismo tab): avisamos nosotros
    const fallback = setTimeout(() => {
      if (acked) return;
      notifyAndClose(result, params.get("return_url"));
      setClosing(false);
    }, 600);

    return () => {
      clearTimeout(fallback);
      channel.close();
    };
  }, [params, status, message]);

  const ok = status === "connected";
  const cancelled = status === "cancelled";
  const provider: Provider = params.get("type")?.startsWith("google") ? "google" : "instagram";
  const label = params.get("label") ?? params.get("email");
  const account = label?.match(/@\S+/)?.[0] ?? label ?? "Tu cuenta";

  return (
    <ConnectModal
      appName={null}
      right={ok ? { account } : { provider }}
      wire={ok ? "solid" : cancelled ? "idle" : "broken"}
      tone={ok ? "ok" : cancelled ? "muted" : "bad"}
      stateKey={status}
      title={ok ? `${account} está conectada` : cancelled ? "Conexión cancelada" : "No pudimos conectar tu cuenta"}
      text={ok ? "Ya puedes volver a la app." : cancelled ? "No se autorizó el acceso." : (message ?? "Inténtalo de nuevo.")}
    >
      <Actions>
        {closing ? (
          <Btn variant="secondary" disabled>
            <Spinner />
            Cerrando
          </Btn>
        ) : (
          <Btn variant="primary" onClick={() => window.close()}>
            Cerrar ventana
          </Btn>
        )}
      </Actions>
    </ConnectModal>
  );
}

export default function ConnectDonePage() {
  return (
    <Suspense fallback={<Spinner />}>
      <DoneInner />
    </Suspense>
  );
}

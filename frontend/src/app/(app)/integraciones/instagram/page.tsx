"use client";

import Link from "next/link";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  ArrowLeft01Icon,
  BubbleChatIcon,
  Clock01Icon,
  InstagramIcon,
  WebhookIcon,
} from "@hugeicons/core-free-icons";
import { Page, Section } from "@/components/app/Page";
import { Button } from "@/components/ui/Button";
import { useChannels } from "@/lib/queries/channels";
import { useConnectHosted } from "@/lib/queries/integrations";

const BENEFITS = [
  {
    icon: BubbleChatIcon,
    title: "Mensajes directos",
    text: "Los DMs de tu cuenta llegan a la Bandeja de Sinapsa y los respondes desde ahí.",
  },
  {
    icon: Clock01Icon,
    title: "Ventana de respuesta",
    text: "Tienes 24 horas desde el último mensaje del cliente para contestarle.",
  },
  {
    icon: WebhookIcon,
    title: "API y webhooks",
    text: "Recibe cada mensaje en tu sistema y responde por API para automatizar conversaciones.",
  },
];

export default function InstagramIntegrationPage() {
  const connect = useConnectHosted("instagram");
  const channels = useChannels();
  const connected = (channels.data ?? []).filter((c) => c.type === "instagram");

  return (
    <Page className="max-w-3xl">
      <div className="space-y-5">
        <Link
          href="/integraciones"
          className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
        >
          <HugeiconsIcon icon={ArrowLeft01Icon} size={16} />
          Integraciones
        </Link>

        <div className="flex items-center gap-3">
          <div className="flex size-11 items-center justify-center rounded-[12px] bg-accent">
            <HugeiconsIcon icon={InstagramIcon} size={24} />
          </div>
          <h1 className="text-[22px] font-semibold leading-tight tracking-tight">Instagram</h1>
        </div>
      </div>

      <div className="rounded-[18px] bg-card p-6 shadow-[0_0_0_1px_rgb(255_255_255/0.07)] md:p-8">
        <div className="max-w-xl space-y-2">
          <h2 className="text-balance text-lg font-semibold">Integra Instagram con Sinapsa</h2>
          <p className="text-pretty text-sm text-muted-foreground">
            Gestiona los mensajes directos de tu cuenta profesional de Instagram desde la Bandeja de
            Sinapsa. Menos cambios de pestaña, respuestas más rápidas.
          </p>
        </div>

        <ul className="mt-8 grid gap-6 md:grid-cols-3">
          {BENEFITS.map((b) => (
            <li key={b.title} className="space-y-1.5">
              <HugeiconsIcon icon={b.icon} size={22} className="text-muted-foreground" />
              <p className="text-sm font-medium">{b.title}</p>
              <p className="text-pretty text-sm text-muted-foreground">{b.text}</p>
            </li>
          ))}
        </ul>

        <div className="mt-8 flex flex-wrap items-center gap-3 border-t border-border pt-6">
          <Button onClick={() => connect.mutate()} disabled={connect.isPending}>
            {connect.isPending ? "Abriendo…" : connected.length > 0 ? "Conectar otra cuenta" : "Conectar Instagram"}
          </Button>
          <p className="text-xs text-muted-foreground">
            Necesitas una cuenta profesional de Instagram vinculada a una página de Facebook.
          </p>
          {connect.isError && <span className="text-xs text-destructive">No se pudo iniciar la conexión</span>}
        </div>
      </div>

      {connected.length > 0 && (
        <Section title="Cuentas conectadas" meta={connected.length}>
          <div className="divide-y divide-rule border-t border-border">
            {connected.map((c) => (
              <div key={c.id} className="flex items-center justify-between gap-3 py-3">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{c.display_name}</p>
                  <p className="text-xs tabular-nums text-muted-foreground">ID {c.external_id}</p>
                </div>
                <span className={c.is_connected ? "text-sm text-positive" : "text-sm text-warning"}>
                  {c.is_connected ? "Conectada" : c.status === "error" ? "Con error" : "Desconectada"}
                </span>
              </div>
            ))}
          </div>
        </Section>
      )}
    </Page>
  );
}

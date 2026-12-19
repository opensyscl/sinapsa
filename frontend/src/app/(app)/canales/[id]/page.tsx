"use client";

import Link from "next/link";
import { useParams, useRouter } from "next/navigation";
import { toast } from "sonner";
import dayjs from "dayjs";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  Activity01Icon,
  ArrowLeft01Icon,
  Cancel01Icon,
  Mailbox01Icon,
  RefreshIcon,
} from "@hugeicons/core-free-icons";
import { Page, Section } from "@/components/app/Page";
import { Button, buttonVariants } from "@/components/ui/Button";
import {
  ChannelStatusBadge,
  channelIcon,
  channelTypeLabel,
  connectedViaLabel,
  externalIdLabel,
} from "@/components/channels/channelMeta";
import {
  useChannel,
  useChannelHealthCheck,
  useDisconnectChannel,
  type Channel,
} from "@/lib/queries/channels";

const fmt = (d: string | null | undefined) => (d ? dayjs(d).format("DD/MM/YYYY HH:mm") : null);
const str = (v: unknown) => (typeof v === "string" && v !== "" ? v : null);

function Row({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="grid gap-1 py-3 sm:grid-cols-[200px_1fr] sm:gap-4">
      <dt className="text-sm text-muted-foreground">{label}</dt>
      <dd className="min-w-0 break-words text-sm">{children}</dd>
    </div>
  );
}

function Stat({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="rounded-[14px] bg-card px-4 py-3 shadow-[0_0_0_1px_rgb(255_255_255/0.07)]">
      <p className="text-xs text-muted-foreground">{label}</p>
      <p className="mt-1 text-lg font-semibold tabular-nums">{value}</p>
    </div>
  );
}

// Filas que dependen del canal y de cómo se conectó
function connectionRows(c: Channel) {
  const cfg = c.config ?? {};
  const username = str(cfg.username);
  const rows: [string, React.ReactNode][] = [
    ["Cómo se conectó", connectedViaLabel(c)],
  ];
  if (username) rows.push(["Cuenta", `@${username}`]);
  if (str(cfg.name)) rows.push(["Nombre", str(cfg.name)]);
  if (str(cfg.account_type)) rows.push(["Tipo de cuenta", str(cfg.account_type)]);
  if (str(cfg.page_name)) rows.push(["Página de Facebook", str(cfg.page_name)]);
  rows.push([externalIdLabel[c.type], <code key="ext">{c.external_id}</code>]);
  if (c.meta_business_id)
    rows.push([c.type === "whatsapp" ? "WABA" : "ID de página", <code key="biz">{c.meta_business_id}</code>]);
  return rows;
}

export default function ChannelDetailPage() {
  const { id } = useParams<{ id: string }>();
  const router = useRouter();
  const query = useChannel(Number(id));
  const healthCheck = useChannelHealthCheck();
  const disconnect = useDisconnectChannel();

  const back = (
    <Link
      href="/canales"
      className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
    >
      <HugeiconsIcon icon={ArrowLeft01Icon} size={16} />
      Conexiones
    </Link>
  );

  if (query.isLoading)
    return (
      <Page>
        {back}
        <p className="text-sm text-muted-foreground">Cargando…</p>
      </Page>
    );

  if (!query.data)
    return (
      <Page>
        {back}
        <p className="text-sm text-muted-foreground">No encontramos esta conexión.</p>
      </Page>
    );

  const { channel: c, stats } = query.data;
  const Icon = channelIcon[c.type];
  const metadata = c.client_metadata && Object.keys(c.client_metadata).length > 0 ? c.client_metadata : null;

  return (
    <Page className="max-w-4xl gap-8">
      <div className="space-y-5">
        {back}
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div className="flex min-w-0 items-center gap-3">
            <div className="flex size-11 shrink-0 items-center justify-center rounded-[12px] bg-accent">
              <HugeiconsIcon icon={Icon} size={24} />
            </div>
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-2">
                <h1 className="truncate text-[22px] font-semibold leading-tight tracking-tight">{c.display_name}</h1>
                <ChannelStatusBadge status={c.status} />
              </div>
              <p className="text-sm text-muted-foreground">
                {channelTypeLabel[c.type]} · {connectedViaLabel(c)}
              </p>
            </div>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <Button
              variant="outline"
              size="sm"
              disabled={healthCheck.isPending}
              onClick={() =>
                healthCheck.mutate(c.id, {
                  onSuccess: ({ ok }) => toast[ok ? "success" : "error"](ok ? "La conexión responde" : "La conexión falló"),
                  onError: () => toast.error("La conexión falló"),
                })
              }
            >
              <HugeiconsIcon icon={RefreshIcon} size={14} />
              {healthCheck.isPending ? "Probando…" : "Probar conexión"}
            </Button>
            <Link href="/inbox" className={buttonVariants({ variant: "outline", size: "sm" })}>
              <HugeiconsIcon icon={Mailbox01Icon} size={14} />
              Bandeja
            </Link>
            <Link href={`/registros?channel_id=${c.id}`} className={buttonVariants({ variant: "outline", size: "sm" })}>
              <HugeiconsIcon icon={Activity01Icon} size={14} />
              Registros
            </Link>
          </div>
        </div>
      </div>

      {c.status === "error" && c.last_error_message && (
        <p className="rounded-lg bg-destructive/5 px-4 py-3 text-sm text-destructive">
          {c.last_error_code ? `[${c.last_error_code}] ` : ""}
          {c.last_error_message}
        </p>
      )}

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Conversaciones" value={stats.conversations} />
        <Stat label="Mensajes recibidos" value={stats.messages_inbound} />
        <Stat label="Mensajes enviados" value={stats.messages_outbound} />
        <Stat
          label="Último mensaje"
          value={stats.last_message_at ? dayjs(stats.last_message_at).format("DD/MM HH:mm") : "—"}
        />
      </div>

      <Section title="Conexión">
        <dl className="divide-y divide-rule border-t border-border">
          {connectionRows(c).map(([label, value]) => (
            <Row key={label} label={label}>{value}</Row>
          ))}
          <Row label="Usuario final">{c.end_user_id ?? <span className="text-muted-foreground">Sin usuario</span>}</Row>
        </dl>
      </Section>

      <Section title="Estado">
        <dl className="divide-y divide-rule border-t border-border">
          <Row label="Conectado el">{fmt(c.created_at)}</Row>
          <Row label="Webhooks suscritos">
            {fmt(c.webhook_subscribed_at) ?? <span className="text-warning">No suscrito</span>}
          </Row>
          <Row label="Token">
            {c.token_expires_at ? (
              <>
                Vence {fmt(c.token_expires_at)}
                {c.config?.connected_via === "instagram_login" && (
                  <span className="text-muted-foreground"> · se renueva solo</span>
                )}
              </>
            ) : (
              "No vence"
            )}
          </Row>
          <Row label="Último chequeo">{fmt(c.last_health_check_at) ?? "—"}</Row>
          {c.type === "whatsapp" && <Row label="Plantillas">{c.templates_count ?? 0}</Row>}
        </dl>
      </Section>

      {metadata && (
        <Section title="Metadatos del cliente">
          <pre className="overflow-x-auto rounded-[14px] bg-muted px-4 py-3 text-xs">
            {JSON.stringify(metadata, null, 2)}
          </pre>
        </Section>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-6">
        <p className="text-sm text-muted-foreground">
          Al desconectar dejas de recibir y enviar mensajes por esta cuenta.
        </p>
        <Button
          variant="outline"
          size="sm"
          disabled={disconnect.isPending || c.status === "disconnected"}
          onClick={() => {
            if (!confirm(`¿Desconectar "${c.display_name}"?`)) return;
            disconnect.mutate(c.id, {
              onSuccess: () => {
                toast.success("Conexión desconectada");
                router.push("/canales");
              },
            });
          }}
        >
          <HugeiconsIcon icon={Cancel01Icon} size={14} />
          Desconectar
        </Button>
      </div>
    </Page>
  );
}

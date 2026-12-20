"use client";

import { useState } from "react";
import Link from "next/link";
import { toast } from "sonner";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  PlusSignIcon,
  Cancel01Icon,
  CodeIcon,
  Copy01Icon,
  ConnectIcon,
  Mailbox01Icon,
  Search01Icon,
  PencilEdit02Icon,
  ArrowDown01Icon,
  ArrowUp01Icon,
} from "@hugeicons/core-free-icons";
import dayjs from "dayjs";
import { Button } from "@/components/ui/Button";
import { Card, CardHeader } from "@/components/ui/Card";
import { Badge } from "@/components/ui/Badge";
import { cn } from "@/lib/utils";
import { useApiTokens, type ApiToken } from "@/lib/queries/api-tokens";
import {
  useWebhookEndpoints,
  useDeleteWebhook,
  type WebhookEndpoint,
} from "@/lib/queries/webhooks";
import { CreateTokenDialog } from "@/components/developers/CreateTokenDialog";
import { EditTokenDialog } from "@/components/developers/EditTokenDialog";
import { CreateWebhookDialog } from "@/components/developers/CreateWebhookDialog";
import { WebhookDeliveriesDialog } from "@/components/developers/WebhookDeliveriesDialog";

function copyText(text: string, what: string) {
  navigator.clipboard.writeText(text).then(
    () => toast.success(`${what} copiado`),
    () => toast.error("No se pudo copiar"),
  );
}

// "1 dic 2026", en español sin cargar locales de dayjs
const date = (iso: string | null) =>
  iso ? new Date(iso).toLocaleDateString("es", { day: "numeric", month: "short", year: "numeric" }).replace(".", "") : "Nunca";

function tokenStatus(t: ApiToken): { label: string; tone: "positive" | "destructive" | "neutral" | "outline" } {
  if (t.is_revoked) return { label: "Revocada", tone: "neutral" };
  if (t.is_expired) return { label: "Caducada", tone: "destructive" };
  if (t.mode === "test") return { label: "Prueba", tone: "outline" };
  return { label: "Activa", tone: "positive" };
}

function permissionsLabel(scopes: string[]) {
  if (scopes.includes("*")) return "Todos";
  return scopes.length === 1 ? scopes[0] : `${scopes.length} permisos`;
}

type SortKey = "created_at" | "last_used_at" | "calls_30d";

function SortHeader({
  label,
  k,
  sort,
  onSort,
  className,
}: {
  label: string;
  k: SortKey;
  sort: { key: SortKey; desc: boolean };
  onSort: (k: SortKey) => void;
  className?: string;
}) {
  const on = sort.key === k;
  return (
    <th className={cn("h-11 pr-4 font-medium", className)}>
      <button type="button" onClick={() => onSort(k)} className={cn("inline-flex items-center gap-1 hover:text-foreground", on && "text-foreground")}>
        {label}
        <HugeiconsIcon icon={on && !sort.desc ? ArrowUp01Icon : ArrowDown01Icon} size={12} className={on ? "" : "opacity-40"} />
      </button>
    </th>
  );
}

function TokensTable({ tokens, onEdit }: { tokens: ApiToken[]; onEdit: (t: ApiToken) => void }) {
  const [query, setQuery] = useState("");
  const [sort, setSort] = useState<{ key: SortKey; desc: boolean }>({ key: "created_at", desc: true });

  const q = query.trim().toLowerCase();
  const rows = tokens
    .filter((t) => !q || [t.name, t.public_id ?? "", t.prefix, t.last_four ?? "", t.created_by?.name ?? ""].some((v) => v.toLowerCase().includes(q)))
    .sort((a, b) => {
      // Las revocadas siempre al final, como historial
      if (a.is_revoked !== b.is_revoked) return Number(a.is_revoked) - Number(b.is_revoked);
      const va = sort.key === "calls_30d" ? (a.calls_30d ?? 0) : a[sort.key] ? Date.parse(a[sort.key] as string) : 0;
      const vb = sort.key === "calls_30d" ? (b.calls_30d ?? 0) : b[sort.key] ? Date.parse(b[sort.key] as string) : 0;
      return sort.desc ? vb - va : va - vb;
    });
  const onSort = (k: SortKey) => setSort((s) => ({ key: k, desc: s.key === k ? !s.desc : true }));

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        <label className="flex h-9 w-full max-w-xs items-center gap-2 rounded-xl bg-muted px-3 text-sm">
          <HugeiconsIcon icon={Search01Icon} size={14} className="text-muted-foreground" />
          <input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Buscar por nombre, ID o clave"
            className="w-full bg-transparent outline-none placeholder:text-muted-foreground"
          />
        </label>
        <span className="text-sm text-muted-foreground tabular-nums">
          {rows.length} {rows.length === 1 ? "resultado" : "resultados"}
        </span>
      </div>

      <Card className="overflow-x-auto px-5">
        <table className="w-full min-w-[1000px] text-sm">
          <thead>
            <tr className="text-left text-xs text-muted-foreground">
              <th className="h-11 pr-4 font-medium">Nombre</th>
              <th className="h-11 pr-4 font-medium">Estado</th>
              <th className="h-11 pr-4 font-medium">ID</th>
              <th className="h-11 pr-4 font-medium">Clave</th>
              <SortHeader label="Creada" k="created_at" sort={sort} onSort={onSort} />
              <th className="h-11 pr-4 font-medium">Caduca</th>
              <SortHeader label="Último uso" k="last_used_at" sort={sort} onSort={onSort} />
              <th className="h-11 pr-4 font-medium">Creada por</th>
              <th className="h-11 pr-4 font-medium">Permisos</th>
              <SortHeader label="Llamadas 30 días" k="calls_30d" sort={sort} onSort={onSort} className="text-right" />
              <th className="h-11 w-10" />
            </tr>
          </thead>
          <tbody className="divide-y divide-rule">
            {rows.map((t) => {
              const st = tokenStatus(t);
              const off = t.is_revoked;
              return (
                <tr key={t.id} className={cn(off && "text-muted-foreground")}>
                  <td className="max-w-[200px] py-3 pr-4">
                    <div className={cn("truncate", !off && "text-foreground")}>{t.name}</div>
                  </td>
                  <td className="py-3 pr-4">
                    <Badge tone={st.tone}>{st.label}</Badge>
                  </td>
                  <td className="py-3 pr-4">
                    {t.public_id ? (
                      <button
                        type="button"
                        onClick={() => copyText(t.public_id!, "ID")}
                        className="inline-flex items-center gap-1.5 hover:text-foreground"
                        aria-label={`Copiar ID ${t.public_id}`}
                      >
                        <code className="text-xs">{t.public_id}</code>
                        <HugeiconsIcon icon={Copy01Icon} size={12} className="text-muted-foreground" />
                      </button>
                    ) : (
                      <span className="text-muted-foreground">-</span>
                    )}
                  </td>
                  <td className="py-3 pr-4">
                    <code className="text-xs">
                      {t.last_four ? `${t.prefix.slice(0, 8)}…${t.last_four}` : `${t.prefix}…`}
                    </code>
                  </td>
                  <td className="py-3 pr-4 tabular-nums">{date(t.created_at)}</td>
                  <td className={cn("py-3 pr-4 tabular-nums", t.is_expired && !off && "text-destructive")}>{date(t.expires_at)}</td>
                  <td className="py-3 pr-4 tabular-nums">{date(t.last_used_at)}</td>
                  <td className="max-w-[160px] py-3 pr-4">
                    <div className="truncate">{t.created_by?.name ?? "-"}</div>
                  </td>
                  <td className="py-3 pr-4" title={t.scopes.join("\n")}>
                    {permissionsLabel(t.scopes)}
                  </td>
                  <td className="py-3 pr-4 text-right tabular-nums">{(t.calls_30d ?? 0).toLocaleString("es")}</td>
                  <td className="py-3 text-right">
                    {!off && (
                      <button
                        type="button"
                        onClick={() => onEdit(t)}
                        className="rounded-lg p-1.5 text-muted-foreground hover:bg-accent hover:text-foreground"
                        aria-label={`Editar ${t.name}`}
                      >
                        <HugeiconsIcon icon={PencilEdit02Icon} size={16} />
                      </button>
                    )}
                  </td>
                </tr>
              );
            })}
            {!rows.length && (
              <tr>
                <td colSpan={11} className="py-8 text-center text-muted-foreground">
                  Ninguna clave coincide con «{query}».
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </Card>
    </div>
  );
}

function WebhookRow({
  endpoint,
  onOpenDeliveries,
}: {
  endpoint: WebhookEndpoint;
  onOpenDeliveries: (e: WebhookEndpoint) => void;
}) {
  const del = useDeleteWebhook();
  return (
    <Card className="p-5">
      <div className="flex flex-wrap items-start gap-4">
        <div className="flex-1 min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <code className="truncate font-mono text-sm">{endpoint.url}</code>
            <Badge
              tone={
                endpoint.status === "active"
                  ? "positive"
                  : endpoint.status === "failing"
                    ? "destructive"
                    : "neutral"
              }
            >
              {endpoint.status}
            </Badge>
          </div>
          {endpoint.description && (
            <p className="mt-0.5 text-xs text-muted-foreground">{endpoint.description}</p>
          )}
          <div className="mt-2 flex flex-wrap gap-1">
            {endpoint.events.map((e) => (
              <code
                key={e}
                className="rounded-md bg-accent px-1.5 py-0.5 text-xs"
              >
                {e}
              </code>
            ))}
          </div>
          <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-0.5 text-[11px] text-muted-foreground">
            {endpoint.last_success_at && (
              <span>último OK {dayjs(endpoint.last_success_at).format("DD/MM HH:mm")}</span>
            )}
            {endpoint.consecutive_failures > 0 && (
              <span className="text-destructive">
                {endpoint.consecutive_failures} fallos consecutivos
              </span>
            )}
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" size="sm" onClick={() => onOpenDeliveries(endpoint)}>
            Ver deliveries
          </Button>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => {
              if (!confirm(`¿Eliminar webhook ${endpoint.url}?`)) return;
              del.mutate(endpoint.id, {
                onSuccess: () => toast.success("Webhook eliminado"),
              });
            }}
            disabled={del.isPending}
          >
            <HugeiconsIcon icon={Cancel01Icon} size={14} />
            Eliminar
          </Button>
        </div>
      </div>
    </Card>
  );
}

function CurlSnippet() {
  const [copied, setCopied] = useState(false);
  const snippet = `# Sustituye sk_live_xxx por tu token real
curl -X POST https://api.sinapsahq.com/api/v1/messages \\
  -H "Authorization: Bearer sk_live_xxx" \\
  -H "Idempotency-Key: $(uuidgen)" \\
  -H "Content-Type: application/json" \\
  -d '{
    "channel_id": 1,
    "to": { "contact_id": 1 },
    "type": "text",
    "text": { "body": "Hola desde mi app" }
  }'`;

  return (
    <Card className="p-5">
      <CardHeader className="flex flex-row items-center justify-between p-0 pb-3">
        <div>
          <h3 className="text-base font-semibold tracking-tight">Quickstart</h3>
          <p className="text-xs text-muted-foreground mt-0.5">
            Envía un mensaje desde la línea de comandos.
          </p>
        </div>
        <Button
          variant="outline"
          size="sm"
          onClick={async () => {
            await navigator.clipboard.writeText(snippet);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
          }}
        >
          <HugeiconsIcon icon={Copy01Icon} size={12} />
          {copied ? "Copiado" : "Copiar"}
        </Button>
      </CardHeader>
      <pre className="mt-3 overflow-x-auto rounded-[14px] bg-muted p-4 text-xs font-mono leading-relaxed">
        {snippet}
      </pre>
    </Card>
  );
}

export default function DevelopersPage() {
  const [tab, setTab] = useState<"tokens" | "webhooks">("tokens");
  const [openCreateToken, setOpenCreateToken] = useState(false);
  const [openCreateWebhook, setOpenCreateWebhook] = useState(false);
  const [deliveriesFor, setDeliveriesFor] = useState<WebhookEndpoint | null>(null);
  const [editing, setEditing] = useState<ApiToken | null>(null);
  const tokens = useApiTokens();
  const webhooks = useWebhookEndpoints();

  return (
    <main className="mx-auto flex w-full max-w-[1280px] flex-1 flex-col gap-7 px-[clamp(1rem,3vw,2rem)] pt-7 pb-16">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="space-y-1">
          <h1 className="text-[24px] font-semibold leading-tight tracking-tight">Desarrolladores</h1>
          <p className="text-sm text-muted-foreground">
            Tokens API, webhooks salientes y documentación.{" "}
            <Link href="/docs" className="text-foreground underline underline-offset-2">
              Guías de integración
            </Link>
          </p>
        </div>
        {tab === "tokens" ? (
          <Button onClick={() => setOpenCreateToken(true)}>
            <HugeiconsIcon icon={PlusSignIcon} size={16} />
            Crear token
          </Button>
        ) : (
          <Button onClick={() => setOpenCreateWebhook(true)}>
            <HugeiconsIcon icon={PlusSignIcon} size={16} />
            Suscribir webhook
          </Button>
        )}
      </div>

      <div className="flex w-fit items-center gap-0.5 rounded-[12px] bg-muted p-[3px]">
        <button
          type="button"
          onClick={() => setTab("tokens")}
          className={cn(
            "inline-flex h-7 items-center gap-2 rounded-[9px] px-3 text-[13px] font-medium transition-colors",
            tab === "tokens"
              ? "bg-accent text-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.06),0_1px_2px_rgb(0_0_0/0.4)]"
              : "text-muted-foreground",
          )}
        >
          <HugeiconsIcon icon={CodeIcon} size={14} />
          Tokens API
        </button>
        <button
          type="button"
          onClick={() => setTab("webhooks")}
          className={cn(
            "inline-flex h-7 items-center gap-2 rounded-[9px] px-3 text-[13px] font-medium transition-colors",
            tab === "webhooks"
              ? "bg-accent text-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.06),0_1px_2px_rgb(0_0_0/0.4)]"
              : "text-muted-foreground",
          )}
        >
          <HugeiconsIcon icon={ConnectIcon} size={14} />
          Webhooks
        </button>
      </div>

      {tab === "tokens" && (
        <div className="space-y-3">
          {tokens.isLoading && (
            <Card className="p-8 text-center text-sm text-muted-foreground">Cargando…</Card>
          )}
          {tokens.data?.data.length === 0 && (
            <Card className="p-10 text-center">
              <CardHeader className="space-y-3 text-center">
                <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-[12px] bg-accent">
                  <HugeiconsIcon icon={CodeIcon} size={22} />
                </div>
                <h3 className="text-lg font-semibold tracking-tight">Aún sin tokens</h3>
                <p className="text-sm text-muted-foreground">
                  Crea tu primer token para empezar a llamar a la API.
                </p>
                <div className="flex justify-center pt-2">
                  <Button onClick={() => setOpenCreateToken(true)}>
                    <HugeiconsIcon icon={PlusSignIcon} size={16} />
                    Crear token
                  </Button>
                </div>
              </CardHeader>
            </Card>
          )}
          {!!tokens.data?.data.length && <TokensTable tokens={tokens.data.data} onEdit={setEditing} />}
          <CurlSnippet />
        </div>
      )}

      {tab === "webhooks" && (
        <div className="space-y-3">
          {webhooks.isLoading && (
            <Card className="p-8 text-center text-sm text-muted-foreground">Cargando…</Card>
          )}
          {webhooks.data?.data.length === 0 && (
            <Card className="p-10 text-center">
              <CardHeader className="space-y-3 text-center">
                <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-[12px] bg-accent">
                  <HugeiconsIcon icon={Mailbox01Icon} size={22} />
                </div>
                <h3 className="text-lg font-semibold tracking-tight">Sin webhooks</h3>
                <p className="text-sm text-muted-foreground">
                  Suscribe una URL para recibir eventos en tiempo real.
                </p>
                <div className="flex justify-center pt-2">
                  <Button onClick={() => setOpenCreateWebhook(true)}>
                    <HugeiconsIcon icon={PlusSignIcon} size={16} />
                    Suscribir webhook
                  </Button>
                </div>
              </CardHeader>
            </Card>
          )}
          {webhooks.data?.data.map((e) => (
            <WebhookRow key={e.id} endpoint={e} onOpenDeliveries={setDeliveriesFor} />
          ))}
        </div>
      )}

      <CreateTokenDialog open={openCreateToken} onClose={() => setOpenCreateToken(false)} />
      <EditTokenDialog token={editing} onClose={() => setEditing(null)} />
      <CreateWebhookDialog open={openCreateWebhook} onClose={() => setOpenCreateWebhook(false)} />
      <WebhookDeliveriesDialog
        open={!!deliveriesFor}
        onClose={() => setDeliveriesFor(null)}
        endpoint={deliveriesFor}
      />
    </main>
  );
}
